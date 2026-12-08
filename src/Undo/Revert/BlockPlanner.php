<?php
/**
 * Plans a revert of post content block by block.
 *
 * @package Albert
 * @subpackage Undo\Revert
 * @since      1.7.0
 */

namespace Albert\Undo\Revert;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\BlockTree;
use Albert\Undo\Preview;

/**
 * Takes out the blocks an assistant changed and leaves the ones a person
 * changed since.
 *
 * Works on top-level blocks: an edit inside a Group changes the Group's hash,
 * so a nested change is one change to its top-level block. What the assistant
 * did is the difference between the content before and after its call, as
 * runs of blocks ("hunks") between blocks both kept. A hunk comes out only
 * when every block the assistant left is still in the live content, in a row;
 * a block it removed goes back after the block that preceded it, or before
 * the one that followed it. Blocks have no id, so all matching is by hash and
 * order, never by position alone.
 *
 * When more than half of the assistant's blocks are no longer in the content,
 * the content was rearranged too much to tell its blocks from a person's:
 * the plan says `blocks_unmatched` and nothing is written.
 *
 * @since 1.7.0
 */
final class BlockPlanner {

	/**
	 * Plan one change's content against the live content.
	 *
	 * @param string            $before     The content before the change.
	 * @param array<int, mixed> $after_tree The block tree the change left.
	 * @param string            $live       The content now (or as planned so far in a batch).
	 *
	 * @return array{parts: array<int, array<string, mixed>>, content: string|null}
	 *         One part per hunk, and the content to write when any comes back.
	 * @since 1.7.0
	 */
	public static function plan( string $before, array $after_tree, string $live ): array {
		$before_blocks = self::top_level( $before );
		$live_blocks   = self::top_level( $live );
		$after         = array_map( static fn( $node ): string => (string) $node[1], $after_tree );
		$after_names   = array_map( static fn( $node ): string => (string) $node[0], $after_tree );
		$before_hashes = array_map( [ BlockTree::class, 'hash' ], $before_blocks );
		$live_hashes   = array_map( [ BlockTree::class, 'hash' ], $live_blocks );

		$hunks = self::hunks( $before_hashes, $after );
		if ( $hunks === [] ) {
			return [
				'parts'   => [],
				'content' => null,
			];
		}

		// Where each block the assistant left is now.
		$at        = self::matches( $after, $live_hashes );
		$unmatched = count( $after ) - count( $at );

		if ( $after !== [] && $unmatched * 2 > count( $after ) ) {
			return [
				'parts'   => [
					[
						'key'     => 'post:post_content',
						'kind'    => 'field',
						'label'   => __( 'Changed the content', 'albert-ai-butler' ),
						'outcome' => RevertPlan::CANNOT,
						'reason'  => Reason::BLOCKS_UNMATCHED,
					],
				],
				'content' => null,
			];
		}

		$parts = [];
		$edits = [];
		$keys  = [];

		foreach ( $hunks as $hunk ) {
			[ $b_from, $b_to, $a_from, $a_to ] = $hunk;

			$restore = array_slice( $before_blocks, $b_from, $b_to - $b_from );
			$part    = self::describe( $restore, array_slice( $after_names, $a_from, $a_to - $a_from ), array_slice( $after, $a_from, $a_to - $a_from ), $a_from > 0 ? $after[ $a_from - 1 ] : null );

			// Identical blocks share a hash; the part key still has to be unique.
			$keys[ $part['key'] ] = ( $keys[ $part['key'] ] ?? 0 ) + 1;
			if ( $keys[ $part['key'] ] > 1 ) {
				$part['key'] .= '-' . $keys[ $part['key'] ];
			}

			$place = self::place( $at, $a_from, $a_to, count( $after ), count( $live_blocks ) );
			if ( is_string( $place ) ) {
				$parts[] = $part + [
					'outcome' => RevertPlan::STAYS,
					'reason'  => $place,
				];
				continue;
			}

			$parts[] = $part + [
				'outcome' => RevertPlan::BACK,
				'reason'  => null,
			];
			$edits[] = [ $place[0], $place[1], $restore, count( $edits ) ];
		}

		if ( $edits === [] ) {
			return [
				'parts'   => $parts,
				'content' => null,
			];
		}

		// From the end, so earlier positions stay valid; at one position, the
		// later hunk first, so the earlier one lands before it.
		usort( $edits, static fn( $a, $b ) => [ $b[0], $b[3] ] <=> [ $a[0], $a[3] ] );
		foreach ( $edits as [ $position, $length, $blocks ] ) {
			array_splice( $live_blocks, $position, $length, $blocks );
		}

		return [
			'parts'   => $parts,
			'content' => self::serialize( $live_blocks ),
		];
	}

