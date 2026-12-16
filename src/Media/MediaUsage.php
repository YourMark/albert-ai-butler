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

use Albert\Abilities\WordPress\ProtectedContent;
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
 * Found by a text search for the ways blocks, the classic editor, `[gallery]`
 * shortcodes and synced pattern overrides refer to an attachment, then
 * confirmed by parsing. Only content the current user may read.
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
		$placements          = [];
		[ $featured, $more ] = self::featured_in( $attachment_id );

		foreach ( $featured as $post ) {
			$placements[] = self::base( $post ) + [
				'kind' => 'featured_image',
				'note' => 'Themes show the media library alt text for a featured image; a block theme that links it to the post shows the post title instead.',
			];
		}

		[ $posts, $capped ] = self::mentions( $attachment_id );
		$patterns           = [];
		foreach ( $posts as $post ) {
			if ( $post->post_type === 'wp_block' ) {
				$patterns[ $post->ID ] = true;
			}
		}
		[ $users, $capped_users ] = self::instances( array_keys( $patterns ) );
		$posts                    = self::unique( [ ...$posts, ...$users ] );
		$more                     = $more || $capped || $capped_users;

		$reader = new BlockReader();
		$editor = new BlockTreeEditor();
		foreach ( $posts as $post ) {
			$parsed  = array_values( parse_blocks( $post->post_content ) );
			$heading = '';
			array_push( $placements, ...self::in_blocks( $reader->shape( $parsed ), $attachment_id, $post, $heading, [], $parsed, $editor, $patterns ) );
		}

		/**
		 * Filters the places a media file is used, before they are cut to the limit.
		 *
		 * Lets an add-on list places Albert does not search, such as a product
		 * gallery. Albert keeps an added place only when its post exists and the
		 * current user may read it, and it has a `kind` and a non-empty `note`
		 * that tells the person how to change it. One of Albert's places that
		 * the add-on changed counts as added. Albert fills in `post_type`,
		 * `title`, `status` and `shared` from the post, and removes `occurrence`
		 * and `override`: albert/update-image-alt changes only places Albert
		 * found itself.
		 *
		 * @since 1.7.0
		 *
		 * @param list<array<string, mixed>> $placements    Each place: `post_id`, `post_type`, `title`, `status`,
		 *                                                  `kind`, optional `shared`, and per kind `block`, `path`,
		 *                                                  `heading`, `before`, `after`, `alt`, `link`, `caption`;
		 *                                                  `occurrence` where albert/update-image-alt can change it,
		 *                                                  otherwise a `note`.
		 * @param int                        $attachment_id The media file.
		 */
		$filtered = apply_filters( 'albert/media/usage', $placements, $attachment_id );
		if ( is_array( $filtered ) ) {
			$placements = self::sanitize( $filtered, $placements );
		} else {
			_doing_it_wrong( 'albert/media/usage', esc_html__( 'The filter must return an array of places; Albert\'s own places are used instead.', 'albert-ai-butler' ), '1.7.0' );
		}

		return [
			'placements' => array_slice( $placements, 0, self::LIMIT ),
			'more'       => $more || count( $placements ) > self::LIMIT,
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
	 * @param array<int, true>                                 $patterns      Synced patterns whose content refers to the file, by ID.
	 *
	 * @return list<array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function in_blocks( array $blocks, int $attachment_id, WP_Post $post, string &$heading, array $ancestors, array $parsed, BlockTreeEditor $editor, array $patterns ): array {
		$found    = [];
		$editable = self::can_change( $post );

		foreach ( $blocks as $index => $block ) {
			$name = $block['name'];

			if ( $name === 'core/heading' && trim( (string) $block['plaintext'] ) !== '' ) {
				$heading = trim( (string) $block['plaintext'] );
			}

			if ( $name === 'core/block' ) {
				array_push( $found, ...self::in_pattern( $block, $attachment_id, $post, $heading, [ ...$ancestors, [ $blocks, $index ] ], $editable, $patterns ) );
				continue;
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

			foreach ( self::gallery_shortcodes( $html, $attachment_id, $post ) as [ $before, $after, $link ] ) {
				$levels  = [ ...$ancestors, [ $blocks, $index ] ];
				$found[] = self::base( $post ) + [
					'kind'       => 'gallery_shortcode',
					'block'      => $name,
					'path'       => $block['path'],
					'heading'    => $heading,
					'before'     => $before !== '' ? mb_substr( $before, -self::CONTEXT_CHARS ) : self::context( $levels, -1 ),
					'after'      => $after !== '' ? mb_substr( $after, 0, self::CONTEXT_CHARS ) : self::context( $levels, 1 ),
					'alt'        => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
					'decorative' => false,
					'link'       => $link,
					// gallery_shortcode() shows the file's own caption.
					'caption'    => trim( wp_strip_all_tags( (string) get_post( $attachment_id )?->post_excerpt ) ),
					'note'       => 'A [gallery] shortcode shows the media library alt text, unless a plugin replaces galleries: set it with albert/update-media.',
				];
			}

			if ( $block['innerBlocks'] !== [] ) {
				array_push( $found, ...self::in_blocks( $block['innerBlocks'], $attachment_id, $post, $heading, [ ...$ancestors, [ $blocks, $index ] ], $parsed, $editor, $patterns ) );
			}
		}

		return $found;
	}

	/**
	 * The images a synced pattern instance shows with an override of its own.
	 *
	 * An image the instance shows as the pattern has it is listed once, in the
	 * pattern itself. An override in an older shape is listed with what the
	 * front end shows, so setting it saves it in the shape that shows.
	 *
	 * @param array<string, mixed>                             $block         The shaped core/block.
	 * @param int                                              $attachment_id The media file.
	 * @param WP_Post                                          $post          The post it is in.
	 * @param string                                           $heading       The last heading so far.
	 * @param list<array{0: array<int, mixed>, 1: int|string}> $levels        Each block list with a position in it, the instance's own last.
	 * @param bool                                             $editable      {@see self::can_change()} for the post.
	 * @param array<int, true>                                 $patterns      Synced patterns whose content refers to the file, by ID.
	 *
	 * @return list<array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function in_pattern( array $block, int $attachment_id, WP_Post $post, string $heading, array $levels, bool $editable, array $patterns ): array {
		$attributes = $block['attributes'];
		$content    = is_array( $attributes['content'] ?? null ) ? $attributes['content'] : [];
		$named      = array_map( static fn( mixed $values ): int => is_array( $values ) ? (int) ( $values['id'] ?? 0 ) : 0, $content );

		// Shown only by a pattern that has the file, or by an override that names it; this skips parsing the rest.
		if ( ! isset( $patterns[ (int) ( $attributes['ref'] ?? 0 ) ] ) && ! in_array( $attachment_id, $named, true ) ) {
			return [];
		}

		$found = [];
		foreach ( PatternOverride::names( $attributes ) as $override ) {
			$shown = PatternOverride::image( $attributes, $override, $attachment_id );
			if ( $shown === null || ( ! $shown['id_overridden'] && ! $shown['alt_overridden'] && ! $shown['legacy'] ) ) {
				continue;
			}

			$place = self::base( $post ) + [
				'kind'       => 'block',
				'block'      => 'core/block',
				'path'       => $block['path'],
				'override'   => $override,
				'heading'    => $heading,
				'before'     => self::context( $levels, -1 ),
				'after'      => self::context( $levels, 1 ),
				'alt'        => $shown['alt'],
				// role="none" in the pattern hides the image whatever alt text it gets here.
				'decorative' => $shown['hidden'] || ( $shown['alt'] === '' && $shown['alt_overridden'] ),
				'link'       => $shown['link'],
				'caption'    => $shown['caption'] ?? self::first_caption( (string) $shown['block']['innerHTML'] ),
			];

			if ( $shown['alt_bound'] && $shown['alt_applies_to'] > 1 ) {
				$place['alt_applies_to'] = $shown['alt_applies_to'];
			}

			if ( ! $editable ) {
				$place['note'] = 'Albert cannot save this kind of content, such as a template: the person sets this alt text in the editor.';
			} elseif ( ! $shown['alt_bound'] ) {
				$place['note'] = 'The synced pattern gives this place no alt text of its own: it shows the pattern\'s, which the person sets in the editor.';
			} else {
				$place['occurrence'] = 1;
			}
			$found[] = $place;
		}

		return $found;
	}

	/**
	 * Each `[gallery]` shortcode in the markup that shows the file, with the text on either side.
	 *
	 * Mirrors gallery_shortcode(): `ids` or `include` list the files, otherwise
	 * it shows the images attached to `id` (default the post), minus `exclude`.
	 *
	 * @param string  $html          A block's own markup.
	 * @param int     $attachment_id The media file.
	 * @param WP_Post $post          The post the markup is in.
	 *
	 * @return list<array{0: string, 1: string, 2: string}> The text before and after, and where the image links to.
	 * @since 1.7.0
	 */
	private static function gallery_shortcodes( string $html, int $attachment_id, WP_Post $post ): array {
		$file = str_contains( $html, '[gallery' ) ? get_post( $attachment_id ) : null;
		if ( ! $file instanceof WP_Post || ! str_starts_with( $file->post_mime_type, 'image/' ) ) {
			return [];
		}

		preg_match_all( '/' . get_shortcode_regex( [ 'gallery' ] ) . '/', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$found = [];
		foreach ( $matches as $match ) {
			// [[gallery]] is shown as text.
			if ( $match[1][0] === '[' && $match[6][0] === ']' ) {
				continue;
			}

			$attributes = shortcode_parse_atts( $match[3][0] );
			$attributes = is_array( $attributes ) ? $attributes : [];
			$include    = ! empty( $attributes['ids'] ) ? $attributes['ids'] : ( $attributes['include'] ?? '' );

			if ( ! empty( $include ) ) {
				$shown = in_array( $attachment_id, wp_parse_id_list( $include ), true );
			} elseif ( ! array_key_exists( 'id', $attributes ) && in_array( $post->post_type, [ 'wp_block', 'wp_template', 'wp_template_part' ], true ) ) {
				// Without an id it shows the images attached to the page that shows it, which is not known here.
				$shown = false;
			} else {
				$parent = array_key_exists( 'id', $attributes ) ? (int) $attributes['id'] : $post->ID;
				$shown  = $file->post_parent === $parent && ! in_array( $attachment_id, wp_parse_id_list( $attributes['exclude'] ?? '' ), true );
			}

			if ( $shown ) {
				$link    = $attributes['link'] ?? '';
				$found[] = [
					self::text_of( substr( $html, 0, $match[0][1] ) ),
					self::text_of( substr( $html, $match[0][1] + strlen( $match[0][0] ) ) ),
					match ( $link ) {
						'none'  => '',
						'file'  => (string) wp_get_attachment_url( $attachment_id ),
						default => (string) get_attachment_link( $attachment_id ),
					},
				];
			}
		}

		return $found;
	}

	/**
	 * The text of some markup on one line, words in separate elements kept apart.
	 *
	 * @param string $html The markup.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function text_of( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( (string) preg_replace( '/<[^>]+>/', ' $0', $html ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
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
		$base = [
			'post_id'   => $post->ID,
			'post_type' => $post->post_type,
			'title'     => $post->post_title,
			'status'    => $post->post_status,
		];

		// Its alt text shows wherever the pattern is used without an override.
		if ( $post->post_type === 'wp_block' ) {
			$base['shared'] = true;
		}

		return $base;
	}

	/**
	 * The filtered placements, with what an add-on added held to the rules of {@see self::of()}'s filter.
	 *
	 * @param array<mixed>               $filtered What the filter returned.
	 * @param list<array<string, mixed>> $own      Albert's placements, kept as they are.
	 *
	 * @return list<array<string, mixed>>
	 * @since 1.7.0
	 */
	private static function sanitize( array $filtered, array $own ): array {
		$kept    = [];
		$invalid = false;

		foreach ( $filtered as $place ) {
			if ( in_array( $place, $own, true ) ) {
				$kept[] = $place;
				continue;
			}
			if ( ! is_array( $place ) || ! is_string( $place['kind'] ?? null ) || $place['kind'] === '' || ! is_string( $place['note'] ?? null ) || trim( $place['note'] ) === '' ) {
				$invalid = true;
				continue;
			}

			$post = self::readable( [ is_numeric( $place['post_id'] ?? null ) ? (int) $place['post_id'] : 0 ] )[0] ?? null;
			if ( $post === null ) {
				continue;
			}

			unset( $place['occurrence'], $place['override'], $place['shared'] );
			$kept[] = self::base( $post ) + $place;
		}

		// A changed place of Albert's lands here too, so the add-on learns why it is gone.
		if ( $invalid ) {
			_doing_it_wrong( 'albert/media/usage', esc_html__( 'Each place an add-on adds or changes needs a "kind" and a "note"; places without them were left out.', 'albert-ai-butler' ), '1.7.0' );
		}

		return $kept;
	}

	/**
	 * The posts in order, each once.
	 *
	 * @param list<WP_Post> $posts Posts.
	 *
	 * @return list<WP_Post>
	 * @since 1.7.0
	 */
	private static function unique( array $posts ): array {
		$by_id = [];
		foreach ( $posts as $post ) {
			$by_id[ $post->ID ] ??= $post;
		}

		return array_values( $by_id );
	}

	/**
	 * Post types whose content is searched: those with an editor.
	 *
	 * The LIKE search cannot use an index; this leaves out orders, logs and
	 * other data rows that never hold an image.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function searched_types(): array {
		return array_values( array_diff( get_post_types_by_support( 'editor' ), [ 'attachment', 'revision', 'albert_skill' ] ) );
	}

	/**
	 * Readable content whose text may refer to the attachment, and whether the search was cut off.
	 *
	 * Blocks and classic content name it by class or attribute; each pattern
	 * ends where the id ends, so attachment 12 does not pull in posts that use
	 * 123. A `[gallery]` shortcode lists it among its ids, or shows the images
	 * attached to a post: its parent, named by `id` or by the post itself.
	 * Parsing confirms each placement.
	 *
	 * @param int $attachment_id The media file.
	 *
	 * @return array{0: list<WP_Post>, 1: bool}
	 * @since 1.7.0
	 */
	private static function mentions( int $attachment_id ): array {
		$like = [];
		foreach ( [ 'wp-image-%d"', 'wp-image-%d ', '"id":%d,', '"id":%d}', '"mediaId":%d,', '"mediaId":%d}' ] as $pattern ) {
			$like[] = sprintf( $pattern, $attachment_id );
		}

		// gallery_shortcode() shows images only.
		$file = get_post( $attachment_id );
		if ( ! $file instanceof WP_Post || ! str_starts_with( $file->post_mime_type, 'image/' ) ) {
			return self::search( self::any_like( count( $like ) ), array_map( [ self::class, 'like' ], $like ) );
		}

		// The id as an attribute value or in a list. Not a REGEXP, which can hit MySQL 8's time limit on long content.
		$ids     = $file->post_parent > 0 ? [ $attachment_id, $file->post_parent ] : [ $attachment_id ];
		$gallery = [];
		foreach ( $ids as $id ) {
			foreach ( [ '"', "'", '=', ',', ' ' ] as $before ) {
				foreach ( [ '"', "'", ',', ' ', ']' ] as $after ) {
					$gallery[] = $before . $id . $after;
				}
			}
		}

		return self::search(
			self::any_like( count( $like ) ),
			array_map( [ self::class, 'like' ], $like ),
			'post_content LIKE %s AND ( ' . self::any_like( count( $gallery ) ) . ( $file->post_parent > 0 ? ' OR ID = %d' : '' ) . ' )',
			[ self::like( '[gallery' ), ...array_map( [ self::class, 'like' ], $gallery ), ...( $file->post_parent > 0 ? [ $file->post_parent ] : [] ) ]
		);
	}

	/**
	 * Readable content with an instance of these synced patterns that overrides something, and whether the search was cut off.
	 *
	 * An instance that overrides only the alt text does not name the file.
	 *
	 * @param list<int> $patterns Synced patterns that show the file.
	 *
	 * @return array{0: list<WP_Post>, 1: bool}
	 * @since 1.7.0
	 */
	private static function instances( array $patterns ): array {
		$like = [];
		foreach ( $patterns as $pattern ) {
			$like[] = '"ref":' . $pattern . ',';
			$like[] = '"ref":' . $pattern . '}';
		}

		if ( $like === [] ) {
			return [ [], false ];
		}

		return self::search(
			'( ' . self::any_like( count( $like ) ) . ' ) AND ( ' . self::any_like( 2 ) . ' )',
			array_map( [ self::class, 'like' ], [ ...$like, '"content":{', '"overrides":{' ] )
		);
	}

	/**
	 * A LIKE value that matches the text anywhere.
	 *
	 * @param string $text The text.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function like( string $text ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( $text ) . '%';
	}

	/**
	 * A condition that the content is LIKE one of this many values.
	 *
	 * @param int $count Values.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function any_like( int $count ): string {
		return implode( ' OR ', array_fill( 0, $count, 'post_content LIKE %s' ) );
	}

	/**
	 * The newest 100 readable posts of the searched types that meet the condition, and whether there may be more.
	 *
	 * A failed query does not count as nothing found: the search is then
	 * reported as cut off, and retried once without the optional condition.
	 *
	 * @param string            $where           A condition with placeholders.
	 * @param array<int, mixed> $values          Its values.
	 * @param string            $optional        A condition ORed to it, dropped when the query fails; '' for none.
	 * @param array<int, mixed> $optional_values Its values.
	 *
	 * @return array{0: list<WP_Post>, 1: bool}
	 * @since 1.7.0
	 */
	private static function search( string $where, array $values, string $optional = '', array $optional_values = [] ): array {
		$ids    = $optional === '' ? null : self::matching( "{$where} OR ( {$optional} )", [ ...$values, ...$optional_values ] );
		$failed = $optional !== '' && $ids === null;
		$ids  ??= self::matching( $where, $values );

		if ( $ids === null ) {
			return [ [], true ];
		}

		return [ self::readable( array_slice( $ids, 0, 100 ) ), $failed || count( $ids ) > 100 ];
	}

	/**
	 * Up to 101 ids of the newest posts of the searched types that meet the condition, or null when the query failed.
	 *
	 * @param string            $where  A condition with placeholders.
	 * @param array<int, mixed> $values Its values.
	 *
	 * @return array<int, mixed>|null
	 * @since 1.7.0
	 */
	private static function matching( string $where, array $values ): ?array {
		global $wpdb;

		$types = self::searched_types();
		if ( $types === [] ) {
			return [];
		}

		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// A content search core has no API for; results are confirmed by parsing.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_type IN ( {$in} ) AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) AND ( {$where} ) ORDER BY post_modified DESC LIMIT 101",
				$wpdb->posts,
				...$types,
				...$values
			)
		);
		// phpcs:enable

		return $wpdb->last_error === '' ? $ids : null;
	}

	/**
	 * Readable content with the attachment as its featured image, the first 100, and whether there may be more.
	 *
	 * @param int $attachment_id The media file.
	 *
	 * @return array{0: list<WP_Post>, 1: bool}
	 * @since 1.7.0
	 */
	private static function featured_in( int $attachment_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed meta lookup.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value = %s LIMIT 101', $wpdb->postmeta, '_thumbnail_id', (string) $attachment_id ) );
		if ( $wpdb->last_error !== '' ) {
			return [ [], true ];
		}

		$posts = array_filter(
			self::readable( array_slice( $ids, 0, 100 ) ),
			static fn( WP_Post $post ): bool => ! in_array( $post->post_status, [ 'trash', 'auto-draft', 'inherit' ], true ) && $post->post_type !== 'revision'
		);

		return [ array_values( $posts ), count( $ids ) > 100 ];
	}

	/**
	 * The posts whose stored content the current user may read, skipping password-protected ones they cannot edit.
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
			// A placement quotes the stored text around the image.
			if ( ! ProtectedContent::shows_stored( $post ) ) {
				continue;
			}
			$posts[] = $post;
		}

		return $posts;
	}
}
