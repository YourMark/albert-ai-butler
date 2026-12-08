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
use Albert\Undo\ChangeQuery;
use Albert\Undo\History;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Storage\Repository;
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
	 * A commenter without an account is found by address: the export holds
	 * the kept version of their comment, and erasing clears it with its hashes.
	 *
	 * @return void
	 */
	public function test_a_commenters_kept_comment_is_exported_and_erased(): void {
		global $wpdb;

		$comment_id = self::factory()->comment->create(
			[
				'comment_post_ID'      => self::factory()->post->create(),
				'comment_author'       => 'Jane Visitor',
				'comment_author_email' => 'jane.visitor@example.com',
				'comment_content'      => 'My phone is 0612345678',
				'comment_approved'     => '1',
			]
		);

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->person->ID, 'client-sam', 'Claude' ) );
		wp_update_comment(
			[
				'comment_ID'      => $comment_id,
				'comment_content' => 'Edited by the assistant',
			]
		);
		$change = (int) Window::close();

		$export = ( new ChangeDataPrivacy() )->export( 'jane.visitor@example.com' );
		$values = array_merge( ...array_map( static fn( $item ) => array_column( $item['data'], 'value' ), $export['data'] ) );
		$this->assertContains( 'My phone is 0612345678', $values );

		$erase = ( new ChangeDataPrivacy() )->erase( 'jane.visitor@example.com' );
		$this->assertTrue( $erase['items_removed'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the journal's own rows.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT before_image, after_hashes FROM %i WHERE change_id = %d AND entity_type = 'comment'", Tables::change_items(), $change ), ARRAY_A );
		$this->assertNull( $row['before_image'] );
		$this->assertNull( $row['after_hashes'] );
	}

	/**
	 * Add-ons' entry data is exported with the change and erased with the notes.
	 *
	 * @return void
	 */
	public function test_entry_data_is_exported_and_erased(): void {
		global $wpdb;

		$meta = static fn() => [ 'acme/session_label' => 'Sam at the office' ];
		add_filter( 'albert/changes/entry_meta', $meta );
		try {
			$change = $this->rename_self( 'Sam T.' );
		} finally {
			remove_filter( 'albert/changes/entry_meta', $meta );
		}

		$export = ( new ChangeDataPrivacy() )->export( 'sam@example.com' );
		$this->assertStringContainsString( 'Sam at the office', (string) wp_json_encode( $export['data'] ) );

		( new ChangeDataPrivacy() )->erase( 'sam@example.com' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the journal's own rows.
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT meta FROM %i WHERE id = %d', Tables::changes(), $change ) ) );
	}

	/**
	 * An account an assistant deletes can never come back, so its kept
	 * versions are erased once the call is recorded; the change stays listed.
	 *
	 * @return void
	 */
	public function test_an_account_deleted_in_a_call_is_not_kept(): void {
		$gone = self::factory()->user->create(
			[
				'role'       => 'subscriber',
				'user_email' => 'gone@example.test',
			]
		);
		update_user_meta( $gone, 'acme_phone', '555-0100' );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/delete-user', $this->person->ID, 'client-sam', 'Claude' ) );
		self::delete_user( $gone );
		$change = (int) Window::close();
		$this->assertNotSame( [], $this->kept_with( $change, '555-0100' ), 'Written as the call closes.' );
		Window::announce();

		$this->assertGreaterThan( 0, $change );
		$this->assertSame( [], $this->kept_with( $change, 'gone@example.test' ) );
		$this->assertSame( [], $this->kept_with( $change, '555-0100' ) );

		$listed = array_column( ( new History() )->things( new ChangeQuery() )['things'], 'label', 'key' );
		$this->assertSame( 'A deleted account', $listed[ "user:{$gone}" ] ?? null, 'Named in words, not by its key.' );
	}

	/**
	 * The erase also runs at shutdown, so a call whose recording failed, and
	 * so is never announced, does not leave the account's earlier versions.
	 *
	 * @return void
	 */
	public function test_an_account_deleted_in_a_call_is_erased_at_shutdown_too(): void {
		$privacy = new ChangeDataPrivacy();
		$gone    = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/delete-user', $this->person->ID, 'client-sam', 'Claude' ) );
		self::delete_user( $gone );
		$privacy->forget_account( $gone );
		Window::close();

		$this->assertNotFalse( has_action( 'shutdown', [ $privacy, 'forget_departed' ] ) );
	}

	/**
	 * An account deleted later, outside any call, takes its kept versions with it.
	 *
	 * @return void
	 */
	public function test_an_account_deleted_later_takes_its_versions(): void {
		$gone = self::factory()->user->create(
			[
				'role'         => 'subscriber',
				'user_email'   => 'later@example.test',
				'display_name' => 'Old Name',
			]
		);

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-user', $this->person->ID, 'client-sam', 'Claude' ) );
		wp_update_user(
			[
				'ID'           => $gone,
				'display_name' => 'New Name',
			]
		);
		$change = (int) Window::close();
		$this->assertNotSame( [], $this->kept_with( $change, 'later@example.test' ), 'Kept while the account exists.' );

		self::delete_user( $gone );

		$this->assertSame( [], $this->kept_with( $change, 'later@example.test' ) );
	}

	/**
	 * Items of a change whose kept version holds a value.
	 *
	 * @param int    $change The change.
	 * @param string $value  The value.
	 *
	 * @return array<int, int> Item ids.
	 */
	private function kept_with( int $change, string $value ): array {
		$found = [];
		foreach ( ( new Repository() )->items( $change ) as $item ) {
			if ( str_contains( (string) wp_json_encode( $item['before'] ), $value ) ) {
				$found[] = (int) $item['id'];
			}
		}

		return $found;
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