	/**
	 * What one change did to the content, block by block, as text to show
	 * side by side. Each hunk is a run of blocks it changed, added or removed.
	 *
	 * @param string                $before     The content before the change.
	 * @param array<int, mixed>     $after_tree The block tree the change left.
	 * @param array<string, string> $after_text Text of the blocks it left, by hash ({@see Preview}).
	 *
	 * @return array<int, array{key: string, label: string, block: array<string, mixed>, was: string|null, now: string|null}>
	 * @since 1.7.0
	 */
	public static function diff( string $before, array $after_tree, array $after_text ): array {
		$before_blocks = self::top_level( $before );
		$after         = array_map( static fn( $node ): string => (string) $node[1], $after_tree );
		$after_names   = array_map( static fn( $node ): string => (string) $node[0], $after_tree );
		$hunks         = [];

		foreach ( self::hunks( array_map( [ BlockTree::class, 'hash' ], $before_blocks ), $after ) as [ $b_from, $b_to, $a_from, $a_to ] ) {
			$restore = array_slice( $before_blocks, $b_from, $b_to - $b_from );
			$hashes  = array_slice( $after, $a_from, $a_to - $a_from );
			$part    = self::describe( $restore, array_slice( $after_names, $a_from, $a_to - $a_from ), $hashes, $a_from > 0 ? $after[ $a_from - 1 ] : null );
			$was     = array_filter( array_map( static fn( array $block ): ?string => Preview::text( serialize_block( $block ) ), $restore ) );
			$now     = array_filter( array_map( static fn( string $hash ): ?string => $after_text[ $hash ] ?? null, $hashes ) );

			$hunks[] = [
				'key'   => $part['key'],
				'label' => $part['label'],
				'block' => $part['block'],
				'was'   => $was === [] ? null : implode( "\n", $was ),
				'now'   => $now === [] ? null : implode( "\n", $now ),
			];
		}

		return $hunks;
	}

	/**
	 * Where the first block a hunk left is in some content now, so the block
	 * editor can point at it. Always one top-level index: hunks are top-level
	 * blocks, so a change inside a Group points at the Group. Null for a hunk
	 * that only removed blocks, whose block is no longer there, or whose block
	 * has identical twins: pointing at none beats pointing at the wrong one.
	 *
	 * @param string             $key  A hunk's key, as {@see self::diff()} gives it.
	 * @param array<int, string> $live Top-level block hashes of the content now.
	 *
	 * @return array<int, int>|null
	 * @since 1.7.0
	 */
	public static function path( string $key, array $live ): ?array {
		$hash = explode( '#', $key, 2 )[1] ?? '';
		if ( $hash === '' || str_starts_with( $hash, 'after-' ) ) {
			return null;
		}

		$found = array_keys( $live, $hash, true );

		return count( $found ) === 1 ? [ (int) $found[0] ] : null;
	}

