<?php
/**
 * Records one assistant call.
 *
 * @package Albert
 * @subpackage Undo
 * @since      1.7.0
 */

namespace Albert\Undo;

defined( 'ABSPATH' ) || exit;

use Albert\Logging\ExecutionLogMarker;
use Albert\Undo\Capture\CoreHooks;
use Albert\Undo\Coverage\QueryMonitor;
use Albert\Undo\Coverage\WpdbState;
use Albert\Undo\Handlers\Registry;
use Albert\Undo\Storage\Repository;

/**
 * The journal entry for one call while it runs: before-images in, a verdict out.
 *
 * First touch wins: the first before-image of an entity is its state before
 * the call. Images are held in memory and written at the end, because a
 * WooCommerce transaction rollback would take journal rows with it. Only the
 * entry row is written early, so a killed process still leaves a trace.
 *
 * At the end each entity is read again; one left as it was is dropped.
 *
 * @since 1.7.0
 */
final class Recorder {

	/**
	 * Entry statuses.
	 *
	 * @var string
	 */
	public const STATUS_RECORDED    = 'recorded';
	public const STATUS_INTERRUPTED = 'interrupted';

	/**
	 * Why an entry cannot be reverted, most serious first.
	 *
	 * @var string
	 */
	public const REASON_INTERRUPTED   = 'interrupted';
	public const REASON_RECORD_FAILED = 'record_failed';
	public const REASON_TOO_LARGE     = 'too_large';
	public const REASON_REMOVED       = 'removed';
	public const REASON_DIRECT_WRITE  = 'direct_write';
	public const REASON_OTHER_TABLE   = 'other_table';
	public const REASON_SECRET        = 'secret';

	/**
	 * Why one thing a call did is not recorded, beside the entry reasons:
	 * files on disk, which no row brings back.
	 *
	 * @var string
	 */
	public const REASON_FILES = 'files';

	/**
	 * What an add-on's handler can name as never coming back: money moved
	 * through a gateway, an email a customer received, stock sold since, a
	 * webhook sent to another service. Owned here so the wording is one.
	 *
	 * @var string
	 */
	public const REASON_MONEY_MOVED  = 'money_moved';
	public const REASON_EMAIL_SENT   = 'email_sent';
	public const REASON_STOCK_SOLD   = 'stock_sold';
	public const REASON_WEBHOOK_SENT = 'webhook_sent';

	/**
	 * What a "not recorded" line names when the whole call could not be recorded.
	 *
	 * @var string
	 */
	public const WHOLE_CALL = '*';

	/**
	 * What a query the monitor could not read is noted as.
	 *
	 * @var string
	 */
	public const UNREADABLE = 'unreadable';

	/**
	 * Compressed before-images one call may hold before it is too large to revert.
	 *
	 * @var int
	 */
	public const MAX_CALL_BYTES = 8388608;

	/**
	 * Entities one call may record before it is too large to revert.
	 *
	 * @var int
	 */
	public const MAX_ITEMS = 2000;

	/**
	 * Most bytes of add-on data one entry stores, encoded.
	 *
	 * @var int
	 */
	private const MAX_META_BYTES = 1024;

	/**
	 * An add-on's entry data key: a namespace, a slash, a name.
	 *
	 * @var string
	 */
	private const META_KEY = '#^[a-z0-9_-]+/[a-z0-9_./-]+$#i';

	/**
	 * Most revision ids an entry lists.
	 *
	 * @var int
	 */
	private const MAX_REVISION_IDS = 200;

	/**
	 * The entry, once something was captured.
	 *
	 * @var array{id: int, run_id: int}|null
	 */
	private ?array $entry = null;

	/**
	 * Whether creating the entry failed, which turns the recorder into a no-op.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Failures to report, so "nothing recorded" never looks like "nothing changed".
	 *
	 * @var int
	 */
	private int $failures = 0;

	/**
	 * Captured entities by id.
	 *
	 * @var array<string, array{entity: Entity, image: string|null, before: array<string, string>, existed: bool, by: string}>
	 */
	private array $items = [];

	/**
	 * What the call wrote that the journal does not capture, with why: tables,
	 * unreadable queries, files, failed captures.
	 *
	 * @var array<string, string>
	 */
	private array $untracked = [];

