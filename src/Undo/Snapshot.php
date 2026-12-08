<?php
/**
 * Reads an entity's current state from the database.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\Undo\Handlers\Registry;

/**
 * The state of one entity, straight from its rows.
 *
 * Raw reads, not `get_post()` or `get_option()`: the object cache can be stale
 * inside a write and filters can rewrite what those functions return. The
 * journal has to hold what is stored.
 *
 * Every read returns a map of field => value, or null when the entity does not
 * exist. Derived columns (term and comment counts) and credentials are left out,
 * so a recount is never mistaken for a change and a password never reaches the
 * journal.
 *
 * @since 1.7.0
 */
final class Snapshot {

	/**
	 * Meta tables by meta type: table property, object column, id column.
	 *
	 * @var array<string, array{0: string, 1: string, 2: string}>
	 */
	public const META_TABLES = [
		'post'    => [ 'postmeta', 'post_id', 'meta_id' ],
		'term'    => [ 'termmeta', 'term_id', 'meta_id' ],
		'user'    => [ 'usermeta', 'user_id', 'umeta_id' ],
		'comment' => [ 'commentmeta', 'comment_id', 'meta_id' ],
	];

	/**
	 * Comment fields never stored: personal data that no edit changes, so a
	 * revert has no use for it. A deleted comment comes back without them.
	 *
	 * @var array<int, string>
	 */
	private const COMMENT_PERSONAL = [ 'comment_author_IP', 'comment_agent' ];

	/**
	 * Fields WordPress rewrites on every save, left out when comparing states so
	 * they never look like somebody's edit. Still kept in the before-image.
	 *
	 * @var array<string, array<int, string>>
	 */
	private const VOLATILE = [
		Entity::POST => [ 'post_modified', 'post_modified_gmt' ],
	];

	/**
	 * Revisions searched for one holding a before-image's content.
	 *
	 * @var int
	 */
	private const REVISIONS_SEARCHED = 3;

	/**
	 * Build a reader.
	 *
	 * @param Registry $handlers Handler registry, for custom entities.
	 */
	public function __construct( private Registry $handlers ) {}

	/**
	 * Read an entity, on its own blog.
	 *
	 * @param Entity $entity The entity.
	 * @param bool   $lock   Read with FOR UPDATE: inside a transaction this
	 *                       sees what other requests committed since it began,
	 *                       and keeps them from writing the rows until it ends.
	 *
	 * @return array<string, mixed>|null Field => value, or null when it does not exist.
	 * @since 1.7.0
	 */
	public function read( Entity $entity, bool $lock = false ): ?array {
		return self::on_blog( $entity, fn() => $this->read_here( $entity, $lock ) );
	}

	/**
	 * A fingerprint of an entity's password, kept in memory only, so a call
	 * that changes it is noticed without the password ever being stored.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return string|null Null for an entity without credentials.
	 * @since 1.7.0
	 */
	public function credentials( Entity $entity ): ?string {
		$column = Exclusions::CREDENTIAL_COLUMNS[ $entity->type ][0] ?? null;
		if ( $column === null ) {
			return null;
		}

		return self::on_blog(
			$entity,
			static function () use ( $entity, $column ): string {
				global $wpdb;

				$table = $entity->type === Entity::USER ? $wpdb->users : $wpdb->posts;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The stored row, not the cache.
				$value = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE ID = %d', $column, $table, (int) $entity->parts[0] ) );

				return hash( 'sha256', (string) $value );
			}
		);
	}

