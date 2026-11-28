<?php
/**
 * Change-journal storage.
 *
 * @package Albert
 * @subpackage Undo\Storage
 * @since      1.7.0
 */

namespace Albert\Undo\Storage;

defined( 'ABSPATH' ) || exit;

use Albert\Database\Tables;
use Albert\Undo\Entity;
use Albert\Undo\Recorder;
use Albert\Undo\Retention\BoundedRetentionPolicy;
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Snapshot;
use Albert\Undo\Thing;
use Albert\Undo\WindowContext;

/**
 * Reads and writes `albert_changes` and `albert_change_items`.
 *
 * Retention prunes whole sessions (`run_id`), never part of one, so "revert
 * this session" never finds half its before-images gone. A session goes when
 * its last call is past the window, or, past the byte ceiling, least recently
 * active first.
 *
 * @since 1.7.0
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Albert's own tables; never cached.
 */
class Repository {

	/**
	 * Longest gap between two calls from one connection that still makes one session.
	 *
	 * @var int
	 */
	public const RUN_GAP_SECONDS = 600;

	/**
	 * Longest a session may run before the next call starts a new one.
	 *
	 * @var int
	 */
	public const RUN_MAX_SECONDS = DAY_IN_SECONDS;

	/**
	 * What an item's `pruned` says when the revision holding its content
	 * before the call is gone or changed.
	 *
	 * @var string
	 */
	public const REVISION_GONE = 'revision_gone';

	/**
	 * What an item's `pruned` says when its personal data was erased.
	 *
	 * @var string
	 */
	public const ERASED = 'erased';

	/**
	 * Longest a revert may hold its claim on items.
	 *
	 * @var int
	 */
	public const CLAIM_SECONDS = 60;

	/**
	 * Most names kept in `other_tables` or an effect's list.
	 *
	 * @var int
	 */
	private const MAX_NAMES = 50;

	/**
	 * Longest name kept in those lists.
	 *
	 * @var int
	 */
	private const MAX_NAME_LENGTH = 191;

	/**
	 * The blog whose journal this reads and writes.
	 *
	 * Fixed at construction, so a call that switches blogs half way still
	 * writes its whole entry to the journal it started in.
	 *
	 * @var int
	 */
	private int $blog_id;

	/**
	 * Bind the repository to a blog's journal.
	 *
	 * @param int|null $blog_id The blog; the current one by default.
	 */
	public function __construct( ?int $blog_id = null ) {
		$this->blog_id = $blog_id ?? get_current_blog_id();
	}

	/**
	 * The blog whose journal this is.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function blog_id(): int {
		return $this->blog_id;
	}

	/**
	 * Start an entry, joining the connection's current session when there is one.
	 *
	 * @param WindowContext $context The call.
	 *
	 * @return array{id: int, run_id: int}|null Null when the insert failed.
	 * @since 1.7.0
	 */
	public function create_entry( WindowContext $context ): ?array {
		global $wpdb;

		$table   = Tables::changes( $this->blog_id );
		$blog_id = $this->blog_id;

		$run_id = $this->current_run( $context, $blog_id );

		$inserted = $wpdb->insert(
			$table,
			[
				'run_id'            => $run_id,
				'blog_id'           => $blog_id,
				'source'            => $context->source,
				'ability_name'      => $context->ability_name,
				'user_id'           => $context->user_id,
				'client_id'         => $context->client_id,
				'client_name'       => $context->client_name,
				'session_id'        => $context->session_id,
				'pending_action_id' => $context->pending_action_id,
				'approved_by'       => $context->approved_by,
				'note'              => $context->note,
				'status'            => 'recording',
				'created_at'        => gmdate( 'Y-m-d H:i:s' ),
			]
		);

		if ( ! $inserted ) {
			return null;
		}

		$id = (int) $wpdb->insert_id;

		if ( $run_id === 0 ) {
			$run_id = $id;
			if ( ! $wpdb->update( $table, [ 'run_id' => $run_id ], [ 'id' => $id ] ) ) {
				$wpdb->delete( $table, [ 'id' => $id ] );
				return null;
			}
		}

		return [
			'id'     => $id,
			'run_id' => $run_id,
		];
	}

