<?php
/**
 * Integration tests for find-changes and revert-change, the chat lane.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\SafeMode\Gate;
use Albert\Tests\TestCase;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * Chat lane tests.
 *
 * @covers \Albert\Abilities\WordPress\Changes\FindChanges
 * @covers \Albert\Abilities\WordPress\Changes\RevertChange
 * @covers \Albert\Abilities\WordPress\Changes\ChangeLane
 */
class ChangesAbilityTest extends TestCase {

	/**
	 * The user the connection runs as.
	 *
	 * @var int
	 */
	private int $user;

	/**
	 * Fresh tables, a connection, every ability on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		Installer::install();
		$this->user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->user );
		delete_option( 'albert_disabled_abilities' );
		update_option( 'albert_abilities_saved', true );
		ConnectionContext::set( 'client-acme' );
	}

	/**
	 * Forget the connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * The assistant finds its own change, previews it with dry_run, and reverts it.
	 *
	 * @return void
	 */
	public function test_an_assistant_reverts_its_own_change(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$found = wp_get_ability( 'albert/find-changes' )->execute( [] );
		$this->assertSame( $change, $found['changes'][0]['change_id'] );
		$this->assertSame( 'back', $found['changes'][0]['revert'] );

		$dry = wp_get_ability( 'albert/revert-change' )->execute(
			[
				'change_id' => $change,
				'dry_run'   => true,
			]
		);
		$this->assertSame( 'back', $dry['outcome'] );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title, 'A dry run writes nothing.' );

		$done = wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );
		$this->assertSame( 'back', $done['outcome'], wp_json_encode( $done ) );
		$this->assertTrue( $done['verified'] );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
	}

	/**
	 * Reverting inside an assistant's tool call is recorded on that call's
	 * entry, saying what it took back.
	 *
	 * @return void
	 */
	public function test_a_revert_from_chat_is_recorded_on_the_call(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/revert-change', $this->user, 'client-acme', 'Acme' ) );
		wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );
		$entry_id = (int) Window::close();

		$entry = ( new \Albert\Undo\Storage\Repository() )->entry( $entry_id );
		$this->assertSame( 'albert/revert-change', $entry['ability_name'] );
		$this->assertSame( $change, json_decode( (string) $entry['effects'], true )['reverts'][0]['change_id'] );
		$this->assertNull( $entry['reason'], 'The revert\'s own bookkeeping is not a write to another table: ' . (string) $entry['other_tables'] );
	}

	/**
	 * Without a change id, the assistant's last change is the one reverted.
	 *
	 * @return void
	 */
	public function test_last_means_its_own_last_change(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Two',
				]
			)
		);
		$this->record( 'client-other', static fn() => update_option( 'acme_other', 'x' ) );
		$this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Three',
				]
			)
		);

		wp_get_ability( 'albert/revert-change' )->execute( [] );

		$this->assertSame( 'Two', get_post( $post_id )->post_title );
	}

	/**
	 * Another connection's change is not this assistant's to revert.
	 *
	 * @return void
	 */
	public function test_another_connections_change_is_refused(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-other',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$result = wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_changes_not_yours', $result->get_error_code() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
		$this->assertSame( [], wp_get_ability( 'albert/find-changes' )->execute( [] )['changes'], 'Nor is it listed.' );
	}

	/**
	 * A dry run names another connection's later change by id and time only.
	 *
	 * @return void
	 */
	public function test_a_dry_run_hides_another_connections_later_change(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$other = self::factory()->user->create( [ 'role' => 'administrator' ] );
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $other, 'client-other', 'Other', null, null, null, 'secret note' ) );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Secret launch',
			]
		);
		Window::close();

		$dry = wp_get_ability( 'albert/revert-change' )->execute(
			[
				'change_id' => $change,
				'dry_run'   => true,
			]
		);

		$this->assertIsArray( $dry );
		$this->assertSame( [ 'id', 'at' ], array_keys( $dry['later'][0] ) );
		$this->assertArrayHasKey( 'actor', $dry['changes'][0], 'Its own change is shown in full.' );
		$this->assertStringNotContainsString( 'secret note', (string) wp_json_encode( $dry ) );
		$this->assertStringNotContainsString( 'client-other', (string) wp_json_encode( $dry ) );
	}

	/**
	 * There is no way to force past a person's edit.
	 *
	 * @return void
	 */
	public function test_an_assistant_cannot_force(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna',
			]
		);

		$forced = wp_get_ability( 'albert/revert-change' )->execute(
			[
				'change_id' => $change,
				'force'     => true,
			]
		);
		$this->assertInstanceOf( WP_Error::class, $forced, 'No force input exists.' );

		$result = wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );
		$this->assertSame( 'stays', $result['outcome'] );
		$this->assertSame( Reason::CHANGED_SINCE, $result['parts'][0]['reason'] );
		$this->assertSame( 'Anna', get_post( $post_id )->post_title );
	}

	/**
	 * Settings are the owner's to revert, from the screen.
	 *
	 * @return void
	 */
	public function test_settings_are_screen_only(): void {
		update_option( 'acme_banner', 'old' );
		$change = $this->record( 'client-acme', static fn() => update_option( 'acme_banner', 'new' ) );

		$result = wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );

		$this->assertSame( Reason::SCREEN_ONLY, $result['parts'][0]['reason'] );
		$this->assertSame( 'new', get_option( 'acme_banner' ) );
	}

	/**
	 * A change the owner approved is the owner's to revert.
	 *
	 * @return void
	 */
	public function test_an_approved_change_is_refused(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			'client-acme',
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			),
			WindowContext::SOURCE_APPROVAL
		);

		$result = wp_get_ability( 'albert/revert-change' )->execute( [ 'change_id' => $change ] );

		$this->assertSame( 'albert_changes_screen_only', $result->get_error_code() );
	}

	/**
	 * Safe mode lets revert-change through by default, and a site can hold it again.
	 *
	 * @return void
	 */
	public function test_revert_change_is_exempt_from_safe_mode_by_default(): void {
		$gate = new Gate();
		$this->assertTrue( $gate->is_exempt( 'albert/revert-change' ) );

		$hold = static fn( $ids ) => array_diff( (array) $ids, [ 'albert/revert-change' ] );
		add_filter( 'albert/safe_mode/exempt_abilities', $hold );
		try {
			$this->assertFalse( $gate->is_exempt( 'albert/revert-change' ) );
		} finally {
			remove_filter( 'albert/safe_mode/exempt_abilities', $hold );
		}
	}

	/**
	 * Record a call made through a connection.
	 *
	 * @param string   $client_id The connection.
	 * @param callable $work      What it does.
	 * @param string   $source    How it was run.
	 *
	 * @return int The change.
	 */
	private function record( string $client_id, callable $work, string $source = WindowContext::SOURCE_MCP ): int {
		Window::open( new WindowContext( $source, 'acme/work', $this->user, $client_id, 'Acme' ) );
		$work();

		return (int) Window::close();
	}
}
