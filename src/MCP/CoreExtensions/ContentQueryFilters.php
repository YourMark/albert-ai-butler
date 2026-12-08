<?php
/**
 * Search, term filters and ordering for core's content query
 *
 * @package Albert
 * @subpackage MCP\CoreExtensions
 * @since      1.7.0
 */

namespace Albert\MCP\CoreExtensions;

defined( 'ABSPATH' ) || exit;

use Albert\Abilities\WordPress\ProtectedContent;
use Closure;
use WP_Error;
use WP_Query;

/**
 * Adds `where.search`, `where.terms`, `orderby` and `order` to `core/content-query`.
 *
 * What Albert's Find Posts and Find Pages filter on beyond core. They are set on
 * core's own post query, recognised by its post type and sticky-free listing,
 * until core starts rendering the first post: queries made while rendering
 * content (a Query Loop block) are not core's listing and are left alone. Core's
 * per-post read check still decides what is returned.
 *
 * @since 1.7.0
 */
final class ContentQueryFilters implements CoreAbilityExtension {

	/**
	 * The `orderby` values, mapped to WP_Query's.
	 *
	 * @since 1.7.0
	 * @var array<string, string>
	 */
	private const ORDERBY = [
		'date'       => 'date',
		'modified'   => 'modified',
		'title'      => 'title',
		'id'         => 'ID',
		'menu_order' => 'menu_order',
		'relevance'  => 'relevance',
	];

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
			'where' => [
				'search' => [
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'description' => 'Full-text search in the title, excerpt and content. Other authors\' password-protected posts are left out unless you may edit them.',
				],
				'terms'  => [
					'type'                 => 'object',
					'minProperties'        => 1,
					'additionalProperties' => [
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => 100,
						'uniqueItems' => true,
						'items'       => [
							'type'    => 'integer',
							'minimum' => 1,
						],
					],
					'description'          => 'Term IDs per taxonomy of the post type, e.g. {"category": [3]}. A post must have one of the listed terms in every listed taxonomy.',
				],
			],
			''      => [
				'orderby' => [
					'type'        => 'string',
					'enum'        => array_keys( self::ORDERBY ),
					'description' => 'Sort by this field instead of the date. `relevance` needs where.search.',
				],
				'order'   => [
					'type'        => 'string',
					'enum'        => [ 'asc', 'desc' ],
					'description' => 'Sort direction. Default desc.',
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
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @since 1.7.0
	 */
	public function description( array $properties ): string {
		$names = array_map( static fn( string $name ): string => in_array( $name, [ 'search', 'terms' ], true ) ? 'where.' . $name : $name, $properties );

		return sprintf( 'Through this connection it also takes %s. To read or edit a post\'s blocks, use albert/view-post or albert/view-page.', implode( ', ', $names ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * A taxonomy must belong to the post type and be one the caller may see,
	 * or filtering on it would reveal which posts carry a hidden term.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function check( array $extra, array $input ): ?WP_Error {
		$type = is_array( $input['where'] ?? null ) && is_string( $input['where']['type'] ?? null ) ? $input['where']['type'] : '';

		foreach ( array_keys( (array) ( $extra['terms'] ?? [] ) ) as $taxonomy ) {
			$object = get_taxonomy( (string) $taxonomy );
			if ( ! $object || ! is_object_in_taxonomy( $type, $object->name ) || ! ( is_taxonomy_viewable( $object ) || current_user_can( $object->cap->assign_terms ) ) ) {
				return new WP_Error(
					'content_invalid_filter',
					sprintf( 'The taxonomy %s cannot filter this post type.', (string) $taxonomy ),
					[
						'status' => 400,
						'params' => [ 'where[terms]' => (string) $taxonomy ],
					]
				);
			}
		}

		$searches = isset( $extra['search'] ) || isset( $input['where']['search'] );
		if ( ( $extra['orderby'] ?? '' ) === 'relevance' && ! $searches ) {
			return new WP_Error(
				'content_invalid_filter',
				'Ordering by relevance needs where.search.',
				[
					'status' => 400,
					'params' => [ 'orderby' => 'relevance' ],
				]
			);
		}

		return null;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra The extra input.
	 * @param array<string, mixed> $input Core's own input.
	 *
	 * @since 1.7.0
	 */
	public function start( array $extra, array $input ): Closure {
		$type   = (string) ( $input['where']['type'] ?? '' );
		$search = isset( $extra['search'] ) ? sanitize_text_field( (string) $extra['search'] ) : '';
		$guard  = $search !== '' ? ProtectedContent::search_guard( $type ) : null;

		$tax_query = [];
		foreach ( (array) ( $extra['terms'] ?? [] ) as $taxonomy => $ids ) {
			$tax_query[] = [
				'taxonomy'         => (string) $taxonomy,
				'field'            => 'term_id',
				'terms'            => array_map( 'absint', (array) $ids ),
				'include_children' => false,
			];
		}

		$shape = static function ( WP_Query $query ) use ( $type, $search, $tax_query, $extra ): void {
			if ( $query->get( 'post_type' ) !== $type || ! $query->get( 'ignore_sticky_posts' ) ) {
				return;
			}
			if ( $search !== '' ) {
				$query->set( 's', $search );
			}
			if ( $tax_query !== [] ) {
				$existing = $query->get( 'tax_query' );
				$query->set( 'tax_query', array_merge( is_array( $existing ) ? $existing : [], $tax_query, [ 'relation' => 'AND' ] ) );
			}
			if ( isset( $extra['orderby'] ) ) {
				$query->set( 'orderby', self::ORDERBY[ $extra['orderby'] ] ?? 'date' );
			}
			if ( isset( $extra['order'] ) ) {
				$query->set( 'order', strtoupper( (string) $extra['order'] ) );
			}
		};

		$stop = static function () use ( &$stop, $shape, $guard ): void {
			remove_action( 'pre_get_posts', $shape, PHP_INT_MAX );
			remove_action( 'the_post', $stop, PHP_INT_MIN );
			if ( $guard !== null ) {
				remove_filter( 'posts_search', $guard );
			}
		};

		add_action( 'pre_get_posts', $shape, PHP_INT_MAX );
		// Core sets up each post before rendering it: from then on, queries are not its listing.
		add_action( 'the_post', $stop, PHP_INT_MIN );
		if ( $guard !== null ) {
			add_filter( 'posts_search', $guard );
		}

		return $stop;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $extra  The extra input.
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function apply( array $extra, array $result ): array {
		return $result;
	}
}