	/**
	 * The session a new entry joins, or 0 to start one.
	 *
	 * Same connection, user, blog and MCP session (two chats on one connection
	 * are two sessions), the last call under {@see self::RUN_GAP_SECONDS} ago,
	 * and the session started under {@see self::RUN_MAX_SECONDS} ago, so an
	 * always-busy connection cannot keep old before-images alive by never
	 * pausing.
	 *
	 * @param WindowContext $context The call.
	 * @param int           $blog_id The blog.
	 *
	 * @return int
	 */
	private function current_run( WindowContext $context, int $blog_id ): int {
		global $wpdb;

		$table = Tables::changes( $this->blog_id );
		$sql   = 'SELECT run_id FROM %i WHERE client_id = %s AND user_id = %d AND blog_id = %d AND COALESCE(finished_at, created_at) >= %s AND '
			. ( $context->session_id === null ? 'session_id IS NULL' : 'session_id = %s' )
			. ' ORDER BY id DESC LIMIT 1';
		$args  = [ $table, $context->client_id, $context->user_id, $blog_id, gmdate( 'Y-m-d H:i:s', time() - self::RUN_GAP_SECONDS ) ];
		if ( $context->session_id !== null ) {
			$args[] = $context->session_id;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed fragments; values are placeholders.
		$run_id = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
		if ( $run_id === 0 ) {
			return 0;
		}

		$started = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE id = %d', $table, $run_id ) );

		return $started >= gmdate( 'Y-m-d H:i:s', time() - self::RUN_MAX_SECONDS ) ? $run_id : 0;
	}

	/**
	 * Whether an entry row still exists (a rollback can remove it).
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return bool True when it exists, or when the database could not say:
	 *              creating a second entry for one call is the worse mistake.
	 * @since 1.7.0
	 */
	public function entry_exists( int $change_id ): bool {
		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %d', Tables::changes( $this->blog_id ), $change_id ) );

		return $found !== null || $wpdb->last_error !== '';
	}

	/**
	 * Store one changed entity.
	 *
	 * @param int                    $change_id    Entry id.
	 * @param int                    $run_id       Session id.
	 * @param Entity                 $entity       The entity.
	 * @param string|null            $image        Encoded before-image; null for a create, or when not kept.
	 * @param string                 $operation    create, update or delete.
	 * @param array<string, string>  $after_hashes Field => hash of the state the call left.
	 * @param string                 $captured_by  `hook` or `handler`.
	 * @param string|null            $claimed_by   Handler that restores this entity itself.
	 * @param array<int, mixed>|null $after_blocks The block tree the call left in a post's content
	 *                                             ({@see \Albert\Undo\BlockTree}), when it changed it.
	 * @param array<string, mixed>   $preview      Short text of what changed ({@see \Albert\Undo\Preview}).
	 * @param int|null               $revision_id  The revision holding the post content left out of `$image`.
	 * @param string|null            $content_hash sha256 of that content, checked on every read.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function insert_item( int $change_id, int $run_id, Entity $entity, ?string $image, string $operation, array $after_hashes, string $captured_by, ?string $claimed_by, ?array $after_blocks = null, array $preview = [], ?int $revision_id = null, ?string $content_hash = null ): bool {
		global $wpdb;

		$thing = Thing::for( $entity );

		return (bool) $wpdb->insert(
			Tables::change_items( $this->blog_id ),
			[
				'change_id'           => $change_id,
				'run_id'              => $run_id,
				'blog_id'             => $entity->blog_id,
				'entity_type'         => $entity->type,
				'entity_key'          => $entity->key(),
				'entity_hash'         => self::entity_hash( $entity ),
				// Cut to the column: an option name fills it on its own. The hash keeps the full key.
				'thing_key'           => mb_substr( $thing->key(), 0, 191 ),
				'thing_hash'          => $thing->hash(),
				'operation'           => $operation,
				'captured_by'         => $captured_by,
				'before_image'        => $image,
				'image_bytes'         => $image === null ? 0 : strlen( $image ),
				'after_hashes'        => (string) wp_json_encode( $after_hashes ),
				'claimed_by'          => $claimed_by,
				'after_blocks'        => $after_blocks === null ? null : (string) wp_json_encode( $after_blocks ),
				'after_preview'       => $preview === [] ? null : (string) wp_json_encode( $preview, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'content_revision_id' => $revision_id,
				'content_hash'        => $content_hash,
			]
		);
	}

	/**
	 * Close an entry.
	 *
	 * @param int                  $change_id    Entry id.
	 * @param string               $status       recorded or interrupted.
	 * @param string|null          $reason       Why it cannot be reverted, or null.
	 * @param array<int, string>   $other_tables What the journal does not capture.
	 * @param array<string, mixed> $effects      What no revert takes back (emails, secrets by name).
	 * @param int                  $item_count   Items stored.
	 * @param int|null             $log_id       The ability-log row for the same call.
	 * @param array<string, mixed> $coverage     How much of the call was recorded, and what was not, with why.
	 * @param array<string, mixed> $meta         Add-ons' own keys from `albert/changes/entry_meta`, already checked.
	 *
	 * @return bool Whether the row was updated.
	 * @since 1.7.0
	 */
	public function finish_entry( int $change_id, string $status, ?string $reason, array $other_tables, array $effects, int $item_count, ?int $log_id, array $coverage = [], array $meta = [] ): bool {
		global $wpdb;

		$other_tables = self::capped( $other_tables );
		if ( isset( $effects['secrets'] ) && is_array( $effects['secrets'] ) ) {
			$effects['secrets'] = self::capped( $effects['secrets'] );
		}
		if ( isset( $coverage['not_recorded'] ) && is_array( $coverage['not_recorded'] ) ) {
			$coverage['not_recorded'] = self::capped_lines( $coverage['not_recorded'] );
		}

		$updated = $wpdb->update(
			Tables::changes( $this->blog_id ),
			[
				'status'       => $status,
				'reason'       => $reason,
				'other_tables' => $other_tables === [] ? null : (string) wp_json_encode( array_values( $other_tables ) ),
				'effects'      => $effects === [] ? null : (string) wp_json_encode( $effects ),
				'item_count'   => $item_count,
				'log_id'       => $log_id,
				'coverage'     => $coverage === [] ? null : (string) wp_json_encode( $coverage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'meta'         => $meta === [] ? null : (string) wp_json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				'finished_at'  => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $change_id ]
		);

		return $updated !== false;
	}

	/**
	 * A list cut to what its column can hold: a call writing hundreds of
	 * tables would otherwise overflow it, and WordPress turns off strict mode,
	 * so the JSON would be silently truncated.
	 *
	 * @param array<int|string, mixed> $names Names.
	 *
	 * @return array<int, string>
	 */
	private static function capped( array $names ): array {
		$names = array_map( static fn( $name ): string => mb_substr( (string) $name, 0, self::MAX_NAME_LENGTH ), array_values( $names ) );

		if ( count( $names ) <= self::MAX_NAMES ) {
			return $names;
		}

		$kept   = array_slice( $names, 0, self::MAX_NAMES );
		$kept[] = sprintf( '+%d more', count( $names ) - self::MAX_NAMES );

		return $kept;
	}

	/**
	 * "Not recorded" lines cut like {@see self::capped()}, the last line
	 * saying how many more there were.
	 *
	 * @param array<int, mixed> $lines Lines of `{ what, reason }`.
	 *
	 * @return array<int, array{what: string, reason: string}>
	 */
	private static function capped_lines( array $lines ): array {
		$kept = [];

		foreach ( array_values( $lines ) as $line ) {
			$kept[] = [
				'what'   => mb_substr( (string) ( $line['what'] ?? '' ), 0, self::MAX_NAME_LENGTH ),
				'reason' => (string) ( $line['reason'] ?? Recorder::REASON_OTHER_TABLE ),
			];
		}

		if ( count( $kept ) <= self::MAX_NAMES ) {
			return $kept;
		}

		$more   = count( $kept ) - self::MAX_NAMES;
		$kept   = array_slice( $kept, 0, self::MAX_NAMES );
		$kept[] = [
			'what'   => sprintf( '+%d more', $more ),
			'reason' => Recorder::REASON_OTHER_TABLE,
		];

		return $kept;
	}

	/**
	 * Leave a row for a call the journal could not record at all, so it is
	 * listed as "not recorded" instead of missing.
	 *
	 * @param WindowContext $context The call.
	 *
	 * @return int|null The entry id, or null when even that could not be written.
	 * @since 1.7.0
	 */
	public function not_recorded( WindowContext $context ): ?int {
		$entry = $this->create_entry( $context );
		if ( $entry === null ) {
			return null;
		}

		$coverage = [
			'items'        => 0,
			'kept'         => 0,
			'not_recorded' => [
				[
					'what'   => Recorder::WHOLE_CALL,
					'reason' => Recorder::REASON_RECORD_FAILED,
				],
			],
		];

		$this->finish_entry( $entry['id'], Recorder::STATUS_RECORDED, Recorder::REASON_RECORD_FAILED, [], [], 0, null, $coverage );

		return $entry['id'];
	}

	/**
	 * Changes made through connections a user authorised, newest first.
	 *
	 * @param int $user_id The user.
	 * @param int $limit   Most rows.
	 * @param int $offset  Rows to skip.
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function user_entries( int $user_id, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE user_id = %d AND status <> 'recording' ORDER BY id DESC LIMIT %d OFFSET %d", Tables::changes( $this->blog_id ), $user_id, max( 1, $limit ), max( 0, $offset ) ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Everything held about one thing, in one query: every item with its
	 * before-image decoded (`before`) and its after preview decoded
	 * (`preview`), retention not applied. For the privacy export, which
	 * shows what is stored, the same rows the eraser clears.
	 *
	 * @param string $thing_key The thing (`user:12`).
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function items_of_thing( string $thing_key ): array {
		global $wpdb;

		$thing = Thing::from_key( $thing_key );
		if ( $thing === null ) {
			return [];
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE thing_hash = %s ORDER BY id', Tables::change_items( $this->blog_id ), $thing->hash() ),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				$row['before']  = is_string( $row['before_image'] ) ? self::decode( $row['before_image'] ) : null;
				$row['preview'] = is_string( $row['after_preview'] ) ? json_decode( $row['after_preview'], true ) : null;
				return $row;
			},
			is_array( $rows ) ? $rows : []
		);
	}

	/**
	 * Erase what the journal keeps about one thing: its before-images and
	 * previews. The rows stay, so the history still says something changed
	 * and a revert says why it cannot.
	 *
	 * @param string $thing_key The thing (`user:12`).
	 *
	 * @return int Items erased.
	 * @since 1.7.0
	 */
	public function erase_thing( string $thing_key ): int {
		global $wpdb;

		$thing = Thing::from_key( $thing_key );
		if ( $thing === null ) {
			return 0;
		}

		$erased = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET before_image = NULL, image_bytes = 0, after_preview = NULL, pruned = %s WHERE thing_hash = %s AND ( pruned IS NULL OR pruned <> %s OR after_preview IS NOT NULL )',
				Tables::change_items( $this->blog_id ),
				self::ERASED,
				$thing->hash(),
				self::ERASED
			)
		);

		return is_int( $erased ) ? $erased : 0;
	}

