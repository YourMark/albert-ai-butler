<?php
/**
 * Integration tests for whose personal details the user and customer abilities show.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WooCommerce\FindCustomers;
use Albert\Abilities\WooCommerce\ViewCustomer;
use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\Tests\TestCase;

/**
 * Someone may list users without being allowed to edit them all.
 *
 * @covers \Albert\Core\UserDetails
 * @since 1.7.0
 */
class UserDetailsTest extends TestCase {

	private const SECRETS = [ 'boss_login', 'boss@albert.test', 'Beatrix', 'Bossman', 'Secret Street', '0612345678' ];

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
				'user_login'    => 'boss_login',
				'user_nicename' => 'public-slug',
				'user_email'    => 'boss@albert.test',
				'display_name'  => 'The Boss',
				'first_name'    => 'Beatrix',
				'last_name'     => 'Bossman',
				'role'          => 'administrator',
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
				$this->assertSame( 'public-slug', $result['user']['username'] );
				$this->assertSame( 'The Boss', $result['user']['display_name'] );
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
		$this->assertSame( '', $rows[ $this->boss ]['email'] );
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
