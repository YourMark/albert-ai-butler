<?php
/**
 * The change history, read per thing.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\Cron\ChangeJournalPrune;
use Albert\Database\Tables;
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Revert\BlockPlanner;
use Albert\Undo\Revert\Labels;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Storage\Repository;

/**
 * What the Changes screen and the assistant read: changed things, and each
 * thing's history as dots.
 *
 * A dot is evidence of a change, never a complete record: assistants' changes
 * come from the journal, people's edits from WordPress revisions not written
 * by any recorded call, and a gap where a part's state before one change
 * differs from what the previous change left and no revision explains it.
 *
 * @api
 * @since 1.7.0
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Albert's own tables; never cached.
 */
final class History {

	/**
	 * Fields that name a thing in its before-image, most telling first.
	 *
	 * @var array<int, string>
	 */
	private const NAME_FIELDS = [ 'post_title', 'name', 'display_name', 'comment_author' ];

	/**
	 * Fields a deleted row's history shows from its before-image.
	 *
	 * @var array<int, string>
	 */
	private const DELETED_FIELDS = [ 'post_title', 'post_excerpt', 'post_content', 'comment_author', 'comment_content', 'name', 'display_name' ];

	/**
	 * Journal storage.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * The user whose own connections are read, or 0 for everyone's.
	 *
	 * @var int
	 */
	private int $scope = 0;

	/**
	 * Build a reader.
	 *
	 * @param Repository|null $repository Storage; the current blog's by default.
	 */
	public function __construct( ?Repository $repository = null ) {
		$this->repository = $repository ?? new Repository();
	}

	/**
	 * Read as one user sees it: the names of connections on a row are only
	 * their own. The changes themselves are narrowed by the query or the
	 * `user_id` argument.
	 *
	 * @param int $user_id The user, or 0 for everyone's.
	 *
	 * @return static
	 * @since 1.7.0
	 */
	public function for_user( int $user_id ): self {
		$this->scope = max( 0, $user_id );
		return $this;
	}

	/**
	 * Changed things, the most recently changed first.
	 *
	 * @param ChangeQuery $query Which changes count.
	 *
	 * @return array{things: array<int, array<string, mixed>>, total: int, pages: int}
	 * @since 1.7.0
	 */
	public function things( ChangeQuery $query ): array {
		global $wpdb;

		$blog             = $this->repository->blog_id();
		[ $where, $args ] = $query->where_sql( $blog );
		$items            = Tables::change_items( $blog );
		$changes          = Tables::changes( $blog );

		// A person's revert on this screen is counted apart from the assistants' changes.
		$person = "c.source = '" . WindowContext::SOURCE_REVERT . "' AND COALESCE(c.client_id, '') = ''";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The WHERE clause is fixed fragments with placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT t.thing_hash) FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE {$where}", $items, $changes, ...$args ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.thing_hash, MAX(t.thing_key) AS thing_key, MAX(c.created_at) AS latest_at, COUNT(DISTINCT CASE WHEN {$person} THEN NULL ELSE c.id END) AS changes, COUNT(DISTINCT CASE WHEN {$person} THEN c.id END) AS reverts, MAX(c.id) AS last_change FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE {$where} GROUP BY t.thing_hash ORDER BY last_change DESC LIMIT %d OFFSET %d",
				$items,
				$changes,
				...[ ...$args, $query->per_page(), $query->offset() ]
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$rows     = is_array( $rows ) ? $rows : [];
		$last     = array_map( static fn( array $row ): int => (int) $row['last_change'], $rows );
		$entries  = $this->repository->entries( $last );
		$reverted = $this->reverted_by( $last );

