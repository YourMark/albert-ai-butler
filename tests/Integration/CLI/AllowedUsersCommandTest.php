<?php
/**
 * Integration tests for `wp albert allowed-users`.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\CLI;

require_once dirname( __DIR__, 3 ) . '/tests-fakes/wp-cli.php';

use Albert\CLI\AllowedUsersCommand;
use Albert\CLI\Commands;
use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\AllowedUsers;
use Albert\Tests\TestCase;
use RuntimeException;
use WP_CLI;
use WP_CLI\Formatter;

/**
 * Smoke tests; AllowedUsersTest covers the list itself.
 *
 * @covers \Albert\CLI\AllowedUsersCommand
 */
class AllowedUsersCommandTest extends TestCase {

	/**
	 * A clean list and output.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		delete_option( AllowedUsers::OPTION );
		WP_CLI::$output   = [];
		WP_CLI::$commands = [];
		WP_CLI::$deferred = [];
		Formatter::$items = [];
	}

	/**
	 * `wp albert allowed-users` exists once registered: WP-CLI drops a subcommand whose parent is missing.
	 *
	 * @return void
	 */
	public function test_the_command_is_registered(): void {
		$this->assertFalse( WP_CLI::add_command( 'albert allowed-users', AllowedUsersCommand::class ) );
		$this->assertNotContains( 'albert allowed-users', WP_CLI::$commands );

		WP_CLI::$deferred = [];
		Commands::add_commands();

		$this->assertContains( 'albert allowed-users', WP_CLI::$commands );
		$this->assertSame( [], WP_CLI::$deferred );
	}

	/**
	 * `--format=ids` gets bare IDs, which is what Formatter prints for that format.
	 *
	 * @return void
	 */
	public function test_ids_format_lists_bare_ids(): void {
		$jan = self::factory()->user->create( [ 'role' => 'editor' ] );
		AllowedUsers::add( $jan );

		( new AllowedUsersCommand() )->list_( [], [ 'format' => 'ids' ] );

		$this->assertSame( [ $jan ], Formatter::$items );
	}

	/**
	 * Adding someone whose invitation expired restarts it, as sending a setup link does.
	 *
	 * @return void
	 */
	public function test_add_restarts_an_expired_invitation(): void {
		$jan = self::factory()->user->create(
			[
				'user_login' => 'jan',
				'role'       => 'editor',
			]
		);
		update_option(
			AllowedUsers::OPTION,
			[
				$jan => [
					'added_at'      => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ),
					'authorised_at' => null,
					'expires_at'    => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				],
			]
		);

		( new AllowedUsersCommand() )->add( [ 'jan' ] );

