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
