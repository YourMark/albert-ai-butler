<?php
/**
 * Skills Admin Page
 *
 * Mounts the Albert → Skills screen, a React app on the skill registry. The
 * PHP side renders the mount point and enqueues the bundle; the data flows
 * over REST (see Admin\Rest\SkillsController).
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.4.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Albert → Skills admin page.
 *
 * Since 1.7.0 the owner switches skills on and off, writes their own, adds
 * lines to or replaces Albert's and add-ons', and uploads or downloads one.
 *
 * @since 1.4.0
 */
class SkillsPage extends AbstractReactPage {

	/**
	 * Admin page slug.
	 *
	 * @since 1.4.0
	 * @var string
	 */
	const PAGE_SLUG = 'albert-skills';

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function asset_key(): string {
		return 'skills';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function menu_position(): int {
		return Menu::POSITION_SKILLS;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function screen_title(): string {
		return __( 'Skills', 'albert-ai-butler' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function root_id(): string {
		return 'albert-skills-root';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function js_global(): string {
		return 'albertSkills';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function rest_suffix(): string {
		return 'skills';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 1.4.0
	 */
	protected function stylesheet(): array {
		return [
			'handle' => 'albert-skills',
			'path'   => 'assets/css/admin-skills.css',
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
