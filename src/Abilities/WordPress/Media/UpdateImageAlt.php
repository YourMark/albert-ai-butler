<?php
/**
 * Update Image Alt Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Media
 * @since      1.7.0
 */

namespace Albert\Abilities\WordPress\Media;

use Albert\Abstracts\BaseAbility;
use Albert\Blocks\BlockTreeEditor;
use Albert\Core\Annotations;
use Albert\Media\ImageMarkup;
use Albert\Media\MediaUsage;
use Albert\Media\PatternOverride;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Sets the alt text of images where they are shown, each place on its own.
 *
 * Alt text belongs to the place, not to the file. The block abilities can
 * change it too, but only by sending the block's markup back, which no
 * assistant can do for a cover or classic content without risking the rest.
 * Here it names the place and the text; the server changes that one `<img>`.
 *
 * @since 1.7.0
 */
class UpdateImageAlt extends BaseAbility {

	/**
	 * Images one call may change.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	private const MAX_IMAGES = 50;

	/**
	 * Constructor.
	 *
	 * @since 1.7.0
	 */
	public function __construct() {
		$this->id          = 'albert/update-image-alt';
		$this->label       = __( 'Update Image Alt', 'albert-ai-butler' );
		$this->description = __( 'Set the alt text of images in a post, page or other content, each place on its own, leaving the other images and the text as they are; get the places from albert/view-media with "include_usage" first.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'media';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::update(
				'Copy `path`, `occurrence` and any `override` from the `used_in` of `albert/view-media`, read just before. Write each '
				. 'alt text for what the image does in that place; do not repeat one text for every place the file is '
				. 'used. A featured image has no alt text of its own: themes show the media library\'s, set with '
				. '`albert/update-media`. Send the images of one post together: one save, one revision.'
			),
		];