		$this->assertTrue( AllowedUsers::is_allowed( $jan ) );
		$this->assertGreaterThan( time(), AllowedUsers::expires_at( $jan ) );
		$this->assertSame( [], array_filter( WP_CLI::$output, static fn( $line ) => $line[0] === 'warning' ) );
		$this->assertSame( [ 'success', 'Added 1 of 1.' ], end( WP_CLI::$output ) );
	}

	/**
	 * Remove takes the ID of someone listed whose account is gone, next to a login.
	 *
	 * @return void
	 */
	public function test_remove_takes_the_id_of_a_deleted_user(): void {
		$jan  = self::factory()->user->create( [ 'user_login' => 'jan' ] );
		$gone = $jan + 1000;
		AllowedUsers::add( $jan );
		update_option( AllowedUsers::OPTION, get_option( AllowedUsers::OPTION ) + [ $gone => [] ] );

		( new AllowedUsersCommand() )->remove( [ (string) $gone, 'jan' ] );

		$this->assertSame( [], AllowedUsers::ids() );
		$this->assertSame( [ 'success', 'Removed 2 of 2.' ], end( WP_CLI::$output ) );
	}

	/**
	 * Only a plain number is read as a deleted user's ID, so `1e3` or `1000.5` is not cast to one.
	 *
	 * @return void
	 */
	public function test_remove_reads_only_digits_as_a_deleted_users_id(): void {
		$gone = self::factory()->user->create() + 1000;
		update_option( AllowedUsers::OPTION, [ $gone => [] ] );

		foreach ( [ $gone . '.5', ' ' . $gone ] as $arg ) {
			try {
				( new AllowedUsersCommand() )->remove( [ $arg ] );
				$this->fail( "Expected {$arg} not to be read as an ID." );
			} catch ( RuntimeException $e ) {
				$this->assertSame( [ $gone ], AllowedUsers::ids() );
			}
		}
	}

	/**
	 * A refused save on add or remove errors, so the command exits non-zero.
	 *
	 * @return void
	 */
	public function test_a_refused_save_errors(): void {
		$command = new AllowedUsersCommand();
		$jan     = self::factory()->user->create(
			[
				'user_login' => 'jan',
				'role'       => 'editor',
			]
		);
		$refuse  = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_' . AllowedUsers::OPTION, $refuse, 10, 2 );

		try {
			$command->add( [ 'jan' ] );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Added 0 of 1; 1 could not be saved.', $e->getMessage() );
		}

		remove_filter( 'pre_update_option_' . AllowedUsers::OPTION, $refuse, 10 );
		AllowedUsers::add( $jan );
		add_filter( 'pre_update_option_' . AllowedUsers::OPTION, $refuse, 10, 2 );

		try {
			$command->remove( [ 'jan' ] );
			$this->fail( 'Expected an error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Removed 0 of 1; 1 could not be saved.', $e->getMessage() );
		}

		$this->assertSame( [ $jan ], AllowedUsers::ids() );
	}

	/**
	 * Add takes several users; an unknown user, or one a site's filter leaves out, changes nothing; list shows status.
	 *
	 * @return void
	 */
	public function test_add_and_list(): void {
		$command = new AllowedUsersCommand();
		$jan     = self::factory()->user->create(
			[
				'user_login' => 'jan',
				'role'       => 'editor',
			]
		);
		$maria   = self::factory()->user->create(
			[
				'user_email' => 'maria@example.test',
				'role'       => 'author',
			]
		);
		self::factory()->user->create(
			[
				'user_login' => 'sub',
				'role'       => 'subscriber',
			]
		);

		$narrow = static fn(): string => 'edit_posts';
		add_filter( 'albert/connections/allowed_user_capability', $narrow );

		foreach ( [ [ 'jan', 'nobody' ], [ 'jan', 'sub' ] ] as $users ) {
			try {
				$command->add( $users );
				$this->fail( 'Expected an error.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( [], AllowedUsers::ids() );
			}
		}

		remove_filter( 'albert/connections/allowed_user_capability', $narrow );

		$command->add( [ 'jan', 'maria@example.test', (string) $jan ] );
		AllowedUsers::mark_authorised( $maria );

		$this->assertSame( [ 'success', 'Added 2 of 2.' ], end( WP_CLI::$output ) );

		$command->add( [ 'jan' ] );

		$this->assertSame( [ 'success', 'Added 0 of 1.' ], end( WP_CLI::$output ) );

		$command->list_( [], [] );

		$rows = array_column( Formatter::$items, null, 'ID' );
		$this->assertSame( 'invited', $rows[ $jan ]['status'] );
		$this->assertSame( (string) wp_date( 'Y-m-d H:i', (int) AllowedUsers::expires_at( $jan ) ), $rows[ $jan ]['expires'] );
		$this->assertSame( 'authorised', $rows[ $maria ]['status'] );
	}

	/**
	 * Someone who cannot edit content can be added.
	 *
	 * @return void
	 */
	public function test_add_takes_a_user_who_cannot_edit_content(): void {
		add_role( 'albert_reader', 'Reader', [ 'read' => true ] );
		$reader = self::factory()->user->create(
			[
				'user_login' => 'reader',
				'role'       => 'albert_reader',
			]
		);

		( new AllowedUsersCommand() )->add( [ 'reader' ] );
		remove_role( 'albert_reader' );

		$this->assertSame( [ $reader ], AllowedUsers::ids() );
	}

	/**
	 * On a network, someone from another site is refused with the reason, also where a capability is asked.
	 *
	 * @return void
	 */
	public function test_add_refuses_someone_from_another_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}

		$stranger = self::factory()->user->create( [ 'user_login' => 'stranger' ] );
		remove_user_from_blog( $stranger );

		foreach ( [ '', 'edit_posts' ] as $capability ) {
			$narrow = static fn(): string => $capability;
			add_filter( 'albert/connections/allowed_user_capability', $narrow );

			try {
				( new AllowedUsersCommand() )->add( [ 'stranger' ] );
				$this->fail( 'Expected an error.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'is not a user of this site', $e->getMessage() );
			}
			remove_filter( 'albert/connections/allowed_user_capability', $narrow );
		}

		$this->assertSame( [], AllowedUsers::ids() );
	}

	/**
	 * Remove takes the person off the list and revokes their tokens.
	 *
	 * @return void
	 */
	public function test_remove_revokes_their_tokens(): void {
		global $wpdb;

		$jan   = self::factory()->user->create( [ 'user_login' => 'jan' ] );
		$table = Tables::oauth()['access_tokens'];
		self::factory()->user->create( [ 'user_login' => 'maria' ] );
		AllowedUsers::add( $jan );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Test fixture.
		$wpdb->insert(
			$table,
			[
				'token_id'   => 'tok_' . wp_generate_password( 12, false ),
				'client_id'  => 'client-a',
				'user_id'    => $jan,
				'scopes'     => '[]',
				'revoked'    => 0,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			]
		);

		( new AllowedUsersCommand() )->remove( [ 'jan', 'maria' ] );

		$this->assertSame( [], AllowedUsers::ids() );
		$this->assertContains( [ 'warning', 'maria (ID ' . get_user_by( 'login', 'maria' )->ID . ') is not on the list. Any assistants they connected were signed out.' ], WP_CLI::$output );
		$this->assertSame( [ 'success', 'Removed 1 of 2.' ], end( WP_CLI::$output ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		$live = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND revoked = 0', $table, $jan ) );
		$this->assertSame( 0, $live );
	}
}
