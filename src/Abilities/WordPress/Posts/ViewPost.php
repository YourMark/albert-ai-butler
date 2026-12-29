<?php
/**
 * View Post Ability
 *
 * @package Albert
 * @subpackage Abilities\WordPress\Posts
 * @since      1.0.0
 */

namespace Albert\Abilities\WordPress\Posts;

use Albert\Abilities\WordPress\PostTerms;
defined( 'ABSPATH' ) || exit;

use Albert\Abilities\WordPress\ProtectedContent;
use Albert\Abstracts\BaseAbility;
use Albert\Blocks\ContentFormatter;
use Albert\Core\Annotations;
use Albert\Core\CoreAbilityOverlap;
use Albert\Core\Deprecation;
use WP_Error;

/**
 * View Post Ability class
 *
 * Allows AI assistants to view a single WordPress post by ID.
 *
 * @since 1.0.0
 */
class ViewPost extends BaseAbility {
	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id          = 'albert/view-post';
		$this->label       = __( 'View Post', 'albert-ai-butler' );
		$this->description = __( 'Retrieve a single WordPress post by ID.', 'albert-ai-butler' );
		$this->category    = 'content';
		$this->group       = 'posts';

		$this->input_schema  = $this->get_input_schema();
		$this->output_schema = $this->get_output_schema();

		$this->meta = [
			'mcp'         => [
				'public' => true,
			],
			'annotations' => Annotations::read(
				'`format` must be an array, even for one format: `"format": ["blocks"]`. A bare string '
				. 'is ignored and you get the default instead, which is the most common reason a read looks '
				. 'wrong. Ask for `["blocks"]` when you intend to edit, `["plaintext"]` to summarise. Check '
				. '`editor` on the result before writing: `classic` means send HTML in `content`, not '
				. 'blocks. A large post comes back as a window of top-level blocks, when `_meta.truncated` '
				. 'is true and `_meta.next_offset` is present, request the next window before concluding '
				. 'anything about the whole post.'
			),
		];