	/**
	 * Which of one change's block parts are still in place in some content,
	 * given only that content's top-level block hashes: the parts
	 * {@see self::plan()} would bring back. Keys as `plan()` gives them.
	 *
	 * @param string             $before      The content before the change.
	 * @param array<int, mixed>  $after_tree  The block tree the change left.
	 * @param array<int, string> $live_hashes Top-level block hashes of the content to check.
	 *
	 * @return array<string, bool> Part key => in place. Empty when the content
	 *         was rearranged too much to tell (`blocks_unmatched`).
	 * @since 1.7.0
	 */
	public static function intact( string $before, array $after_tree, array $live_hashes ): array {
		$before_blocks = self::top_level( $before );
		$after         = array_map( static fn( $node ): string => (string) $node[1], $after_tree );
		$after_names   = array_map( static fn( $node ): string => (string) $node[0], $after_tree );
		$at            = self::matches( $after, $live_hashes );

		if ( $after !== [] && ( count( $after ) - count( $at ) ) * 2 > count( $after ) ) {
			return [];
		}

		$intact = [];
		$keys   = [];
		foreach ( self::hunks( array_map( [ BlockTree::class, 'hash' ], $before_blocks ), $after ) as [ $b_from, $b_to, $a_from, $a_to ] ) {
			$part = self::describe( array_slice( $before_blocks, $b_from, $b_to - $b_from ), array_slice( $after_names, $a_from, $a_to - $a_from ), array_slice( $after, $a_from, $a_to - $a_from ), $a_from > 0 ? $after[ $a_from - 1 ] : null );

			$keys[ $part['key'] ] = ( $keys[ $part['key'] ] ?? 0 ) + 1;
			$key                  = $keys[ $part['key'] ] > 1 ? $part['key'] . '-' . $keys[ $part['key'] ] : $part['key'];

			$intact[ $key ] = ! is_string( self::place( $at, $a_from, $a_to, count( $after ), count( $live_hashes ) ) );
		}

		return $intact;
	}

	/**
	 * Top-level block hashes of some content.
	 *
	 * @param string $content The content.
	 *
	 * @return array<int, string>
	 * @since 1.7.0
	 */
	public static function hashes( string $content ): array {
		return array_map( [ BlockTree::class, 'hash' ], self::top_level( $content ) );
	}

	/**
	 * Top-level blocks of some content, without the whitespace between them.
	 *
	 * @param string $content The content.
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.7.0
	 */
	public static function top_level( string $content ): array {
		$blocks = [];

		foreach ( parse_blocks( $content ) as $block ) {
			if ( is_array( $block ) && BlockTree::hash( $block ) !== '' ) {
				$blocks[] = $block;
			}
		}

		return $blocks;
	}

	/**
	 * Blocks back to content, one blank line between them as the editor saves.
	 *
	 * @param array<int, array<string, mixed>> $blocks The blocks.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function serialize( array $blocks ): string {
		return implode( "\n\n", array_map( 'serialize_block', $blocks ) );
	}

	/**
	 * Where a hunk's blocks are in the live content, as `[ position, length ]`
	 * to replace, or the reason it stays.
	 *
	 * @param array<int, int> $at         After index => live index.
	 * @param int             $a_from     First after index of the hunk.
	 * @param int             $a_to       One past its last.
	 * @param int             $after_size Blocks the change left.
	 * @param int             $live_size  Blocks now.
	 *
	 * @return array{0: int, 1: int}|string
	 */
	private static function place( array $at, int $a_from, int $a_to, int $after_size, int $live_size ) {
		if ( $a_to > $a_from ) {
			$first = $at[ $a_from ] ?? null;
			for ( $i = $a_from; $i < $a_to; $i++ ) {
				if ( ! isset( $at[ $i ] ) || $at[ $i ] !== $first + ( $i - $a_from ) ) {
					return Reason::CHANGED_SINCE;
				}
			}

			return [ (int) $first, $a_to - $a_from ];
		}

		// The assistant only removed blocks: put them back next to a neighbour that survived.
		if ( $a_from === 0 ) {
			return [ 0, 0 ];
		}
		if ( isset( $at[ $a_from - 1 ] ) ) {
			return [ $at[ $a_from - 1 ] + 1, 0 ];
		}
		if ( $a_from >= $after_size ) {
			return [ $live_size, 0 ];
		}
		if ( isset( $at[ $a_from ] ) ) {
			return [ $at[ $a_from ], 0 ];
		}

		return Reason::NO_ANCHOR;
	}