	/**
	 * Drop the assistant's notes from the changes a user's connections made.
	 *
	 * @param int $user_id The user.
	 *
	 * @return int Notes dropped.
	 * @since 1.7.0
	 */
	public function forget_notes( int $user_id ): int {
		global $wpdb;

		$dropped = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET note = NULL WHERE user_id = %d AND note IS NOT NULL', Tables::changes( $this->blog_id ), $user_id ) );

		return is_int( $dropped ) ? $dropped : 0;
	}

	/**
	 * Delete an entry that turned out to record nothing.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return bool Whether both deletes ran without error.
	 * @since 1.7.0
	 */
	public function delete_entry( int $change_id ): bool {
		global $wpdb;

		$items = $wpdb->delete( Tables::change_items( $this->blog_id ), [ 'change_id' => $change_id ] );
		$entry = $wpdb->delete( Tables::changes( $this->blog_id ), [ 'id' => $change_id ] );

		return $items !== false && $entry !== false;
	}

	/**
	 * One entry row.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public function entry( int $change_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Tables::changes( $this->blog_id ), $change_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Several entry rows in one query.
	 *
	 * @param array<int, int> $change_ids Entry ids.
	 *
	 * @return array<int, array<string, mixed>> Entry id => row; unknown ids are left out.
	 * @since 1.7.0
	 */
	public function entries( array $change_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $change_ids ) ) ) );
		if ( $ids === [] ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ($in)", Tables::changes( $this->blog_id ), ...$ids ), ARRAY_A );

		$by = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$by[ (int) $row['id'] ] = $row;
		}

		return $by;
	}

	/**
	 * An entry as add-ons see it: who, what and how much was recorded, and
	 * the things it changed with their items' previews. No before-images.
	 *
	 * Shape: the entry's columns (ids as int, `effects`, `coverage`, `meta`
	 * and `other_tables` decoded), plus `things`: a list of
	 * `{ key, items: [ { entity_type, entity_key, operation, preview } ] }`.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public function view( int $change_id ): ?array {
		global $wpdb;

		$entry = $this->entry( $change_id );
		if ( $entry === null ) {
			return null;
		}

		foreach ( [ 'id', 'run_id', 'blog_id', 'user_id', 'pending_action_id', 'approved_by', 'log_id', 'item_count' ] as $column ) {
			$entry[ $column ] = $entry[ $column ] === null ? null : (int) $entry[ $column ];
		}
		foreach ( [ 'effects', 'coverage', 'meta', 'other_tables' ] as $column ) {
			$entry[ $column ] = is_string( $entry[ $column ] ) ? json_decode( $entry[ $column ], true ) : null;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT thing_key, entity_type, entity_key, operation, after_preview FROM %i WHERE change_id = %d ORDER BY id', Tables::change_items( $this->blog_id ), $change_id ),
			ARRAY_A
		);

		$things = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$things[ $row['thing_key'] ]['key']     = $row['thing_key'];
			$things[ $row['thing_key'] ]['items'][] = [
				'entity_type' => $row['entity_type'],
				'entity_key'  => $row['entity_key'],
				'operation'   => $row['operation'],
				'preview'     => is_string( $row['after_preview'] ) ? json_decode( $row['after_preview'], true ) : null,
			];
		}
		$entry['things'] = array_values( $things );

		return $entry;
	}

	/**
	 * An entry's items, with before-images decoded.
	 *
	 * Retention is enforced here too, so a prune that has not run yet never
	 * stretches it: an item of a session past the window comes back without
	 * its before-image, as if pruned.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.7.0
	 */
	public function items( int $change_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE change_id = %d ORDER BY id', Tables::change_items( $this->blog_id ), $change_id ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || $rows === [] ) {
			return [];
		}

		$last_seen = $this->run_last_seen( (int) $rows[0]['run_id'] );
		$expired   = null;
		foreach ( self::cutoffs( Registrar::current() ) as $cutoff ) {
			if ( $last_seen < $cutoff ) {
				$expired = 'age';
			}
		}

		return array_map(
			static function ( array $row ) use ( $expired ): array {
				if ( $expired !== null && $row['pruned'] === null ) {
					$row['before_image'] = null;
					$row['pruned']       = $expired;
				}
				$row['before'] = is_string( $row['before_image'] ) ? self::decode( $row['before_image'] ) : null;

				if ( $row['before'] !== null && $row['content_revision_id'] !== null ) {
					$row['before'] = Snapshot::hydrate( $row['before'], (int) $row['content_revision_id'], (string) $row['content_hash'] );
					if ( $row['before'] === null ) {
						$row['pruned'] = self::REVISION_GONE;
					}
				}

				return $row;
			},
			$rows
		);
	}

	/**
	 * The items of some changes that belong to one thing, with before-images
	 * decoded and retention applied as {@see self::items()} does.
	 *
	 * @param string          $thing_hash The thing.
	 * @param array<int, int> $change_ids The changes.
	 *
	 * @return array<int, array<string, mixed>> Oldest change first, then item order.
	 * @since 1.7.0
	 */
	public function thing_items( string $thing_hash, array $change_ids ): array {
		$items = [];

		foreach ( array_unique( array_map( 'intval', $change_ids ) ) as $change_id ) {
			foreach ( $this->items( $change_id ) as $row ) {
				if ( $row['thing_hash'] === $thing_hash ) {
					$items[] = $row;
				}
			}
		}

		usort( $items, static fn( $a, $b ) => [ (int) $a['change_id'], (int) $a['id'] ] <=> [ (int) $b['change_id'], (int) $b['id'] ] );

		return $items;
	}

	/**
	 * Ids of the changes that touched a thing, newest first.
	 *
	 * @param string   $thing_hash The thing.
	 * @param int|null $after_id   Only changes newer than this one.
	 * @param int|null $before_id  Only changes older than this one.
	 * @param int      $limit      Most ids.
	 * @param int      $user_id    Only changes of connections this user authorised; 0 for everyone's.
	 *
	 * @return array<int, int>
	 * @since 1.7.0
	 */
	public function thing_changes( string $thing_hash, ?int $after_id = null, ?int $before_id = null, int $limit = 200, int $user_id = 0 ): array {
		global $wpdb;

		$ids = $user_id > 0
			? $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT i.change_id FROM %i i INNER JOIN %i c ON c.id = i.change_id WHERE i.thing_hash = %s AND i.change_id > %d AND i.change_id < %d AND c.user_id = %d ORDER BY i.change_id DESC LIMIT %d',
					Tables::change_items( $this->blog_id ),
					Tables::changes( $this->blog_id ),
					$thing_hash,
					$after_id ?? 0,
					$before_id ?? PHP_INT_MAX,
					$user_id,
					max( 1, $limit )
				)
			)
			: $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT change_id FROM %i WHERE thing_hash = %s AND change_id > %d AND change_id < %d ORDER BY change_id DESC LIMIT %d',
					Tables::change_items( $this->blog_id ),
					$thing_hash,
					$after_id ?? 0,
					$before_id ?? PHP_INT_MAX,
					max( 1, $limit )
				)
			);

		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}

	/**
	 * The thing keys and hashes a change touched.
	 *
	 * @param int $change_id Entry id.
	 *
	 * @return array<string, string> Thing hash => thing key.
	 * @since 1.7.0
	 */
	public function change_things( int $change_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT DISTINCT thing_hash, thing_key FROM %i WHERE change_id = %d ORDER BY id', Tables::change_items( $this->blog_id ), $change_id ),
			ARRAY_A
		);

		return is_array( $rows ) ? array_column( $rows, 'thing_key', 'thing_hash' ) : [];
	}

	/**
	 * Claim items for one revert, unless another revert holds them: a
	 * conditional update, so two reverts of the same change cannot both run.
	 * A claim older than {@see self::CLAIM_SECONDS} is taken as abandoned.
	 *
	 * @param array<int, int> $item_ids The items.
	 * @param string          $claim    This revert's claim.
	 *
	 * @return bool Whether every item was claimed.
	 * @since 1.7.0
	 */
	public function claim_items( array $item_ids, string $claim ): bool {
		global $wpdb;

		$item_ids = array_values( array_unique( array_map( 'intval', $item_ids ) ) );
		if ( $item_ids === [] ) {
			return true;
		}

		$in = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET revert_claim = %s, revert_claimed_at = %s WHERE id IN ($in) AND ( revert_claim IS NULL OR revert_claimed_at < %s )",
				Tables::change_items( $this->blog_id ),
				$claim,
				gmdate( 'Y-m-d H:i:s' ),
				...[ ...$item_ids, gmdate( 'Y-m-d H:i:s', time() - self::CLAIM_SECONDS ) ]
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( (int) $claimed === count( $item_ids ) ) {
			return true;
		}

		$this->release_items( $claim );

		return false;
	}

	/**
	 * Release a revert's claim.
	 *
	 * @param string $claim The claim.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function release_items( string $claim ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET revert_claim = NULL, revert_claimed_at = NULL WHERE revert_claim = %s', Tables::change_items( $this->blog_id ), $claim )
		);
	}

	/**
	 * Entries matching a query, newest first.
	 *
	 * @param \Albert\Undo\ChangeQuery $query The query.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 * @since 1.7.0
	 */
	public function find( \Albert\Undo\ChangeQuery $query ): array {
		global $wpdb;

		[ $where, $args ] = $query->where_sql( $this->blog_id );
		$changes          = Tables::changes( $this->blog_id );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The WHERE clause is built from fixed fragments with placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i c WHERE {$where}", $changes, ...$args ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT c.* FROM %i c WHERE {$where} ORDER BY c.id DESC LIMIT %d OFFSET %d", $changes, ...[ ...$args, $query->per_page(), $query->offset() ] ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * Mark entries still `recording` long after they started as interrupted.
	 *
	 * The shutdown fallback closes a window a fatal left open; this catches a
	 * process that died without running shutdown at all.
	 *
	 * @param string $before UTC datetime; entries started earlier are closed.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function close_abandoned( string $before ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = %s, reason = %s, finished_at = created_at WHERE status = 'recording' AND created_at < %s",
				Tables::changes( $this->blog_id ),
				Recorder::STATUS_INTERRUPTED,
				Recorder::REASON_INTERRUPTED,
				$before
			)
		);
		self::check();
	}

	/**
	 * Prune whole sessions whose last call is older than a cutoff.
	 *
	 * @param string $before UTC datetime.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function prune_older_than( string $before ): void {
		global $wpdb;

		$runs = $wpdb->get_col(
			$wpdb->prepare( 'SELECT run_id FROM %i GROUP BY run_id HAVING MAX(created_at) < %s', Tables::changes( $this->blog_id ), $before )
		);

		self::check();
		$this->prune_runs( array_map( 'intval', $runs ), 'age' );
	}

	/**
	 * Prune sessions, least recently active first, until the stored before-images fit the ceiling.
	 *
	 * @param int $max_bytes Ceiling.
	 *
	 * @return bool Whether anything was pruned.
	 * @since 1.7.0
	 */
	public function prune_to_bytes( int $max_bytes ): bool {
		global $wpdb;

		$items  = Tables::change_items( $this->blog_id );
		$excess = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(image_bytes), 0) FROM %i WHERE pruned IS NULL', $items ) ) - $max_bytes;
		self::check();

		if ( $excess <= 0 ) {
			return false;
		}

		$sizes = $wpdb->get_results(
			$wpdb->prepare( 'SELECT run_id, SUM(image_bytes) AS bytes, MAX(change_id) AS last_change FROM %i WHERE pruned IS NULL GROUP BY run_id ORDER BY last_change', $items ),
			ARRAY_A
		);
		self::check();

		$prune = [];
		foreach ( is_array( $sizes ) ? $sizes : [] as $size ) {
			if ( $excess <= 0 ) {
				break;
			}
			$prune[] = (int) $size['run_id'];
			$excess -= (int) $size['bytes'];
		}

		$this->prune_runs( $prune, 'size' );

		return $prune !== [];
	}

	/**
	 * Delete entries, and their items, of sessions whose last call is older than a cutoff.
	 *
	 * @param string $before UTC datetime.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function delete_older_than( string $before ): void {
		global $wpdb;

		$runs = array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( 'SELECT run_id FROM %i GROUP BY run_id HAVING MAX(created_at) < %s', Tables::changes( $this->blog_id ), $before ) )
		);
		self::check();

		foreach ( array_chunk( $runs, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the chunk.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ($in)", Tables::change_items( $this->blog_id ), ...$chunk ) );
			self::check();
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ($in)", Tables::changes( $this->blog_id ), ...$chunk ) );
			self::check();
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
	}

	/**
	 * The UTC cutoff for a retention window in days.
	 *
	 * @param int $days Window.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function cutoff( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - max( 0, $days ) * DAY_IN_SECONDS );
	}

	/**
	 * The UTC cutoffs a policy sets: a session last active before any of them
	 * is past retention.
	 *
	 * A {@see BoundedRetentionPolicy} adds one: a session last active before
	 * its start keeps only Free's window.
	 *
	 * @param RetentionPolicy $policy     The policy.
	 * @param int             $extra_days Days added to every window, for the
	 *                                    deletion that follows pruning.
	 *
	 * @return array<int, string>
	 * @since 1.7.0
	 */
	public static function cutoffs( RetentionPolicy $policy, int $extra_days = 0 ): array {
		$cutoffs = [ self::cutoff( $policy->max_age_days() + $extra_days ) ];

		if ( $policy instanceof BoundedRetentionPolicy ) {
			// Both conditions are "before", so the earlier of the two decides.
			$cutoffs[] = min( gmdate( 'Y-m-d H:i:s', $policy->not_before() ), self::cutoff( FreeRetentionPolicy::MAX_AGE_DAYS + $extra_days ) );
		}

		return $cutoffs;
	}

	/**
	 * Hash identifying an entity across calls and blogs.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function entity_hash( Entity $entity ): string {
		return hash( 'sha256', $entity->id() );
	}

	/**
	 * Serialize and compress a before-image.
	 *
	 * `serialize()`, not JSON: stored values are raw strings that may not be
	 * valid UTF-8, which JSON cannot carry.
	 *
	 * @param array<string, mixed> $state The state.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	public static function encode( array $state ): string {
		$compressed = gzcompress( serialize( $state ), 6 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Binary-safe; decoded with allowed_classes false.

		return $compressed === false ? '' : $compressed;
	}

	/**
	 * Decode a before-image.
	 *
	 * @param string $image Stored image.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.7.0
	 */
	public static function decode( string $image ): ?array {
		$raw = gzuncompress( $image );
		if ( $raw === false ) {
			return null;
		}

		$state = unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Our own payload, no classes allowed.

		return is_array( $state ) ? $state : null;
	}

	/**
	 * When a session's last call was made.
	 *
	 * @param int $run_id Session id.
	 *
	 * @return string UTC datetime.
	 */
	private function run_last_seen( int $run_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM %i WHERE run_id = %d', Tables::changes( $this->blog_id ), $run_id ) );
	}

	/**
	 * Throw when the last query failed: wpdb reports errors by return value,
	 * so a failing prune would otherwise pass for one with nothing to do.
	 *
	 * @return void
	 * @throws \RuntimeException When the last query failed.
	 */
	private static function check(): void {
		global $wpdb;

		if ( $wpdb->last_error !== '' ) {
			throw new \RuntimeException( 'Change journal query failed.' );
		}
	}

	/**
	 * Drop the before-images of whole sessions, keeping their rows.
	 *
	 * @param array<int, int> $runs   Session ids.
	 * @param string          $reason age or size.
	 *
	 * @return void
	 */
	private function prune_runs( array $runs, string $reason ): void {
		global $wpdb;

		foreach ( array_chunk( $runs, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the chunk.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET before_image = NULL, image_bytes = 0, pruned = %s WHERE pruned IS NULL AND run_id IN ($in)",
					Tables::change_items( $this->blog_id ),
					$reason,
					...$chunk
				)
			);
			self::check();
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		}
	}
}