	/**
	 * Whether a plugin wrote WordPress's own tables without the hooks.
	 *
	 * @var bool
	 */
	private bool $direct_write = false;

	/**
	 * Entities refused after reading, because their value held a credential.
	 *
	 * @var array<string, true>
	 */
	private array $refused = [];

	/**
	 * What reverts run inside this call took back.
	 *
	 * @var array<int, array{change_id: int, parts: array<int, string>}>
	 */
	private array $reverts = [];

	/**
	 * Revisions and autosaves the call wrote, by id: never items.
	 *
	 * @var array<int, true>
	 */
	private array $revisions = [];

	/**
	 * Credentials the call changed, by name. Never their values.
	 *
	 * @var array<string, true>
	 */
	private array $secrets = [];

	/**
	 * In-memory fingerprints of Albert's controls the call tried to write, by
	 * name, so one that really changed is listed as a secret.
	 *
	 * @var array<string, array{entity: Entity, hash: string}>
	 */
	private array $controls = [];

	/**
	 * In-memory fingerprints of captured entities' credential columns, by entity id.
	 *
	 * @var array<string, array{entity: Entity, hash: string}>
	 */
	private array $credentials = [];

	/**
	 * Compressed bytes held so far.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * Whether the call outgrew what one entry may hold.
	 *
	 * @var bool
	 */
	private bool $too_large = false;

	/**
	 * Emails WordPress tried to send during the call, and how many failed.
	 *
	 * @var array{attempted: int, failed: int}
	 */
	private array $emails = [
		'attempted' => 0,
		'failed'    => 0,
	];

	/**
	 * Depth of the journal's own database work, which the monitor ignores.
	 *
	 * @var int
	 */
	private int $busy = 0;

	/**
	 * Mail listeners: hook => callback.
	 *
	 * @var array<string, callable>
	 */
	private array $mail = [];

	/**
	 * Before-write hooks on WordPress's own data.
	 *
	 * @var CoreHooks
	 */
	private CoreHooks $hooks;

	/**
	 * The wpdb `query` filter listener.
	 *
	 * @var QueryMonitor
	 */
	private QueryMonitor $monitor;

	/**
	 * Build a recorder for one call.
	 *
	 * @param WindowContext $context    The call.
	 * @param Repository    $repository Storage.
	 * @param Registry      $handlers   Custom-table handlers.
	 * @param Snapshot      $snapshot   State reader.
	 */
	public function __construct(
		private WindowContext $context,
		private Repository $repository,
		private Registry $handlers,
		private Snapshot $snapshot,
	) {
		$this->hooks   = new CoreHooks( $this );
		$this->monitor = new QueryMonitor( $this, $handlers );
	}

	/**
	 * Start listening. A handler that fails to open is dropped, so its tables
	 * count as gaps rather than as covered.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function start(): void {
		ExecutionLogMarker::forget_row( $this->context->ability_name );
		$this->hooks->attach();
		$this->monitor->attach();

		$this->mail = [
			'wp_mail'                   => function ( $atts ) {
				++$this->emails['attempted'];
				return $atts;
			},
			'wp_mail_failed'            => function (): void {
				++$this->emails['failed'];
			},
			// Installs and updates change files, which no row brings back.
			'upgrader_process_complete' => function (): void {
				$this->untracked( 'plugin, theme or core files', self::REASON_FILES );
			},
		];
		foreach ( $this->mail as $hook => $callback ) {
			add_filter( $hook, $callback, self::listener_priority( $hook ) );
		}

		foreach ( $this->handlers->all() as $id => $handler ) {
			try {
				$handler->open( $this );
			} catch ( \Throwable $e ) {
				$this->handlers->drop( $id );
				++$this->failures;
			}
		}
	}

	/**
	 * When a call-wide listener runs.
	 *
	 * Mail is counted last, after every plugin had its say. An install or update
	 * is noted first: it changed files whatever another listener does after,
	 * and a listener that throws must not hide that.
	 *
	 * @param string $hook The hook.
	 *
	 * @return int
	 * @since 1.7.0
	 */
	private static function listener_priority( string $hook ): int {
		return $hook === 'upgrader_process_complete' ? PHP_INT_MIN : PHP_INT_MAX;
	}

