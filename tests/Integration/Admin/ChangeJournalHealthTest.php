<?php
/**
 * Integration tests for the change-history size check.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\ChangeJournalHealth;
use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\Tests\TestCase;
use Albert\Undo\Entity;
use Albert\Undo\Storage\Repository;
use Albert\Undo\WindowContext;
use WPDieException;

/**
 * The Site Health result above and below the threshold, and who may empty the history.
 *
 * @covers \Albert\Admin\ChangeJournalHealth
 * @covers \Albert\Undo\Storage\Repository::size_bytes
 * @covers \Albert\Undo\Storage\Repository::delete_all
 */
class ChangeJournalHealthTest extends TestCase {

	/**
	 * Journal storage.
	 *
	 * @var Repository
	 */
	private Repository $journal;

	/**
	 * Fresh tables with one recorded change.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();

		$this->journal = new Repository();
		$this->journal->delete_all();
		$entry = $this->journal->create_entry( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', 1, 'client-a' ) );
		$this->journal->insert_item( $entry['id'], $entry['run_id'], Entity::option( 'a' ), Repository::encode( [ 'value' => 'x' ] ), 'update', [ 'value' => 'hash' ], 'hook', null );
		$this->journal->finish_entry( $entry['id'], 'recorded', null, [], [], 1, null );
	}

	/**
	 * Clear the request and filters.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_POST    = [];
		$_REQUEST = [];
		remove_all_filters( 'albert/changes/size_notice_bytes' );
		remove_all_filters( 'wp_redirect' );

		parent::tear_down();
	}

	/**
	 * Below the threshold the result is good and offers nothing.
	 *
	 * @return void
	 */
	public function test_below_the_threshold_is_good(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'albert/changes/size_notice_bytes', static fn() => PHP_INT_MAX );

		$result = ( new ChangeJournalHealth() )->run_test();

		$this->assertSame( 'good', $result['status'] );
		$this->assertArrayNotHasKey( 'actions', $result );
	}

	/**
	 * Above it the result recommends emptying, with the form for an administrator.
	 *
	 * @return void
	 */
	public function test_above_the_threshold_recommends_emptying(): void {
		$this->assertGreaterThan( 0, $this->journal->size_bytes() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'albert/changes/size_notice_bytes', static fn() => 1 );

		$result = ( new ChangeJournalHealth() )->run_test();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'value="' . ChangeJournalHealth::ACTION . '"', $result['actions'] );
		$this->assertStringContainsString( 'name="_wpnonce"', $result['actions'] );
		$this->assertStringContainsString( 'required', $result['actions'] );
	}

	/**
	 * Someone who cannot manage options sees the advice, not the action.
	 *
	 * @return void
	 */
	public function test_no_action_without_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		add_filter( 'albert/changes/size_notice_bytes', static fn() => 1 );

		$result = ( new ChangeJournalHealth() )->run_test();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertArrayNotHasKey( 'actions', $result );
	}

	/**
	 * The default threshold is the documented 200 MB.
	 *
	 * @return void
	 */
	public function test_default_threshold(): void {
		$this->assertSame( 200 * MB_IN_BYTES, ChangeJournalHealth::threshold() );
	}

	/**
	 * An editor with a valid nonce is refused.
	 *
	 * @return void
	 */
	public function test_emptying_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertDies( $this->post( wp_create_nonce( ChangeJournalHealth::ACTION ) ) );
		$this->assertSame( 1, $this->count_entries() );
	}

	/**
	 * An administrator without a valid nonce is refused.
	 *
	 * @return void
	 */
	public function test_emptying_needs_a_nonce(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertDies( $this->post( 'not-a-nonce' ) );
		$this->assertSame( 1, $this->count_entries() );
	}

	/**
	 * Without the confirmation ticked nothing is emptied.
	 *
	 * @return void
	 */
	public function test_emptying_needs_the_confirmation(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->assertDies( $this->post( wp_create_nonce( ChangeJournalHealth::ACTION ), false ) );
		$this->assertSame( 1, $this->count_entries() );
	}

	/**
	 * An administrator with the nonce and confirmation empties the history.
	 *
	 * @return void
	 */
	public function test_an_administrator_empties_the_history(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$outcome = $this->post( wp_create_nonce( ChangeJournalHealth::ACTION ) );

		$this->assertStringContainsString( ChangeJournalHealth::DONE_ARG . '=1', $outcome );
		$this->assertSame( 0, $this->count_entries() );
		$this->assertSame( 0, $this->count_items() );
	}

	/**
	 * Post to the handler; return the redirect URL, or `died` when it stopped.
	 *
	 * @param string $nonce   The nonce sent.
	 * @param bool   $confirm Whether the box is ticked.
	 *
	 * @return string
	 */
	private function post( string $nonce, bool $confirm = true ): string {
		$_POST    = array_filter(
			[
				'action'   => ChangeJournalHealth::ACTION,
				'_wpnonce' => $nonce,
				'confirm'  => $confirm ? '1' : null,
			]
		);
		$_REQUEST = $_POST;

		add_filter(
			'wp_redirect',
			static function ( $location ): void {
				throw new \RuntimeException( 'redirect:' . $location );
			}
		);

		try {
			( new ChangeJournalHealth() )->handle_empty();
		} catch ( WPDieException $e ) {
			return 'died';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}

		return '';
	}

	/**
	 * Assert the handler stopped without doing anything.
	 *
	 * @param string $outcome What {@see self::post()} returned.
	 *
	 * @return void
	 */
	private function assertDies( string $outcome ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Reads as a PHPUnit assertion.
		$this->assertSame( 'died', $outcome );
	}

	/**
	 * Entries in the journal.
	 *
	 * @return int
	 */
	private function count_entries(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Tables::changes() ) );
	}

	/**
	 * Items in the journal.
	 *
	 * @return int
	 */
	private function count_items(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Tables::change_items() ) );
	}
}
