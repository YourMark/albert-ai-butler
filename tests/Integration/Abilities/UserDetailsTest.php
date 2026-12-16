<?php
/**
 * Integration tests for whose personal details the user and customer abilities show.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WooCommerce\FindCustomers;
use Albert\Abilities\WooCommerce\ViewCustomer;
use Albert\Abilities\WordPress\Users\FindUsers;
use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\Core\UserDetails;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;

/**
 * Someone may list users without being allowed to edit them all.
 *
 * @covers \Albert\Core\UserDetails
 * @since 1.7.0
 */
class UserDetailsTest extends TestCase {

	private const SECRETS = [ 'bosslogin', 'boss@albert.test', 'Beatrix', 'Bossman', 'Secret Street', '0612345678' ];

	/**
	 * An administrator with details worth keeping.
	 *
	 * @var int
	 */
	private int $boss;

	/**
	 * Create the administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->boss = self::factory()->user->create(
			[
				'user_login'   => 'bosslogin',
				'user_email'   => 'boss@albert.test',
				// What WordPress fills in when someone is created without a name.
				'display_name' => 'bosslogin',
				'first_name'   => 'Beatrix',
				'last_name'    => 'Bossman',
				'role'         => 'administrator',
			]
		);
		update_user_meta( $this->boss, 'billing_address_1', 'Secret Street 1' );
		update_user_meta( $this->boss, 'billing_phone', '0612345678' );
	}

	/**
	 * Without edit rights, View User shows what is public and says why.
	 *
	 * @return void
	 */
	public function test_view_user_shows_only_public_details_of_someone_the_caller_may_not_edit(): void {
		add_role( 'albert_lister', 'Lister', [ 'list_users' => true ] );
		// On a network, a site administrator is such a user too.
		$roles = is_multisite() ? [ 'albert_lister', 'administrator' ] : [ 'albert_lister' ];

		try {
			foreach ( $roles as $role ) {
				$caller = self::factory()->user->create( [ 'role' => $role ] );
				wp_set_current_user( $caller );

				$result = ( new ViewUser() )->execute( [ 'id' => $this->boss ] );
				$this->assert_no_secrets( $result );
				$this->assertSame( 'User #' . $this->boss, $result['user']['display_name'], 'A display name that is the login is not shown.' );
				$this->assert_no_secrets( ( new FindUsers() )->execute( [ 'id' => $this->boss ] ) );
				$this->assertSame( [], $result['user']['roles'] );
				$this->assertSame( '', $result['user']['registered'] );
				$this->assertNotEmpty( $result['notice'] );

				$own = ( new ViewUser() )->execute( [ 'id' => $caller ] );
				$this->assertSame( get_userdata( $caller )->user_email, $own['user']['email'], 'Their own details stay.' );
				$this->assertArrayNotHasKey( 'notice', $own );
			}
		} finally {
			remove_role( 'albert_lister' );
		}
	}