	/**
	 * A part's key, label and block, from what the hunk takes out and puts back.
	 *
	 * @param array<int, array<string, mixed>> $restore   Blocks that come back.
	 * @param array<int, string>               $names     Names of the blocks the change left.
	 * @param array<int, string>               $hashes    Their hashes.
	 * @param string|null                      $preceding Hash of the block before, for a pure removal.
	 *
	 * @return array<string, mixed>
	 */
	private static function describe( array $restore, array $names, array $hashes, ?string $preceding ): array {
		$name  = $names[0] ?? ( is_string( $restore[0]['blockName'] ?? null ) ? $restore[0]['blockName'] : BlockTree::FREEFORM );
		$title = self::title( $name );

		if ( $names === [] ) {
			/* translators: 1: number of blocks, 2: block title. */
			$label = sprintf( _n( 'Removed %1$d %2$s block', 'Removed %1$d blocks, starting with a %2$s block', count( $restore ), 'albert-ai-butler' ), count( $restore ), $title );
		} elseif ( $restore === [] ) {
			/* translators: 1: number of blocks, 2: block title. */
			$label = sprintf( _n( 'Added %1$d %2$s block', 'Added %1$d blocks, starting with a %2$s block', count( $names ), 'albert-ai-butler' ), count( $names ), $title );
		} else {
			/* translators: %s: block title. */
			$label = sprintf( __( 'Changed the %s block', 'albert-ai-butler' ), $title );
		}

		$excerpt = $restore !== [] ? Preview::text( (string) ( $restore[0]['innerHTML'] ?? '' ) ) : null;

		return [
			'key'   => 'post:post_content#' . ( $hashes[0] ?? 'after-' . ( $preceding ?? 'start' ) ),
			'kind'  => 'block',
			'label' => $label,
			'block' => [
				'name'    => $name,
				'title'   => $title,
				'excerpt' => $excerpt === null ? null : mb_substr( $excerpt, 0, 60 ),
			],
		];
	}

	/**
	 * A block type's title from the registry, or its name.
	 *
	 * @param string $name Block name.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function title( string $name ): string {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );

		return $type instanceof \WP_Block_Type && $type->title !== '' ? $type->title : $name;
	}

	/**
	 * The runs where two hash lists differ, as `[ b_from, b_to, a_from, a_to ]`.
	 *
	 * @param array<int, string> $before Hashes before.
	 * @param array<int, string> $after  Hashes after.
	 *
	 * @return array<int, array{0: int, 1: int, 2: int, 3: int}>
	 */
	private static function hunks( array $before, array $after ): array {
		$pairs   = self::lcs( $before, $after );
		$pairs[] = [ count( $before ), count( $after ) ];
		$hunks   = [];
		$b       = 0;
		$a       = 0;

		foreach ( $pairs as [ $bi, $ai ] ) {
			if ( $bi > $b || $ai > $a ) {
				$hunks[] = [ $b, $bi, $a, $ai ];
			}
			$b = $bi + 1;
			$a = $ai + 1;
		}

		return $hunks;
	}

	/**
	 * Index pairs of a longest common subsequence, in order.
	 *
	 * @param array<int, string> $x One list.
	 * @param array<int, string> $y The other.
	 *
	 * @return array<int, array{0: int, 1: int}>
	 */
	private static function lcs( array $x, array $y ): array {
		$n    = count( $x );
		$m    = count( $y );
		$size = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );

		for ( $i = $n - 1; $i >= 0; $i-- ) {
			for ( $j = $m - 1; $j >= 0; $j-- ) {
				$size[ $i ][ $j ] = $x[ $i ] === $y[ $j ] ? $size[ $i + 1 ][ $j + 1 ] + 1 : max( $size[ $i + 1 ][ $j ], $size[ $i ][ $j + 1 ] );
			}
		}

		$pairs = [];
		$i     = 0;
		$j     = 0;
		while ( $i < $n && $j < $m ) {
			if ( $x[ $i ] === $y[ $j ] ) {
				$pairs[] = [ $i, $j ];
				++$i;
				++$j;
			} elseif ( $size[ $i + 1 ][ $j ] >= $size[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}

		return $pairs;
	}

	/**
	 * Where each block of one list is in another, matched in order.
	 *
	 * @param array<int, string> $after The change's blocks.
	 * @param array<int, string> $live  The live blocks.
	 *
	 * @return array<int, int> After index => live index.
	 */
	private static function matches( array $after, array $live ): array {
		$at = [];
		foreach ( self::lcs( $after, $live ) as [ $a, $l ] ) {
			$at[ $a ] = $l;
		}

		return $at;
	}
}
