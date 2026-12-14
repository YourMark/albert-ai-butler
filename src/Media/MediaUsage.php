<?php
/**
 * Where a media file is used
 *
 * @package Albert
 * @subpackage Media
 * @since      1.7.0
 */

namespace Albert\Media;

defined( 'ABSPATH' ) || exit;

use Albert\Blocks\BlockReader;
use Albert\Blocks\BlockTreeEditor;
use WP_Post;

/**
 * Finds each place a media file appears, with what surrounds it there.
 *
 * Good alt text depends on the place: the same image is decorative in one
 * spot, informative in another, and the description of a link in a third.
 * The media library's alt is only a default; a block keeps its own, so an
 * assistant writing alt text needs each placement and its context, not the
 * file alone.
 *
 * Found by a text search for the ways blocks and the classic editor refer to
 * an attachment, then confirmed by parsing. Only content the current user may
 * read.
 *
 * @since 1.7.0
 */
class MediaUsage {

	/**
	 * Placements returned at most.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const LIMIT = 20;

	/**
	 * Characters of surrounding text kept per side.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	private const CONTEXT_CHARS = 300;

	/**
	 * Every placement of one attachment, up to {@see self::LIMIT}.
	 *
	 * @param int $attachment_id The media file.
	 *
	 * @return array{placements: list<array<string, mixed>>, more: bool}
	 * @since 1.7.0
	 */
	public static function of( int $attachment_id ): array {
		$placements = [];

		foreach ( self::featured_in( $attachment_id ) as $post ) {
			$placements[] = self::base( $post ) + [
				'kind' => 'featured_image',
				'note' => 'Themes show the media library alt text for a featured image.',
			];
		}

		$reader = new BlockReader();
		$editor = new BlockTreeEditor();
		foreach ( self::candidates( $attachment_id ) as $post ) {
			$parsed  = array_values( parse_blocks( $post->post_content ) );
			$heading = '';
			array_push( $placements, ...self::in_blocks( $reader->shape( $parsed ), $attachment_id, $post, $heading, [], $parsed, $editor ) );
		}

		return [
			'placements' => array_slice( $placements, 0, self::LIMIT ),
			'more'       => count( $placements ) > self::LIMIT,
		];
	}

