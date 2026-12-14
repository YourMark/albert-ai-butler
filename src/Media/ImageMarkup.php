<?php
/**
 * One media file's images inside a block's or classic post's markup
 *
 * @package Albert
 * @subpackage Media
 * @since      1.7.0
 */

namespace Albert\Media;

defined( 'ABSPATH' ) || exit;

use WP_HTML_Tag_Processor;

/**
 * Finds the `<img>` tags of one attachment and sets the alt text of one of them.
 *
 * Finding and changing go through the same match, so the place an assistant
 * was shown is the place that changes.
 *
 * @since 1.7.0
 */
class ImageMarkup {

	/**
	 * The attribute that holds the attachment id, for blocks that show one image.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private const ID_ATTRIBUTE = [
		'core/image'      => 'id',
		'core/cover'      => 'id',
		'core/media-text' => 'mediaId',
	];

	/**
	 * Elements that end a word, so text on either side is not joined.
	 *
	 * @since 1.7.0
	 * @var string[]
	 */
	private const BREAKS = [ 'P', 'BR', 'DIV', 'LI', 'FIGURE', 'FIGCAPTION', 'TD', 'TH', 'BLOCKQUOTE', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6' ];

	/**
	 * Whether the block itself names this attachment, as the image, cover and media & text blocks do.
	 *
	 * @param string|null          $name          Block name; null for classic content.
	 * @param array<string, mixed> $attributes    The block's attributes.
	 * @param int                  $attachment_id The media file.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function is_own( ?string $name, array $attributes, int $attachment_id ): bool {
		$key = self::ID_ATTRIBUTE[ (string) $name ] ?? null;

		return $key !== null && (int) ( $attributes[ $key ] ?? 0 ) === $attachment_id;
	}

	/**
	 * Whether Albert knows how this block keeps an image's alt text: core blocks and classic content.
	 *
	 * A plugin block may keep its own copy in the comment, which would no longer match.
	 *
	 * @param string|null $name Block name; null for classic content.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function knows_block( ?string $name ): bool {
		return $name === null || str_starts_with( $name, 'core/' );
	}

	/**
	 * Every image of one attachment in the markup, in order.
	 *
	 * @param string $html          The markup.
	 * @param int    $attachment_id The media file.
	 * @param bool   $own           {@see self::is_own()}: the markup's first image is the one, with or without its class.
	 *
	 * @return list<array{alt: string, role: string, link: string, link_named: bool, heading: string, before: string, after: string}>
	 *         `link_named`: the link has a name of its own, from other text, another image or an `aria-label`.
	 * @since 1.7.0
	 */
	public static function find( string $html, int $attachment_id, bool $own ): array {
		$images  = [];
		$seen_at = [];
		$text    = '';
		$heading = '';
		$opened  = null; // Where the open heading's text starts.
		$links   = [];   // Every link so far; an image remembers which one it is in.
		$in_link = null;
		$tags    = new WP_HTML_Tag_Processor( $html );

		while ( $tags->next_token() ) {
			$token = $tags->get_token_name();

			if ( $token === '#text' ) {
				$piece = $tags->get_modifiable_text();
				$text .= $piece;
				if ( $in_link !== null ) {
					$links[ $in_link ]['name'] .= $piece;
				}
				continue;
			}

			if ( in_array( $token, self::BREAKS, true ) ) {
				$text .= ' ';
			}

			if ( preg_match( '/^H[1-6]$/', (string) $token ) === 1 ) {
				if ( ! $tags->is_tag_closer() ) {
					$opened = strlen( $text );
				} elseif ( $opened !== null ) {
					$heading = self::tidy( substr( $text, $opened ) );
					$opened  = null;
				}
				continue;
			}

			if ( $token === 'A' ) {
				$in_link = null;
				if ( ! $tags->is_tag_closer() ) {
					$in_link = count( $links );
					$links[] = [
						'href' => self::attribute( $tags, 'href' ),
						'name' => self::attribute( $tags, 'aria-label' ),
					];
				}
				continue;
			}

			if ( $token !== 'IMG' ) {
				continue;
			}

			$alt = trim( self::attribute( $tags, 'alt' ) );
			if ( self::matches( $tags, $attachment_id, $own, $seen_at === [] ) ) {
				$seen_at[] = [ strlen( $text ), $alt, self::attribute( $tags, 'role' ), $heading, $in_link ];
			} elseif ( $in_link !== null ) {
				$links[ $in_link ]['name'] .= $alt;
			}
		}

		foreach ( $seen_at as [ $offset, $alt, $role, $above, $at ] ) {
			$images[] = [
				'alt'        => $alt,
				'role'       => $role,
				'link'       => $at === null ? '' : $links[ $at ]['href'],
				'link_named' => $at !== null && trim( $links[ $at ]['name'] ) !== '',
				'heading'    => $above,
				'before'     => self::tidy( substr( $text, 0, $offset ) ),
				'after'      => self::tidy( substr( $text, $offset ) ),
			];
		}

		return $images;
	}

	/**
	 * Set the alt text of one image in a parsed block.
	 *
	 * Only that `<img>` changes, plus what the block keeps about it in its
	 * comment. A value that is already right stays as written, so sending the
	 * current alt text changes nothing: rewritten, `'` would become `&apos;`
	 * and a comment key would move. The caller checked with {@see self::find()}
	 * that the image is there.
	 *
	 * @param array<string, mixed> $block         Parsed block, as `parse_blocks()` returns it.
	 * @param int                  $attachment_id The media file.
	 * @param int                  $occurrence    Which of its images in this block, from 1.
	 * @param string               $alt           The alt text; empty marks the image as decorative.
	 *
	 * @return array<string, mixed> The block.
	 * @since 1.7.0
	 */
	public static function set_alt( array $block, int $attachment_id, int $occurrence, string $alt ): array {
		$name       = $block['blockName'] ?? null;
		$attributes = (array) ( $block['attrs'] ?? [] );
		$own        = self::is_own( $name, $attributes, $attachment_id );
		$declared   = (array) ( $name === null ? [] : \WP_Block_Type_Registry::get_instance()->get_registered( $name )?->attributes );
		// Other blocks' save() writes no role; the Image block writes it from isDecorative, kept only for its own image.
		$has_role = $name === null || $name === 'core/html' || ( $own && isset( $declared['isDecorative'] ) );
		$seen     = 0;

		foreach ( $block['innerContent'] as $index => $chunk ) {
			if ( ! is_string( $chunk ) ) {
				continue;
			}

			$tags = new WP_HTML_Tag_Processor( $chunk );
			while ( $tags->next_tag( [ 'tag_name' => 'IMG' ] ) ) {
				if ( ! self::matches( $tags, $attachment_id, $own, $seen === 0 ) || ++$seen !== $occurrence ) {
					continue;
				}

				if ( $tags->get_attribute( 'alt' ) !== $alt ) {
					$tags->set_attribute( 'alt', $alt );
				}
				$no_role = in_array( $tags->get_attribute( 'role' ), [ 'none', 'presentation' ], true );
				if ( $alt !== '' && $no_role ) {
					$tags->remove_attribute( 'role' );
				} elseif ( $alt === '' && $has_role && ! $no_role ) {
					$tags->set_attribute( 'role', 'none' );
				}
				break;
			}
			$block['innerContent'][ $index ] = $tags->get_updated_html();
		}
		$block['innerHTML'] = implode( '', array_filter( $block['innerContent'], 'is_string' ) );

		if ( $own ) {
			// Cover keeps its alt in the comment; where it is read from the markup, a copy there only goes stale.
			unset( $attributes['mediaAlt'] );
			if ( $alt !== '' && isset( $declared['alt'] ) && ! isset( $declared['alt']['source'] ) ) {
				$attributes['alt'] = $alt;
			} else {
				unset( $attributes['alt'] );
			}
		}
		// The flag and role="none" go together: save() writes the role from the flag.
		if ( $alt === '' && $own && isset( $declared['isDecorative'] ) ) {
			$attributes['isDecorative'] = true;
		} elseif ( $alt !== '' || $own ) {
			unset( $attributes['isDecorative'] );
		}
		$block['attrs'] = $attributes;

		return $block;
	}

	/**
	 * Whether the current `<img>` shows the attachment.
	 *
	 * @param WP_HTML_Tag_Processor $tags          Positioned on an `<img>`.
	 * @param int                   $attachment_id The media file.
	 * @param bool                  $own           {@see self::is_own()}.
	 * @param bool                  $first         No image matched before this one.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function matches( WP_HTML_Tag_Processor $tags, int $attachment_id, bool $own, bool $first ): bool {
		return $own ? $first : $tags->has_class( 'wp-image-' . $attachment_id ) === true;
	}

	/**
	 * An attribute's text; a valueless one, such as `<img alt>`, is empty rather than "1".
	 *
	 * @param WP_HTML_Tag_Processor $tags Positioned on a tag.
	 * @param string                $name The attribute.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function attribute( WP_HTML_Tag_Processor $tags, string $name ): string {
		$value = $tags->get_attribute( $name );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Text on one line, without the spaces around it.
	 *
	 * @param string $text The text.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function tidy( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
