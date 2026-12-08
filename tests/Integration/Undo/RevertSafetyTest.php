<?php
/**
 * Integration tests for what keeps a revert from overwriting or half-writing.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Entity;
use Albert\Undo\Handlers\Handler;
use Albert\Undo\Handlers\Reverts;
use Albert\Undo\Recorder;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * Revert safety tests.
 *
 * @covers \Albert\Undo\Revert\Reverter
 */
class RevertSafetyTest extends TestCase {

	/**
	 * The administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Statements the transaction tests saw, in order.
	 *
	 * @var array<int, string>
	 */
	private array $statements = [];

	/**
	 * Fresh tables.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Close anything left open.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		parent::tear_down();
	}

	/**
	 * A person who saves between the final check and the write keeps their edit.
	 *
	 * @return void
	 */
	public function test_an_edit_made_during_the_revert_survives(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		// Fires after execute planned again, right before it writes.
		$edit = static function ( $atomic ) use ( $post_id ) {
			wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Anna, mid-revert',
				]
			);
			return false;
		};
		add_filter( 'albert/changes/revert_transaction', $edit );
		try {
			$result = $this->revert( "post:{$post_id}", [ $change ] );
		} finally {
			remove_filter( 'albert/changes/revert_transaction', $edit );
		}

		$this->assertSame( 'Anna, mid-revert', get_post( $post_id )->post_title );
		$this->assertSame( Reason::CHANGED_SINCE, $result->parts[0]['reason'] );
		$this->assertSame( RevertPlan::STAYS, $result->outcome() );
	}

	/**
	 * Inside a real transaction, a save another request commits while the
	 * revert writes is seen and kept: the pre-write read is a locking read,
	 * not the transaction's snapshot.
	 *
	 * @return void
	 */
	public function test_a_save_from_another_request_during_the_transaction_survives(): void {
		global $wpdb;

		// The test case runs inside a transaction of its own; this one needs real ones.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Transaction control and a second connection.
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$first  = self::factory()->post->create( [ 'post_title' => 'First' ] );
		$second = self::factory()->post->create( [ 'post_title' => 'Second' ] );
		$other  = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$change = 0;

		try {
			$change = $this->record(
				static function () use ( $first, $second ): void {
					wp_update_post(
						[
							'ID'         => $first,
							'post_title' => 'First by Claude',
						]
					);
					wp_update_post(
						[
							'ID'         => $second,
							'post_title' => 'Second by Claude',
						]
					);
				}
			);

			$saved = false;
			$save  = static function ( $post_id ) use ( $first, $second, $other, &$saved, $wpdb ): void {
				if ( $saved || ! in_array( (int) $post_id, [ $first, $second ], true ) ) {
					return;
				}
				$saved = true;
				$other->query( $other->prepare( "UPDATE {$wpdb->posts} SET post_title = %s WHERE ID = %d", 'Anna, from another request', (int) $post_id === $first ? $second : $first ) );
			};
			add_action( 'pre_post_update', $save );
			$reverter = new Reverter();
			$result   = $reverter->execute( $reverter->plan_changes( [ $change ] ), $this->admin );
			remove_action( 'pre_post_update', $save );

			$this->assertInstanceOf( RevertResult::class, $result );
			$titles = $other->get_col( $other->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID IN (%d, %d) ORDER BY ID", $first, $second ) );
			$this->assertContains( 'Anna, from another request', $titles );
			$this->assertContains( Reason::CHANGED_SINCE, array_column( $result->to_array()['parts'], 'reason' ) );
		} finally {
			$other->close();
			wp_delete_post( $first, true );
			wp_delete_post( $second, true );
			// Committed rows outlive the test's rollback: the change, the revert's own entry, the admin.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE change_id >= %d', \Albert\Database\Tables::change_items(), $change ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id >= %d', \Albert\Database\Tables::changes(), $change ) );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $this->admin );
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
			// phpcs:enable
		}
	}

	/**
	 * A handler is given the field hashes it must find, not a digest.
	 *
	 * @return void
	 */
	public function test_a_handler_gets_the_field_hashes_it_must_find(): void {
		$store   = new \ArrayObject(
			[
				'stock'    => '5',
				'expected' => null,
			]
		);
		$handler = $this->handler( $store );
		$filter  = static fn( $handlers ) => array_merge( (array) $handlers, [ $handler ] );
		add_filter( 'albert/undo/handlers', $filter );

		try {
			$change = $this->record(
				static function () use ( $store ): void {
					Window::recorder()?->capture( Entity::custom( 'acme-stock', 'item-1' ) );
					$store['stock'] = '3';
				}
			);
			$this->revert( 'custom:acme-stock:item-1', [ $change ] );
		} finally {
			remove_filter( 'albert/undo/handlers', $filter );
		}

		$this->assertSame( Recorder::field_hashes( [ 'stock' => '3' ] ), $store['expected'] );
		$this->assertSame( '5', $store['stock'] );
	}

	/**
	 * Named locks are server-wide: another site on the same MySQL server,
	 * reverting a thing with the same key, takes a different lock.
	 *
	 * @return void
	 */
	public function test_another_installs_revert_takes_another_lock(): void {
		global $wpdb;

		$here         = Reverter::lock_name( 'post:5' );
		$prefix       = $wpdb->prefix;
		$wpdb->prefix = 'othersite_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		try {
			$there = Reverter::lock_name( 'post:5' );
		} finally {
			$wpdb->prefix = $prefix; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring.
		}

		$this->assertNotSame( $here, $there );
		$this->assertSame( $here, Reverter::lock_name( 'post:5' ) );
		$this->assertLessThanOrEqual( 64, strlen( $here ), 'GET_LOCK names are at most 64 characters.' );
	}

	/**
	 * Two reverts whose things overlap block each other, whatever else they cover.
	 *
	 * @return void
	 */
	public function test_overlapping_reverts_block_each_other(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		update_option( 'acme_banner', 'old' );
		$change = $this->record(
			static function () use ( $post_id ): void {
				wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Pricing',
					]
				);
				update_option( 'acme_banner', 'new' );
			}
		);

		// Another request reverting only the option holds its lock.
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', Reverter::lock_name( 'option:acme_banner' ) ) ) );

		try {
			$reverter = new Reverter();
			$result   = $reverter->execute( $reverter->plan_changes( [ $change ] ), $this->admin );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', Reverter::lock_name( 'option:acme_banner' ) ) );
			$other->close();
		}

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_changes_busy', $result->get_error_code() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * When a step fails after one that cannot be undone, the result says what
	 * stayed written instead of claiming nothing was.
	 *
	 * @return void
	 */
	public function test_a_step_that_could_not_be_undone_is_reported(): void {
		$term_id = 0;
		$post_id = 0;
		$change  = $this->record(
			static function () use ( &$term_id, &$post_id ): void {
				$term_id = (int) wp_insert_term( 'Made by Claude', 'category' )['term_id'];
				$post_id = (int) wp_insert_post( [ 'post_title' => 'Also by Claude' ] );
			}
		);

		$refuse = static fn() => false;
		add_filter( 'pre_trash_post', $refuse );
		try {
			$reverter = new Reverter();
			$result   = $reverter->execute( $reverter->plan_changes( [ $change ] ), $this->admin );
		} finally {
			remove_filter( 'pre_trash_post', $refuse );
		}

		$this->assertInstanceOf( RevertResult::class, $result );
		$this->assertNull( get_term( $term_id ), 'The term delete went through.' );
		$this->assertSame( RevertPlan::PARTIAL, $result->outcome() );
		$this->assertFalse( $result->verified );
		$this->assertContains( 'albert_changes_put_back_failed', array_column( $result->errors, 'code' ) );
		$this->assertSame( [ "term:{$term_id}" ], $result->differences );
		$this->assertNotSame( 'trash', get_post_status( $post_id ) );
	}

	/**
	 * Bringing back a deleted page needs the right to create, and publish, pages.
	 *
	 * @return void
	 */
	public function test_recreating_a_page_needs_page_capabilities(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About',
			]
		);
		$change  = $this->record( static fn() => wp_delete_post( $page_id, true ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'author' ] ) );
		$this->assertFalse( ( new Reverter() )->plan( "post:{$page_id}", [ $change ] )->can['revert'], 'An author cannot create pages.' );

		wp_set_current_user( $this->admin );
		$this->assertTrue( ( new Reverter() )->plan( "post:{$page_id}", [ $change ] )->can['revert'] );
	}

	/**
	 * With a transaction, the revert commits it.
	 *
	 * @return void
	 */
	public function test_a_transaction_is_committed(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$result = $this->with_transactions( [], fn() => $this->revert( "post:{$post_id}", [ $change ] ) );

		$this->assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->statements );
		$this->assertTrue( $result->verified );
	}

	/**
	 * A commit the database refused is a failed revert, rolled back.
	 *
	 * @return void
	 */
	public function test_a_refused_commit_is_a_failure(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$result = $this->with_transactions( [ 'COMMIT' ], fn() => $this->revert( "post:{$post_id}", [ $change ] ) );

		$this->assertSame( [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], $this->statements );
		$this->assertFalse( $result->verified );
		$this->assertSame( 'albert_changes_commit_failed', $result->errors[0]['code'] );
	}

	/**
	 * After a refused rollback nothing is written back by hand, and what
	 * stayed written is named.
	 *
	 * @return void
	 */
	public function test_a_refused_rollback_writes_nothing_back(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		update_post_meta( $post_id, 'acme_color', 'blue' );
		$change = $this->record(
			static function () use ( $post_id ): void {
				wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Pricing',
					]
				);
				update_post_meta( $post_id, 'acme_color', 'red' );
			}
		);

		$refuse = static fn( $check, $object_id, $meta_key ) => $meta_key === 'acme_color' ? false : $check;
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		try {
			$result = $this->with_transactions( [ 'ROLLBACK' ], fn() => $this->revert( "post:{$post_id}", [ $change ] ) );
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
		}

		$this->assertSame( 'Plans', get_post( $post_id )->post_title, 'Not written back after the rollback failed.' );
		$this->assertContains( 'post:post_title', $result->differences );
		$this->assertContains( 'albert_changes_put_back_failed', array_column( $result->errors, 'code' ) );
	}

	/**
	 * Run a revert as if the database took transactions: the statements are
	 * recorded and answered without reaching MySQL, whose test run is already
	 * inside a transaction of its own.
	 *
	 * @param array<int, string> $refused Statements the database refuses.
	 * @param callable           $run     The revert.
	 *
	 * @return mixed What the revert returned.
	 */
	private function with_transactions( array $refused, callable $run ) {
		global $wpdb;

		$this->statements = [];
		$on               = static fn() => true;
		$intercept        = function ( $query ) use ( $refused ) {
			if ( in_array( $query, [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
				$this->statements[] = $query;
				return in_array( $query, $refused, true ) ? 'SELECT refused FROM nowhere_at_all' : 'SELECT 1';
			}
			return $query;
		};

		add_filter( 'albert/changes/revert_transaction', $on );
		add_filter( 'query', $intercept, 1 );
		$suppress = $wpdb->suppress_errors( true );
		try {
			return $run();
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $intercept, 1 );
			remove_filter( 'albert/changes/revert_transaction', $on );
		}
	}

	/**
	 * Record one assistant call.
	 *
	 * @param callable $work What it does.
	 *
	 * @return int The change.
	 */
	private function record( callable $work ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, 'client-acme', 'Acme' ) );
		$work();

		return (int) Window::close();
	}

	/**
	 * Plan and execute, as the current user.
	 *
	 * @param string          $thing The thing.
	 * @param array<int, int> $ids   The changes.
	 *
	 * @return RevertResult
	 */
	private function revert( string $thing, array $ids ): RevertResult {
		$reverter = new Reverter();
		$result   = $reverter->execute( $reverter->plan( $thing, $ids ), get_current_user_id() );
		$this->assertInstanceOf( RevertResult::class, $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * A handler keeping one value in memory, remembering the hashes it was given.
	 *
	 * @param \ArrayObject<string, mixed> $store The value.
	 *
	 * @return Handler
	 */
	private function handler( \ArrayObject $store ): Handler {
		return new class( $store ) implements Handler, Reverts {

			/**
			 * Build.
			 *
			 * @param \ArrayObject<string, mixed> $store The value.
			 */
			public function __construct( private \ArrayObject $store ) {}

			/**
			 * {@inheritDoc}
			 */
			public function id(): string {
				return 'acme-stock';
			}

			/**
			 * {@inheritDoc}
			 */
			public function tables(): array {
				return [];
			}

			/**
			 * {@inheritDoc}
			 */
			public function derived_tables(): array {
				return [];
			}

			/**
			 * {@inheritDoc}
			 */
			public function claims( Entity $entity ): bool {
				return false;
			}

			/**
			 * {@inheritDoc}
			 */
			public function open( Recorder $recorder ): void {}

			/**
			 * {@inheritDoc}
			 */
			public function close(): void {}

			/**
			 * {@inheritDoc}
			 */
			public function read( string $key ): ?array {
				return [ 'stock' => $this->store['stock'] ];
			}

			/**
			 * {@inheritDoc}
			 */
			public function can_revert( string $key, int $user_id ): bool {
				return true;
			}

			/**
			 * {@inheritDoc}
			 */
			public function restore( string $key, array $before, array $expected_after_hashes ): bool|WP_Error {
				$this->store['expected'] = $expected_after_hashes;
				$this->store['stock']    = (string) $before['stock'];
				return true;
			}
		};
	}
}