		parent::__construct();
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.7.0
	 */
	private function get_input_schema(): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				'post_id' => [
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'The content the images are in: `post_id` of the placement.',
				],
				'images'  => [
					'type'        => 'array',
					'minItems'    => 1,
					'maxItems'    => self::MAX_IMAGES,
					'description' => 'The images to change. If one fails, nothing is saved.',
					'items'       => [
						'type'                 => 'object',
						'description'          => 'One place, with either `alt` or `decorative`.',
						'properties'           => [
							'media_id'   => [
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => 'The media file shown there. Refused when the place shows another image.',
							],
							'path'       => [
								'type'        => 'array',
								'minItems'    => 1,
								'items'       => [
									'type'    => 'integer',
									'minimum' => 0,
								],
								'description' => 'The `path` of the placement, e.g. [2,0]. Classic content has one too.',
							],
							'occurrence' => [
								'type'        => 'integer',
								'minimum'     => 1,
								'default'     => 1,
								'description' => 'The `occurrence` of the placement, when the file is shown more than once at that path. Default 1.',
							],
							'override'   => [
								'type'        => 'string',
								'minLength'   => 1,
								'description' => 'The `override` of the placement: an image in a synced pattern that has alt text of its own in this place. Leave out otherwise.',
							],
							'alt'        => [
								'type'        => 'string',
								'minLength'   => 1,
								'description' => 'The alt text for this place: what the image tells a reader here, or where it leads when it is a link.',
							],
							'decorative' => [
								'type'        => 'boolean',
								'description' => 'True when the image tells nothing the text does not: screen readers then skip it. Refused for an image that is all there is in a link.',
							],
						],
						'required'             => [ 'media_id', 'path' ],
						'additionalProperties' => false,
					],
				],
			],
			'required'             => [ 'post_id', 'images' ],
			'additionalProperties' => false,
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.7.0
	 */
	private function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'post_id'   => [ 'type' => 'integer' ],
				'title'     => [ 'type' => 'string' ],
				'updated'   => [
					'type'        => 'boolean',
					'description' => 'False when every image already had the alt text sent.',
				],
				'images'    => [
					'type'        => 'array',
					'description' => 'Each image as it is now, with the alt text it had before. An empty alt is a decorative image. alt_applies_to: the images in the synced pattern this alt text went to.',
					'items'       => [ 'type' => 'object' ],
				],
				'permalink' => [ 'type' => 'string' ],
				'edit_url'  => [ 'type' => 'string' ],
				'notice'    => [
					'type'        => 'string',
					'description' => 'Present when WordPress stored something other than what was sent, or older pattern overrides that never showed were removed.',
				],
			],
			'required'   => [ 'post_id', 'updated', 'images' ],
		];
	}

	/**
	 * Check if the current user may edit content; {@see self::execute()} checks the post itself.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.7.0
	 */
	public function check_permission(): bool|WP_Error {
		return current_user_can( 'edit_pages' ) ? true : $this->require_capability( 'edit_posts' );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array<string, mixed> $args Ability arguments.
	 * @return array<string, mixed>|WP_Error Result array or error.
	 * @since 1.7.0
	 */
	public function execute( array $args ): array|WP_Error {
		$post_id = absint( $args['post_id'] ?? 0 );
		// get_post( 0 ) returns the global post.
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		// One answer for missing and not allowed, so it does not tell which exist.
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'post_not_found',
				/* translators: %d: post ID. */
				sprintf( __( 'No content with ID %d that this account may edit.', 'albert-ai-butler' ), $post_id ),
				[ 'status' => 404 ]
			);
		}

		if ( ! MediaUsage::can_change( $post ) ) {
			return new WP_Error(
				'invalid_post_id',
				__( 'Albert cannot change this kind of content. Tell the person where the image is, so they can change it in the editor.', 'albert-ai-butler' ),
				[ 'status' => 400 ]
			);
		}

		$route   = rest_get_route_for_post( $post );
		$tree    = array_values( parse_blocks( $post->post_content ) );
		$before  = $tree;
		$done    = [];
		$dropped = [];
		$sent    = [];
		$editor  = new BlockTreeEditor();

		foreach ( array_values( (array) ( $args['images'] ?? [] ) ) as $index => $image ) {
			$result = $this->apply( $editor, $tree, (array) $image );

			// One override feeds every image with that name in the instance, so two texts for it cannot both hold.
			if ( ! $result instanceof WP_Error && isset( $result[1]['override'] ) ) {
				$key            = (string) wp_json_encode( [ $result[1]['path'], $result[1]['override'] ] );
				$sent[ $key ] ??= $result[1]['alt'];
				if ( $sent[ $key ] !== $result[1]['alt'] ) {
					$result = new WP_Error(
						'invalid_alt',
						/* translators: 1: the override name, 2: the path, e.g. [2,0]. */
						sprintf( __( 'An earlier image in this call gives "%1$s" in the synced pattern at path %2$s another alt text. One text goes to every image with that name there: send one that fits them all.', 'albert-ai-butler' ), $result[1]['override'], (string) wp_json_encode( $result[1]['path'] ) )
					);
				}
			}

			if ( $result instanceof WP_Error ) {
				return new WP_Error(
					$result->get_error_code(),
					/* translators: 1: zero-based position in the images list, 2: the error message. */
					sprintf( __( 'images[%1$d] failed, so nothing was saved: %2$s', 'albert-ai-butler' ), $index, $result->get_error_message() ),
					[
						'status'      => 400,
						'image_index' => $index,
					]
				);
			}
			[ $tree, $done[] ] = $result;
			foreach ( $result[2] ?? [] as $name => $keys ) {
				/* translators: 1: an override name, 2: the path, e.g. [2,0], 3: the keys removed, e.g. "id, url". */
				$dropped[] = sprintf( __( '"%1$s" at path %2$s: %3$s', 'albert-ai-butler' ), $name, (string) wp_json_encode( $result[1]['path'] ), implode( ', ', $keys ) );
			}
		}

		$content = serialize_blocks( $tree );
		$changed = $content !== serialize_blocks( $before );

		if ( $changed ) {
			// Through REST, so capabilities, KSES and revisions apply as in the editor.
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_param( 'content', $content );
			$response = rest_do_request( $request );

			if ( $response->is_error() ) {
				return self::rest_failure( $response->get_data(), $response->get_status(), __( 'The alt text could not be saved.', 'albert-ai-butler' ), 'post_permission_denied' );
			}
		}

		$result = [
			'post_id'   => $post_id,
			'title'     => $post->post_title,
			'updated'   => $changed,
			'images'    => $done,
			'permalink' => (string) get_permalink( $post_id ),
			'edit_url'  => admin_url( 'post.php?post=' . $post_id . '&action=edit' ),
		];

		$notices = [];
		if ( $dropped !== [] ) {
			/* translators: %s: per override, the keys removed, e.g. "Hero" at path [2]: id, url. */
			$notices[] = sprintf( __( 'Older pattern overrides that never showed on the front end were removed, so opening the post in the editor does not bring them back: %s.', 'albert-ai-butler' ), implode( '; ', $dropped ) );
		}
		if ( $changed && ! self::same_html( (string) get_post( $post_id )?->post_content, $content ) ) {
			$notices[] = __( 'WordPress changed the content while saving it, for example by removing HTML this account may not post. Read it again before the next edit.', 'albert-ai-butler' );
		}
		if ( $notices !== [] ) {
			$result['notice'] = implode( ' ', $notices );
		}

		return $result;
	}

	/**
	 * Whether two pieces of HTML hold the same tags, attributes and text.
	 *
	 * KSES rewrites tags it changes nothing in: WordPress 7.2 sorts the attributes.
	 *
	 * @param string $a HTML.
	 * @param string $b HTML.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function same_html( string $a, string $b ): bool {
		return $a === $b || self::html_tokens( $a ) === self::html_tokens( $b );
	}

	/**
	 * The tags with their attributes, and the texts, in a piece of HTML.
	 *
	 * @param string $html HTML.
	 *
	 * @return list<array{0: string|null, 1: bool, 2: array<string, string|true|null>, 3: string}>
	 * @since 1.7.0
	 */
	private static function html_tokens( string $html ): array {
		$tokens    = [];
		$processor = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_token() ) {
			$attributes = [];
			foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? [] as $name ) {
				$attributes[ $name ] = $processor->get_attribute( $name );
			}
			ksort( $attributes );

			$tokens[] = [ $processor->get_token_name(), $processor->is_tag_closer(), $attributes, $processor->get_modifiable_text() ];
		}

		// The processor stops at a tag or comment that never closes; the rest only counts as equal when it is.
		if ( $processor->paused_at_incomplete_token() ) {
			$tokens[] = [ null, false, [], $html ];
		}

		return $tokens;
	}

	/**
	 * Change one image in the tree.
	 *
	 * @param BlockTreeEditor      $editor The call's editor.
	 * @param array<int, mixed>    $tree   Parsed blocks as the earlier images left them.
	 * @param array<string, mixed> $image  One item of `images`.
	 *
	 * @return array{0: array<int, mixed>, 1: array<string, mixed>, 2?: array<string, list<string>>}|WP_Error The new tree, what changed, and any pattern override keys dropped per name.
	 * @since 1.7.0
	 */
	private function apply( BlockTreeEditor $editor, array $tree, array $image ): array|WP_Error {
		$media_id   = absint( $image['media_id'] ?? 0 );
		$path       = array_map( 'intval', array_values( (array) ( $image['path'] ?? [] ) ) );
		$occurrence = max( 1, (int) ( $image['occurrence'] ?? 1 ) );
		$decorative = ( $image['decorative'] ?? false ) === true;
		$alt        = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $image['alt'] ?? '' ) ) );

		if ( $decorative === ( $alt !== '' ) ) {
			return new WP_Error( 'invalid_alt', __( 'Send either "alt" with a text, or "decorative": true.', 'albert-ai-butler' ) );
		}

		$block = $editor->find( $tree, $path );
		$name  = $block['blockName'] ?? null;

		if ( $name === 'core/block' ) {
			if ( ! isset( $image['override'] ) ) {
				return new WP_Error(
					'invalid_path',
					/* translators: %s: the path, e.g. [2,0]. */
					sprintf( __( 'The block at path %s is a synced pattern: send the "override" of the placement. An image the pattern shows unchanged is set in the pattern itself.', 'albert-ai-butler' ), (string) wp_json_encode( $path ) )
				);
			}

			return $this->apply_override( $editor, $tree, (array) $block, $path, $media_id, $occurrence, (string) $image['override'], $alt );
		}

		if ( $block !== null && isset( $image['override'] ) ) {
			return new WP_Error(
				'invalid_path',
				/* translators: %s: the path, e.g. [2,0]. */
				sprintf( __( 'Only a synced pattern takes an "override", and the block at path %s is not one. Leave "override" out.', 'albert-ai-butler' ), (string) wp_json_encode( $path ) )
			);
		}

		$own    = $block !== null && ImageMarkup::is_own( $name, (array) $block['attrs'], $media_id );
		$images = $block === null ? [] : ImageMarkup::find( (string) $block['innerHTML'], $media_id, $own );
		$found  = $images[ $occurrence - 1 ] ?? null;

		if ( $own && $images === [] ) {
			return new WP_Error(
				'invalid_path',
				/* translators: 1: media ID, 2: the path, e.g. [2,0]. */
				sprintf( __( 'The block at path %2$s shows media %1$d without an <img>, as a video or a fixed cover background, so there is no alt text to set.', 'albert-ai-butler' ), $media_id, (string) wp_json_encode( $path ) )
			);
		}

		if ( $found === null ) {
			return new WP_Error(
				'invalid_path',
				/* translators: 1: media ID, 2: the path, e.g. [2,0]. */
				sprintf( __( 'Image %1$d is not at path %2$s. The content may have changed: read albert/view-media with "include_usage" again.', 'albert-ai-butler' ), $media_id, (string) wp_json_encode( $path ) )
			);
		}

		if ( ! ImageMarkup::knows_block( $name ) ) {
			return new WP_Error(
				'invalid_path',
				/* translators: %s: block name. */
				sprintf( __( 'The image is in a %s block, and Albert does not know how that block keeps its alt text. Tell the person, so they can change it in the editor.', 'albert-ai-butler' ), $name )
			);
		}

		if ( $decorative && $found['link'] !== '' && ! $found['link_named'] ) {
			return new WP_Error(
				'invalid_decorative',
				/* translators: %s: the link's address. */
				sprintf( __( 'This image is all there is in a link to %s, so its alt text is the name of that link. Send an "alt" that says where it leads.', 'albert-ai-butler' ), $found['link'] )
			);
		}

		$tree = $editor->change( $tree, $path, static fn( array $node ): array => ImageMarkup::set_alt( $node, $media_id, $occurrence, $alt ) );
		if ( $tree instanceof WP_Error ) {
			return $tree;
		}

		return [
			$tree,
			[
				'media_id'     => $media_id,
				'path'         => $path,
				'occurrence'   => $occurrence,
				'alt'          => $alt,
				'decorative'   => $decorative,
				'previous_alt' => $found['alt'],
			],
		];
	}

	/**
	 * Change the alt text one synced pattern instance gives an image of the pattern.
	 *
	 * The override goes to every image with that name in the pattern, as on the front end.
	 *
	 * @param BlockTreeEditor      $editor     The call's editor.
	 * @param array<int, mixed>    $tree       Parsed blocks as the earlier images left them.
	 * @param array<string, mixed> $block      The core/block at `$path`.
	 * @param array<int, int>      $path       Its path.
	 * @param int                  $media_id   The media file shown there.
	 * @param int                  $occurrence Anything but 1 is refused: a placement is listed once per name and file.
	 * @param string               $override   The image's `metadata.name` in the pattern.
	 * @param string               $alt        The alt text; empty marks the image as decorative.
	 *
	 * @return array{0: array<int, mixed>, 1: array<string, mixed>, 2: array<string, list<string>>}|WP_Error The new tree, what changed, and the override keys dropped per name.
	 * @since 1.7.0
	 */
	private function apply_override( BlockTreeEditor $editor, array $tree, array $block, array $path, int $media_id, int $occurrence, string $override, string $alt ): array|WP_Error {
		$shown = PatternOverride::image( (array) $block['attrs'], $override, $media_id );

		if ( $shown === null || $occurrence !== 1 || ( ! $shown['id_overridden'] && ! $shown['alt_overridden'] && ! $shown['legacy'] ) ) {
			return new WP_Error(
				'invalid_path',
				/* translators: 1: media ID, 2: the override name, 3: the path, e.g. [2,0]. */
				sprintf( __( 'The synced pattern at path %3$s does not show image %1$d as "%2$s" with an override of its own. An image the pattern shows unchanged is set in the pattern itself. The content may have changed: read albert/view-media with "include_usage" again.', 'albert-ai-butler' ), $media_id, $override, (string) wp_json_encode( $path ) )
			);
		}

		if ( ! $shown['alt_bound'] ) {
			return new WP_Error(
				'invalid_path',
				__( 'The synced pattern gives this place no alt text of its own: it shows the pattern\'s. Tell the person, so they can change it in the editor.', 'albert-ai-butler' )
			);
		}

		// An empty alt goes to every image of that name, so one sole link content is enough to refuse.
		if ( $alt === '' && $shown['link_only'] !== '' ) {
			return new WP_Error(
				'invalid_decorative',
				/* translators: %s: the link's address. */
				sprintf( __( 'This image is all there is in a link to %s, so its alt text is the name of that link. Send an "alt" that says where it leads.', 'albert-ai-butler' ), $shown['link_only'] )
			);
		}

		// No override removes role="none", so screen readers would still skip the image.
		if ( $alt !== '' && $shown['hidden'] ) {
			return new WP_Error(
				'invalid_alt',
				/* translators: %d: the pattern's post ID. */
				sprintf( __( 'The synced pattern marks this image as decorative, which hides it in every place the pattern is used. Set its alt text in the pattern first (post %d), then here.', 'albert-ai-butler' ), (int) ( $block['attrs']['ref'] ?? 0 ) )
			);
		}

		$dropped = [];
		// An older shape is rewritten even with the same text, or opening the post in the editor could make it show.
		if ( $shown['alt'] !== $alt || $shown['legacy'] ) {
			$tree = $editor->change(
				$tree,
				$path,
				static function ( array $node ) use ( $override, $alt, &$dropped ): array {
					[ $node, $dropped ] = PatternOverride::set_alt( $node, $override, $alt );
					return $node;
				}
			);
			if ( $tree instanceof WP_Error ) {
				return $tree;
			}
		}

		$done = [
			'media_id'     => $media_id,
			'path'         => $path,
			'occurrence'   => 1,
			'override'     => $override,
			'alt'          => $alt,
			'decorative'   => $alt === '',
			'previous_alt' => $shown['alt'],
		];
		if ( $shown['alt_applies_to'] > 1 ) {
			$done['alt_applies_to'] = $shown['alt_applies_to'];
		}

		return [ $tree, $done, $dropped ];
	}
}