	/**
	 * Take an entity's before-image, unless it was taken already this call.
	 *
	 * @param Entity $entity      The entity about to change.
	 * @param string $captured_by `hook` or `handler`.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function capture( Entity $entity, string $captured_by = 'handler' ): void {
		if ( ! $this->admit( $entity ) ) {
			return;
		}

		$this->safely(
			$entity,
			function () use ( $entity, $captured_by ): void {
				$before = $this->snapshot->read( $entity );

				if ( Exclusions::is_revision( $entity, $before ) ) {
					$this->revision( (int) $entity->parts[0] );
					return;
				}

				$verdict = Exclusions::holds_secret( $entity, $before );
				if ( $verdict === Exclusions::CONTROL ) {
					$this->refused[ $entity->id() ] = true;
					$this->watch_control( $entity, $before );
					return;
				}

				if ( $verdict === Exclusions::SECRET ) {
					$this->refused[ $entity->id() ]                                 = true;
					$this->secrets[ $entity->parts[ count( $entity->parts ) - 1 ] ] = true;
					return;
				}

				// Not checked for credentials, so never stored: the call stops
				// keeping images, and the entity is still tracked so the entry
				// says what changed.
				if ( $verdict === Exclusions::UNREADABLE ) {
					$this->too_large();
				}

				$hash = $before !== null ? $this->snapshot->credentials( $entity ) : null;
				if ( $hash !== null ) {
					$this->credentials[ $entity->id() ] = [
						'entity' => $entity,
						'hash'   => $hash,
					];
				}

				$this->take( $entity, $before, $captured_by );
			}
		);
	}

	/**
	 * Record an entity the call created, so its before-image is "did not exist".
	 *
	 * @param Entity $entity      The new entity.
	 * @param string $captured_by `hook` or `handler`.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function created( Entity $entity, string $captured_by = 'handler' ): void {
		if ( ! $this->admit( $entity ) ) {
			return;
		}

		$this->safely( $entity, fn() => $this->take( $entity, null, $captured_by ) );
	}

	/**
	 * Whether an entity was captured this call, or is never captured.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function has( Entity $entity ): bool {
		return isset( $this->items[ $entity->id() ] ) || Exclusions::classify( $entity ) !== null;
	}

	/**
	 * Note a write the journal does not capture.
	 *
	 * @param string $what   A table name, {@see self::UNREADABLE}, or a plain description (`media files`).
	 * @param string $reason Why it is not recorded: one of the REASON_ constants.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function untracked( string $what, string $reason = self::REASON_OTHER_TABLE ): void {
		$this->untracked[ $what ] ??= $reason;
	}

	/**
	 * Note what a revert run inside this call takes back, when the call is an
	 * assistant's tool call rather than a revert window of its own.
	 *
	 * @param array<int, array{change_id: int, parts: array<int, string>}> $reverts Changes and their parts.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function reverting( array $reverts ): void {
		foreach ( $reverts as $revert ) {
			$this->reverts[] = [
				'change_id' => (int) $revert['change_id'],
				'parts'     => array_values( array_map( 'strval', $revert['parts'] ) ),
			];
		}
	}

	/**
	 * Note a revision or autosave the call wrote, so its row, meta and terms
	 * are never items and a later history can tell it from a person's edit.
	 *
	 * @param int $post_id The revision's id.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function revision( int $post_id ): void {
		$this->revisions[ $post_id ] = true;
	}

	/**
	 * Note a credential the call changed, by name, never its value.
	 *
	 * @param string $name The secret's name.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function secret( string $name ): void {
		$this->secrets[ $name ] = true;
	}

	/**
	 * Note a write to WordPress's own tables that bypassed the hooks, so nothing
	 * captured it, unless a handler vouches it captured the write itself.
	 *
	 * @param string $table  The table.
	 * @param string $writer The function that issued the query.
	 * @param string $origin Where that function lives, as ` (plugin)`, for the note.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function direct_write( string $table, string $writer, string $origin = '' ): void {
		if ( $this->handlers->covers_direct_write( $table, $writer ) ) {
			return;
		}

		$this->direct_write = true;
		$this->untracked( "{$table}, written directly by {$writer}{$origin}", self::REASON_DIRECT_WRITE );
	}

	/**
	 * Run the journal's own database work unseen: the monitor does not count it,
	 * and wpdb's per-query state is left as the caller had it.
	 *
	 * @param callable $work The work.
	 *
	 * @return void
	 */
	public function quietly( callable $work ): void {
		if ( $this->busy > 0 ) {
			$work();
			return;
		}

		++$this->busy;

		try {
			WpdbState::preserve( $work );
		} finally {
			--$this->busy;
		}
	}