	/**
	 * A recent revision of a post holding exactly this content, so the
	 * journal can point at it instead of keeping a second copy.
	 *
	 * Looks a few revisions back, not only at the latest: since WordPress 6.4
	 * the revision of a save is written after it, so at the end of a call the
	 * latest one usually holds the new content. Autosaves are skipped, they
	 * are rewritten in place.
	 *
	 * @param int    $post_id The post.
	 * @param string $content The content to find.
	 *
	 * @return int|null The revision's id, or null when none holds it.
	 * @since 1.7.0
	 */
	public static function matching_revision( int $post_id, string $content ): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The stored rows, not the cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM %i WHERE post_parent = %d AND post_type = 'revision' AND post_name NOT LIKE %s ORDER BY ID DESC LIMIT %d",
				$wpdb->posts,
				$post_id,
				'%' . $wpdb->esc_like( '-autosave-v1' ),
				self::REVISIONS_SEARCHED
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( (string) $row['post_content'] === $content ) {
				return (int) $row['ID'];
			}
		}

		return null;
	}

	/**
	 * Put a revision's content back into a before-image that points at it.
	 *
	 * @param array<string, mixed> $before      The image, without `post_content`.
	 * @param int                  $revision_id The revision it points at.
	 * @param string               $hash        sha256 of the content it held.
	 *
	 * @return array<string, mixed>|null Null when the revision is gone or no
	 *                                   longer holds that content.
	 * @since 1.7.0
	 */
	public static function hydrate( array $before, int $revision_id, string $hash ): ?array {
		$content = self::revision_content( $revision_id );

		if ( $content === null || ! hash_equals( $hash, hash( 'sha256', $content ) ) ) {
			return null;
		}

		$before['post_content'] = $content;

		return $before;
	}

	/**
	 * A revision's stored content.
	 *
	 * @param int $revision_id The revision.
	 *
	 * @return string|null Null when it does not exist.
	 * @since 1.7.0
	 */
	public static function revision_content( int $revision_id ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The stored row, not the cache.
		$content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM %i WHERE ID = %d AND post_type = 'revision'", $wpdb->posts, $revision_id ) );

		return is_string( $content ) ? $content : null;
	}

	/**
	 * Run a read on the entity's own blog.
	 *
	 * @template T
	 * @param Entity        $entity The entity.
	 * @param callable(): T $read   The read.
	 *
	 * @return T
	 */
	private static function on_blog( Entity $entity, callable $read ) {
		if ( ! is_multisite() || $entity->blog_id === get_current_blog_id() ) {
			return $read();
		}

		switch_to_blog( $entity->blog_id );

		try {
			return $read();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * A state as it is compared: volatile fields out, meta by value only (a
	 * rewritten row gets a new meta_id for the same value).
	 *
	 * @param Entity                    $entity The entity.
	 * @param array<string, mixed>|null $state  Its state.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public static function comparable( Entity $entity, ?array $state ): ?array {
		if ( $state === null ) {
			return null;
		}

		if ( $entity->type === Entity::META ) {
			return [ 'values' => array_column( is_array( $state['values'] ?? null ) ? $state['values'] : [], 'meta_value' ) ];
		}

		return self::without( $state, self::VOLATILE[ $entity->type ] ?? [] );
	}

	/**
	 * Read an entity on the current blog.
	 *
	 * @param Entity $entity The entity.
	 * @param bool   $lock   Read with FOR UPDATE.
	 *
	 * @return array<string, mixed>|null
	 * @throws \RuntimeException When the read fails.
	 */
	private function read_here( Entity $entity, bool $lock ): ?array {
		global $wpdb;

		$parts = $entity->parts;

		// Cleared first: a handler's read may run no query, and an earlier
		// failure must not be taken for this read's. Recorder::quietly() puts
		// the caller's value back.
		$wpdb->last_error = '';
		$state            = $this->query( $entity, $parts, $lock ? ' FOR UPDATE' : '' );

		// A failed read must not pass for "did not exist": that would record an
		// existing row as created, and a revert would delete it.
		if ( self::failed() ) {
			throw new \RuntimeException( 'Snapshot read failed.' );
		}

		return $state;
	}

	/**
	 * The queries behind {@see self::read_here()}.
	 *
	 * @param Entity             $entity The entity.
	 * @param array<int, string> $parts  Its key parts.
	 * @param string             $lock   ` FOR UPDATE`, or empty.
	 *
	 * @return array<string, mixed>|null
	 * @throws \RuntimeException When a first query fails before a second runs.
	 */
	private function query( Entity $entity, array $parts, string $lock ): ?array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The journal must read the stored rows, not the cache; $lock is a fixed clause.
		switch ( $entity->type ) {
			case Entity::POST:
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d' . $lock, $wpdb->posts, (int) $parts[0] ), ARRAY_A );
				return is_array( $row ) ? self::without( $row, [ 'comment_count', ...Exclusions::CREDENTIAL_COLUMNS[ Entity::POST ] ] ) : null;

			case Entity::COMMENT:
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE comment_ID = %d' . $lock, $wpdb->comments, (int) $parts[0] ), ARRAY_A );
				return is_array( $row ) ? self::without( $row, self::COMMENT_PERSONAL ) : null;

			case Entity::USER:
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ID = %d' . $lock, $wpdb->users, (int) $parts[0] ), ARRAY_A );
				return is_array( $row ) ? self::without( $row, Exclusions::CREDENTIAL_COLUMNS[ Entity::USER ] ) : null;

			case Entity::OPTION:
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_name, option_value, autoload FROM %i WHERE option_name = %s' . $lock, $wpdb->options, $parts[0] ), ARRAY_A );
				return is_array( $row ) ? $row : null;

			case Entity::TERM:
				$term = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE term_id = %d' . $lock, $wpdb->terms, (int) $parts[0] ), ARRAY_A );
				if ( self::failed() ) {
					throw new \RuntimeException( 'Snapshot read failed.' );
				}
				if ( ! is_array( $term ) ) {
					return null;
				}
				$taxonomies         = $wpdb->get_results(
					$wpdb->prepare( 'SELECT term_taxonomy_id, taxonomy, description, parent FROM %i WHERE term_id = %d ORDER BY term_taxonomy_id' . $lock, $wpdb->term_taxonomy, (int) $parts[0] ),
					ARRAY_A
				);
				$term['taxonomies'] = is_array( $taxonomies ) ? $taxonomies : [];
				return $term;

			case Entity::RELATIONSHIPS:
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT tr.term_taxonomy_id, tr.term_order FROM %i tr INNER JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tr.term_taxonomy_id' . $lock,
						$wpdb->term_relationships,
						$wpdb->term_taxonomy,
						(int) $parts[0],
						$parts[1]
					),
					ARRAY_A
				);
				return is_array( $rows ) && $rows !== [] ? [ 'terms' => $rows ] : null;

			case Entity::META:
				$table = self::META_TABLES[ $parts[0] ] ?? null;
				if ( $table === null ) {
					return null;
				}
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT %i AS meta_id, meta_key, meta_value FROM %i WHERE %i = %d AND meta_key = %s ORDER BY %i' . $lock,
						$table[2],
						$wpdb->{$table[0]},
						$table[1],
						(int) $parts[1],
						$parts[2],
						$table[2]
					),
					ARRAY_A
				);
				return is_array( $rows ) && $rows !== [] ? [ 'values' => $rows ] : null;

			case Entity::CUSTOM:
				$handler = $this->handlers->get( $parts[0] );
				return $handler !== null ? $handler->read( $parts[1] ?? '' ) : null;
		}
		// phpcs:enable

		return null;
	}

	/**
	 * Whether the last query failed.
	 *
	 * @return bool
	 */
	private static function failed(): bool {
		global $wpdb;

		return $wpdb->last_error !== '';
	}

	/**
	 * Drop columns from a row.
	 *
	 * @param array<string, mixed> $row     The row.
	 * @param array<int, string>   $columns Columns to drop.
	 *
	 * @return array<string, mixed>
	 */
	private static function without( array $row, array $columns ): array {
		return array_diff_key( $row, array_flip( $columns ) );
	}
}
