<?php
/**
 * An image a synced pattern shows with values of its own in one place
 *
 * @package Albert
 * @subpackage Media
 * @since      1.7.0
 */

namespace Albert\Media;

defined( 'ABSPATH' ) || exit;

use WP_Post;

/**
 * Reads and sets the pattern overrides of one synced pattern instance (core/block).
 *
 * WordPress fills each attribute a pattern's block binds to core/pattern-overrides
 * from the instance's `content[<name>][<attribute>]`, for every block with that
 * `metadata.name`, and keeps the pattern's value where it is missing or null, so
 * an empty alt is an override of its own.
 *
 * Older shapes, `overrides` (6.5) and items that wrap their values in `values`,
 * show nothing on the front end: render_block_core_block() migrates only a local
 * copy, and the bindings read the block context, the stored `content`. Opening the
 * post in the editor migrates them, but only while `overrides` exists or every
 * `content` item is wrapped.
 *
 * @since 1.7.0
 */
class PatternOverride {

	/**
	 * The block bindings source of pattern overrides.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private const SOURCE = 'core/pattern-overrides';

	/**
	 * Parsed patterns of this request, by ref, with the content they were parsed from.
	 *
	 * @since 1.7.0
	 * @var array<int, array{0: string, 1: array<mixed>}>
	 */
	private static array $parsed = [];

	/**
	 * The names an instance has overrides for, in any shape.
	 *
	 * @param array<string, mixed> $attributes The core/block's attributes.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	public static function names( array $attributes ): array {
		$names = [];
		foreach ( [ 'content', 'overrides' ] as $key ) {
			foreach ( is_array( $attributes[ $key ] ?? null ) ? $attributes[ $key ] : [] as $name => $values ) {
				if ( is_array( $values ) ) {
					$names[] = (string) $name;
				}
			}
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * How one instance shows this attachment as a pattern image with this name, or null when it does not.
	 *
	 * Only `content[<name>]` without `values` counts as shown. An older shape
	 * for the name is reported as `legacy`, with what the front end shows now.
	 *
	 * @param array<string, mixed> $attributes    The core/block's attributes.
	 * @param string               $name          The `metadata.name` in the pattern.
	 * @param int                  $attachment_id The media file.
	 *
	 * @return array{block: array<string, mixed>, id: int, id_overridden: bool, alt: string, alt_bound: bool, alt_overridden: bool, hidden: bool, link: string, link_named: bool, caption: string|null, legacy: bool, alt_applies_to: int, link_only: string}|null
	 *         `hidden`: the pattern's image has role="none", which no override removes. `caption`: the overriding caption, null when the
	 *         pattern's shows. `alt_applies_to`: the images of that name an alt override goes to. `link_only`: the link of one of them
	 *         that is all there is in it, '' when none.
	 * @since 1.7.0
	 */
	public static function image( array $attributes, string $name, int $attachment_id ): ?array {
		$images = self::images( $attributes, $name );
		$alt_to = array_filter( $images, static fn( array $image ): bool => $image['alt_bound'] );
		$linked = array_values( array_filter( $alt_to, static fn( array $image ): bool => $image['link'] !== '' && ! $image['link_named'] ) );

		foreach ( $images as $image ) {
			if ( $image['id'] === $attachment_id ) {
				return $image + [
					'legacy'         => self::is_legacy( $attributes, $name ),
					'alt_applies_to' => count( $alt_to ),
					'link_only'      => $linked[0]['link'] ?? '',
				];
			}
		}

		return null;
	}

