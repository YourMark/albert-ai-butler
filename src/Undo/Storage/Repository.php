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
use Albert\Undo\Retention\FreeRetentionPolicy;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Snapshot;
use Albert\Undo\Thing;
use Albert\Undo\WindowContext;

/**
 * Reads and writes `albert_changes` and `albert_change_items`.
 *
 * Retention works per session (`run_id`) and item: a session loses its
 * records of an item once enough newer sessions changed it, or, under a
 * policy with a time limit, once it is too old and not among Free's last
 * sessions for that item. What is left of it for each item stays complete.
 *
 * @since 1.7.0
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Albert's own tables; never cached.
 */
class Repository {

	/**
	 * Longest quiet gap that still makes one session when the client sends no
	 * MCP session id (MCP 2026-07-28 is stateless). An hour, not minutes: a
	 * person reading the result before the next request is still in the chat.
	 *
	 * @var int
	 */
	public const RUN_GAP_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Longest a session may run before the next call starts a new one, also
	 * when the client sends a session id. A client that reuses one id across
	 * chats would otherwise make one endless session that no age limit reaches.
	 * A day, as long as the MCP adapter keeps an idle session id.
	 *
	 * @var int
	 */
	public const RUN_MAX_SECONDS = DAY_IN_SECONDS;

	/**
	 * Seconds to wait for, and the age of a session that counts as started
	 * in parallel without, the lock that serialises one chat's entries.
	 *
	 * @var int
	 */
	private const CHAT_LOCK_SECONDS = 5;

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
	 * What an item's `pruned` says, on read, when newer sessions changed its
	 * thing and the prune has not deleted it yet.
	 *
	 * @var string
	 */
	public const SUPERSEDED = 'superseded';

	/**
	 * Things handled per query when dropping superseded records, and items
	 * read per query when scanning kept comment versions.
	 *
	 * @var int
	 */
	private const THING_BATCH = 200;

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

