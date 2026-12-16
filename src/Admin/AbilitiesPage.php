<?php
/**
 * Abilities Admin Page
 *
 * Mounts the Albert → Abilities screen: a React app built on Albert's data
 * views (assets/src/shared/data-views/) that lists every registered ability in
 * a flat, filterable list with per-row enable/disable, bulk actions, and a
 * detail fly-in. The PHP side only renders
 * the mount point and enqueues the compiled bundle; all data flows over REST
 * (see Admin\Rest\AbilitiesController).
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.1.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\Dashboard\AddonState;
use Albert\Admin\Dashboard\Icons;
use Albert\Core\AbilitiesState;

/**
 * AbilitiesPage class
 *
 * Registers the Albert → Abilities admin page and enqueues the React app
 * bundle for it. The page is entirely client-rendered; persistence happens
 * through the REST controller, not the Settings API.
 *
 * @since 1.1.0
 */
class AbilitiesPage extends AbstractReactPage {

	/**
	 * Option name for storing the disabled-abilities blocklist.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const DISABLED_ABILITIES_OPTION = AbilitiesState::OPTION;

	/**
	 * Admin page slug.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	const PAGE_SLUG = 'albert-abilities';

	/**
	 * Get currently disabled abilities.
	 *
	 * On fresh install returns the default blocklist (Albert write abilities).
	 * Thin wrapper over {@see AbilitiesState::disabled()}, kept for existing callers.
	 *
	 * @return array<int, string>
	 * @since 1.1.0
	 */
	public static function get_disabled_abilities(): array {
		return AbilitiesState::disabled();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function asset_key(): string {
		return 'abilities';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function menu_position(): int {
		return Menu::POSITION_ABILITIES;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function screen_title(): string {
		return __( 'Abilities', 'albert-ai-butler' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function root_id(): string {
		return 'albert-abilities-root';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function js_global(): string {
		return 'albertAbilities';
	}

	/**
	 * The review bar's warning triangle, and Premium's state for the permissions section.
	 *
	 * The permissions section only reaches Free when Premium's editor did not
	 * load: Premium is absent, switched off on this site, or its script is
	 * missing. Each needs different words, and only the first is an offer.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	protected function script_config(): array {
		return [
			'warningIcon' => Icons::get( 'attention' ),
			'premium'     => [
				'state'       => AddonState::of(
					'AlbertPremium\\AlbertPremiumService',
					'albert-premium-service/albert-premium-service.php'
				),
				'activateUrl' => AddonState::can_activate() ? AddonState::activation_url( 'Albert Premium Service' ) : '',
				'multisite'   => is_multisite(),
			],
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function rest_suffix(): string {
		return 'abilities';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function stylesheet(): array {
		return [
			'handle' => 'albert-abilities',
			'path'   => 'assets/css/admin-abilities.css',
		];
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function needs_dataviews_css(): bool {
		return true;
	}
}