	/**
	 * Set the alt text one instance gives the pattern's images with this name.
	 *
	 * Writes `content[<name>]` in the current shape, keeping its other values.
	 * Values that never showed are dropped, as the editor would otherwise put
	 * them over what shows: for this name, `overrides[<name>]` and the `values` of
	 * `content[<name>]`; for another name, `overrides[<other>]` when
	 * `content[<other>]` exists. Any other `overrides[<other>]` moves to
	 * `content` still wrapped in `values`, so nothing that did not show starts to.
	 *
	 * @param array<string, mixed> $block Parsed core/block.
	 * @param string               $name  The `metadata.name` in the pattern.
	 * @param string               $alt   The alt text; empty marks the images as decorative here.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, list<string>>} The block, and the keys dropped per name; the replaced alt is not one.
	 * @since 1.7.0
	 */
	public static function set_alt( array $block, string $name, string $alt ): array {
		$attributes = (array) ( $block['attrs'] ?? [] );
		$content    = is_array( $attributes['content'] ?? null ) ? $attributes['content'] : [];
		$dropped    = [];

		// The editor replaces `content` with `overrides` while that exists, which
		// would drop this alt. Its items move to `content` still wrapped, so they
		// keep showing nothing.
		foreach ( is_array( $attributes['overrides'] ?? null ) ? $attributes['overrides'] : [] as $other => $values ) {
			if ( ! is_array( $values ) ) {
				continue;
			}
			$values = self::wraps( $values ) ? $values : [ 'values' => $values ];
			if ( ! array_key_exists( $other, $content ) ) {
				$content[ $other ] = $values;
			} else {
				$dropped[ $other ] = array_keys( $values['values'] );
			}
		}
		unset( $attributes['overrides'] );

		$values = is_array( $content[ $name ] ?? null ) ? $content[ $name ] : [];
		if ( isset( $values['values'] ) ) {
			$dropped[ $name ] = [ ...( $dropped[ $name ] ?? [] ), ...( is_array( $values['values'] ) ? array_keys( $values['values'] ) : [ 'values' ] ) ];
		}
		unset( $values['values'] );
		$values['alt']         = $alt;
		$content[ $name ]      = $values;
		$attributes['content'] = $content;
		$block['attrs']        = $attributes;

		$report = [];
		foreach ( $dropped as $other => $keys ) {
			$keys = array_unique( array_map( 'strval', $keys ) );
			$keys = array_values( (string) $other === $name ? array_diff( $keys, [ 'alt' ] ) : $keys );
			if ( $keys !== [] ) {
				$report[ (string) $other ] = $keys;
			}
		}

		return [ $block, $report ];
	}

	/**
	 * What one instance shows for each Image block with this name that takes an id or alt override.
	 *
	 * Mirrors _block_bindings_pattern_overrides_get_value(): one override feeds
	 * every block with the name.
	 *
	 * @param array<string, mixed> $attributes The core/block's attributes.
	 * @param string               $name       The `metadata.name` in the pattern.
	 *
	 * @return list<array{block: array<string, mixed>, id: int, id_overridden: bool, alt: string, alt_bound: bool, alt_overridden: bool, hidden: bool, link: string, link_named: bool, caption: string|null}>
	 * @since 1.7.0
	 */
	private static function images( array $attributes, string $name ): array {
		$content = is_array( $attributes['content'] ?? null ) ? $attributes['content'] : [];
		$values  = is_array( $content[ $name ] ?? null ) ? $content[ $name ] : [];
		$found   = [];

		foreach ( self::named( (int) ( $attributes['ref'] ?? 0 ), $name ) as $block ) {
			$id_bound  = self::binds( $block, 'id' );
			$alt_bound = self::binds( $block, 'alt' );
			if ( ! $id_bound && ! $alt_bound ) {
				continue;
			}

			$markup         = ImageMarkup::find( (string) $block['innerHTML'], 0, true )[0] ?? null;
			$own_id         = (int) ( $block['attrs']['id'] ?? 0 );
			$id_overridden  = $id_bound && isset( $values['id'] ) && (int) $values['id'] > 0 && (int) $values['id'] !== $own_id;
			$alt_overridden = $alt_bound && isset( $values['alt'] ) && is_scalar( $values['alt'] );
			$caption        = self::binds( $block, 'caption' ) && isset( $values['caption'] ) && is_scalar( $values['caption'] ) ? trim( wp_strip_all_tags( (string) $values['caption'] ) ) : null;

			$found[] = [
				'block'          => $block,
				'id'             => $id_overridden ? (int) $values['id'] : $own_id,
				'id_overridden'  => $id_overridden,
				'alt'            => $alt_overridden ? trim( (string) $values['alt'] ) : (string) ( $markup['alt'] ?? '' ),
				'alt_bound'      => $alt_bound,
				'alt_overridden' => $alt_overridden,
				'hidden'         => in_array( $markup['role'] ?? '', [ 'none', 'presentation' ], true ),
				'link'           => (string) ( $markup['link'] ?? '' ),
				'link_named'     => (bool) ( $markup['link_named'] ?? false ),
				'caption'        => $caption,
			];
		}

		return $found;
	}

