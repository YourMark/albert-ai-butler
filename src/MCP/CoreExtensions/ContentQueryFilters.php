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
 * core's own listing only: the query for the requested page, and the count query
 * core runs when that page is empty. Any other query, before or while core
 * renders a post (a Query Loop block), is left alone. Core's per-post read check
 * still decides what is returned.
 *
 * A search or term filter matches on what a post says, so its total would tell
 * a caller about posts they cannot read. Without the right to edit others' posts
 * a caller searches only published posts (and private ones they may read) and
 * their own, and never the text of others' password-protected posts.
 *
 * @since 1.7.0
 */
final class ContentQueryFilters extends BaseCoreAbilityExtension {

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
	 * Whether the last call's filters reached core's listing.
	 *
	 * @since 1.7.0
	 * @var bool
	 */
	private bool $applied = false;

	/**
	 * The extra input of the last call.
	 *
	 * @since 1.7.0
	 * @var list<string>
	 */
	private array $asked = [];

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
	 * @param list<string> $properties The extra input properties offered.
	 *
	 * @since 1.7.0
	 */
	public function description( array $properties ): string {
		return sprintf( 'Through this connection it also takes %s.', implode( ', ', self::paths( $properties ) ) );
	}

	/**
	 * Extra input properties as the assistant writes them, such as `where.search`.
	 *
	 * @param list<string> $properties The properties.
	 *
	 * @return list<string>
	 * @since 1.7.0
	 */
	private static function paths( array $properties ): array {
		return array_map( static fn( string $name ): string => in_array( $name, [ 'search', 'terms' ], true ) ? 'where.' . $name : $name, $properties );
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

		// A term that sanitises to nothing would silently list everything.
		if ( isset( $extra['search'] ) && self::term( $extra ) === '' ) {
			return new WP_Error(
				'content_invalid_filter',
				'The search must contain text.',
				[
					'status' => 400,
					'params' => [ 'where[search]' => 'empty' ],
				]
			);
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
		$type      = (string) ( $input['where']['type'] ?? '' );
		$page      = max( 1, (int) ( $input['pagination']['page'] ?? 1 ) );
		$search    = self::term( $extra );
		$tax_query = [];
		foreach ( (array) ( $extra['terms'] ?? [] ) as $taxonomy => $ids ) {
			$tax_query[] = [
				'taxonomy'         => (string) $taxonomy,
				'field'            => 'term_id',
				'terms'            => array_map( 'absint', (array) $ids ),
				'include_children' => false,
			];
		}

		$guard = $search !== '' ? ProtectedContent::search_guard( $type ) : null;
		$limit = $search !== '' || $tax_query !== [] ? self::visibility_clause( $type ) : '';
		$ours  = [];

		$this->asked   = array_keys( $extra );
		$this->applied = false;
		$applied       = &$this->applied;

		$shape = static function ( WP_Query $query ) use ( $type, $page, $search, $tax_query, $extra, &$ours, &$shape, &$applied ): void {
			if ( $query->get( 'post_type' ) !== $type || ! $query->get( 'ignore_sticky_posts' ) ) {
				return;
			}
			$count = $query->get( 'fields' ) === 'ids' && (int) $query->get( 'posts_per_page' ) === 1 && ! $query->get( 'paged' );
			if ( ! $count && (int) $query->get( 'paged' ) !== $page ) {
				return;
			}

			if ( $search !== '' ) {
				$query->set( 's', $search );
			}
			if ( $tax_query !== [] ) {
				$existing = $query->get( 'tax_query' );
				$query->set( 'tax_query', array_merge( is_array( $existing ) ? $existing : [], $tax_query, [ 'relation' => 'AND' ] ) );
			}
			// The visibility clause and password guard ride on the query's SQL filters.
			if ( $search !== '' || $tax_query !== [] ) {
				$query->set( 'suppress_filters', false );
			}
			if ( isset( $extra['orderby'] ) ) {
				$query->set( 'orderby', self::ORDERBY[ $extra['orderby'] ] ?? 'date' );
			}
			if ( isset( $extra['order'] ) ) {
				$query->set( 'order', strtoupper( (string) $extra['order'] ) );
			}
			$ours[ spl_object_id( $query ) ] = true;
			$applied                         = true;

			// Core counts again only when a page past the first comes back empty.
			if ( $count || $page === 1 ) {
				remove_action( 'pre_get_posts', $shape, PHP_INT_MAX );
			}
		};

		$where = static function ( $clause, $query ) use ( $limit, &$ours ) {
			return is_string( $clause ) && $query instanceof WP_Query && isset( $ours[ spl_object_id( $query ) ] ) ? $clause . $limit : $clause;
		};

		$protect = static function ( $clause, $query ) use ( $guard, &$ours ) {
			return $guard !== null && $query instanceof WP_Query && isset( $ours[ spl_object_id( $query ) ] ) ? $guard( $clause ) : $clause;
		};

		$stop = static function () use ( &$stop, &$ours, $shape, $where, $protect ): void {
			// A later query may reuse a freed object's id.
			$ours = [];
			remove_action( 'pre_get_posts', $shape, PHP_INT_MAX );
			remove_filter( 'posts_where', $where, PHP_INT_MAX );
			remove_filter( 'posts_search', $protect, PHP_INT_MAX );
			remove_action( 'the_post', $stop, PHP_INT_MIN );
		};

		add_action( 'pre_get_posts', $shape, PHP_INT_MAX );
		if ( $limit !== '' ) {
			add_filter( 'posts_where', $where, PHP_INT_MAX, 2 );
		}
		if ( $guard !== null ) {
			add_filter( 'posts_search', $protect, PHP_INT_MAX, 2 );
		}
		// Core sets up each post before rendering it: from then on, queries are not its listing.
		add_action( 'the_post', $stop, PHP_INT_MIN );

		return $stop;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Nothing found stands: core may answer without a query.
	 *
	 * @param array<string, mixed> $result Core's result.
	 *
	 * @since 1.7.0
	 */
	public function verify( array $result ): ?WP_Error {
		if ( $this->applied || ( ( $result['items'] ?? [] ) === [] && (int) ( $result['pagination']['total'] ?? 0 ) === 0 ) ) {
			return null;
		}

		return new WP_Error(
			'content_filter_not_applied',
			sprintf( 'Another plugin on this site changed the query, so %s could not be applied. Nothing is returned, because the list would not be the one asked for.', implode( ', ', self::paths( $this->asked ) ) ),
			[ 'status' => 500 ]
		);
	}

	/**
	 * The search term as it reaches the query.
	 *
	 * @param array<string, mixed> $extra The extra input.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function term( array $extra ): string {
		return trim( sanitize_text_field( (string) ( $extra['search'] ?? '' ) ) );
	}

	/**
	 * The SQL that keeps a search to posts the caller may read, or '' when they may read all.
	 *
	 * @param string $type The post type.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function visibility_clause( string $type ): string {
		$object = get_post_type_object( $type );
		if ( ! $object || current_user_can( $object->cap->edit_others_posts ) ) {
			return '';
		}

		global $wpdb;

		$statuses = array_values( get_post_stati( [ 'public' => true ] ) );
		if ( current_user_can( $object->cap->read_private_posts ) ) {
			$statuses[] = 'private';
		}
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The placeholders are built for the statuses.
		return $wpdb->prepare( " AND ( {$wpdb->posts}.post_status IN ( {$placeholders} ) OR {$wpdb->posts}.post_author = %d )", ...array_merge( $statuses, [ get_current_user_id() ] ) );
	}
}