	/**
	 * A shop manager sees buyers, but not the administrator above them.
	 *
	 * @return void
	 */
	public function test_a_shop_manager_sees_buyers_and_no_staff(): void {
		if ( ! class_exists( 'WooCommerce' ) || get_role( 'shop_manager' ) === null ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$buyers = [];
		foreach ( [ 'customer', 'subscriber' ] as $role ) {
			$buyer = self::factory()->user->create(
				[
					'role'       => $role,
					'user_email' => $role . '@albert.test',
				]
			);
			update_user_meta( $buyer, 'billing_address_1', 'Buyer Street 1' );
			$buyers[ $role ] = $buyer;
		}
		// Also a customer, so Find Customers lists them.
		get_userdata( $this->boss )->add_role( 'customer' );

		$manager = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		get_userdata( $manager )->add_cap( 'list_users' );
		wp_set_current_user( $manager );
		$this->assertFalse( current_user_can( 'edit_user', $this->boss ) );

		$this->assert_no_secrets( ( new ViewUser() )->execute( [ 'id' => $this->boss ] ) );

		$refused = ( new ViewCustomer() )->execute( [ 'id' => $this->boss ] );
		$this->assertWPError( $refused );
		$this->assertSame( 'customer_permission_denied', $refused->get_error_code() );

		foreach ( $buyers as $role => $buyer ) {
			$customer = ( new ViewCustomer() )->execute( [ 'id' => $buyer ] );
			$this->assertIsArray( $customer, $role );
			$this->assertSame( $role . '@albert.test', $customer['customer']['email'] );
			$this->assertSame( 'Buyer Street 1', $customer['customer']['billing']['address_1'] );
		}

		$found = ( new FindCustomers() )->execute( [ 'per_page' => 100 ] );
		$this->assert_no_secrets( $found );
		$rows = array_column( $found['customers'], null, 'id' );
		$this->assertSame( 'customer@albert.test', $rows[ $buyers['customer'] ]['email'] );
		$this->assertArrayNotHasKey( $this->boss, $rows );
		foreach ( [ 'boss@', 'bosslogin' ] as $guess ) {
			$this->assertSame( 0, ( new FindCustomers() )->execute( [ 'search' => $guess ] )['total'], 'Nor does a search confirm them.' );
			$this->assertSame( 0, ( new FindUsers() )->execute( [ 'search' => $guess ] )['total'] );
		}
		$this->assertSame( 1, ( new FindCustomers() )->execute( [ 'search' => 'customer@albert.test' ] )['total'], 'Customers are still found by email.' );
	}

	/**
	 * A role that manages users, but not administrators, cannot find those by what it may not see.
	 *
	 * @return void
	 */
	public function test_a_user_manager_cannot_search_what_they_may_not_see(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On a network nobody but a network administrator edits users.' );
		}

		add_role( 'albert_people', 'People', array_fill_keys( [ 'list_users', 'edit_users', 'promote_users' ], true ) );
		// As WooCommerce does, and role plugins.
		$protect = fn( array $caps, string $cap, int $user_id, array $args ): array => $cap === 'edit_user' && $user_id !== $this->boss && (int) ( $args[0] ?? 0 ) === $this->boss ? [ 'do_not_allow' ] : $caps;
		// The site's first user is an administrator too; only the boss is protected here.
		wp_delete_user( 1 );
		add_filter( 'map_meta_cap', $protect, 10, 4 );

		try {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'albert_people' ] ) );
			$this->assertFalse( UserDetails::all_visible() );
			$this->assertSame( 0, ( new FindUsers() )->execute( [ 'search' => 'boss@' ] )['total'] );
		} finally {
			remove_filter( 'map_meta_cap', $protect, 10 );
			remove_role( 'albert_people' );
		}
	}

	/**
	 * Filtering on a role of staff would tell who has it; someone with a hidden name is still found by ID.
	 *
	 * @return void
	 */
	public function test_a_role_filter_does_not_reveal_staff(): void {
		add_role( 'albert_lister', 'Lister', [ 'list_users' => true ] );

		try {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'albert_lister' ] ) );

			$refused = ( new FindUsers() )->execute( [ 'role' => 'administrator' ] );
			$this->assertWPError( $refused );
			$this->assertSame( 'role_permission_denied', $refused->get_error_code() );
			$this->assertIsArray( ( new FindUsers() )->execute( [ 'role' => 'subscriber' ] ) );

			wp_update_user(
				[
					'ID'           => $this->boss,
					'display_name' => 'boss@albert.test',
				]
			);
			$this->assertSame( 0, ( new FindUsers() )->execute( [ 'search' => 'albert.test' ] )['total'], 'A name that is an address stays hidden.' );
			$by_id = ( new FindUsers() )->execute( [ 'search' => (string) $this->boss ] );
			$this->assertContains( $this->boss, array_column( $by_id['users'], 'id' ) );
			$this->assert_no_secrets( $by_id );
		} finally {
			remove_role( 'albert_lister' );
		}
	}

	/**
	 * A customer search does not confirm an address that privacy mode masks.
	 *
	 * @return void
	 */
	public function test_a_customer_search_follows_privacy_mode(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		self::factory()->user->create(
			[
				'role'         => 'customer',
				'user_login'   => 'kimklant',
				'display_name' => 'Kim Klant',
				'user_email'   => 'kim@shop.test',
			]
		);
		wp_set_current_user( self::create_full_administrator() );
		ConnectionContext::set( 'client-1' );
		$total = static fn( string $term ): int => ( new FindCustomers() )->execute( [ 'search' => $term ] )['total'];

		try {
			update_option( 'albert_privacy_mode', 'balanced' );
			$this->assertSame( 0, $total( '@shop.test' ) );
			$this->assertSame( 1, $total( 'kim@shop.test' ), 'A complete address still finds the customer.' );
			$this->assertSame( 1, $total( 'Kim K' ) );
		} finally {
			ConnectionContext::reset();
		}

		$this->assertSame( 1, $total( '@shop.test' ), 'Outside a connection nothing changes.' );
	}

	/**
	 * Every kind of staff counts as working on the site.
	 *
	 * @return void
	 */
	public function test_a_role_for_orders_only_is_staff(): void {
		add_role( 'albert_desk', 'Order desk', [ 'edit_shop_orders' => true ] );
		add_role( 'albert_lister', 'Lister', [ 'list_users' => true ] );

		try {
			$desk  = get_userdata( self::factory()->user->create( [ 'role' => 'albert_desk' ] ) );
			$buyer = get_userdata( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'albert_lister' ] ) );

			$this->assertFalse( UserDetails::visible_as_customer( $desk ) );
			$this->assertContains( 'albert_desk', UserDetails::staff_roles() );
			$this->assertTrue( UserDetails::visible_as_customer( $buyer ) );
			$this->assertNotContains( 'subscriber', UserDetails::staff_roles() );
		} finally {
			remove_role( 'albert_desk' );
			remove_role( 'albert_lister' );
		}
	}

	/**
	 * Someone who may edit everyone sees and finds everything, as before.
	 *
	 * @return void
	 */
	public function test_a_full_administrator_sees_everything(): void {
		wp_set_current_user( self::create_full_administrator() );

		$user = ( new ViewUser() )->execute( [ 'id' => $this->boss ] );
		$this->assertSame( 'bosslogin', $user['user']['username'] );
		$this->assertSame( 'Beatrix', $user['user']['first_name'] );
		$this->assertArrayNotHasKey( 'notice', $user );

		$found = ( new FindUsers() )->execute( [ 'search' => 'boss@albert' ] );
		$this->assertSame( [ 'boss@albert.test' ], array_column( $found['users'], 'email' ) );
		$this->assertArrayNotHasKey( 'notice', $found );

		if ( class_exists( 'WooCommerce' ) ) {
			$customer = ( new ViewCustomer() )->execute( [ 'id' => $this->boss ] );
			$this->assertSame( '0612345678', $customer['customer']['billing']['phone'] );
		}
	}

	/**
	 * Check that nothing personal of the administrator is in a result.
	 *
	 * @param mixed $result Ability result.
	 *
	 * @return void
	 */
	private function assert_no_secrets( $result ): void {
		$this->assertIsArray( $result );

		foreach ( self::SECRETS as $secret ) {
			$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $result ) );
		}
	}
}
