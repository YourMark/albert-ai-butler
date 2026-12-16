<?php
/**
 * Integration tests for the deprecated abilities warning on a network.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin\Dashboard;

use Albert\Admin\Dashboard\Attention;
use Albert\Core\AbilitiesState;
use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use Albert\Tests\TestCase;

/**
 * The warning is judged for the whole site, so on a network it leaves out a deprecation that differs per user.
 *
 * @covers \Albert\Admin\Dashboard\Attention::items
 */
class DeprecatedWarningTest extends TestCase {

	/**
	 * Register an old and a new ability, and deprecate the old one for network administrators only.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'Needs the Abilities API.' );
		}

		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );

		$this->during(
			'wp_abilities_api_init',
			static function (): void {
				foreach ( [ 'acme/old-thing', 'acme/new-thing' ] as $id ) {
					wp_register_ability(
						$id,
						[
							'label'               => $id,
							'description'         => 'Stand-in.',
							'category'            => 'site',
							'execute_callback'    => '__return_true',
							'permission_callback' => '__return_true',
						]
					);
				}
			}
		);
		add_filter(
			'albert/abilities/deprecated',
			static function ( array $deprecations ): array {
				$deprecations['acme/old-thing'] = new Deprecation( 'acme/new-thing', '2.0.0', null, false, false, static fn(): bool => is_super_admin(), true );
				return $deprecations;
			}
		);
		AbilitiesState::set_enabled( 'acme/old-thing', true );
		AbilitiesState::set_enabled( 'acme/new-thing', true );
	}

	/**
	 * Remove the stand-ins.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( [ 'acme/old-thing', 'acme/new-thing' ] as $id ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
		}
		parent::tear_down();
	}

	/**
	 * On a network a per-user deprecation is left out of the warning, as Switch leaves it out; on a single site it counts.
	 *
	 * @return void
	 */
	public function test_a_per_user_deprecation_counts_on_a_single_site_only(): void {
		$this->assertNotNull( Deprecations::get( 'acme/old-thing' ), 'It applies to this administrator.' );

		$members = [];
		foreach ( ( new Attention() )->items() as $item ) {
			if ( $item['id'] === Attention::DEPRECATED_ID ) {
				$members = (array) $item['fingerprint'];
			}
		}

		$this->assertSame( ! is_multisite(), preg_grep( '#^acme/old-thing(:ready)?$#', $members ) !== [] );
	}

	/**
	 * Run a callback while the given one-shot action reports as in progress.
	 *
	 * @param string   $action   Action name.
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private function during( string $action, callable $callback ): void {
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = $action;

		try {
			$callback();
		} finally {
			array_pop( $wp_current_filter );
		}
	}
}