		return [
			'things' => array_map( fn( array $row ): array => $this->thing_row( $row ) + [ 'latest' => $this->latest( $row, $entries, $reverted ) ], $rows ),
			'total'  => $total,
			'pages'  => (int) ceil( $total / max( 1, $query->per_page() ) ),
		];
	}

	/**
	 * One thing's history, newest first.
	 *
	 * @param string               $thing_key The thing (`post:47`).
	 * @param array<string, mixed> $args      `before_id` (cursor), `limit` (default 50), `include_people` (default true),
	 *                                        `user_id` (only the changes of connections this user authorised),
	 *                                        `live` (each change's revert state from a plan against the live site).
	 *
	 * @return array<string, mixed>|null Null when nothing was recorded for it.
	 * @since 1.7.0
	 */
	public function for_thing( string $thing_key, array $args = [] ): ?array {
		$thing = Thing::from_key( $thing_key );
		if ( $thing === null ) {
			return null;
		}

		$limit = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );
		$user  = (int) ( $args['user_id'] ?? 0 );
		$ids   = $this->repository->thing_changes( $thing->hash(), null, isset( $args['before_id'] ) ? (int) $args['before_id'] : null, $limit + 1, $user );
		if ( $user > 0 ) {
			$this->scope = $user;
		}
		if ( $ids === [] ) {
			return null;
		}

		$next = count( $ids ) > $limit ? $ids[ $limit - 1 ] : null;
		$ids  = array_slice( $ids, 0, $limit );

		$items   = $this->repository->thing_items( $thing->hash(), $ids );
		$entries = $this->repository->entries( $ids );
		$ids     = array_values( array_filter( $ids, static fn( int $id ): bool => isset( $entries[ $id ] ) ) );
		if ( $ids === [] ) {
			return null;
		}

		$reverted = $this->reverted_by( $ids );
		$dots     = [];
		$previous = [];

		// Oldest first, to compare each change with the one before it.
		foreach ( array_reverse( $ids ) as $id ) {
			$of = array_values( array_filter( $items, static fn( $item ) => (int) $item['change_id'] === $id ) );

			foreach ( $this->gaps( $of, $previous, $entries[ $id ] ) as $gap ) {
				$dots[] = $gap;
			}

			$dots[] = $this->dot( $entries[ $id ], $of, $reverted[ $id ] ?? null );

			foreach ( $of as $item ) {
				$previous[ $item['entity_type'] . ':' . $item['entity_key'] ] = [
					'after' => (array) json_decode( (string) $item['after_hashes'], true ),
					'at'    => (string) ( $entries[ $id ]['finished_at'] ?? $entries[ $id ]['created_at'] ),
				];
			}
		}

		// Who else edited a post is for someone who may edit it themselves.
		if ( ( $args['include_people'] ?? true ) && $thing->type === Thing::POST && current_user_can( 'edit_post', (int) $thing->id ) ) {
			$dots = [ ...$dots, ...$this->people( (int) $thing->id, $entries ) ];
		}

		usort( $dots, static fn( $a, $b ) => strcmp( (string) $b['at'], (string) $a['at'] ) );

		if ( ! empty( $args['live'] ) ) {
			$reverter = new Reverter( $this->repository );
			$dots     = array_map( fn( array $dot ): array => $this->live( $dot, $thing->key(), $reverter, $user ), $dots );

			if ( $thing->type === Thing::POST ) {
				$dots = self::with_block_paths( $dots, (int) $thing->id );
			}
		}

		$dots = array_map( fn( array $dot ): array => $this->filtered_dot( $dot, $thing->key() ), $dots );

		return [
			'thing'          => $this->thing_row(
				[
					'thing_key'   => $thing->key(),
					'thing_hash'  => $thing->hash(),
					'latest_at'   => (string) $entries[ $ids[0] ]['created_at'],
					'changes'     => count( $ids ),
					'last_change' => $ids[0],
				]
			),
			'dots'           => $dots,
			'next_before_id' => $next,
			'retention'      => self::retention(),
		];
	}

	/**
	 * The changes of one conversation: the MCP session a change was made in,
	 * through the same connection, newest first. A change made outside a
	 * session is a conversation of one.
	 *
	 * @param int $change_id Any change of the conversation.
	 * @param int $user_id   Only changes of connections this user authorised; 0 for everyone's.
	 *
	 * @return array<string, mixed>|null Null when the change is unknown or not this user's.
	 * @since 1.7.0
	 */
	public function conversation( int $change_id, int $user_id = 0 ): ?array {
		$entry = $this->repository->entry( $change_id );
		if ( $entry === null || $entry['status'] === 'recording' || ( $user_id > 0 && (int) $entry['user_id'] !== $user_id ) ) {
			return null;
		}

		$ids = [ $change_id ];
		if ( is_string( $entry['session_id'] ) && $entry['session_id'] !== '' ) {
			$ids = $this->session_ids( $entry );
		}

		$entries  = $this->repository->entries( $ids );
		$reverted = $this->reverted_by( $ids );
		$changes  = [];
		foreach ( $ids as $id ) {
			$of = $entries[ $id ] ?? null;
			if ( $of === null ) {
				continue;
			}

			$things = $this->repository->change_things( $id );
			if ( $things === [] ) {
				$changes[] = $this->conversation_line( $of, null, [], $reverted[ $id ] ?? null );
				continue;
			}

			$items = $this->repository->items( $id );
			foreach ( $things as $hash => $key ) {
				$changes[] = $this->conversation_line( $of, (string) $key, array_values( array_filter( $items, static fn( array $item ): bool => $item['thing_hash'] === $hash ) ), $reverted[ $id ] ?? null );
			}
		}

		$times = array_column( $changes, 'at' );

		return [
			'change_id'  => $change_id,
			'change_ids' => $ids,
			'actor'      => Reverter::actor( $entry ),
			'from'       => $times === [] ? null : min( $times ),
			'to'         => $times === [] ? null : max( $times ),
			'changes'    => $changes,
		];
	}

	/**
	 * A thing's name from the newest before-image that has one, for a thing
	 * that is gone. Live things overwrite it with their own name.
	 *
	 * @param string $thing_key The thing.
	 *
	 * @return string|null
	 */
	private function kept_name( string $thing_key ): ?string {
		foreach ( array_reverse( $this->repository->items_of_thing( $thing_key ) ) as $item ) {
			foreach ( self::NAME_FIELDS as $field ) {
				$name = $item['before'][ $field ] ?? null;
				if ( is_string( $name ) && $name !== '' ) {
					return $name;
				}
			}
		}

		return null;
	}

	/**
	 * Every change of an entry's session, newest first, a page at a time: a
	 * conversation longer than one page must not be cut off unannounced.
	 *
	 * @param array<string, mixed> $entry The entry.
	 *
	 * @return array<int, int>
	 */
	private function session_ids( array $entry ): array {
		$ids = [];

		for ( $page = 1; ; $page++ ) {
			$query = ( new ChangeQuery() )->where_session( (string) $entry['session_id'] )->where_client( (string) $entry['client_id'] )->where_user( (int) $entry['user_id'] )->page( $page, ChangeQuery::MAX_PER_PAGE );
			$found = $this->repository->find( $query );
			$ids   = [ ...$ids, ...array_map( 'intval', array_column( $found['rows'], 'id' ) ) ];

			if ( count( $found['rows'] ) < ChangeQuery::MAX_PER_PAGE || count( $ids ) >= $found['total'] ) {
				return $ids;
			}
		}
	}

	/**
	 * Calls the journal could not record in the last {@see self::not_recorded_days()}:
	 * an entry with nothing kept and the reason why, newest first.
	 *
	 * @param int $user_id Only calls of connections this user authorised; 0 for everyone's.
	 * @param int $limit   Most rows.
	 *
	 * @return array{count: int, days: int, rows: array<int, array<string, mixed>>}
	 * @since 1.7.0
	 */
	public function not_recorded( int $user_id = 0, int $limit = 20 ): array {
		global $wpdb;

		$table = Tables::changes( $this->repository->blog_id() );
		$days  = self::not_recorded_days();
		$since = Repository::cutoff( $days );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Fixed fragments with placeholders.
		$where = "status <> 'recording' AND item_count = 0 AND reason IS NOT NULL AND created_at >= %s" . ( $user_id > 0 ? ' AND user_id = %d' : '' );
		$args  = $user_id > 0 ? [ $since, $user_id ] : [ $since ];
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $table, ...$args ) );
		$rows  = $count === 0 ? [] : $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d", $table, ...[ ...$args, max( 1, $limit ) ] ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$lines = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$coverage = is_string( $row['coverage'] ) ? (array) json_decode( $row['coverage'], true ) : [];
			$what     = (string) ( $coverage['not_recorded'][0]['what'] ?? Recorder::WHOLE_CALL );
			$reason   = (string) ( $coverage['not_recorded'][0]['reason'] ?? $row['reason'] );
			$lines[]  = [
				'change_id' => (int) $row['id'],
				'at'        => self::iso( (string) $row['created_at'] ),
				'ability'   => (string) $row['ability_name'],
				'what'      => $what === Recorder::WHOLE_CALL ? null : $what,
				'reason'    => $reason,
				'message'   => Reason::message( $reason ),
				'actor'     => Reverter::actor( $row ),
			];
		}

		$lost = FailureCounter::get();
		if ( $lost['last_at'] !== null && $lost['last_at'] >= $since && $user_id === 0 ) {
			$count += $lost['count'];
		}

		return [
			'count' => $count,
			'days'  => $days,
			'rows'  => $lines,
		];
	}

	/**
	 * Days a call Albert could not record stays listed: the policy's window,
	 * or {@see ChangeJournalPrune::NOTHING_KEPT_DAYS} when it has none.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public static function not_recorded_days(): int {
		$days = Registrar::current()->max_age_days();

		return $days > 0 ? $days : ChangeJournalPrune::NOTHING_KEPT_DAYS;
	}

	/**
	 * When the oldest change still listed was made.
	 *
	 * @return string|null ISO 8601 UTC, or null when nothing is listed.
	 * @since 1.7.0
	 */
	public function oldest_at(): ?string {
		global $wpdb;

		$at = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at) FROM %i WHERE status <> 'recording'", Tables::changes( $this->repository->blog_id() ) ) );

		return is_string( $at ) && $at !== '' ? self::iso( $at ) : null;
	}

	/**
	 * One change of a conversation on one thing.
	 *
	 * @param array<string, mixed>             $entry The change.
	 * @param string|null                      $key   The thing, or null when the change kept nothing.
	 * @param array<int, array<string, mixed>> $items    Its items on the thing.
	 * @param array<string, mixed>|null        $reverted The revert that took it back, if any.
	 *
	 * @return array<string, mixed>
	 */
	private function conversation_line( array $entry, ?string $key, array $items, ?array $reverted ): array {
		$dot   = $this->dot( $entry, $items, $reverted );
		$thing = $key === null ? null : $this->thing_row(
			[
				'thing_key'   => $key,
				'thing_hash'  => '',
				'latest_at'   => (string) $entry['created_at'],
				'changes'     => 1,
				'last_change' => (int) $entry['id'],
			]
		);

		return [
			'change_id' => (int) $entry['id'],
			'at'        => $dot['at'],
			'ability'   => (string) $entry['ability_name'],
			'label'     => $key === null ? __( 'Everything this change did', 'albert-ai-butler' ) : $dot['label'],
			'emails'    => $dot['emails'],
			'thing'     => $thing === null ? null : array_intersect_key( $thing, array_flip( [ 'key', 'type', 'subtype', 'label', 'exists', 'status' ] ) ),
		];
	}

	/**
	 * The latest change on a listed thing, as its collapsed row says it.
	 *
	 * @param array<string, mixed>             $row      The grouped row: `thing_hash`, `last_change`.
	 * @param array<int, array<string, mixed>> $entries  The rows' latest changes, by id.
	 * @param array<int, array<string, mixed>> $reverted Reverts of them, by id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function latest( array $row, array $entries, array $reverted ): ?array {
		$id    = (int) $row['last_change'];
		$entry = $entries[ $id ] ?? null;
		if ( $entry === null ) {
			return null;
		}

		$dot = $this->dot( $entry, $this->repository->thing_items( (string) $row['thing_hash'], [ $id ] ), $reverted[ $id ] ?? null );

		return [
			'change_id' => $id,
			'kind'      => $dot['kind'],
			'label'     => $dot['label'],
			'actor'     => $dot['actor'],
			'emails'    => $dot['emails'],
			'revert'    => $dot['revert'],
		];
	}

	/**
	 * One change with everything it touched.
	 *
	 * @param int $change_id The change.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public function change( int $change_id ): ?array {
		return $this->repository->view( $change_id );
	}

	/**
	 * The change an ability-log row belongs to, for the Activity Log link.
	 *
	 * @param int $log_id The log row.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public function change_for_log( int $log_id ): ?array {
		global $wpdb;

		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE log_id = %d ORDER BY id DESC LIMIT 1', Tables::changes( $this->repository->blog_id() ), $log_id ) );

		return $id === null ? null : $this->change( (int) $id );
	}

	/**
	 * A dot after add-ons had their say: they may add keys, never change Albert's.
	 *
	 * @param array<string, mixed> $dot       The dot.
	 * @param string               $thing_key The thing.
	 *
	 * @return array<string, mixed>
	 */
	private function filtered_dot( array $dot, string $thing_key ): array {
		if ( ! has_filter( 'albert/changes/dot' ) ) {
			return $dot;
		}

		$change = $dot['change_id'] !== null ? $this->change( (int) $dot['change_id'] ) : null;

		/**
		 * Filters one dot of a thing's history. Append-only: keys Albert set
		 * are kept as they were; `links` may gain entries.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, mixed>      $dot       The dot.
		 * @param array<string, mixed>|null $change    Its change ({@see Repository::view()}), null for a person's edit or gap.
		 * @param string                    $thing_key The thing.
		 */
		$filtered = apply_filters( 'albert/changes/dot', $dot, $change, $thing_key );
		if ( ! is_array( $filtered ) ) {
			return $dot;
		}

		$links = is_array( $filtered['links'] ?? null ) ? array_values( $filtered['links'] ) : [];

		return array_merge( $filtered, $dot, [ 'links' => array_merge( $dot['links'], array_slice( $links, count( $dot['links'] ) ) ) ] );
	}

	/**
	 * The retention in force, as the screen is told it. `days` is the
	 * policy's age limit and `per_item` the count past which a record goes
	 * whatever its age, 0 for none; either way an item keeps Free's last
	 * three sessions. `since` is for an add-on to fill.
	 *
	 * @return array{days: int, per_item: int, since: string|null, extended: bool}
	 * @since 1.7.0
	 */
	public static function retention(): array {
		$policy = Registrar::current();

		$retention = [
			'days'     => $policy->max_age_days(),
			'per_item' => FreeRetentionPolicy::sessions_kept( $policy ),
			'since'    => null,
			'extended' => ! $policy instanceof FreeRetentionPolicy,
		];

		/**
		 * Filters what the screen is told about retention.
		 *
		 * @since 1.7.0
		 *
		 * @param array<string, mixed> $retention `days`, `per_item`, `since`, `extended`.
		 */
		$filtered = apply_filters( 'albert/changes/retention', $retention );

		return is_array( $filtered ) ? array_merge( $retention, array_intersect_key( $filtered, $retention ) ) : $retention;
	}

	/**
	 * A thing as one row of the list.
	 *
	 * @param array<string, mixed> $row `thing_key`, `latest_at`, `changes`, `last_change`.
	 *
	 * @return array<string, mixed>
	 */
	private function thing_row( array $row ): array {
		$key   = (string) $row['thing_key'];
		$thing = Thing::from_key( $key );
		$at    = (string) $row['latest_at'];
		$base  = [
			'key'         => $key,
			'type'        => $thing->type ?? '',
			'subtype'     => null,
			'label'       => $key,
			'exists'      => false,
			'status'      => null,
			'links'       => [
				'edit' => null,
				'view' => null,
			],
			'latest_at'   => self::iso( $at ),
			'day'         => wp_date( 'Y-m-d', (int) strtotime( $at . ' UTC' ) ),
			'changes'     => [
				'assistant'    => (int) $row['changes'],
				'reverts'      => (int) ( $row['reverts'] ?? 0 ),
				'last_clients' => $this->clients( (string) $row['thing_hash'] ),
			],
			'last_change' => (int) $row['last_change'],
		];

		if ( $thing === null ) {
			return $base;
		}

		$id = (int) $thing->id;

		switch ( $thing->type ) {
			case Thing::POST:
				$post = get_post( $id );
				if ( $post instanceof \WP_Post ) {
					$base['subtype']       = $post->post_type;
					$base['label']         = $post->post_title !== '' ? $post->post_title : __( '(no title)', 'albert-ai-butler' );
					$base['exists']        = true;
					$base['status']        = $post->post_status;
					$base['links']['edit'] = get_edit_post_link( $id, 'raw' );
					$base['links']['view'] = $post->post_status === 'publish' ? get_permalink( $id ) : null;
				}
				break;

			case Thing::TERM:
				$term = get_term( $id );
				if ( $term instanceof \WP_Term ) {
					$base['subtype']       = $term->taxonomy;
					$base['label']         = $term->name;
					$base['exists']        = true;
					$link                  = get_edit_term_link( $term );
					$base['links']['edit'] = is_string( $link ) ? $link : null;
				}
				break;

			case Thing::USER:
				$user = get_userdata( $id );
				if ( $user instanceof \WP_User ) {
					$base['label']         = $user->display_name;
					$base['exists']        = true;
					$base['links']['edit'] = get_edit_user_link( $id );
				}
				break;

			case Thing::OPTION:
				$base['label']  = $thing->id;
				$base['exists'] = get_option( $thing->id, null ) !== null;
				break;
		}

		if ( ! $base['exists'] && $base['label'] === $key ) {
			// A deleted account's kept versions are erased with it, so no name is left to show.
			$fallback      = $thing->type === Thing::USER ? __( 'A deleted account', 'albert-ai-butler' ) : $key;
			$base['label'] = $this->kept_name( $key ) ?? $fallback;
		}

		return $base;
	}

	/**
	 * The connections that changed a thing, most recent first; only the
	 * scoped user's own when the history is read for one.
	 *
	 * @param string $thing_hash The thing.
	 *
	 * @return array<int, string>
	 */
	private function clients( string $thing_hash ): array {
		global $wpdb;

		if ( $thing_hash === '' ) {
			return [];
		}

		$blog  = $this->repository->blog_id();
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.client_name FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE t.thing_hash = %s AND c.client_name IS NOT NULL AND c.client_name <> '' AND ( %d = 0 OR c.user_id = %d ) GROUP BY c.client_name ORDER BY MAX(c.id) DESC LIMIT 3",
				Tables::change_items( $blog ),
				Tables::changes( $blog ),
				$thing_hash,
				$this->scope,
				$this->scope
			)
		);

		return is_array( $names ) ? array_values( array_map( 'strval', $names ) ) : [];
	}

	/**
	 * One change as a dot.
	 *
	 * @param array<string, mixed>             $entry    The change.
	 * @param array<int, array<string, mixed>> $items    Its items on this thing.
	 * @param array<string, mixed>|null        $reverted The revert that took it back, if any.
	 *
	 * @return array<string, mixed>
	 */
	private function dot( array $entry, array $items, ?array $reverted ): array {
		$effects = is_string( $entry['effects'] ?? null ) ? (array) json_decode( $entry['effects'], true ) : [];
		$is_rev  = $entry['source'] === WindowContext::SOURCE_REVERT || isset( $effects['reverts'] );
		$parts   = [];

		foreach ( $items as $item ) {
			$entity = Entity::from_key( (string) $item['entity_type'], (string) $item['entity_key'], (int) $item['blog_id'] );
			if ( $entity === null ) {
				continue;
			}
			$preview = is_string( $item['after_preview'] ) ? (array) json_decode( $item['after_preview'], true ) : [];
			$parts[] = [
				'key'   => $entity->type . ':' . $entity->key(),
				'kind'  => $entity->type,
				'label' => Labels::part( $entity, null, (string) $item['operation'] ),
				'now'   => self::first_preview( $entity, $preview ),
			];
		}

		$state = match ( true ) {
			$reverted !== null                                    => 'reverted',
			$entry['status'] === Recorder::STATUS_INTERRUPTED     => 'cannot',
			$items === [] || self::all_lost( $items )             => 'cannot',
			default                                               => 'revertable',
		};
		$reason = $state === 'cannot' ? self::lost_reason( $items, $entry ) : null;
		$diff   = self::diff( $items );
		$label  = $parts[0]['label'] ?? (string) $entry['ability_name'];

		$blocks = array_values( array_filter( $diff, static fn( array $line ): bool => $line['block'] !== null ) );
		$fields = array_values( array_unique( array_column( array_filter( $diff, static fn( array $line ): bool => $line['block'] === null ), 'noun' ) ) );
		if ( $blocks === [] && $fields !== [] && ! in_array( (string) ( $items[0]['operation'] ?? '' ), [ 'create', 'delete' ], true ) ) {
			/* translators: %s: what changed, such as "title and slug". */
			$label = sprintf( __( 'Changed the %s', 'albert-ai-butler' ), wp_sprintf( '%l', $fields ) );
		}
		if ( count( $items ) === 1 && $blocks !== [] && count( $blocks ) === count( $diff ) ) {
			$label = count( $blocks ) === 1
				? self::quoted( $blocks[0]['label'], $blocks[0]['block']['excerpt'] ?? null )
				/* translators: %d: number of block changes. */
				: sprintf( _n( 'Changed %d block', 'Made %d changes to the blocks', count( $blocks ), 'albert-ai-butler' ), count( $blocks ) );
		}

		return [
			'id'        => 'c:' . (int) $entry['id'],
			'kind'      => $is_rev ? 'revert' : 'assistant',
			'at'        => self::iso( (string) $entry['created_at'] ),
			'until'     => null,
			'change_id' => (int) $entry['id'],
			'log_id'    => isset( $entry['log_id'] ) ? (int) $entry['log_id'] : null,
			'label'     => $label,
			'ability'   => (string) $entry['ability_name'],
			'note'      => $entry['note'] ?? null,
			'actor'     => Reverter::actor( $entry ),
			'parts'     => $parts,
			'diff'      => $diff,
			'emails'    => (int) ( $effects['emails']['attempted'] ?? 0 ),
			'session'   => is_string( $entry['session_id'] ?? null ) && $entry['session_id'] !== '',
			'revert'    => [
				'state'       => $state,
				'reason'      => $reason,
				'message'     => Reason::message( $reason ),
				'later_count' => 0,
				'later'       => [],
				'permitted'   => true,
				'reverted_by' => $reverted,
			],
			'between'   => null,
			'source'    => null,
			'links'     => [],
		];
	}

	/**
	 * Gap dots: a part whose state before this change is not what the
	 * previous recorded change left.
	 *
	 * @param array<int, array<string, mixed>>                               $items    This change's items.
	 * @param array<string, array{after: array<string, string>, at: string}> $previous What earlier changes left, by entity.
	 * @param array<string, mixed>                                           $entry    This change.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function gaps( array $items, array $previous, array $entry ): array {
		$gaps = [];

		foreach ( $items as $item ) {
			$key = $item['entity_type'] . ':' . $item['entity_key'];
			if ( ! isset( $previous[ $key ] ) || ! is_array( $item['before'] ) ) {
				continue;
			}

			$entity = Entity::from_key( (string) $item['entity_type'], (string) $item['entity_key'], (int) $item['blog_id'] );
			if ( $entity === null ) {
				continue;
			}

			$before  = Recorder::field_hashes( Snapshot::comparable( $entity, $item['before'] ) );
			$changed = [];
			foreach ( $previous[ $key ]['after'] as $field => $hash ) {
				if ( ( $before[ $field ] ?? null ) !== $hash ) {
					$changed[] = (string) $field;
				}
			}

			if ( $changed === [] ) {
				continue;
			}

			$gaps[] = [
				'id'        => 'g:' . (int) $entry['id'] . ':' . $key,
				'kind'      => 'gap',
				'at'        => self::iso( $previous[ $key ]['at'] ),
				'until'     => self::iso( (string) $entry['created_at'] ),
				'change_id' => null,
				'log_id'    => null,
				/* translators: %s: comma-separated field names. */
				'label'     => sprintf( __( 'Changed by someone else: %s', 'albert-ai-butler' ), implode( ', ', array_map( [ Labels::class, 'field' ], $changed ) ) ),
				'note'      => null,
				'actor'     => [ 'type' => 'unknown' ],
				'parts'     => [],
				'revert'    => [
					'state'       => 'none',
					'reason'      => null,
					'reverted_by' => null,
				],
				'between'   => [
					'from' => self::iso( $previous[ $key ]['at'] ),
					'to'   => self::iso( (string) $entry['created_at'] ),
				],
				'source'    => 'hash',
				'links'     => [],
			];
		}

		return $gaps;
	}

	/**
	 * People's edits to a post: its revisions no recorded call wrote, within
	 * the span the listed changes cover.
	 *
	 * @param int                              $post_id The post.
	 * @param array<int, array<string, mixed>> $entries The listed changes.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function people( int $post_id, array $entries ): array {
		$ours = [];
		$from = null;
		foreach ( $entries as $entry ) {
			$effects = is_string( $entry['effects'] ?? null ) ? (array) json_decode( $entry['effects'], true ) : [];
			foreach ( (array) ( $effects['revision_ids'] ?? [] ) as $id ) {
				$ours[ (int) $id ] = true;
			}
			$from = $from === null || $entry['created_at'] < $from ? (string) $entry['created_at'] : $from;
		}

		$dots = [];
		foreach ( wp_get_post_revisions( $post_id, [ 'order' => 'DESC' ] ) as $revision ) {
			if ( ! $revision instanceof \WP_Post || isset( $ours[ $revision->ID ] ) || wp_is_post_autosave( $revision ) || ( $from !== null && $revision->post_modified_gmt < $from ) ) {
				continue;
			}

			$author = get_userdata( (int) $revision->post_author );
			$dots[] = [
				'id'          => 'r:' . $revision->ID,
				'kind'        => 'person',
				'at'          => self::iso( $revision->post_modified_gmt ),
				'until'       => null,
				'change_id'   => null,
				'log_id'      => null,
				'label'       => __( 'Edited', 'albert-ai-butler' ),
				'note'        => null,
				'actor'       => [
					'type'   => 'person',
					'id'     => (int) $revision->post_author,
					'name'   => $author ? $author->display_name : '',
					'source' => 'revision',
				],
				'parts'       => [],
				'revert'      => [
					'state'       => 'none',
					'reason'      => null,
					'reverted_by' => null,
				],
				'between'     => null,
				'source'      => 'revision',
				'revision_id' => $revision->ID,
				'links'       => [],
			];
		}

		return $dots;
	}

	/**
	 * Which of some changes a later revert took back, and by whom.
	 *
	 * @param array<int, int> $ids The changes.
	 *
	 * @return array<int, array<string, mixed>> Change id => `{ id, name, at, change_id }`.
	 */
	private function reverted_by( array $ids ): array {
		global $wpdb;

		if ( $ids === [] ) {
			return [];
		}

		$blog = $this->repository->blog_id();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, user_id, created_at, effects FROM %i WHERE id > %d AND effects LIKE %s ORDER BY id',
				Tables::changes( $blog ),
				min( $ids ),
				'%' . $wpdb->esc_like( '"reverts"' ) . '%'
			),
			ARRAY_A
		);

		$by = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$effects = (array) json_decode( (string) $row['effects'], true );
			foreach ( (array) ( $effects['reverts'] ?? [] ) as $revert ) {
				$id = (int) ( $revert['change_id'] ?? 0 );
				if ( in_array( $id, $ids, true ) && ! isset( $by[ $id ] ) ) {
					$user      = get_userdata( (int) $row['user_id'] );
					$by[ $id ] = [
						'id'        => (int) $row['user_id'],
						'name'      => $user ? $user->display_name : '',
						'at'        => self::iso( (string) $row['created_at'] ),
						'change_id' => (int) $row['id'],
					];
				}
			}
		}

		return $by;
	}

	/**
	 * A dot's revert state from a plan against the live site: whether its
	 * parts are still what the assistant left, and which later changes come
	 * with it. Only for changes the cheap summary calls revertable.
	 *
	 * @param array<string, mixed> $dot       The dot.
	 * @param string               $thing_key The thing.
	 * @param Reverter             $reverter  Planner.
	 * @param int                  $scope     The user the history is limited to, or 0 for everyone's.
	 *
	 * @return array<string, mixed>
	 */
	private function live( array $dot, string $thing_key, Reverter $reverter, int $scope ): array {
		if ( $dot['change_id'] === null || $dot['revert']['state'] !== 'revertable' ) {
			return $dot;
		}

		$plan = $reverter->plan( $thing_key, [ (int) $dot['change_id'] ], new PlanOptions( false, false, get_current_user_id() ) );
		if ( ! $plan instanceof RevertPlan ) {
			return $dot;
		}

		$held    = array_values( array_filter( $plan->parts, static fn( array $part ): bool => $part['outcome'] !== RevertPlan::BACK ) );
		$reasons = array_values( array_unique( array_column( $held, 'reason' ) ) );
		$later   = $plan->later;
		$state   = match ( $plan->outcome() ) {
			RevertPlan::BACK    => 'revertable',
			RevertPlan::PARTIAL => 'partial',
			RevertPlan::CANNOT  => 'cannot',
			default             => 'stays',
		};
		$reason = $reasons[0] ?? null;

		// Parts already as they were cost nothing: the rest is simply revertable.
		if ( $state === 'partial' && $reasons === [ Reason::ALREADY_BACK ] ) {
			$state   = 'revertable';
			$reasons = [];
			$reason  = null;
		}

		// Held only by later assistant changes: revertable, together with them.
		if ( $later !== [] && $reasons === [ Reason::LATER_CHANGE ] ) {
			$state  = 'revertable';
			$reason = null;
		}

		// Not this user's to revert: held, whatever the parts say.
		if ( ! $plan->can['revert'] && in_array( $state, [ 'revertable', 'partial' ], true ) ) {
			$state  = 'stays';
			$reason = is_string( $plan->can['reason'] ?? null ) ? $plan->can['reason'] : Reason::NO_PERMISSION;
		}

		if ( $scope > 0 && $later !== [] ) {
			foreach ( $later as $change ) {
				if ( (int) ( $change['actor']['authorised_by']['id'] ?? $change['actor']['id'] ?? 0 ) !== $scope ) {
					$state  = 'stays';
					$reason = Reason::OTHERS_CHANGE;
					$later  = [];
					break;
				}
			}
		}

		$dot['revert'] = array_merge(
			$dot['revert'],
			[
				'state'       => $state,
				'reason'      => $reason,
				'message'     => Reason::message( $reason ),
				'later_count' => $state === 'revertable' ? count( $later ) : 0,
				'later'       => $state === 'revertable' ? array_map(
					static fn( array $change ): array => [
						'id'          => (int) $change['id'],
						'at'          => $change['at'],
						'client_name' => (string) ( $change['actor']['connection']['client_name'] ?? '' ),
					],
					$later
				) : [],
				'permitted'   => (bool) $plan->can['revert'],
			]
		);

		return $dot;
	}

	/**
	 * Each block line's `block.path` in the post's saved content, so the
	 * block editor can highlight the block a change touched.
	 *
	 * @param array<int, array<string, mixed>> $dots    The dots.
	 * @param int                              $post_id The post.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function with_block_paths( array $dots, int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return $dots;
		}

		$live = array_map( [ BlockTree::class, 'hash' ], BlockPlanner::top_level( $post->post_content ) );

		foreach ( $dots as $d => $dot ) {
			foreach ( $dot['diff'] ?? [] as $l => $line ) {
				if ( is_array( $line['block'] ?? null ) ) {
					$dots[ $d ]['diff'][ $l ]['block']['path'] = BlockPlanner::path( (string) $line['key'], $live );
				}
			}
		}

		return $dots;
	}

	/**
	 * Before and after of what one change did, per field and per block, as
	 * text: the before from the stored image, the after from its preview.
	 *
	 * @param array<int, array<string, mixed>> $items The change's items on one thing.
	 *
	 * @return array<int, array{key: string, noun: string|null, label: string, block: array<string, mixed>|null, was: string|null, now: string|null}>
	 */
	private static function diff( array $items ): array {
		$lines = [];

		foreach ( $items as $item ) {
			$entity = Entity::from_key( (string) $item['entity_type'], (string) $item['entity_key'], (int) $item['blog_id'] );
			if ( $entity === null ) {
				continue;
			}

			$preview = is_string( $item['after_preview'] ) ? (array) json_decode( $item['after_preview'], true ) : [];
			$before  = is_array( $item['before'] ) ? $item['before'] : null;
			$by_row  = in_array( $entity->type, [ Entity::POST, Entity::USER, Entity::COMMENT, Entity::TERM ], true );

			// A deleted row has no after state: show what would come back.
			if ( $item['operation'] === 'delete' && $by_row && $before !== null ) {
				$preview = array_fill_keys( array_intersect( self::DELETED_FIELDS, array_keys( $before ) ), '' );
			}

			foreach ( $preview as $field => $now ) {
				if ( $field === Preview::BLOCKS || ! is_string( $now ) ) {
					continue;
				}

				$was = null;
				if ( $before !== null ) {
					$was = Preview::text( $by_row ? ( $before[ $field ] ?? null ) : ( $before['values'] ?? $before['option_value'] ?? $before ) );
				}

				$was = Masking::text( $entity, (string) $field, $was );
				if ( ( $was === null || $was === '' ) && $now === '' ) {
					continue;
				}
				$now = Masking::text( $entity, (string) $field, $now );

				$noun    = $by_row ? Labels::field( (string) $field ) : Labels::noun( $entity );
				$lines[] = [
					'key'   => $entity->type . ':' . $entity->key() . ':' . $field,
					'noun'  => $noun,
					'label' => self::capitalised( $noun ),
					'block' => null,
					'was'   => $was === '' ? null : $was,
					'now'   => $now === '' || $now === null ? null : $now,
				];
			}

			$tree = is_string( $item['after_blocks'] ?? null ) ? json_decode( (string) $item['after_blocks'], true ) : null;
			if ( $entity->type !== Entity::POST || ! is_array( $tree ) ) {
				continue;
			}

			$content = is_string( $before['post_content'] ?? null ) ? $before['post_content'] : ( $item['operation'] === 'create' ? '' : null );
			if ( $content === null ) {
				continue;
			}

			$texts = is_array( $preview[ Preview::BLOCKS ] ?? null ) ? array_filter( $preview[ Preview::BLOCKS ], 'is_string' ) : [];
			foreach ( BlockPlanner::diff( $content, $tree, $texts ) as $hunk ) {
				$lines[] = [
					'key'   => $hunk['key'],
					'noun'  => null,
					'label' => $hunk['label'],
					'block' => $hunk['block'],
					'was'   => $hunk['was'],
					'now'   => $hunk['now'],
				];
			}
		}

		return $lines;
	}

	/**
	 * Why nothing of a change can come back, from what its items lost.
	 *
	 * @param array<int, array<string, mixed>> $items Its items.
	 * @param array<string, mixed>             $entry The change.
	 *
	 * @return string
	 */
	private static function lost_reason( array $items, array $entry ): string {
		if ( $entry['status'] === Recorder::STATUS_INTERRUPTED ) {
			return Recorder::REASON_INTERRUPTED;
		}

		foreach ( $items as $item ) {
			$reason = match ( $item['pruned'] ?? null ) {
				'age', Repository::SUPERSEDED => Reason::EXPIRED,
				Repository::REVISION_GONE => Reason::REVISION_GONE,
				Repository::ERASED        => Reason::ERASED,
				default                   => null,
			};
			if ( $reason !== null ) {
				return $reason;
			}
		}

		return is_string( $entry['reason'] ?? null ) && $entry['reason'] !== '' ? $entry['reason'] : Recorder::REASON_RECORD_FAILED;
	}

	/**
	 * A label with a block's text after it, in quotes.
	 *
	 * @param string      $label   The label.
	 * @param string|null $excerpt The text.
	 *
	 * @return string
	 */
	private static function quoted( string $label, ?string $excerpt ): string {
		if ( $excerpt === null || $excerpt === '' ) {
			return $label;
		}

		/* translators: 1: what changed, such as "Changed the Paragraph block", 2: the start of its text. */
		return sprintf( __( '%1$s “%2$s”', 'albert-ai-butler' ), $label, $excerpt );
	}

	/**
	 * A field name as the start of a caption.
	 *
	 * @param string $text The name.
	 *
	 * @return string
	 */
	private static function capitalised( string $text ): string {
		return mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );
	}

	/**
	 * Whether every item lost what a revert needs.
	 *
	 * @param array<int, array<string, mixed>> $items The items.
	 *
	 * @return bool
	 */
	private static function all_lost( array $items ): bool {
		foreach ( $items as $item ) {
			if ( $item['operation'] === 'create' || is_array( $item['before'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The first preview text of an item.
	 *
	 * @param Entity               $entity  The item's entity.
	 * @param array<string, mixed> $preview The item's preview.
	 *
	 * @return string|null Masked as the privacy mode says.
	 */
	private static function first_preview( Entity $entity, array $preview ): ?string {
		foreach ( $preview as $key => $value ) {
			if ( $key === Preview::BLOCKS && is_array( $value ) ) {
				$first = reset( $value );
				return is_string( $first ) ? $first : null;
			}
			if ( is_string( $value ) ) {
				return Masking::text( $entity, (string) $key, $value );
			}
		}

		return null;
	}

	/**
	 * A UTC datetime as ISO 8601 with `Z`.
	 *
	 * @param string $utc `Y-m-d H:i:s`.
	 *
	 * @return string
	 */
	private static function iso( string $utc ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $utc . ' UTC' ) );
	}
}
