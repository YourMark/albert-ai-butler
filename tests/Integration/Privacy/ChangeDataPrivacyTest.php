<?php
/**
 * Integration tests for the change journal in WordPress's privacy tools.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Privacy;

use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Privacy\ChangeDataPrivacy;
use Albert\Tests\TestCase;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;

/**
 * Exporter and eraser, run through core's own registration.
 *
 * @covers \Albert\Privacy\ChangeDataPrivacy
 * @covers \Albert\Undo\Storage\Repository::erase_thing
 * @covers \Albert\Undo\Storage\Repository::forget_notes
 */
class ChangeDataPrivacyTest extends TestCase {

	/**
	 * The person whose data is asked for.
	 *
	 * @var \WP_User
	 */
	private \WP_User $person;

	/**
	 * Fresh tables, the hooks registered, and one change of each kind.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		( new ChangeDataPrivacy() )->register_hooks();

		$this->person = get_userdata(
			self::factory()->user->create(
				[
					'role'         => 'administrator',
					'user_email'   => 'sam@example.com',
					'display_name' => 'Sam Taylor',
				]
			)
		);
		wp_set_current_user( $this->person->ID );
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
	 * Core lists both tools under Albert's key.
	 *
	 * @return void
	 */
	public function test_core_lists_the_exporter_and_eraser(): void {
		$this->assertArrayHasKey( ChangeDataPrivacy::KEY, apply_filters( 'wp_privacy_personal_data_exporters', [] ) );
		$this->assertArrayHasKey( ChangeDataPrivacy::KEY, apply_filters( 'wp_privacy_personal_data_erasers', [] ) );
	}

	/**
	 * The export holds the person's connections' changes with the note, and
	 * the earlier version of their account.
	 *
	 * @return void
	 */
	public function test_the_export_holds_changes_and_account_versions(): void {
		$this->rename_self( 'Sam T.' );

		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', [] )[ ChangeDataPrivacy::KEY ];
		$export   = call_user_func( $exporter['callback'], 'sam@example.com', 1 );

		$this->assertTrue( $export['done'] );
		$groups = array_column( $export['data'], 'group_id' );
		$this->assertContains( 'albert-changes', $groups );
		$this->assertContains( 'albert-change-account', $groups );

		$values = array_merge( ...array_map( static fn( $item ) => array_column( $item['data'], 'value' ), $export['data'] ) );
		$this->assertContains( 'Fixing your name', $values );
		$this->assertContains( 'Sam Taylor', $values );
		$this->assertContains( 'Sam T.', $values, 'The value after the change is exported too, as the eraser clears it.' );
	}

	/**
	 * An unknown address exports nothing.
	 *
	 * @return void
	 */
	public function test_an_unknown_address_exports_nothing(): void {
		$export = ( new ChangeDataPrivacy() )->export( 'nobody@example.com' );

		$this->assertSame( [], $export['data'] );
		$this->assertTrue( $export['done'] );
	}

	/**
	 * Erasing drops the account's earlier versions and the notes; a revert
	 * then says the data was erased.
	 *
	 * @return void
	 */
	public function test_erasing_drops_account_versions_and_notes(): void {
		global $wpdb;

		$change = $this->rename_self( 'Sam T.' );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', [] )[ ChangeDataPrivacy::KEY ];
		$result = call_user_func( $eraser['callback'], 'sam@example.com', 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertNotEmpty( $result['messages'] );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the journal's own rows.
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT note FROM %i WHERE id = %d', Tables::changes(), $change ) ) );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE change_id = %d AND before_image IS NOT NULL', Tables::change_items(), $change ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$plan = ( new Reverter() )->plan( 'user:' . $this->person->ID, [ $change ] );
		$this->assertSame( 'erased', $plan->parts[0]['reason'] );

		$export = ( new ChangeDataPrivacy() )->export( 'sam@example.com' );
		$this->assertNotContains( 'albert-change-account', array_column( $export['data'], 'group_id' ) );
	}

	/**
	 * Record an assistant changing the person's own display name.
	 *
	 * @param string $name The new name.
	 *
	 * @return int The change.
	 */
	private function rename_self( string $name ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-user', $this->person->ID, 'client-sam', 'Claude', null, null, null, 'Fixing your name' ) );
		wp_update_user(
			[
				'ID'           => $this->person->ID,
				'display_name' => $name,
			]
		);

		return (int) Window::close();
	}
}