	/**
	 * Whether this call can no longer be recorded in full: the entry could not
	 * be created, or the call outgrew what one entry may hold.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function is_failed(): bool {
		return $this->failed || $this->too_large;
	}

	/**
	 * Whether the journal is doing its own database work.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public function is_busy(): bool {
		return $this->busy > 0;
	}

	/**
	 * Stop listening, work out what changed, and write the entry.
	 *
	 * @param string $status One of the STATUS_ constants.
	 *
	 * @return int|null The entry id, or null when the call changed nothing.
	 * @since 1.7.0
	 */
	public function finish( string $status ): ?int {
		$this->detach();

		$entry_id = null;

		// A failed recorder still writes, so the call is listed as not recorded.
		if ( $this->entry !== null || $this->failed || $this->items !== [] || $this->untracked !== [] || $this->secrets !== [] || $this->controls !== [] ) {
			try {
				$this->quietly(
					function () use ( $status, &$entry_id ): void {
						$entry_id = $this->write( $status );
					}
				);
			} catch ( \Throwable $e ) {
				++$this->failures;
				$this->mark_failed();
			}
		}

		// A row lists what failed; only a call that left none is counted.
		if ( $this->failures > 0 && $entry_id === null ) {
			FailureCounter::record();
		}

		return $entry_id;
	}

