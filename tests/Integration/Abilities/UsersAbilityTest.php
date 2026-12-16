<?php
/**
 * Parameter-level integration tests for User abilities.
 *
 * Verifies that every input parameter on FindUsers, ViewUser, CreateUser,
 * UpdateUser, and DeleteUser actually works as documented.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Users\Create as CreateUser;
use Albert\Abilities\WordPress\Users\Delete as DeleteUser;
use Albert\Abilities\WordPress\Users\FindUsers;
use Albert\Abilities\WordPress\Users\Update as UpdateUser;
use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Users ability parameter tests.
 *
 * @since 1.1.0
 */
class UsersAbilityTest extends TestCase {

	/**
	 * Run as administrator with all abilities enabled.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::create_full_administrator() );
		delete_option( 'albert_disabled_abilities' );
		update_option( 'albert_abilities_saved', true );

		// These are ability-behaviour tests, not privacy tests: turn privacy mode
		// off so the raw field values can be asserted. Default (anonymised) output
		// is covered by the Albert\Privacy unit tests and by a dedicated case below.
		update_option( 'albert_privacy_mode', 'off' );
	}

	// ─── FindUsers ──────────────────────────────────────────────────

	/**
	 * Search parameter filters users by name or email.
	 *
	 * @return void
	 */
	public function test_find_users_search(): void {
		self::factory()->user->create(
			[
				'user_login' => 'findme_unique',
				'user_email' => 'findme@albert.test',
			]
		);
		self::factory()->user->create(
			[
				'user_login' => 'someone_else',
				'user_email' => 'else@albert.test',
			]
		);

		$result = ( new FindUsers() )->execute( [ 'search' => 'findme_unique' ] );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 'findme_unique', $result['users'][0]['username'] );
	}

	/**
	 * Role parameter filters users by role.
	 *
	 * @return void
	 */
	public function test_find_users_role_filter(): void {
		self::factory()->user->create( [ 'role' => 'editor' ] );
		self::factory()->user->create( [ 'role' => 'subscriber' ] );
		self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$result = ( new FindUsers() )->execute( [ 'role' => 'subscriber' ] );

		$this->assertIsArray( $result );

		// The role filter should only return the 2 subscribers, not the editor.
		$this->assertSame( 2, $result['total'] );
	}

	/**
	 * Pagination works correctly.
	 *
	 * @return void
	 */
	public function test_find_users_pagination(): void {
		self::factory()->user->create_many( 5, [ 'role' => 'subscriber' ] );

		$page1 = ( new FindUsers() )->execute(
			[
				'per_page' => 2,
				'page'     => 1,
			]
		);
		$page2 = ( new FindUsers() )->execute(
			[
				'per_page' => 2,
				'page'     => 2,
			]
		);

		$this->assertCount( 2, $page1['users'] );
		$this->assertCount( 2, $page2['users'] );
		$this->assertNotSame( $page1['users'][0]['id'], $page2['users'][0]['id'] );
	}

	/**
	 * Email, roles and the login come back: the request runs in the edit context.
	 *
	 * @return void
	 */
	public function test_find_users_returns_email_roles_and_login(): void {
		$user_id = self::factory()->user->create(
			[
				'user_login'    => 'login_differs',
				'user_nicename' => 'nice-slug',
				'user_email'    => 'differs@albert.test',
				'role'          => 'editor',
			]
		);

		$result = ( new FindUsers() )->execute( [ 'search' => 'differs@albert.test' ] );

		$this->assertIsArray( $result );
		$this->assertSame( $user_id, $result['users'][0]['id'] );
		$this->assertSame( 'login_differs', $result['users'][0]['username'] );
		$this->assertSame( 'differs@albert.test', $result['users'][0]['email'] );
		$this->assertSame( [ 'editor' ], $result['users'][0]['roles'] );
	}

	/**
	 * Someone who may list users but not edit them all sees everyone, with details only of who they may edit.
	 *
	 * A site administrator on a network is such a user, and so is a shop manager.
	 *
	 * @return void
	 */
	public function test_find_users_lists_people_the_caller_may_not_edit(): void {
		add_role(
			'albert_lister',
			'Lister',
			[
				'read'       => true,
				'list_users' => true,
			]
		);
		$editor = self::factory()->user->create(
			[
				'user_login'    => 'thecolleague',
				'user_nicename' => 'another-slug',
				'display_name'  => 'Jo Colleague',
				'user_email'    => 'colleague@albert.test',
				'role'          => 'editor',
			]
		);
		$roles  = is_multisite() ? [ 'albert_lister', 'administrator' ] : [ 'albert_lister' ];

		try {
			foreach ( $roles as $role ) {
				$caller = self::factory()->user->create( [ 'role' => $role ] );
				wp_set_current_user( $caller );

				$result = ( new FindUsers() )->execute( [ 'id' => $editor ] );
				$this->assertSame( 1, $result['total'], $role );
				$this->assertSame( [ $editor ], array_column( $result['users'], 'id' ), $role );
				$this->assertSame( '', $result['users'][0]['username'], 'Not the login, nor the slug made of it.' );
				$this->assertSame( '', $result['users'][0]['email'] );
				$this->assertSame( [], $result['users'][0]['roles'] );

				// Both on one page: their own details stay.
				$rows = array_column( ( new FindUsers() )->execute( [ 'per_page' => 100 ] )['users'], null, 'id' );
				$this->assertSame( [ $role ], $rows[ $caller ]['roles'] );
				$this->assertSame( '', $rows[ $editor ]['email'] );

				$found = ( new FindUsers() )->execute( [ 'search' => 'Jo Colleague' ] );
				$this->assertSame( [ $editor ], array_column( $found['users'], 'id' ) );

				foreach ( [ 'thecolleague', 'another-slug', 'colleague@albert.test', 'colleague@' ] as $secret ) {
					$guess = ( new FindUsers() )->execute( [ 'search' => $secret ] );
					$this->assertSame( 0, $guess['total'], "A search for {$secret} would confirm what is withheld." );
					$this->assertNotEmpty( $guess['notice'] );
				}
			}
		} finally {
			remove_role( 'albert_lister' );
		}
	}

	/**
	 * A site that hides the email from REST hides it here too.
	 *
	 * @return void
	 */
	public function test_find_users_follows_the_rest_filter_on_a_user(): void {
		$user_id = self::factory()->user->create( [ 'user_email' => 'hidden@albert.test' ] );
		$hide    = static function ( \WP_REST_Response $response ): \WP_REST_Response {
			$data = $response->get_data();
			unset( $data['email'] );
			$response->set_data( $data );
			return $response;
		};

		add_filter( 'rest_prepare_user', $hide );
		$result = ( new FindUsers() )->execute( [ 'id' => $user_id ] );
		remove_filter( 'rest_prepare_user', $hide );

		$this->assertSame( '', $result['users'][0]['email'] );
		$this->assertSame( [ 'subscriber' ], $result['users'][0]['roles'] );
	}

	/**
	 * A site administrator on a network may not create, change or delete users, and hears so.
	 *
	 * @return void
	 */
	public function test_a_site_administrator_on_a_network_may_not_manage_users(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}

		$other = self::factory()->user->create();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		foreach ( [ new CreateUser(), new UpdateUser(), new DeleteUser() ] as $ability ) {
			$this->assertWPError( $ability->check_permission(), $ability::class );
		}
		$this->assertWPError(
			( new UpdateUser() )->execute(
				[
					'id'         => $other,
					'first_name' => 'Changed',
				]
			)
		);
		$this->assertSame( '', get_userdata( $other )->first_name );
	}

	/**
	 * With `id`, the one user comes back as a one-item list.
	 *
	 * @return void
	 */
	public function test_find_users_by_id_returns_one_user(): void {
		self::factory()->user->create();
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'the_one',
				'user_email' => 'one@albert.test',
			]
		);

		$result = ( new FindUsers() )->execute( [ 'id' => $user_id ] );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['total'] );
		$this->assertCount( 1, $result['users'] );
		$this->assertSame( $user_id, $result['users'][0]['id'] );
		$this->assertSame( 'the_one', $result['users'][0]['username'] );
		$this->assertSame( 'one@albert.test', $result['users'][0]['email'] );
	}

	/**
	 * An `id` below 1 is refused rather than dropped.
	 *
	 * @return void
	 */
	public function test_find_users_refuses_an_invalid_id(): void {
		$ability = wp_get_ability( 'albert/find-users' );
		$this->assertNotNull( $ability );

		$result = $ability->execute( [ 'id' => -5 ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}

	/**
	 * Privacy mode still masks the email and login.
	 *
	 * @return void
	 */
	public function test_find_users_anonymises_with_privacy_mode_on(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'private_login',
				'user_email' => 'private@albert.test',
			]
		);

		ConnectionContext::set( 'client-1' );
		try {
			$result = wp_get_ability( 'albert/find-users' )->execute( [ 'id' => $user_id ] );
		} finally {
			ConnectionContext::reset();
		}

		$this->assertIsArray( $result );
		$this->assertNotSame( 'private@albert.test', $result['users'][0]['email'] );
		$this->assertNotSame( 'private_login', $result['users'][0]['username'] );
	}

	// ─── ViewUser ───────────────────────────────────────────────────

	/**
	 * ViewUser returns all expected fields.
	 *
	 * @return void
	 */
	public function test_view_user_returns_all_fields(): void {
		$user_id = self::factory()->user->create(
			[
				'user_login'  => 'viewme_user',
				'user_email'  => 'viewme@albert.test',
				'first_name'  => 'View',
				'last_name'   => 'Me',
				'role'        => 'editor',
				'user_url'    => 'https://example.com',
				'description' => 'Test bio',
			]
		);

		$result = ( new ViewUser() )->execute( [ 'id' => $user_id ] );

		$this->assertIsArray( $result );
		$this->assertSame( $user_id, $result['user']['id'] );
		$this->assertSame( 'viewme_user', $result['user']['username'] );
		$this->assertSame( 'viewme@albert.test', $result['user']['email'] );
		$this->assertSame( 'View', $result['user']['first_name'] );
		$this->assertSame( 'Me', $result['user']['last_name'] );
		$this->assertContains( 'editor', $result['user']['roles'] );
		$this->assertSame( 'https://example.com', $result['user']['url'] );
		$this->assertSame( 'Test bio', $result['user']['description'] );
	}

	/**
	 * An assistant's call to ViewUser is anonymised under Balanced, through core's execution path.
	 *
	 * @return void
	 */
	public function test_view_user_anonymises_by_default(): void {
		update_option( 'albert_privacy_mode', 'balanced' );

		$user_id = self::factory()->user->create(
			[
				'user_login'  => 'maskeduser',
				'user_email'  => 'masked@albert.test',
				'first_name'  => 'Mask',
				'last_name'   => 'Ed',
				'user_url'    => 'https://maskeduser.example',
				'description' => 'A personal bio that must not reach the LLM.',
			]
		);

		ConnectionContext::set( 'client-1' );
		try {
			$result = wp_get_ability( 'albert/view-user' )->execute( [ 'id' => $user_id ] );
		} finally {
			ConnectionContext::reset();
		}

		$this->assertIsArray( $result );
		$this->assertNotSame( 'masked@albert.test', $result['user']['email'] );
		$this->assertStringContainsString( '***', $result['user']['email'] );

		// Previously-leaked account fields are now masked, not raw.
		$this->assertSame( 'User #' . $user_id, $result['user']['username'] );
		$this->assertNotSame( 'https://maskeduser.example', $result['user']['url'] );
		$this->assertSame( '', $result['user']['url'] );
		$this->assertNotSame( 'A personal bio that must not reach the LLM.', $result['user']['description'] );
		$this->assertSame( '[redacted]', $result['user']['description'] );
	}

	/**
	 * ViewUser returns error for non-existent user.
	 *
	 * @return void
	 */
	public function test_view_user_not_found(): void {
		$result = ( new ViewUser() )->execute( [ 'id' => 99999 ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'user_not_found', $result->get_error_code() );
	}

	// ─── CreateUser ─────────────────────────────────────────────────

	/**
	 * CreateUser with all optional parameters.
	 *
	 * @return void
	 */
	public function test_create_user_with_all_params(): void {
		$result = ( new CreateUser() )->execute(
			[
				'username'    => 'fulluser',
				'email'       => 'fulluser@albert.test',
				'first_name'  => 'Full',
				'last_name'   => 'User',
				'roles'       => [ 'editor' ],
				'url'         => 'https://fulluser.test',
				'description' => 'Full user bio',
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'fulluser', $result['username'] );
		$this->assertSame( 'fulluser@albert.test', $result['email'] );
		$this->assertContains( 'editor', $result['roles'] );

		$user = get_userdata( $result['id'] );
		$this->assertSame( 'Full', $user->first_name );
		$this->assertSame( 'User', $user->last_name );
		$this->assertSame( 'https://fulluser.test', $user->user_url );
		$this->assertSame( 'Full user bio', $user->description );
	}

	/**
	 * CreateUser defaults to subscriber role.
	 *
	 * @return void
	 */
	public function test_create_user_defaults_to_subscriber(): void {
		$result = ( new CreateUser() )->execute(
			[
				'username' => 'defaultrole',
				'email'    => 'defaultrole@albert.test',
			]
		);

		$this->assertIsArray( $result );
		$user = get_userdata( $result['id'] );
		$this->assertContains( 'subscriber', $user->roles );
	}

	/**
	 * CreateUser returns edit_url.
	 *
	 * @return void
	 */
	public function test_create_user_returns_edit_url(): void {
		$result = ( new CreateUser() )->execute(
			[
				'username' => 'editurluser',
				'email'    => 'editurl@albert.test',
			]
		);

		$this->assertIsArray( $result );
		$this->assertStringContainsString( 'user-edit.php', $result['edit_url'] );
	}

	/**
	 * CreateUser does not accept a password from the caller.
	 *
	 * The schema is the contract an assistant reads, so the absence has to be
	 * asserted there, not only in behaviour.
	 *
	 * @return void
	 */
	public function test_create_user_does_not_accept_a_password(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'wp_get_ability() not available.' );
		}

		$ability = wp_get_ability( 'albert/create-user' );

		if ( ! $ability ) {
			$this->markTestSkipped( 'albert/create-user is not registered.' );
		}

		$schema = $ability->get_input_schema();

		$this->assertArrayNotHasKey( 'password', $schema['properties'] );
		$this->assertNotContains( 'password', $schema['required'] ?? [] );
	}

	/**
	 * CreateUser emails WordPress's own set-password link and never returns it.
	 *
	 * The link is a credential; returned, it would sit in the AI provider's
	 * transcript.
	 *
	 * @return void
	 */
	public function test_create_user_emails_the_set_password_link(): void {
		$mails = [];
		$catch = static function ( $args ) use ( &$mails ) {
			$mails[] = $args;
			return $args;
		};
		add_filter( 'wp_mail', $catch );

		try {
			$result = ( new CreateUser() )->execute(
				[
					'username' => 'inviteuser',
					'email'    => 'invite@albert.test',
				]
			);
		} finally {
			remove_filter( 'wp_mail', $catch );
		}

		$this->assertIsArray( $result );
		$this->assertTrue( $result['invitation_sent'] );
		$this->assertStringNotContainsString( 'action=rp', (string) wp_json_encode( $result ) );

		$to_user = array_filter( $mails, static fn( $mail ) => $mail['to'] === 'invite@albert.test' );
		$this->assertCount( 1, $to_user );
		$this->assertStringContainsString( 'action=rp', (string) reset( $to_user )['message'] );
	}

	/**
	 * A site with password resets switched off says so instead of going quiet.
	 *
	 * The account is still created, because deleting it again would be worse,
	 * but nobody can sign in to it. Silence here would have the caller telling
	 * somebody their account is ready when it is not.
	 *
	 * @return void
	 */
	public function test_create_user_explains_itself_when_no_invitation_can_be_sent(): void {
		add_filter( 'allow_password_reset', '__return_false' );

		try {
			$result = ( new CreateUser() )->execute(
				[
					'username' => 'noresetuser',
					'email'    => 'noreset@albert.test',
				]
			);
		} finally {
			remove_filter( 'allow_password_reset', '__return_false' );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'id', $result );
		$this->assertFalse( $result['invitation_sent'] );
		$this->assertNotEmpty( $result['invitation_note'] ?? '' );
	}

	/**
	 * The generated password is never disclosed to the caller.
	 *
	 * @return void
	 */
	public function test_create_user_never_returns_a_password(): void {
		$result = ( new CreateUser() )->execute(
			[
				'username' => 'nopassuser',
				'email'    => 'nopass@albert.test',
			]
		);

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'password', $result );
		$this->assertArrayNotHasKey( 'user_pass', $result );
	}

	// ─── UpdateUser ─────────────────────────────────────────────────

	/**
	 * UpdateUser refuses every email change, the caller's own included.
	 *
	 * @return void
	 */
	public function test_update_user_refuses_email_changes(): void {
		$user_id = self::factory()->user->create( [ 'user_email' => 'old@albert.test' ] );

		$refused = ( new UpdateUser() )->execute(
			[
				'id'    => $user_id,
				'email' => 'new@albert.test',
			]
		);

		$this->assertWPError( $refused );
		$this->assertSame( 'email_change_refused', $refused->get_error_code() );

		wp_set_current_user( $user_id );

		$own = ( new UpdateUser() )->execute(
			[
				'id'    => $user_id,
				'email' => 'new@albert.test',
			]
		);

		$this->assertWPError( $own );
		$this->assertSame( 'old@albert.test', get_userdata( $user_id )->user_email );
	}

	/**
	 * UpdateUser changes name fields.
	 *
	 * @return void
	 */
	public function test_update_user_name_fields(): void {
		$user_id = self::factory()->user->create();

		$result = ( new UpdateUser() )->execute(
			[
				'id'         => $user_id,
				'first_name' => 'Updated',
				'last_name'  => 'Name',
			]
		);

		$this->assertIsArray( $result );
		$user = get_userdata( $user_id );
		$this->assertSame( 'Updated', $user->first_name );
		$this->assertSame( 'Name', $user->last_name );
	}

	/**
	 * UpdateUser changes roles.
	 *
	 * @return void
	 */
	public function test_update_user_roles(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$result = ( new UpdateUser() )->execute(
			[
				'id'    => $user_id,
				'roles' => [ 'editor' ],
			]
		);

		$this->assertIsArray( $result );
		$user = get_userdata( $user_id );
		$this->assertContains( 'editor', $user->roles );
		$this->assertNotContains( 'subscriber', $user->roles );
	}

	/**
	 * UpdateUser returns error for non-existent user.
	 *
	 * @return void
	 */
	public function test_update_user_not_found(): void {
		$result = ( new UpdateUser() )->execute(
			[
				'id'    => 99999,
				'email' => 'ghost@albert.test',
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'user_not_found', $result->get_error_code() );
	}

	/**
	 * UpdateUser does not accept a password.
	 *
	 * @return void
	 */
	public function test_update_user_does_not_accept_a_password(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'wp_get_ability() not available.' );
		}

		$ability = wp_get_ability( 'albert/update-user' );

		if ( ! $ability ) {
			$this->markTestSkipped( 'albert/update-user is not registered.' );
		}

		$this->assertArrayNotHasKey( 'password', $ability->get_input_schema()['properties'] );
	}

	/**
	 * A password supplied anyway is refused, and the stored hash is untouched.
	 *
	 * The schema no longer declares the key, but the Abilities API does not
	 * forbid unrecognised ones, so the refusal has to hold at execution. The
	 * hash assertion is the one that matters: a refusal that still wrote the
	 * password would be worse than no refusal at all.
	 *
	 * @return void
	 */
	public function test_update_user_refuses_a_supplied_password(): void {
		$user_id = self::factory()->user->create( [ 'user_email' => 'keeper@albert.test' ] );
		$before  = get_userdata( $user_id )->user_pass;

		$result = ( new UpdateUser() )->execute(
			[
				'id'       => $user_id,
				'password' => 'attacker-chosen-password-12345',
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'password_change_refused', $result->get_error_code() );

		clean_user_cache( $user_id );
		$this->assertSame( $before, get_userdata( $user_id )->user_pass );
	}

	/**
	 * The refusal wins even when the request carries legitimate changes too.
	 *
	 * Nothing is applied: a partial write would leave the caller unsure which
	 * half landed.
	 *
	 * @return void
	 */
	public function test_update_user_refuses_the_whole_request_when_a_password_rides_along(): void {
		$user_id = self::factory()->user->create( [ 'user_email' => 'partial@albert.test' ] );

		$result = ( new UpdateUser() )->execute(
			[
				'id'         => $user_id,
				'first_name' => 'Changed',
				'password'   => 'attacker-chosen-password-12345',
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );

		clean_user_cache( $user_id );
		$this->assertNotSame( 'Changed', get_userdata( $user_id )->first_name );
	}

	/**
	 * An update that changes nothing is accepted as in 1.6.0 and says so.
	 *
	 * `email` may only repeat the current address, so it does not count as a change.
	 *
	 * @return void
	 */
	public function test_update_user_without_a_change_says_so(): void {
		$ability = wp_get_ability( 'albert/update-user' );
		if ( ! $ability ) {
			$this->markTestSkipped( 'albert/update-user is not registered.' );
		}

		$user_id = self::factory()->user->create( [ 'user_email' => 'same@albert.test' ] );

		foreach ( [
			[ 'id' => $user_id ],
			[
				'id'    => $user_id,
				'email' => 'same@albert.test',
			],
		] as $input ) {
			$result = $ability->execute( $input );

			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertFalse( $result['changed'] );
			$this->assertStringStartsWith( 'Nothing changed.', $result['message'] );
		}

		$result = $ability->execute(
			[
				'id'          => $user_id,
				'description' => '',
			]
		);
		$this->assertArrayNotHasKey( 'changed', $result, 'Clearing one field is a change.' );
	}

	// ─── DeleteUser ─────────────────────────────────────────────────

	/**
	 * DeleteUser with reassign moves content to another user.
	 *
	 * @return void
	 */
	public function test_delete_user_with_reassign(): void {
		$inheritor = self::create_full_administrator();
		$victim    = self::factory()->user->create( [ 'role' => 'author' ] );
		$post_id   = self::factory()->post->create( [ 'post_author' => $victim ] );

		$result = ( new DeleteUser() )->execute(
			[
				'id'       => $victim,
				'reassign' => $inheritor,
			]
		);

		if ( is_multisite() ) {
			$this->assertWPError( $result, 'WordPress does not delete users over REST on a network.' );
			$this->assertNotFalse( get_userdata( $victim ) );
			return;
		}

		$this->assertIsArray( $result );
		$this->assertTrue( $result['deleted'] );
		$this->assertFalse( get_userdata( $victim ) );

		// Post should now belong to the inheritor.
		$this->assertEquals( $inheritor, get_post( $post_id )->post_author );
	}

	/**
	 * DeleteUser returns error for non-existent user.
	 *
	 * @return void
	 */
	public function test_delete_user_not_found(): void {
		$result = ( new DeleteUser() )->execute(
			[
				'id'       => 99999,
				'reassign' => get_current_user_id(),
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'user_not_found', $result->get_error_code() );
	}

	/**
	 * The schema refuses a delete without a valid user to receive the content.
	 *
	 * @return void
	 */
	public function test_delete_user_requires_reassign(): void {
		$victim  = self::factory()->user->create( [ 'role' => 'author' ] );
		$ability = wp_get_ability( 'albert/delete-user' );
		$this->assertNotNull( $ability );

		foreach ( [ [], [ 'reassign' => -5 ] ] as $extra ) {
			$result = $ability->execute( array_merge( [ 'id' => $victim ], $extra ) );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
		}

		$this->assertNotFalse( get_userdata( $victim ) );
	}

	/**
	 * DeleteUser refuses to delete the current user, which core's REST route would allow.
	 *
	 * @return void
	 */
	public function test_delete_user_refuses_self(): void {
		$self      = get_current_user_id();
		$inheritor = self::create_full_administrator();

		$result = ( new DeleteUser() )->execute(
			[
				'id'       => $self,
				'reassign' => $inheritor,
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'cannot_delete_self', $result->get_error_code() );
		$this->assertNotFalse( get_userdata( $self ) );
	}
}