	/**
	 * Whether albert/update-image-alt can save this content.
	 *
	 * Templates are saved through their own route, by theme and slug, which it does not use.
	 *
	 * @param WP_Post $post The content.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function can_change( WP_Post $post ): bool {
		return ! in_array( $post->post_type, [ 'wp_template', 'wp_template_part' ], true )
			&& post_type_supports( $post->post_type, 'editor' )
			&& rest_get_route_for_post( $post ) !== '';
	}

	/**
	 * Placements in one block list, depth first, each with its neighbours' text.
	 *
	 * @param array<int, array<string, mixed>>                 $blocks        Shaped blocks ({@see BlockReader}).
	 * @param int                                              $attachment_id The media file.
	 * @param WP_Post                                          $post          The post they belong to.
	 * @param string                                           $heading       The last heading so far in document order, updated in place.
	 * @param list<array{0: array<int, mixed>, 1: int|string}> $ancestors     Each enclosing list with the parent's position in it, nearest last.
	 * @param array<int, mixed>                                $parsed        The whole post, as `parse_blocks()` returns it.
	 * @param BlockTreeEditor                                  $editor        Finds a block's own markup in `$parsed`.
	 *
	 * @return list<array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function in_blocks( array $blocks, int $attachment_id, WP_Post $post, string &$heading, array $ancestors, array $parsed, BlockTreeEditor $editor ): array {
		$found    = [];
		$editable = self::can_change( $post );

		foreach ( $blocks as $index => $block ) {
			$name = $block['name'];

			if ( $name === 'core/heading' && trim( (string) $block['plaintext'] ) !== '' ) {
				$heading = trim( (string) $block['plaintext'] );
			}

			// A container's own markup, such as a cover's image, is not in the shaped tree.
			$html   = (string) ( $editor->find( $parsed, $block['path'] )['innerHTML'] ?? '' );
			$own    = ImageMarkup::is_own( $name, $block['attributes'], $attachment_id );
			$images = $own || str_contains( $html, 'wp-image-' . $attachment_id ) ? ImageMarkup::find( $html, $attachment_id, $own ) : [];

			foreach ( $images as $at => $image ) {
				// Beside or over the image in Media & Text and Cover; around it in classic content and inline images.
				$inside = trim( BlockReader::plaintext_of( $block['innerBlocks'] ) );
				$before = $own ? '' : $image['before'];
				$after  = $own ? $inside : $image['after'];
				$levels = [ ...$ancestors, [ $blocks, $index ] ];

				$place = self::base( $post ) + [
					'kind'       => $name === null ? 'classic' : 'block',
					'block'      => $name,
					'path'       => $block['path'],
					'heading'    => $image['heading'] !== '' ? $image['heading'] : $heading,
					'before'     => $before !== '' ? mb_substr( $before, -self::CONTEXT_CHARS ) : self::context( $levels, -1 ),
					'after'      => $after !== '' ? mb_substr( $after, 0, self::CONTEXT_CHARS ) : self::context( $levels, 1 ),
					'alt'        => $image['alt'],
					'decorative' => $image['alt'] === '' && ( ! empty( $block['attributes']['isDecorative'] ) || in_array( $image['role'], [ 'none', 'presentation' ], true ) ),
					'link'       => $image['link'],
					// Shown more than once there, the caption of each is in `after`.
					'caption'    => $own ? self::first_caption( $html ) : ( count( $images ) === 1 ? self::classic_caption( $html, $attachment_id ) : '' ),
				];

				// No occurrence where albert/update-image-alt would refuse the call, so no assistant makes it.
				if ( ! $editable ) {
					$place['note'] = 'Albert cannot save this kind of content, such as a template: the person sets this alt text in the editor.';
				} elseif ( ! ImageMarkup::knows_block( $name ) ) {
					$place['note'] = 'In a ' . $name . ' block, which may keep its own copy of the alt text: the person sets it in the editor.';
				} else {
					$place['occurrence'] = $at + 1;
				}
				$found[] = $place;
			}

			if ( $own && $images === [] ) {
				$levels  = [ ...$ancestors, [ $blocks, $index ] ];
				$inside  = trim( BlockReader::plaintext_of( $block['innerBlocks'] ) );
				$found[] = self::base( $post ) + [
					'kind'       => 'block',
					'block'      => $name,
					'path'       => $block['path'],
					'heading'    => $heading,
					'before'     => self::context( $levels, -1 ),
					'after'      => $inside !== '' ? mb_substr( $inside, 0, self::CONTEXT_CHARS ) : self::context( $levels, 1 ),
					'alt'        => '',
					'decorative' => false,
					'link'       => '',
					'caption'    => '',
					'note'       => 'Shown without an <img>, as a video or a fixed or repeated cover background: there is no alt text here to set.',
				];
			}

			if ( $block['innerBlocks'] !== [] ) {
				array_push( $found, ...self::in_blocks( $block['innerBlocks'], $attachment_id, $post, $heading, [ ...$ancestors, [ $blocks, $index ] ], $parsed, $editor ) );
			}
		}

		return $found;
	}

	/**
	 * The first `<figcaption>` in the markup: an image block has one figure.
	 *
	 * @param string $html The markup.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function first_caption( string $html ): string {
		return preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#s', $html, $match ) === 1 ? trim( wp_strip_all_tags( $match[1] ) ) : '';
	}

	/**
	 * The caption of the figure or `[caption]` shortcode around this file's image.
	 *
	 * Classic content can hold several captioned images; the first caption in
	 * the markup may belong to another one.
	 *
	 * @param string $html          The classic markup.
	 * @param int    $attachment_id The media file.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function classic_caption( string $html, int $attachment_id ): string {
		$image = '/\bwp-image-' . $attachment_id . '\b/';

		preg_match_all( '#<figure\b[^>]*>.*?</figure>#s', $html, $figures );
		foreach ( $figures[0] as $figure ) {
			if ( preg_match( $image, $figure ) === 1 ) {
				return self::first_caption( $figure );
			}
		}

		// The caption is the attribute (older editors) or the text after the image.
		preg_match_all( '#\[caption\b([^\]]*)\](.*?)\[/caption\]#s', $html, $shortcodes, PREG_SET_ORDER );
		foreach ( $shortcodes as $shortcode ) {
			if ( preg_match( $image, $shortcode[2] ) !== 1 ) {
				continue;
			}
			$attributes = shortcode_parse_atts( $shortcode[1] );
			if ( is_array( $attributes ) && trim( (string) ( $attributes['caption'] ?? '' ) ) !== '' ) {
				return trim( wp_strip_all_tags( (string) $attributes['caption'] ) );
			}

			return trim( wp_strip_all_tags( $shortcode[2] ) );
		}

		return '';
	}

	/**
	 * The nearest text on one side, from the siblings first, then the parent's.
	 *
	 * An image in a gallery, columns or group often has no text beside it; the
	 * text that says what it shows is next to the container.
	 *
	 * @param list<array{0: array<int, mixed>, 1: int|string}> $levels    Each block list with a position in it, the image's own last.
	 * @param int                                              $direction -1 for before, 1 for after.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function context( array $levels, int $direction ): string {
		foreach ( array_reverse( $levels ) as [ $blocks, $index ] ) {
			$text = self::text_near( $blocks, (int) $index, $direction );
			if ( $text !== '' ) {
				return $text;
			}
		}

		return '';
	}

	/**
	 * The nearest sibling with text on one side, cut to {@see self::CONTEXT_CHARS}.
	 *
	 * @param array<int, array<string, mixed>> $blocks    The sibling list.
	 * @param int                              $index     The image block's position.
	 * @param int                              $direction -1 for before, 1 for after.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function text_near( array $blocks, int $index, int $direction ): string {
		for ( $i = $index + $direction; isset( $blocks[ $i ] ); $i += $direction ) {
			$text = trim( BlockReader::plaintext_of( [ $blocks[ $i ] ] ) );
			if ( $text !== '' ) {
				return $direction < 0 ? mb_substr( $text, -self::CONTEXT_CHARS ) : mb_substr( $text, 0, self::CONTEXT_CHARS );
			}
		}

		return '';
	}

	/**
	 * What every placement says about the content it is in.
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return array{post_id: int, post_type: string, title: string, status: string}
	 * @since 1.7.0
	 */
	private static function base( WP_Post $post ): array {
		return [
			'post_id'   => $post->ID,
			'post_type' => $post->post_type,
			'title'     => $post->post_title,
			'status'    => $post->post_status,
		];
	}

