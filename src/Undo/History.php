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

use Albert\Database\Tables;
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Revert\Labels;
use Albert\Undo\Revert\Reverter;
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
	 * Journal storage.
	 *
	 * @var Repository
	 */
	private Repository $repository;

	/**
	 * Build a reader.
	 *
	 * @param Repository|null $repository Storage; the current blog's by default.
	 */
	public function __construct( ?Repository $repository = null ) {
		$this->repository = $repository ?? new Repository();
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

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The WHERE clause is fixed fragments with placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT t.thing_hash) FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE {$where}", $items, $changes, ...$args ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.thing_hash, MAX(t.thing_key) AS thing_key, MAX(c.created_at) AS latest_at, COUNT(DISTINCT c.id) AS changes, MAX(c.id) AS last_change FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE {$where} GROUP BY t.thing_hash ORDER BY last_change DESC LIMIT %d OFFSET %d",
				$items,
				$changes,
				...[ ...$args, $query->per_page(), $query->offset() ]
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return [
			'things' => array_map( [ $this, 'thing_row' ], is_array( $rows ) ? $rows : [] ),
			'total'  => $total,
			'pages'  => (int) ceil( $total / max( 1, $query->per_page() ) ),
		];
	}

	/**
	 * One thing's history, newest first.
	 *
	 * @param string               $thing_key The thing (`post:47`).
	 * @param array<string, mixed> $args      `before_id` (cursor), `limit` (default 50), `include_people` (default true).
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
		$ids   = $this->repository->thing_changes( $thing->hash(), null, isset( $args['before_id'] ) ? (int) $args['before_id'] : null, $limit + 1 );
		if ( $ids === [] ) {
			return null;
		}

		$next = count( $ids ) > $limit ? $ids[ $limit - 1 ] : null;
		$ids  = array_slice( $ids, 0, $limit );

		$items   = $this->repository->thing_items( $thing->hash(), $ids );
		$entries = [];
		foreach ( $ids as $id ) {
			$entries[ $id ] = (array) $this->repository->entry( $id );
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

		if ( ( $args['include_people'] ?? true ) && $thing->type === Thing::POST ) {
			$dots = [ ...$dots, ...$this->people( (int) $thing->id, $entries ) ];
		}

		usort( $dots, static fn( $a, $b ) => strcmp( (string) $b['at'], (string) $a['at'] ) );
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

		return $base;
	}

	/**
	 * The connections that changed a thing, most recent first.
	 *
	 * @param string $thing_hash The thing.
	 *
	 * @return array<int, string>
	 */
	private function clients( string $thing_hash ): array {
		global $wpdb;

		$blog  = $this->repository->blog_id();
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT c.client_name FROM %i t INNER JOIN %i c ON c.id = t.change_id WHERE t.thing_hash = %s AND c.client_name IS NOT NULL AND c.client_name <> '' GROUP BY c.client_name ORDER BY MAX(c.id) DESC LIMIT 3",
				Tables::change_items( $blog ),
				Tables::changes( $blog ),
				$thing_hash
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
				'now'   => self::first_preview( $preview ),
			];
		}

		$state = match ( true ) {
			$reverted !== null                                    => 'reverted',
			$entry['status'] === Recorder::STATUS_INTERRUPTED     => 'cannot',
			$items === [] || self::all_lost( $items )             => 'cannot',
			default                                               => 'revertable',
		};

		return [
			'id'        => 'c:' . (int) $entry['id'],
			'kind'      => $is_rev ? 'revert' : 'assistant',
			'at'        => self::iso( (string) $entry['created_at'] ),
			'until'     => null,
			'change_id' => (int) $entry['id'],
			'log_id'    => isset( $entry['log_id'] ) ? (int) $entry['log_id'] : null,
			'label'     => $parts[0]['label'] ?? (string) $entry['ability_name'],
			'note'      => $entry['note'] ?? null,
			'actor'     => Reverter::actor( $entry ),
			'parts'     => $parts,
			'revert'    => [
				'state'       => $state,
				'reason'      => $state === 'cannot' ? ( $entry['reason'] ?? null ) : null,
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
	 * @param array<string, mixed> $preview The item's preview.
	 *
	 * @return string|null
	 */
	private static function first_preview( array $preview ): ?string {
		foreach ( $preview as $key => $value ) {
			if ( $key === Preview::BLOCKS && is_array( $value ) ) {
				$first = reset( $value );
				return is_string( $first ) ? $first : null;
			}
			if ( is_string( $value ) ) {
				return $value;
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