	/**
	 * One hash per field, so a later revert can tell which fields were edited since.
	 *
	 * @param array<string, mixed>|null $state A comparable state.
	 *
	 * @return array<string, string>
	 * @since 1.7.0
	 */
	public static function field_hashes( ?array $state ): array {
		$hashes = [];

		foreach ( $state ?? [] as $field => $value ) {
			$hashes[ (string) $field ] = hash( 'sha256', serialize( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only.
		}

		return $hashes;
	}

	/**
	 * Whether an entity should be captured now. Noise is ignored; a secret is
	 * noted by name and never read.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return bool
	 */
	private function admit( Entity $entity ): bool {
		if ( $this->failed || isset( $this->items[ $entity->id() ] ) || isset( $this->refused[ $entity->id() ] ) || $this->of_revision( $entity ) ) {
			return false;
		}

		try {
			$class = Exclusions::classify( $entity );
		} catch ( \Throwable $e ) {
			$this->untracked( $entity->type, self::REASON_RECORD_FAILED );
			++$this->failures;
			return false;
		}

		if ( $class === Exclusions::SECRET ) {
			$this->secrets[ $entity->parts[ count( $entity->parts ) - 1 ] ] = true;
		}

		if ( $class === Exclusions::CONTROL ) {
			$this->watch_control( $entity );
		}

		// Past the limit nothing more is read or held: the entry is unrevertable already.
		return $class === null && ! $this->too_large;
	}

	/**
	 * Whether an entity is a revision the call wrote, or its meta or terms.
	 *
	 * @param Entity $entity The entity.
	 *
	 * @return bool
	 */
	private function of_revision( Entity $entity ): bool {
		$post_id = match ( $entity->type ) {
			Entity::POST, Entity::RELATIONSHIPS => (int) $entity->parts[0],
			Entity::META                        => $entity->parts[0] === 'post' ? (int) $entity->parts[1] : 0,
			default                             => 0,
		};

		return $post_id > 0 && isset( $this->revisions[ $post_id ] );
	}

	/**
	 * Fingerprint one of Albert's controls before a write, in memory only.
	 *
	 * @param Entity                    $entity The option.
	 * @param array<string, mixed>|null $state  Its state, when already read.
	 *
	 * @return void
	 */
	private function watch_control( Entity $entity, ?array $state = null ): void {
		$name = $entity->parts[0];
		if ( isset( $this->controls[ $name ] ) ) {
			return;
		}

		$this->safely(
			$entity,
			function () use ( $entity, $name, $state ): void {
				$this->controls[ $name ] = [
					'entity' => $entity,
					'hash'   => self::fingerprint( $state ?? $this->snapshot->read( $entity ) ),
				];
			}
		);
	}

	/**
	 * A state's fingerprint, for telling whether it changed without keeping it.
	 *
	 * @param array<string, mixed>|null $state The state.
	 *
	 * @return string
	 */
	private static function fingerprint( ?array $state ): string {
		return hash( 'sha256', serialize( $state ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only.
	}

	/**
	 * Run capture work; a failure becomes a noted gap, never an error in the call.
	 *
	 * @param Entity   $entity The entity.
	 * @param callable $work   The work.
	 *
	 * @return void
	 */
	private function safely( Entity $entity, callable $work ): void {
		try {
			$this->quietly( $work );
		} catch ( \Throwable $e ) {
			$this->untracked( $entity->type === Entity::CUSTOM ? $entity->parts[0] : $entity->type, self::REASON_RECORD_FAILED );
			++$this->failures;
		}
	}

	/**
	 * Hold a before-image in memory.
	 *
	 * @param Entity                    $entity      The entity.
	 * @param array<string, mixed>|null $before      Its state, null when it did not exist.
	 * @param string                    $captured_by How it was captured.
	 *
	 * @return void
	 */
	private function take( Entity $entity, ?array $before, string $captured_by ): void {
		if ( ! $this->ensure_entry() ) {
			return;
		}

		if ( count( $this->items ) >= self::MAX_ITEMS ) {
			$this->too_large();
			return;
		}

		$image = null;

		if ( $before !== null && ! $this->too_large ) {
			// Sized before encoding, which would hold a huge row twice more.
			$image        = self::raw_size( $before ) > self::MAX_CALL_BYTES * 4 ? null : Repository::encode( $before );
			$this->bytes += $image === null ? self::MAX_CALL_BYTES + 1 : strlen( $image );

			if ( $this->bytes > self::MAX_CALL_BYTES ) {
				$image = null;
				$this->too_large();
			}
		}

		$this->items[ $entity->id() ] = [
			'entity'  => $entity,
			'image'   => $image,
			'before'  => self::field_hashes( Snapshot::comparable( $entity, $before ) ),
			'existed' => $before !== null,
			'by'      => $captured_by,
		];
	}

	/**
	 * Bytes of the strings in a state, without copying it.
	 *
	 * @param array<mixed> $state The state.
	 *
	 * @return int
	 */
	private static function raw_size( array $state ): int {
		$size = 0;

		array_walk_recursive(
			$state,
			static function ( $value ) use ( &$size ): void {
				$size += is_string( $value ) ? strlen( $value ) : 8;
			}
		);

		return $size;
	}

	/**
	 * Give up keeping before-images for this call, and free what was held.
	 *
	 * @return void
	 */
	private function too_large(): void {
		$this->too_large = true;

		foreach ( $this->items as $id => $item ) {
			$this->items[ $id ]['image'] = null;
		}
	}

	/**
	 * Re-read what was captured and write the entry.
	 *
	 * @param string $status One of the STATUS_ constants.
	 *
	 * @return int|null
	 */
	private function write( string $status ): ?int {
		$kept = [];

		$lost = false;

		foreach ( $this->items as $item ) {
			try {
				$after = $this->snapshot->read( $item['entity'] );
			} catch ( \Throwable $e ) {
				// Unknown new state: kept, so the change is listed, but not revertable.
				++$this->failures;
				$lost              = true;
				$item['after']     = [];
				$item['blocks']    = null;
				$item['preview']   = [];
				$item['revision']  = null;
				$item['content']   = null;
				$item['operation'] = $item['existed'] ? 'update' : 'create';
				$kept[]            = $item;
				continue;
			}

			$hashes = self::field_hashes( Snapshot::comparable( $item['entity'], $after ) );

			if ( ( $after !== null ) === $item['existed'] && $hashes === $item['before'] ) {
				continue;
			}

			$before = $item['entity']->type === Entity::POST && is_string( $item['image'] ) ? Repository::decode( $item['image'] ) : null;

			// A credential the call wrote into a clean key: no preview of the
			// new value. The clean before-image stays, so it can still be reverted.
			$clean = Exclusions::holds_secret( $item['entity'], $after ) === null;
			if ( ! $clean ) {
				$this->secrets[ $item['entity']->parts[ count( $item['entity']->parts ) - 1 ] ] = true;
			}

			$item['after']   = $hashes;
			$item['blocks']  = self::after_blocks( $item, $after, $hashes );
			$item['preview'] = ! $clean ? [] : Preview::of(
				Snapshot::comparable( $item['entity'], $after ),
				$item['before'],
				$hashes,
				$item['blocks'] !== null && is_string( $before['post_content'] ?? null ) ? $before['post_content'] : null
			);

			[ $item['image'], $item['revision'], $item['content'] ] = $this->revision_backed( $item, $before );

			$item['operation'] = ! $item['existed'] ? 'create' : ( $after === null ? 'delete' : 'update' );
			$kept[]            = $item;
		}

		foreach ( $this->controls as $name => $control ) {
			if ( self::fingerprint( $this->snapshot->read( $control['entity'] ) ) !== $control['hash'] ) {
				$this->secrets[ $name ] = true;
			}
		}

		foreach ( $this->credentials as $credential ) {
			if ( $this->snapshot->credentials( $credential['entity'] ) !== $credential['hash'] ) {
				$this->secrets[ Exclusions::CREDENTIAL_COLUMNS[ $credential['entity']->type ][0] ] = true;
			}
		}

		if ( $kept === [] && ! $this->failed && $this->untracked === [] && $this->secrets === [] ) {
			if ( $this->entry !== null && ! $this->repository->delete_entry( $this->entry['id'] ) ) {
				++$this->failures;
			}
			return null;
		}

		if ( $this->entry === null || ! $this->repository->entry_exists( $this->entry['id'] ) ) {
			$this->entry = $this->repository->create_entry( $this->context );
		}

		if ( $this->entry === null ) {
			++$this->failures;
			return null;
		}

		$stored = 0;

		foreach ( $kept as $item ) {
			$inserted = $this->repository->insert_item(
				$this->entry['id'],
				$this->entry['run_id'],
				$item['entity'],
				$item['image'],
				$item['operation'],
				$item['after'],
				$item['by'],
				$this->handlers->claimant( $item['entity'] ),
				$item['blocks'],
				$item['preview'],
				$item['revision'],
				$item['content']
			);

			if ( $inserted ) {
				++$stored;
			} else {
				$lost = true;
				++$this->failures;
			}
		}

		foreach ( $this->handlers->dropped() as $id ) {
			$this->untracked( "{$id} (handler failed)", self::REASON_RECORD_FAILED );
		}

		$finished = $this->repository->finish_entry(
			$this->entry['id'],
			$status,
			$this->reason( $status, $kept, $lost ),
			array_keys( $this->untracked ),
			$this->effects(),
			$stored,
			ExecutionLogMarker::row_id( $this->context->ability_name ),
			$this->coverage( $kept, $stored ),
			$this->entry_meta()
		);

		if ( ! $finished ) {
			++$this->failures;
		}

		return $this->entry['id'];
	}

	/**
	 * The block tree a call left in a post's content, when it changed the content.
	 *
	 * @param array<string, mixed>      $item   The captured item.
	 * @param array<string, mixed>|null $after  The entity's state now.
	 * @param array<string, string>     $hashes Field hashes of that state.
	 *
	 * @return array<int, mixed>|null
	 */
	private static function after_blocks( array $item, ?array $after, array $hashes ): ?array {
		if ( $item['entity']->type !== Entity::POST || ! is_string( $after['post_content'] ?? null ) ) {
			return null;
		}

		if ( $item['existed'] && ( $item['before']['post_content'] ?? null ) === ( $hashes['post_content'] ?? null ) ) {
			return null;
		}

		return BlockTree::of( $after['post_content'] );
	}

	/**
	 * A post's before-image with its content left to a revision that holds it
	 * exactly, so a long page is not stored twice.
	 *
	 * Only on the journal's own blog: a revision on another blog could be
	 * deleted without this journal hearing of it. Only when the call changed
	 * the content: a lost revision must not cost a title change its image.
	 *
	 * @param array<string, mixed>      $item   The captured item.
	 * @param array<string, mixed>|null $before Its decoded before-image.
	 *
	 * @return array{0: string|null, 1: int|null, 2: string|null} The image to store, the revision, and the content's sha256.
	 */
	private function revision_backed( array $item, ?array $before ): array {
		$content = $before['post_content'] ?? null;

		$unchanged = ( $item['before']['post_content'] ?? null ) === ( $item['after']['post_content'] ?? null );

		if ( ! is_string( $content ) || $content === '' || $unchanged || $item['entity']->blog_id !== $this->repository->blog_id() ) {
			return [ $item['image'], null, null ];
		}

		$revision = Snapshot::matching_revision( (int) $item['entity']->parts[0], $content );
		if ( $revision === null ) {
			return [ $item['image'], null, null ];
		}

		unset( $before['post_content'] );

		return [ Repository::encode( $before ), $revision, hash( 'sha256', $content ) ];
	}

	/**
	 * Why the entry cannot be reverted, most serious first, or null when it can.
	 *
	 * @param string                           $status One of the STATUS_ constants.
	 * @param array<int, array<string, mixed>> $kept   The items that changed.
	 * @param bool                             $lost   Whether an item failed to store.
	 *
	 * @return string|null
	 */
	private function reason( string $status, array $kept, bool $lost ): ?string {
		if ( $status === self::STATUS_INTERRUPTED ) {
			return self::REASON_INTERRUPTED;
		}

		if ( $lost || $this->failed ) {
			return self::REASON_RECORD_FAILED;
		}

		if ( $this->too_large ) {
			return self::REASON_TOO_LARGE;
		}

		// A deleted account is the plainest reason, whatever else ran alongside it.
		foreach ( $kept as $item ) {
			if ( $item['entity']->type === Entity::USER && $item['operation'] === 'delete' ) {
				return self::REASON_REMOVED;
			}
		}

		if ( $this->direct_write ) {
			return self::REASON_DIRECT_WRITE;
		}

		if ( $this->untracked !== [] ) {
			return self::REASON_OTHER_TABLE;
		}

		return $this->secrets !== [] ? self::REASON_SECRET : null;
	}

	/**
	 * How much of the call was recorded: items listed, items whose before
	 * state is kept, and one line per thing it did that is not recorded, with
	 * why. This is what lets a conversation say "4 of 5 changes can be
	 * reverted" and name the fifth.
	 *
	 * @param array<int, array<string, mixed>> $kept   The items that changed.
	 * @param int                              $stored How many of them were stored.
	 *
	 * @return array{items: int, kept: int, not_recorded: array<int, array{what: string, reason: string}>}
	 */
	private function coverage( array $kept, int $stored ): array {
		$whole = $this->failed ? [ self::WHOLE_CALL => self::REASON_RECORD_FAILED ] : [];
		$lines = [];

		foreach ( $whole + $this->untracked + array_fill_keys( array_keys( $this->secrets ), self::REASON_SECRET ) as $what => $reason ) {
			$lines[] = [
				'what'   => (string) $what,
				'reason' => $reason,
			];
		}

		$with_before = 0;
		foreach ( $kept as $item ) {
			if ( $item['after'] !== [] && ( $item['image'] !== null || $item['operation'] === 'create' ) ) {
				++$with_before;
			}
		}

		return [
			'items'        => $stored,
			'kept'         => min( $with_before, $stored ),
			'not_recorded' => $lines,
		];
	}

	/**
	 * The call as hooks are told about it.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public function context_view(): array {
		return [
			'change_id'         => $this->entry['id'] ?? null,
			'run_id'            => $this->entry['run_id'] ?? null,
			'blog_id'           => $this->repository->blog_id(),
			'source'            => $this->context->source,
			'ability_name'      => $this->context->ability_name,
			'user_id'           => $this->context->user_id,
			'client_id'         => $this->context->client_id,
			'client_name'       => $this->context->client_name,
			'session_id'        => $this->context->session_id,
			'pending_action_id' => $this->context->pending_action_id,
			'approved_by'       => $this->context->approved_by,
			'note'              => $this->context->note,
		];
	}

	/**
	 * Add-ons' own data for the entry, held to namespaced keys and a size cap.
	 *
	 * What does not fit is dropped and named under `albert/dropped` with why,
	 * so an add-on can see its data was refused rather than lost.
	 *
	 * @return array<string, mixed>
	 */
	private function entry_meta(): array {
		try {
			/**
			 * Filters the add-on data stored on a change journal entry.
			 *
			 * Keys must be namespaced (`premium/session_label`). The encoded
			 * data may take 1 KB; keys past that are dropped, last first. The
			 * data is change data: the privacy exporter and eraser cover it.
			 *
			 * @since 1.7.0
			 *
			 * @param array<string, mixed> $meta    Data so far.
			 * @param array<string, mixed> $context The call ({@see Recorder::context_view()}).
			 */
			$meta = apply_filters( 'albert/changes/entry_meta', [], $this->context_view() );
		} catch ( \Throwable $e ) {
			++$this->failures;
			return [];
		}

		if ( ! is_array( $meta ) ) {
			return [];
		}

		$kept    = [];
		$dropped = [];
		foreach ( $meta as $key => $value ) {
			if ( ! is_string( $key ) || preg_match( self::META_KEY, $key ) !== 1 || str_starts_with( $key, 'albert/' ) ) {
				$dropped[ (string) $key ] = 'not_namespaced';
				continue;
			}
			$kept[ $key ] = $value;
		}

		while ( $kept !== [] && self::encoded_size( $kept ) > self::MAX_META_BYTES ) {
			$dropped[ (string) array_key_last( $kept ) ] = 'too_large';
			array_pop( $kept );
		}

		if ( $dropped !== [] ) {
			$kept['albert/dropped'] = array_slice( $dropped, 0, 20, true );
		}

		return $kept;
	}

	/**
	 * Bytes data takes as stored JSON.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return int
	 */
	private static function encoded_size( array $data ): int {
		return strlen( (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * What the call did that no revert takes back, named but never valued.
	 *
	 * @return array<string, mixed>
	 */
	private function effects(): array {
		$effects = [];

		if ( $this->emails['attempted'] > 0 ) {
			$effects['emails'] = $this->emails;
		}

		if ( $this->secrets !== [] ) {
			$effects['secrets'] = array_keys( $this->secrets );
		}

		$reverts = [ ...$this->context->reverts, ...$this->reverts ];
		if ( $reverts !== [] ) {
			$effects['reverts'] = $reverts;
		}

		if ( $this->revisions !== [] ) {
			$effects['revision_ids'] = array_slice( array_keys( $this->revisions ), 0, self::MAX_REVISION_IDS );
		}

		return $effects;
	}

	/**
	 * Close an entry whose writing failed half way, so it does not sit as an
	 * open recording that looks like nothing went wrong.
	 *
	 * @return void
	 */
	private function mark_failed(): void {
		if ( $this->entry === null ) {
			return;
		}

		try {
			$this->quietly(
				function (): void {
					$this->repository->finish_entry( $this->entry['id'], self::STATUS_RECORDED, self::REASON_RECORD_FAILED, [], [], 0, null );
				}
			);
		} catch ( \Throwable $e ) {
			// The nightly sweep marks it interrupted.
			unset( $e );
		}
	}

	/**
	 * Create the entry row on the first capture.
	 *
	 * @return bool Whether an entry exists.
	 */
	private function ensure_entry(): bool {
		if ( $this->entry !== null ) {
			return true;
		}

		if ( $this->failed ) {
			return false;
		}

		$this->entry = $this->repository->create_entry( $this->context );

		if ( $this->entry === null ) {
			$this->failed = true;
			++$this->failures;
			return false;
		}

		return true;
	}

	/**
	 * Stop every listener, handlers included.
	 *
	 * @return void
	 */
	private function detach(): void {
		$this->monitor->detach();
		$this->hooks->detach();

		foreach ( $this->mail as $hook => $callback ) {
			remove_filter( $hook, $callback, self::listener_priority( $hook ) );
		}
		$this->mail = [];

		foreach ( $this->handlers->all() as $handler ) {
			try {
				$handler->close();
			} catch ( \Throwable $e ) {
				++$this->failures;
			}
		}
	}
}