	/**
	 * Whether the instance keeps an override for this name in a shape the front end does not show.
	 *
	 * @param array<string, mixed> $attributes The core/block's attributes.
	 * @param string               $name       The `metadata.name`.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function is_legacy( array $attributes, string $name ): bool {
		$content = is_array( $attributes['content'] ?? null ) ? $attributes['content'] : [];
		$older   = is_array( $attributes['overrides'] ?? null ) ? $attributes['overrides'] : [];

		return ( is_array( $content[ $name ] ?? null ) && self::wraps( $content[ $name ] ) ) || is_array( $older[ $name ] ?? null );
	}

	/**
	 * Whether override values are wrapped in `values`, as the editor's deprecation checks.
	 *
	 * @param array<mixed> $values One name's values.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function wraps( array $values ): bool {
		return isset( $values['values'] ) && is_array( $values['values'] ) && ! wp_is_numeric_array( $values['values'] );
	}

	/**
	 * Every Image block with this name in a pattern WordPress renders.
	 *
	 * @param int    $ref  The wp_block post.
	 * @param string $name The `metadata.name`.
	 *
	 * @return list<array<string, mixed>> Parsed blocks.
	 * @since 1.7.0
	 */
	private static function named( int $ref, string $name ): array {
		// The bindings source skips a block whose name is empty().
		$pattern = $ref > 0 && ! empty( $name ) ? get_post( $ref ) : null;

		// render_block_core_block() shows nothing for these.
		if ( ! $pattern instanceof WP_Post || $pattern->post_type !== 'wp_block' || $pattern->post_status !== 'publish' || $pattern->post_password !== '' ) {
			return [];
		}

		// One pattern is often used many times; parse it once while its content is the same.
		if ( ( self::$parsed[ $ref ][0] ?? null ) !== $pattern->post_content ) {
			self::$parsed[ $ref ] = [ $pattern->post_content, parse_blocks( $pattern->post_content ) ];
		}

		return self::find_named( self::$parsed[ $ref ][1], $name );
	}

	/**
	 * Every Image block with this name in a parsed list, depth first.
	 *
	 * A nested pattern instance has no inner blocks here, as its own `content`
	 * is what its blocks read.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @param string       $name   The `metadata.name`.
	 *
	 * @return list<array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function find_named( array $blocks, string $name ): array {
		$found = [];
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ( $block['blockName'] ?? null ) === 'core/image' && (string) ( $block['attrs']['metadata']['name'] ?? '' ) === $name ) {
				$found[] = $block;
			}
			array_push( $found, ...self::find_named( (array) ( $block['innerBlocks'] ?? [] ), $name ) );
		}

		return $found;
	}

	/**
	 * Whether WordPress fills this attribute of the block from the instance's overrides.
	 *
	 * Mirrors WP_Block::process_block_bindings(): `__default` (6.6) binds every
	 * supported attribute that has no binding of its own.
	 *
	 * @param array<string, mixed> $block     Parsed block.
	 * @param string               $attribute The attribute.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function binds( array $block, string $attribute ): bool {
		$bindings = $block['attrs']['metadata']['bindings'] ?? null;
		if ( ! is_array( $bindings ) || ! in_array( $attribute, get_block_bindings_supported_attributes( (string) $block['blockName'] ), true ) ) {
			return false;
		}

		$binding = $bindings[ $attribute ] ?? $bindings['__default'] ?? null;

		return is_array( $binding ) && ( $binding['source'] ?? null ) === self::SOURCE;
	}
}
