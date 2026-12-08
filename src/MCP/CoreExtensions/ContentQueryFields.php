<?php
/**
 * Blocks, text and post details for core's content query
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Albert\Abilities\WordPress\PostTerms;
use Albert\Abilities\WordPress\ProtectedContent;
use Albert\Blocks\ContentFormatter;
use Closure;
use WP_Error;
use WP_Post;

/**
 * Adds `include` and `block_window` to `core/content-query`, and what they ask for to each item.
 *
 * What Albert's Find Posts, Find Pages, View Post and View Page return beyond
 * core: the block tree with the paths the block-edit abilities take, the
 * content as markup, plain text, Markdown or HTML, the editor, terms, and the
 * post's details. The content and block tree come from the same builder
 * (ContentFormatter), the terms and editor from the same helpers; the details
 * read the same WordPress functions View Post does. Only for the
 * items core returned, so core's read check decides which posts get them;
 * a password-protected post's content stays withheld from a caller who
 * cannot edit it, as in those abilities.
 *
 * @since 1.7.0
 */
final class ContentQueryFields implements CoreAbilityExtension {

	/**
	 * The `include` values that are a representation of the content, mapped to {@see ContentFormatter}'s.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private const REPRESENTATIONS = [
		'markup'    => 'content',
		'blocks'    => 'blocks',
		'plaintext' => 'plaintext',
		'markdown'  => 'markdown',
		'html'      => 'html',
	];

	/**
	 * Every `include` value.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	private const INCLUDE = [ 'blocks', 'markup', 'plaintext', 'markdown', 'html', 'editor', 'terms', 'featured_image', 'template', 'sticky', 'format', 'comment_status', 'menu_order' ];

	/**
	 * The most posts per page that may get more than {@see self::MAX_REPRESENTATIONS} representations.
	 *
	 * Each representation is built per post, `html` by rendering every block;
	 * the cap keeps one call from rendering a whole 100-post page several times.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const MAX_POSTS_FOR_MORE = 20;

	/**
	 * Representations any page size may ask for.
	 *
	 * @since 1.7.0
	 * @var int
	 */
	public const MAX_REPRESENTATIONS = 2;

