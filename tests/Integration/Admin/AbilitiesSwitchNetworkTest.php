<?php
/**
 * Integration tests for Switch on a network.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\AbilitiesPayload;
use Albert\Core\AbilitiesState;
use Albert\Core\AbilitySwitch;
use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use Albert\Tests\TestCase;
use WP_REST_Request;

/**
 * A deprecation that depends on the user offers no Switch on a network.
 *
 * Runs only on multisite (`WP_MULTISITE=1`).
 *
 * @covers \Albert\Core\AbilitySwitch
 */
class AbilitiesSwitchNetworkTest extends TestCase {

	/**
	 * Register a stand-in for core's user query and act as a network administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) || ! is_multisite() ) {
			$this->markTestSkipped( 'Needs the Abilities API on a network.' );
		}

		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			if ( wp_has_ability( 'core/users-query' ) ) {
				wp_unregister_ability( 'core/users-query' );
			}
			wp_register_ability(
				'core/users-query',
				[
					'label'               => 'Query Users',
					'description'         => 'Core stand-in.',
					'category'            => 'site',
					'execute_callback'    => '__return_empty_array',
					'permission_callback' => '__return_true',
				]
			);
		} finally {
			array_pop( $wp_current_filter );
		}

		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		update_option( AbilitiesState::SAVED_OPTION, true );
		update_option( AbilitiesState::OPTION, [ 'core/users-query' ] );
	}

	/**
	 * Remove the stand-in.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( function_exists( 'wp_has_ability' ) && wp_has_ability( 'core/users-query' ) ) {
			wp_unregister_ability( 'core/users-query' );
		}
		parent::tear_down();
	}

	/**
	 * Find Users is deprecated for a network administrator, yet switching it off would reach site administrators too.
	 *
	 * @return void
	 */
	public function test_find_users_offers_no_switch_on_a_network(): void {
		$deprecation = Deprecations::get( 'albert/find-users' );
		$this->assertNotNull( $deprecation );
		$this->assertSame( Deprecation::SWITCH_ON, $deprecation->state() );

		$this->assertNull( AbilitySwitch::group( 'albert/find-users' ) );
		$this->assertNull( AbilitiesPayload::row( 'albert/find-users' )['switch'] );

		$request = new WP_REST_Request( 'POST', '/albert/v1/abilities/switch' );
		$request->set_param( 'from', 'albert/find-users' );
		$this->assertSame( 404, rest_do_request( $request )->get_status() );
		$this->assertTrue( AbilitiesState::is_enabled( 'albert/find-users' ) );
	}
}