		// Parallel calls of one chat would each find no session and start two.
		$lock   = $this->lock_chat( $context );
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
			$this->unlock_chat( $lock );
			return null;
		}

		$id = (int) $wpdb->insert_id;

		if ( $run_id === 0 ) {
			$run_id = $lock === null ? $this->concurrent_run( $context, $id ) : $id;
			if ( ! $wpdb->update( $table, [ 'run_id' => $run_id ], [ 'id' => $id ] ) ) {
				$wpdb->delete( $table, [ 'id' => $id ] );
				$this->unlock_chat( $lock );
				return null;
			}
		}
		$this->unlock_chat( $lock );

		return [
			'id'     => $id,
			'run_id' => $run_id,
		];
	}

	/**
	 * The session a new entry joins, or 0 to start one.
	 *
	 * Same connection, user, blog and MCP session id, so a session is one chat
	 * (two chats on one connection are two sessions), however long the person
	 * pauses within it. Without a session id, calls group while the last one
	 * was under {@see self::RUN_GAP_SECONDS} ago. Either way a session started
	 * under {@see self::RUN_MAX_SECONDS} ago.
	 *
	 * @param WindowContext $context The call.
	 * @param int           $blog_id The blog.
	 *
	 * @return int
	 */
	private function current_run( WindowContext $context, int $blog_id ): int {
		global $wpdb;

		$table = Tables::changes( $this->blog_id );

		// No row older than a session may last can belong to one still open:
		// bounding by id keeps the lookup on the `client_recent` index.
		$first = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(id) FROM %i WHERE created_at >= %s', $table, gmdate( 'Y-m-d H:i:s', time() - self::RUN_MAX_SECONDS ) ) );
		if ( $first === 0 ) {
			return 0;
		}

		[ $chat, $args ] = $this->same_chat( $context, $blog_id );
		$sql             = 'SELECT run_id FROM %i WHERE ' . $chat . ' AND id >= %d AND COALESCE(finished_at, created_at) >= %s ORDER BY id DESC LIMIT 1';
		$args            = [ $table, ...$args, $first, gmdate( 'Y-m-d H:i:s', time() - ( $context->session_id === null ? self::RUN_GAP_SECONDS : self::RUN_MAX_SECONDS ) ) ];

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed fragments; values are placeholders.
		$run_id = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );
		if ( $run_id === 0 ) {
			return 0;
		}

		$started = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE id = %d', $table, $run_id ) );

		return $started >= gmdate( 'Y-m-d H:i:s', time() - self::RUN_MAX_SECONDS ) ? $run_id : 0;
	}

	/**
	 * The WHERE fragment and its values that select one chat's entries.
	 *
	 * @param WindowContext $context The call.
	 * @param int           $blog_id The blog.
	 *
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function same_chat( WindowContext $context, int $blog_id ): array {
		$args = [ $context->client_id, $context->user_id, $blog_id ];
		if ( $context->session_id !== null ) {
			$args[] = $context->session_id;
		}

		return [
			'client_id = %s AND user_id = %d AND blog_id = %d AND ' . ( $context->session_id === null ? 'session_id IS NULL' : 'session_id = %s' ),
			$args,
		];
	}

	/**
	 * Take a short database lock on one chat while its entry finds its session.
	 *
	 * @param WindowContext $context The call.
	 *
	 * @return string|null The lock name, or null when the database gave none.
	 */
	private function lock_chat( WindowContext $context ): ?string {
		global $wpdb;

		$name = 'albert_run_' . md5( implode( '|', [ $this->blog_id, $context->client_id, $context->user_id, (string) $context->session_id ] ) );
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::CHAT_LOCK_SECONDS ) );

		return (string) $got === '1' ? $name : null;
	}

	/**
	 * Release a lock from {@see self::lock_chat()}.
	 *
	 * @param string|null $name The lock name.
	 *
	 * @return void
	 */
	private function unlock_chat( ?string $name ): void {
		global $wpdb;

		if ( $name !== null ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Without a lock, the session a just-inserted entry that started one
	 * should join: the earliest session the same chat started moments ago,
	 * so two parallel calls still end up in one.
	 *
	 * @param WindowContext $context The call.
	 * @param int           $id      The new entry.
	 *
	 * @return int
	 */
	private function concurrent_run( WindowContext $context, int $id ): int {
		global $wpdb;

		[ $chat, $args ] = $this->same_chat( $context, $this->blog_id );
		// `run_id` 0: the other call has not set its own id as its session yet.
		$sql  = 'SELECT id FROM %i WHERE ' . $chat . ' AND id < %d AND run_id IN (0, id) AND created_at >= %s ORDER BY id ASC LIMIT 1';
		$args = [ Tables::changes( $this->blog_id ), ...$args, $id, gmdate( 'Y-m-d H:i:s', time() - self::CHAT_LOCK_SECONDS ) ];

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed fragments; values are placeholders.
		$earlier = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$args ) );

		return $earlier > 0 ? $earlier : $id;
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
	 * The comment things whose stored versions name a person: by address, or
	 * by account. Reads every comment item still holding a version, since
	 * images are compressed, a batch at a time so a large journal stays in bounds.
	 *
	 * @param string $email   The address.
	 * @param int    $user_id The account, or 0.
	 *
	 * @return array<int, string> Thing keys (`comment:12`).
	 * @since 1.7.0
	 */
	public function comment_things_of( string $email, int $user_id ): array {
		global $wpdb;

		$email = strtolower( $email );
		$keys  = [];
		$after = 0;

		do {
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, thing_key, before_image, after_preview FROM %i WHERE entity_type = 'comment' AND id > %d AND ( before_image IS NOT NULL OR after_preview IS NOT NULL ) ORDER BY id LIMIT %d",
					Tables::change_items( $this->blog_id ),
					$after,
					self::THING_BATCH
				),
				ARRAY_A
			);
			$rows  = is_array( $rows ) ? $rows : [];
			$batch = count( $rows );

			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				foreach ( [ is_string( $row['before_image'] ) ? self::decode( $row['before_image'] ) : null, is_string( $row['after_preview'] ) ? json_decode( $row['after_preview'], true ) : null ] as $state ) {
					$by_address = is_string( $state['comment_author_email'] ?? null ) && strtolower( $state['comment_author_email'] ) === $email;
					$by_account = $user_id > 0 && (int) ( $state['user_id'] ?? 0 ) === $user_id;
					if ( $by_address || $by_account ) {
						$keys[ (string) $row['thing_key'] ] = true;
					}
				}
			}
		} while ( $batch === self::THING_BATCH );

		return array_keys( $keys );
	}

	/**
	 * Erase what the journal keeps about one thing: its before-images,
	 * previews and hashes, since an unsalted hash still confirms a guessed
	 * address. The rows stay, so the history still says something changed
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
				'UPDATE %i SET before_image = NULL, image_bytes = 0, after_preview = NULL, after_hashes = NULL, after_blocks = NULL, pruned = %s WHERE thing_hash = %s AND ( pruned IS NULL OR pruned <> %s OR after_preview IS NOT NULL OR after_hashes IS NOT NULL )',
				Tables::change_items( $this->blog_id ),
				self::ERASED,
				$thing->hash(),
				self::ERASED
			)
		);

		return is_int( $erased ) ? $erased : 0;
	}

	/**
	 * Drop the assistant's notes and add-ons' entry data from the changes a
	 * user's connections made.
	 *
	 * @param int $user_id The user.
	 *
	 * @return int Entries cleared.
	 * @since 1.7.0
	 */
	public function forget_notes( int $user_id ): int {
		global $wpdb;

		$dropped = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET note = NULL, meta = NULL WHERE user_id = %d AND ( note IS NOT NULL OR meta IS NOT NULL )', Tables::changes( $this->blog_id ), $user_id ) );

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
	 * stretches it: an item of a session past the window, or of a thing newer
	 * sessions changed, comes back without its before-image, as if pruned.
	 *
	 * An item whose content revision is gone comes back with `before` null and
	 * the rest of its image as `partial`, so its other fields can still be reverted.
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

		$policy  = Registrar::current();
		$run_id  = (int) $rows[0]['run_id'];
		$hashes  = array_column( $rows, 'thing_hash' );
		$expired = [];
		foreach ( self::cutoffs( $policy ) as $cutoff ) {
			if ( $this->run_last_seen( $run_id ) < $cutoff ) {
				// Too old for the policy, but Free's floor still holds.
				$expired = $this->superseded_things( $run_id, $hashes, FreeRetentionPolicy::SESSIONS_PER_ITEM );
			}
		}
		$superseded = $this->superseded_things( $run_id, $hashes, FreeRetentionPolicy::sessions_kept( $policy ) );

		return array_map(
			static function ( array $row ) use ( $expired, $superseded ): array {
				$reason = isset( $expired[ $row['thing_hash'] ] ) ? 'age' : ( isset( $superseded[ $row['thing_hash'] ] ) ? self::SUPERSEDED : null );
				if ( $reason !== null && $row['pruned'] === null ) {
					$row['before_image'] = null;
					$row['pruned']       = $reason;
				}
				$row['before'] = is_string( $row['before_image'] ) ? self::decode( $row['before_image'] ) : null;

				if ( $row['before'] !== null && $row['content_revision_id'] !== null ) {
					$hydrated = Snapshot::hydrate( $row['before'], (int) $row['content_revision_id'], (string) $row['content_hash'] );
					if ( $hydrated === null ) {
						// The content is lost, the other fields are not.
						$row['partial'] = $row['before'];
						$row['pruned']  = self::REVISION_GONE;
					}
					$row['before'] = $hydrated;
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
	 * Prune sessions whose last call is older than a cutoff, except their
	 * records of items they are among Free's last sessions for.
	 *
	 * Only sessions with a before-image left are looked at, in session order
	 * from `$after_run`, so a capped run can go on where it stopped.
	 *
	 * @param string $before    UTC datetime.
	 * @param int    $after_run Only sessions after this one.
	 * @param int    $limit     Sessions to look at; 0 for all.
	 *
	 * @return int The last session looked at when the limit was reached, else 0.
	 * @since 1.7.0
	 */
	public function prune_older_than( string $before, int $after_run = 0, int $limit = 0 ): int {
		$runs = $this->runs_before( $before, 'i.pruned IS NULL', false, $after_run, $limit );

		foreach ( array_chunk( $runs, 500 ) as $chunk ) {
			foreach ( $this->past_floor( $chunk ) as $run_id => $thing_hashes ) {
				$this->prune_items( $run_id, $thing_hashes, 'age' );
			}
		}

		return $limit > 0 && count( $runs ) === $limit ? (int) end( $runs ) : 0;
	}

	/**
	 * Sessions whose last call is older than a cutoff and that still have an
	 * item matching a condition: the ones a pass can still change.
	 *
	 * @param string $before    UTC datetime.
	 * @param string $item_rule SQL condition on the item `i`; a fixed fragment.
	 * @param bool   $itemless  Also sessions with no items left.
	 * @param int    $after_run Only sessions after this one.
	 * @param int    $limit     At most this many; 0 for all.
	 *
	 * @return array<int, int> Session ids, ascending.
	 */
	private function runs_before( string $before, string $item_rule, bool $itemless, int $after_run, int $limit ): array {
		global $wpdb;

		$items = Tables::change_items( $this->blog_id );
		$args  = [ Tables::changes( $this->blog_id ), $after_run, $items ];
		$none  = '';
		if ( $itemless ) {
			$none   = ' OR NOT EXISTS ( SELECT 1 FROM %i i WHERE i.run_id = c.run_id )';
			$args[] = $items;
		}
		$args[] = $before;

		$sql = "SELECT c.run_id FROM %i c WHERE c.run_id > %d AND ( EXISTS ( SELECT 1 FROM %i i WHERE i.run_id = c.run_id AND {$item_rule} ){$none} )
			GROUP BY c.run_id HAVING MAX(c.created_at) < %s ORDER BY c.run_id" . ( $limit > 0 ? ' LIMIT %d' : '' );
		if ( $limit > 0 ) {
			$args[] = $limit;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Fixed fragments; values are placeholders.
		$runs = $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		self::check();

		return array_map( 'intval', $runs );
	}

	/**
	 * Delete a session's records of each thing that at least `$keep` newer
	 * sessions changed, then entries left with no items.
	 *
	 * Deleted, not pruned: the newer session's entry says what the thing is
	 * now, and with no time limit the old rows would never go. Indexed per
	 * thing and batched; the nightly sweep finds little once the write-time
	 * drop ({@see self::drop_superseded_by()}) keeps up.
	 *
	 * @param int                     $keep         Sessions kept per thing; 0 does nothing.
	 * @param array<int, string>|null $thing_hashes Only these things; null for all.
	 *
	 * @return int Items deleted.
	 * @since 1.7.0
	 */
	public function drop_superseded( int $keep, ?array $thing_hashes = null ): int {
		global $wpdb;

		if ( $keep <= 0 ) {
			return 0;
		}

		if ( $thing_hashes !== null ) {
			$deleted = 0;
			foreach ( array_chunk( array_values( array_unique( $thing_hashes ) ), self::THING_BATCH ) as $chunk ) {
				$deleted += $this->drop_superseded_in( $chunk, $keep );
			}
			return $deleted;
		}

		$deleted = 0;
		$after   = '';
		do {
			// Things with more sessions than kept, answered from the `thing_run` index alone.
			$chunk = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT thing_hash FROM %i WHERE thing_hash > %s GROUP BY thing_hash HAVING COUNT(DISTINCT run_id) > %d ORDER BY thing_hash LIMIT %d',
					Tables::change_items( $this->blog_id ),
					$after,
					$keep,
					self::THING_BATCH
				)
			);
			self::check();

			if ( $chunk === [] ) {
				break;
			}

			$deleted += $this->drop_superseded_in( $chunk, $keep );
			$after    = (string) end( $chunk );
			$full     = count( $chunk ) === self::THING_BATCH;
		} while ( $full );

		return $deleted;
	}

	/**
	 * Drop older sessions' records of the things one entry changed. Run as
	 * the entry closes, so a newer session replaces them at once.
	 *
	 * @param int $change_id The entry just recorded.
	 * @param int $keep      Sessions kept per thing; 0 does nothing.
	 *
	 * @return int Items deleted.
	 * @since 1.7.0
	 */
	public function drop_superseded_by( int $change_id, int $keep ): int {
		global $wpdb;

		if ( $keep <= 0 ) {
			return 0;
		}

		$hashes = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT thing_hash FROM %i WHERE change_id = %d', Tables::change_items( $this->blog_id ), $change_id ) );
		self::check();

		return $hashes === [] ? 0 : $this->drop_superseded( $keep, $hashes );
	}

	/**
	 * Delete everything the journal holds on this blog.
	 *
	 * @return void
	 * @throws \RuntimeException When a query failed.
	 * @since 1.7.0
	 */
	public function delete_all(): void {
		global $wpdb;

		foreach ( [ Tables::change_items( $this->blog_id ), Tables::changes( $this->blog_id ) ] as $table ) {
			// Truncated: instant where DELETE would rewrite hundreds of megabytes.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Albert's own table, kept.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
			self::check();
		}
	}

	/**
	 * Bytes the journal's two tables take, data and indexes, as the database reports them.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	public function size_bytes(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN (%s, %s)',
				Tables::changes( $this->blog_id ),
				Tables::change_items( $this->blog_id )
			)
		);
	}

	/**
	 * Delete the items of sessions whose last call is older than a cutoff
	 * that age pruned, then their entries left with no items. What Free's
	 * floor keeps was never pruned, so it stays.
	 *
	 * @param string $before    UTC datetime.
	 * @param int    $after_run Only sessions after this one.
	 * @param int    $limit     Sessions to look at; 0 for all.
	 *
	 * @return int The last session looked at when the limit was reached, else 0.
	 * @since 1.7.0
	 */
	public function delete_older_than( string $before, int $after_run = 0, int $limit = 0 ): int {
		global $wpdb;

		$items = Tables::change_items( $this->blog_id );
		$runs  = $this->runs_before( $before, "i.pruned = 'age'", true, $after_run, $limit );

		foreach ( array_chunk( $runs, 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the chunk.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ($in) AND pruned = 'age'", $items, ...$chunk ) );
			self::check();
			$wpdb->query( $wpdb->prepare( "DELETE c FROM %i c WHERE c.run_id IN ($in) AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.change_id = c.id )", Tables::changes( $this->blog_id ), ...[ ...$chunk, $items ] ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			self::check();
		}

		return $limit > 0 && count( $runs ) === $limit ? (int) end( $runs ) : 0;
	}

	/**
	 * Delete finished entries with no items left, made before a cutoff.
	 *
	 * @param string $before UTC datetime.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function delete_itemless_older_than( string $before ): void {
		global $wpdb;

		do {
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM %i WHERE status <> 'recording' AND created_at < %s AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.change_id = %i.id ) LIMIT 1000",
					Tables::changes( $this->blog_id ),
					$before,
					Tables::change_items( $this->blog_id ),
					Tables::changes( $this->blog_id )
				)
			);
			self::check();
		} while ( $deleted === 1000 );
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
	 * is past retention. None when the policy has no time limit.
	 *
	 * @param RetentionPolicy $policy     The policy.
	 * @param int             $extra_days Days added to the window, for the
	 *                                    deletion that follows pruning.
	 *
	 * @return array<int, string>
	 * @since 1.7.0
	 */
	public static function cutoffs( RetentionPolicy $policy, int $extra_days = 0 ): array {
		return $policy->max_age_days() > 0 ? [ self::cutoff( $policy->max_age_days() + $extra_days ) ] : [];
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
	 * Which of a session's things at least `$keep` other sessions changed
	 * later, not counting sessions that only reverted them.
	 *
	 * @param int                $run_id       Session id.
	 * @param array<int, string> $thing_hashes The session's things to check.
	 * @param int                $keep         Sessions kept per thing; 0 for no limit.
	 *
	 * @return array<string, true> Thing hash => true.
	 */
	private function superseded_things( int $run_id, array $thing_hashes, int $keep ): array {
		global $wpdb;

		$thing_hashes = array_values( array_unique( $thing_hashes ) );
		if ( $keep <= 0 || $thing_hashes === [] ) {
			return [];
		}

		$items = Tables::change_items( $this->blog_id );
		$in    = implode( ',', array_fill( 0, count( $thing_hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
		$hashes = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT mine.thing_hash FROM ( SELECT thing_hash, MAX(change_id) AS last_change FROM %i WHERE run_id = %d AND thing_hash IN ($in) GROUP BY thing_hash ) mine
				INNER JOIN %i later ON later.thing_hash = mine.thing_hash AND later.change_id > mine.last_change AND later.run_id <> %d
				INNER JOIN %i c ON c.id = later.change_id AND c.source <> %s
				GROUP BY mine.thing_hash HAVING COUNT(DISTINCT later.run_id) >= %d",
				...[ $items, $run_id, ...$thing_hashes, $items, $run_id, Tables::changes( $this->blog_id ), WindowContext::SOURCE_REVERT, $keep ]
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_fill_keys( is_array( $hashes ) ? $hashes : [], true );
	}

	/**
	 * Drop superseded records of a batch of things.
	 *
	 * Per thing, a session is superseded when at least `$keep` other sessions
	 * changed it, other than by a revert, after its own last change to it.
	 *
	 * @param array<int, string> $thing_hashes The things.
	 * @param int                $keep         Sessions kept per thing.
	 *
	 * @return int Items deleted.
	 */
	private function drop_superseded_in( array $thing_hashes, int $keep ): int {
		global $wpdb;

		$items   = Tables::change_items( $this->blog_id );
		$changes = Tables::changes( $this->blog_id );

		$deleted = 0;
		$runs    = [];
		foreach ( $this->sessions_by_thing( $thing_hashes ) as $thing_hash => $thing_sessions ) {
			$drop = [];
			foreach ( array_keys( $thing_sessions ) as $run_id ) {
				if ( self::newer_sessions( $thing_sessions, $run_id ) >= $keep ) {
					$drop[] = $run_id;
				}
			}

			if ( $drop === [] ) {
				continue;
			}

			$run_in = implode( ',', array_fill( 0, count( $drop ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE thing_hash = %s AND run_id IN ($run_in)", $items, $thing_hash, ...$drop ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			self::check();
			$runs = array_merge( $runs, $drop );
		}

		foreach ( array_chunk( array_values( array_unique( $runs ) ), 500 ) as $chunk ) {
			$run_in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// Entries that recorded items and have none left. One still recording counts 0 and stays.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the chunk.
			$wpdb->query( $wpdb->prepare( "DELETE c FROM %i c WHERE c.run_id IN ($run_in) AND c.item_count > 0 AND NOT EXISTS ( SELECT 1 FROM %i i WHERE i.change_id = c.id )", $changes, ...[ ...$chunk, $items ] ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			self::check();
		}

		return $deleted;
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
	 * Per thing, its sessions: run id => [ last change, last change other than a revert ].
	 *
	 * @param array<int, string> $thing_hashes The things, at most {@see self::THING_BATCH}.
	 *
	 * @return array<string, array<int, array{0: int, 1: int}>>
	 */
	private function sessions_by_thing( array $thing_hashes ): array {
		global $wpdb;

		$in = implode( ',', array_fill( 0, count( $thing_hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.thing_hash, i.run_id, MAX(i.change_id) AS last_change, MAX(CASE WHEN c.source <> %s THEN i.change_id ELSE 0 END) AS last_own
				FROM %i i INNER JOIN %i c ON c.id = i.change_id
				WHERE i.thing_hash IN ($in) GROUP BY i.thing_hash, i.run_id",
				...[ WindowContext::SOURCE_REVERT, Tables::change_items( $this->blog_id ), Tables::changes( $this->blog_id ), ...$thing_hashes ]
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		self::check();

		$by_thing = [];
		foreach ( is_array( $sessions ) ? $sessions : [] as $session ) {
			$by_thing[ $session['thing_hash'] ][ (int) $session['run_id'] ] = [ (int) $session['last_change'], (int) $session['last_own'] ];
		}

		return $by_thing;
	}

	/**
	 * How many other sessions changed a thing, other than by a revert, after
	 * one session's last change to it. Ranked by last change, not by start:
	 * two assistants working at once overlap.
	 *
	 * @param array<int, array{0: int, 1: int}> $thing_sessions The thing's sessions, from {@see self::sessions_by_thing()}.
	 * @param int                               $run_id         The session.
	 *
	 * @return int
	 */
	private static function newer_sessions( array $thing_sessions, int $run_id ): int {
		$last_change = $thing_sessions[ $run_id ][0];
		$newer       = 0;
		foreach ( $thing_sessions as $other_id => [ , $other_own ] ) {
			if ( $other_id !== $run_id && $other_own > $last_change ) {
				++$newer;
			}
		}

		return $newer;
	}

	/**
	 * Of some sessions, the things each is no longer among Free's last
	 * sessions for: what age may take, Free's floor having let it go.
	 *
	 * @param array<int, int> $runs Session ids.
	 *
	 * @return array<int, array<int, string>> Run id => thing hashes.
	 */
	private function past_floor( array $runs ): array {
		global $wpdb;

		if ( $runs === [] ) {
			return [];
		}

		$in = implode( ',', array_fill( 0, count( $runs ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the list.
		$things = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT thing_hash FROM %i WHERE run_id IN ($in)", Tables::change_items( $this->blog_id ), ...$runs ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		self::check();

		$wanted = array_fill_keys( $runs, true );
		$past   = [];
		foreach ( array_chunk( $things, self::THING_BATCH ) as $chunk ) {
			foreach ( $this->sessions_by_thing( $chunk ) as $thing_hash => $thing_sessions ) {
				foreach ( array_keys( $thing_sessions ) as $run_id ) {
					if ( isset( $wanted[ $run_id ] ) && self::newer_sessions( $thing_sessions, $run_id ) >= FreeRetentionPolicy::SESSIONS_PER_ITEM ) {
						$past[ $run_id ][] = (string) $thing_hash;
					}
				}
			}
		}

		return $past;
	}

	/**
	 * Drop a session's before-images of some things, keeping the rows.
	 *
	 * @param int                $run_id       Session id.
	 * @param array<int, string> $thing_hashes The things.
	 * @param string             $reason       Why: `age`.
	 *
	 * @return void
	 */
	private function prune_items( int $run_id, array $thing_hashes, string $reason ): void {
		global $wpdb;

		foreach ( array_chunk( $thing_hashes, self::THING_BATCH ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders built to match the chunk.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET before_image = NULL, image_bytes = 0, pruned = %s WHERE pruned IS NULL AND run_id = %d AND thing_hash IN ($in)",
					Tables::change_items( $this->blog_id ),
					$reason,
					$run_id,
					...$chunk
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			self::check();
		}
	}
}