		parent::__construct();
	}

	/**
	 * Phased out for core's query as Albert's MCP connection extends it.
	 *
	 * @return Deprecation
	 * @since 1.7.0
	 */
	public function deprecation(): Deprecation {
		return CoreAbilityOverlap::phase_out( $this->id );
	}

	/**
	 * Get the input schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_input_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'     => [
					'type'        => 'integer',
					'description' => 'The post ID to retrieve.',
					'minimum'     => 1,
				],
				'format' => ContentFormatter::input_schema_property(),
				'offset' => [
					'type'        => 'integer',
					'description' => 'Block-window start: index of the first top-level block to return. Long posts are paginated by block; use this with "limit" to page through them. Check "_meta.next_offset" in the result and re-request with that value to fetch the next slice. Optional; default 0 (start).',
					'minimum'     => 0,
				],
				'limit'  => [
					'type'        => 'integer',
					'description' => 'Block-window size: maximum number of top-level blocks to return. Optional; 0 or omitted uses the server default window. Each returned representation (content/blocks/plaintext/html/markdown) reflects only this window.',
					'minimum'     => 0,
				],
			],
			'required'   => [ 'id' ],
		];
	}

	/**
	 * Get the output schema for this ability.
	 *
	 * @return array<string, mixed> JSON Schema array.
	 * @since 1.0.0
	 */
	private function get_output_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'post' => [
					'type'        => 'object',
					'description' => 'The requested post object.',
					'properties'  => [
						'content'    => [
							'type'        => 'string',
							'description' => 'The stored post content: raw block markup (<!-- wp:... --> comment-delimited) for block-editor posts, plain HTML for classic-editor posts (see "has_blocks" / "editor"). When a block window is applied (see "_meta"), this is the re-serialised window, not a verbatim excerpt of the stored markup. Included when "content" is requested (default).',
						],
						'blocks'     => [
							'type'        => 'array',
							'description' => 'The post content parsed into a structured block tree. Each node has { name, attributes, innerBlocks, plaintext, path, html }; innerBlocks is the same shape recursively. "path" (e.g. [2], [2,0]) is the block\'s address: pass it to the edit/add/remove/move-post-block abilities. "html" is the saved markup of a block without inner blocks; send it back unchanged to keep the block exactly. Included when "blocks" is requested (default).',
							'items'       => [ 'type' => 'object' ],
						],
						'plaintext'  => [
							'type'        => 'string',
							'description' => 'Human-readable plain text of the whole post content. Included when "plaintext" is requested (default).',
						],
						'html'       => [
							'type'        => 'string',
							'description' => 'Rendered HTML produced by do_blocks(), so it reflects dynamic/server-rendered block output. Only included when "html" is requested.',
						],
						'markdown'   => [
							'type'        => 'string',
							'description' => 'Markdown rendering of the post content. Only included when "markdown" is requested.',
						],
						'editor'     => [
							'type'        => 'string',
							'enum'        => [ 'block', 'classic' ],
							'description' => 'Which editor this post uses. "block" means send structured "blocks" when writing; "classic" means send plain HTML in "content" instead.',
						],
						'has_blocks' => [
							'type'        => 'boolean',
							'description' => 'Whether the stored content actually contains block markup. May differ from "editor" (e.g. classic content saved on a block-editor type).',
						],
						'protected'  => ProtectedContent::schema(),
						'_meta'      => [
							'type'        => 'object',
							'description' => 'Block-window pagination metadata. The returned content/blocks/plaintext/html/markdown reflect only the requested window of top-level blocks. When "truncated" is true, fetch the rest by re-requesting with the suggested "next_offset".',
							'properties'  => [
								'total_blocks'    => [
									'type'        => 'integer',
									'description' => 'Total number of top-level blocks in the post (after dropping empty separators).',
								],
								'offset'          => [
									'type'        => 'integer',
									'description' => 'The window start that was applied.',
								],
								'limit'           => [
									'type'        => 'integer',
									'description' => 'The window size that was applied (0 means no windowing).',
								],
								'returned_blocks' => [
									'type'        => 'integer',
									'description' => 'How many top-level blocks this response contains.',
								],
								'truncated'       => [
									'type'        => 'boolean',
									'description' => 'True if more blocks remain beyond this window, or a text representation was byte-capped.',
								],
								'next_offset'     => [
									'type'        => 'integer',
									'description' => 'Suggested "offset" for the next request. Present only when more blocks remain.',
								],
								'note'            => [
									'type'        => 'string',
									'description' => 'Human-readable, actionable summary of the window and how to fetch more.',
								],
							],
						],
						...PostTerms::schema(),
					],
				],
			],
		];
	}

	/**
	 * Check if the current user has permission to execute this ability.
	 *
	 * @return bool|WP_Error True if permitted, WP_Error with details otherwise.
	 * @since 1.0.0
	 */
	public function check_permission(): bool|WP_Error {
		return $this->require_capability( 'read' );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array<string, mixed> $args Ability arguments.
	 * @return array<string, mixed>|WP_Error Result array or error.
	 * @since 1.0.0
	 */
	public function execute( array $args ): array|WP_Error {
		$post_id = absint( $args['id'] );
		$post    = get_post( $post_id );

		if ( ! $post || $post->post_type !== 'post' ) {
			return new WP_Error(
				'post_not_found',
				sprintf(
					/* translators: %d: Post ID */
					__( 'Post with ID %d not found.', 'albert-ai-butler' ),
					$post_id
				)
			);
		}

		// Check if user can read this specific post.
		if ( ! current_user_can( 'read_post', $post_id ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to view this post.', 'albert-ai-butler' ) );
		}

		$format  = isset( $args['format'] ) && is_array( $args['format'] ) ? $args['format'] : [];
		$options = [ 'paginate' => true ];
		if ( isset( $args['offset'] ) ) {
			$options['offset'] = max( 0, (int) $args['offset'] );
		}
		if ( isset( $args['limit'] ) ) {
			$options['limit'] = max( 0, (int) $args['limit'] );
		}
		$withheld    = ProtectedContent::is_withheld( $post );
		$content     = ContentFormatter::build( ProtectedContent::for_reader( $post ), $format, $options );
		$post_format = get_post_format( $post );

		return [
			'post' => array_merge(
				[
					'id'    => $post->ID,
					'title' => $post->post_title,
				],
				$content,
				ProtectedContent::editor_signal( $post ),
				[
					'excerpt'        => $withheld ? '' : $post->post_excerpt,
					'protected'      => ProtectedContent::is_protected( $post ),
					'status'         => $post->post_status,
					'author_id'      => (int) $post->post_author,
					'date'           => $post->post_date,
					'modified'       => $post->post_modified,
					'slug'           => $post->post_name,
					'permalink'      => get_permalink( $post ),
					'template'       => get_page_template_slug( $post ),
					'comment_status' => $post->comment_status,
					'sticky'         => is_sticky( $post->ID ),
					'format'         => $post_format ? $post_format : 'standard',
					'featured_image' => get_post_thumbnail_id( $post ) ? get_post_thumbnail_id( $post ) : null,
				],
				PostTerms::for_post( $post )
			),
		];
	}
}