	/**
	 * Readable content whose text may refer to the attachment.
	 *
	 * Each pattern ends where the id ends, so attachment 12 does not pull in
	 * posts that use 123. The newest 100 matches only; parsing still confirms
	 * each placement. The LIKE search cannot use an index, so it covers only
	 * post types with an editor: that leaves out orders, logs and other data
	 * rows that never hold an image.
	 *
	 * @param int $attachment_id The media file.
	 *
	 * @return list<WP_Post>
	 * @since 1.7.0
	 */
	private static function candidates( int $attachment_id ): array {
		global $wpdb;

		$types = array_values( array_diff( get_post_types_by_support( 'editor' ), [ 'attachment', 'revision', 'albert_skill' ] ) );
		if ( $types === [] ) {
			return [];
		}

		$like = [];
		foreach ( [ 'wp-image-%d"', 'wp-image-%d ', '"id":%d,', '"id":%d}', '"mediaId":%d,', '"mediaId":%d}' ] as $pattern ) {
			$like[] = '%' . $wpdb->esc_like( sprintf( $pattern, $attachment_id ) ) . '%';
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// A content search core has no API for; results are confirmed by parsing.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_type IN ( {$in} ) AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s ) ORDER BY post_modified DESC LIMIT 100",
				$wpdb->posts,
				...$types,
				...$like
			)
		);
		// phpcs:enable

		return self::readable( $ids );
	}

	/**
	 * Readable content with the attachment as its featured image.
	 *
	 * @param int $attachment_id The media file.
	 *
	 * @return list<WP_Post>
	 * @since 1.7.0
	 */
	private static function featured_in( int $attachment_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed meta lookup.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 100', $wpdb->postmeta, '_thumbnail_id', (string) $attachment_id ) );

		return array_values(
			array_filter(
				self::readable( $ids ),
				static fn( WP_Post $post ): bool => ! in_array( $post->post_status, [ 'trash', 'auto-draft', 'inherit' ], true ) && $post->post_type !== 'revision'
			)
		);
	}

	/**
	 * The posts the current user may read, skipping password-protected ones they cannot edit.
	 *
	 * @param array<int, mixed> $ids Post ids.
	 *
	 * @return list<WP_Post>
	 * @since 1.7.0
	 */
	private static function readable( array $ids ): array {
		$posts = [];
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof WP_Post || ! post_type_exists( $post->post_type ) || ! current_user_can( 'read_post', $post->ID ) ) {
				continue;
			}
			// read_post allows a password-protected post without the password.
			if ( $post->post_password !== '' && ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$posts[] = $post;
		}

		return $posts;
	}
}