	/**
	 * The post type queried on the call in progress.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	private string $type = '';

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function ability(): string {
		return 'core/content-query';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function input_properties(): array {
		return [
			'' => [
				'include'      => [
					'type'        => 'array',
					'minItems'    => 1,
					'uniqueItems' => true,
					'items'       => [
						'type' => 'string',
						'enum' => self::INCLUDE,
					],
					'description' => 'Add these to each post: `blocks` (the block tree; each block\'s `path` is what the block-edit abilities take), `markup` (the stored block markup), `plaintext`, `markdown`, `html` (rendered by do_blocks), `editor` (`editor` and `has_blocks`: "classic" means write HTML, not blocks), `terms` (`categories` and `tags` as {id, name}), `featured_image`, `template`, `sticky`, `format`, `comment_status`, `menu_order`. Content is empty for a password-protected post you cannot edit. More than two of blocks, markup, plaintext, markdown and html need a page of at most 20 posts (`pagination.per_page`).',
				],
				'block_window' => [
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => [
						'offset' => [
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Index of the first top-level block to return. Default 0.',
						],
						'limit'  => [
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Most top-level blocks to return; 0 or omitted uses the server default.',
						],
					],
					'description'          => 'Read the content in windows of top-level blocks, as albert/view-post does; `{}` takes the defaults. Each post then gets `block_window` with `next_offset` while more blocks remain. Without it, the content comes whole, each text cut at a size limit (then `truncated` is true). Needs `include` with a content representation.',
				],
			],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function output_properties(): array {
		return [];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.7.0
	 */
	public function item_properties(): array {
		$string = static fn( string $description ): array => [
			'type'        => 'string',
			'description' => $description,
		];

		return [
			'blocks'         => [
				'type'        => 'array',
				'description' => 'The block tree. Each block has { name, attributes, innerBlocks, plaintext, path, html }; pass `path` to the block-edit abilities.',
				'items'       => [ 'type' => 'object' ],
			],
			'markup'         => $string( 'The stored block markup; in a block window, the window re-serialised.' ),
			'plaintext'      => $string( 'The content as plain text.' ),
			'markdown'       => $string( 'The content as Markdown.' ),
			'html'           => $string( 'The content rendered by do_blocks().' ),
			'truncated'      => [
				'type'        => 'boolean',
				'description' => 'Present and true when a text was cut at the size limit.',
			],
			'block_window'   => [
				'type'        => 'object',
				'description' => 'The window read: total_blocks, offset, limit, returned_blocks, truncated, next_offset (while more blocks remain) and a note.',
			],
			'editor'         => [
				'type'        => 'string',
				'enum'        => [ 'block', 'classic' ],
				'description' => 'Which editor the post uses: "classic" means write HTML, not blocks.',
			],
			'has_blocks'     => [
				'type'        => 'boolean',
				'description' => 'Whether the stored content holds block markup.',
			],
			'categories'     => PostTerms::list_schema( 'Assigned categories. Absent when the post type has none.' ),
			'tags'           => PostTerms::list_schema( 'Assigned tags. Absent when the post type has none.' ),
			'featured_image' => [
				'type'        => [ 'integer', 'null' ],
				'description' => 'The featured image\'s attachment id, or null.',
			],
			'template'       => $string( 'The page template\'s slug; empty for the default.' ),
			'sticky'         => [ 'type' => 'boolean' ],
			'format'         => $string( 'The post format, "standard" when none is set.' ),
			'comment_status' => $string( '"open" or "closed".' ),
			'menu_order'     => [ 'type' => 'integer' ],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @since 1.7.0
	 */
	public function description( array $properties ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		return 'Ask for `include` to get a post\'s blocks (with the paths the block-edit abilities take), its text as Markdown or plain text, its terms and its details; add `block_window` to read a long post in windows.';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error {
		$representations = count( array_intersect( (array) ( $extra['include'] ?? [] ), array_keys( self::REPRESENTATIONS ) ) );

		if ( $representations > self::MAX_REPRESENTATIONS && self::page_size( $input ) > self::MAX_POSTS_FOR_MORE ) {
			return new WP_Error(
				'content_invalid_filter',
				sprintf( 'Asking for more than %1$d of blocks, markup, plaintext, markdown and html works for at most %2$d posts per page. Set pagination.per_page to %2$d or less, or ask for fewer.', self::MAX_REPRESENTATIONS, self::MAX_POSTS_FOR_MORE ),
				[
					'status' => 400,
					'params' => [ 'include' => 'too_many_for_page' ],
				]
			);
		}

		if ( ! isset( $extra['block_window'] ) || $representations > 0 ) {
			return null;
		}

		return new WP_Error(
			'content_invalid_filter',
			'block_window needs include with blocks, markup, plaintext, markdown or html.',
			[
				'status' => 400,
				'params' => [ 'block_window' => 'include' ],
			]
		);
	}

	/**
	 * The most posts core returns on a page for this input, as core works it out.
	 *
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	private static function page_size( array $input ): int {
		$per_page = $input['pagination']['per_page'] ?? null;
		if ( is_numeric( $per_page ) ) {
			return (int) $per_page;
		}

		$where = is_array( $input['where'] ?? null ) ? $input['where'] : [];
		if ( is_array( $where['ids'] ?? null ) ) {
			return min( 100, count( $where['ids'] ) );
		}

		return isset( $where['slugs'] ) ? 100 : 10;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Shapes nothing: the extra output is read once core returned its items.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure {
		$this->type = isset( $extra['include'] ) ? (string) ( $input['where']['type'] ?? '' ) : '';

		return static function (): void {};
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $result ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Interface signature.
		return $result;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed>             $extra The extra input.
	 * @param array<int, array<string, mixed>> $items Core's items.
	 *
	 * @since 1.7.0
	 */
	public function apply_items( array $extra, array $items ): array {
		$type       = $this->type;
		$this->type = '';
		$include    = array_values( array_intersect( self::INCLUDE, (array) ( $extra['include'] ?? [] ) ) );
		if ( $type === '' || $include === [] ) {
			return [];
		}

		$posts = [];
		foreach ( $items as $index => $item ) {
			$post = is_array( $item ) && is_int( $item['id'] ?? null ) ? get_post( $item['id'] ) : null;
			if ( $post instanceof WP_Post && $post->post_type === $type && self::readable( $post ) ) {
				$posts[ $index ] = $post;
			}
		}
		self::prime( $posts, $include, $type );

		$formats = array_values( array_intersect_key( self::REPRESENTATIONS, array_flip( $include ) ) );
		$options = [ 'paginate' => isset( $extra['block_window'] ) ];
		foreach ( [ 'offset', 'limit' ] as $key ) {
			if ( isset( $extra['block_window'][ $key ] ) ) {
				$options[ $key ] = max( 0, (int) $extra['block_window'][ $key ] );
			}
		}

		$fields = [];
		foreach ( $posts as $index => $post ) {
			$fields[ $index ] = array_merge(
				$formats !== [] ? self::content( $post, $formats, $options ) : [],
				self::details( $post, $include )
			);
		}

		return $fields;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param WP_Error             $error Core's error.
	 *
	 * @since 1.7.0
	 */
	public function recover( array $extra, WP_Error $error ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface signature.
		$this->type = '';

		return null;
	}

	/**
	 * The content representations asked for, as View Post and Find Posts build them.
	 *
	 * @param WP_Post              $post    The post.
	 * @param list<string>         $formats ContentFormatter's formats.
	 * @param array<string, mixed> $options ContentFormatter's options.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	private static function content( WP_Post $post, array $formats, array $options ): array {
		$built = ContentFormatter::build( ProtectedContent::is_withheld( $post ) ? '' : $post->post_content, $formats, $options );

		$renamed = [
			'content' => 'markup',
			'_meta'   => 'block_window',
		];
		$out     = [];
		foreach ( $built as $key => $value ) {
			$out[ $renamed[ $key ] ?? $key ] = $value;
		}

		return $out;
	}

	/**
	 * The post details asked for, as View Post and View Page return them.
	 *
	 * @param WP_Post      $post   The post.
	 * @param list<string> $wanted The `include` values.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	private static function details( WP_Post $post, array $wanted ): array {
		$out = [];
		foreach ( $wanted as $name ) {
			switch ( $name ) {
				case 'editor':
					$out = array_merge( $out, ProtectedContent::editor_signal( $post ) );
					break;
				case 'terms':
					$out = array_merge( $out, PostTerms::for_post( $post ) );
					break;
				case 'featured_image':
					$thumbnail             = (int) get_post_thumbnail_id( $post );
					$out['featured_image'] = $thumbnail > 0 ? $thumbnail : null;
					break;
				case 'template':
					$out['template'] = (string) get_page_template_slug( $post );
					break;
				case 'sticky':
					$out['sticky'] = is_sticky( $post->ID );
					break;
				case 'format':
					$format        = get_post_format( $post );
					$out['format'] = $format ? $format : 'standard';
					break;
				case 'comment_status':
					$out['comment_status'] = $post->comment_status;
					break;
				case 'menu_order':
					$out['menu_order'] = (int) $post->menu_order;
					break;
			}
		}

		return $out;
	}

	/**
	 * Load the terms and meta the items need in one query each, not one per post.
	 *
	 * @param array<int, WP_Post> $posts  The posts.
	 * @param list<string>        $wanted The `include` values.
	 * @param string              $type   The post type.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	private static function prime( array $posts, array $wanted, string $type ): void {
		$ids = array_values( array_map( static fn( WP_Post $post ): int => $post->ID, $posts ) );
		if ( $ids === [] ) {
			return;
		}

		if ( array_intersect( $wanted, [ 'terms', 'format' ] ) !== [] ) {
			update_object_term_cache( $ids, $type );
		}
		if ( array_intersect( $wanted, [ 'featured_image', 'template', 'editor' ] ) !== [] ) {
			update_meta_cache( 'post', $ids );
		}
	}

	/**
	 * Whether the current user may read the post, as core's content query decides.
	 *
	 * Core already left out the posts the caller may not read; this keeps the
	 * extra output to them should another filter add an item.
	 *
	 * @param WP_Post $post The post.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function readable( WP_Post $post ): bool {
		if ( is_post_publicly_viewable( $post ) ) {
			return true;
		}

		$status = get_post_status_object( (string) get_post_status( $post ) );
		if ( $status === null ) {
			return false;
		}

		return $status->public ? current_user_can( 'edit_post', $post->ID ) : current_user_can( 'read_post', $post->ID );
	}
}
