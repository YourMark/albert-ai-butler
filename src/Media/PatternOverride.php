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
 * The instance keeps `content[<name>]` for each block in the pattern with that
 * `metadata.name` and bindings to core/pattern-overrides. WordPress fills the
 * bound attributes from it and keeps the pattern's value where an override is
 * missing or null, so an empty alt is an override of its own.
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
	 * Every override of an instance, by block name.
	 *
	 * Read as the editor migrates older instances: `overrides` (6.5) became
	 * `content`, and `content` items once wrapped their values in `values`.
	 *
	 * @param array<string, mixed> $attributes The core/block's attributes.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.7.0
	 */
	public static function overrides( array $attributes ): array {
		$all = $attributes['content'] ?? $attributes['overrides'] ?? [];
		$out = [];

		foreach ( is_array( $all ) ? $all : [] as $name => $values ) {
			if ( ! is_array( $values ) ) {
				continue;
			}
			if ( isset( $values['values'] ) && is_array( $values['values'] ) && ! wp_is_numeric_array( $values['values'] ) ) {
				$values = $values['values'];
			}
			$out[ (string) $name ] = $values;
		}

		return $out;
	}

	/**
	 * What one instance shows for the pattern's block with this name, or null when it shows nothing.
	 *
	 * @param array<string, mixed> $attributes The core/block's attributes.
	 * @param string               $name       The block's `metadata.name` in the pattern.
	 *
	 * @return array{block: array<string, mixed>, image: bool, id: int, id_overridden: bool, alt: string, alt_bound: bool, alt_overridden: bool, hidden: bool, link: string, link_named: bool, caption: string|null}|null
	 *         `image`: the named block is a core/image. `id_overridden`: it shows another file than the pattern's. `hidden`: the pattern's image has role="none", which
	 *         no override removes. `caption`: the overriding caption, null when the pattern's shows.
	 * @since 1.7.0
	 */
	public static function image( array $attributes, string $name ): ?array {
		$block = self::named_block( (int) ( $attributes['ref'] ?? 0 ), $name );
		if ( $block === null ) {
			return null;
		}

		$values   = self::overrides( $attributes )[ $name ] ?? [];
		$is_image = ( $block['blockName'] ?? null ) === 'core/image';
		$markup   = $is_image ? ( ImageMarkup::find( (string) $block['innerHTML'], 0, true )[0] ?? null ) : null;

		$own_id         = (int) ( $block['attrs']['id'] ?? 0 );
		$id_overridden  = isset( $values['id'] ) && (int) $values['id'] > 0 && (int) $values['id'] !== $own_id && ( ! $is_image || self::binds( $block, 'id' ) );
		$alt_bound      = $is_image && self::binds( $block, 'alt' );
		$alt_overridden = $alt_bound && isset( $values['alt'] ) && is_scalar( $values['alt'] );
		$caption        = $is_image && self::binds( $block, 'caption' ) && isset( $values['caption'] ) && is_scalar( $values['caption'] ) ? trim( wp_strip_all_tags( (string) $values['caption'] ) ) : null;

		return [
			'block'          => $block,
			'image'          => $is_image,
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

	/**
	 * Set the alt text one instance gives the pattern's block with this name.
	 *
	 * Writes the current shape, `content` without `values`: WordPress reads
	 * only that when it renders, so an older instance is migrated as the editor
	 * would when it opens it.
	 *
	 * @param array<string, mixed> $block Parsed core/block.
	 * @param string               $name  The block's `metadata.name` in the pattern.
	 * @param string               $alt   The alt text; empty marks the image as decorative here.
	 *
	 * @return array<string, mixed> The block.
	 * @since 1.7.0
	 */
	public static function set_alt( array $block, string $name, string $alt ): array {
		$attributes = (array) ( $block['attrs'] ?? [] );
		$content    = self::overrides( $attributes );

		$content[ $name ]['alt'] = $alt;
		unset( $attributes['overrides'] );
		$attributes['content'] = $content;
		$block['attrs']        = $attributes;

		return $block;
	}

	/**
	 * The first block with this name in a pattern WordPress renders, depth first.
	 *
	 * @param int    $ref  The wp_block post.
	 * @param string $name The block's `metadata.name`.
	 *
	 * @return array<string, mixed>|null Parsed block.
	 * @since 1.7.0
	 */
	private static function named_block( int $ref, string $name ): ?array {
		$pattern = $ref > 0 ? get_post( $ref ) : null;

		// render_block_core_block() shows nothing for these.
		if ( ! $pattern instanceof WP_Post || $pattern->post_type !== 'wp_block' || $pattern->post_status !== 'publish' || $pattern->post_password !== '' ) {
			return null;
		}

		return self::find_named( parse_blocks( $pattern->post_content ), $name );
	}

	/**
	 * The first block with this name in a parsed list, depth first.
	 *
	 * @param array<mixed> $blocks Parsed blocks.
	 * @param string       $name   The `metadata.name`.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	private static function find_named( array $blocks, string $name ): ?array {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( ( $block['attrs']['metadata']['name'] ?? null ) === $name ) {
				return $block;
			}
			$inner = self::find_named( (array) ( $block['innerBlocks'] ?? [] ), $name );
			if ( $inner !== null ) {
				return $inner;
			}
		}

		return null;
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
