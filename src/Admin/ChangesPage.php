<?php
/**
 * Changes Admin Page
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\Rest\ChangesController;

/**
 * Albert > Changes: what assistants changed, each thing's history, and
 * Revert. A React app over `albert/v1/changes`; the page renders only the
 * mount point.
 *
 * Reaches everyone with the changes view capability (`albert_connect` by
 * default, as Approvals); the REST routes decide whose changes they see.
 *
 * @since 1.7.0
 */
class ChangesPage extends AbstractReactPage {

	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'albert-changes';

	/**
	 * Icons for things that are not posts, by thing type, then subtype.
	 *
	 * @var array<string, string>
	 */
	private const TYPE_ICONS = [
		'post'     => 'admin-post',
		'page'     => 'admin-page',
		'term'     => 'category',
		'post_tag' => 'tag',
		'user'     => 'admin-users',
		'comment'  => 'admin-comments',
		'option'   => 'admin-settings',
		'custom'   => 'admin-generic',
	];

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		parent::register_hooks();
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_addon_assets' ], 20 );
	}

	/**
	 * Let add-ons load their scripts for the screen's JS seams, after the
	 * app's handle is enqueued so they can depend on it.
	 *
	 * @param string $hook Current admin page hook.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function enqueue_addon_assets( string $hook ): void {
		if ( Menu::PARENT_SLUG . '_page_' . self::PAGE_SLUG !== $hook || ! wp_script_is( 'albert-changes-app', 'enqueued' ) ) {
			return;
		}

		/**
		 * Fires on the Changes screen once `albert-changes-app` is enqueued, and
		 * in the block editor once `albert-changes-editor` is. Enqueue scripts
		 * that fill `albert.changes.*` with that handle and `wp-hooks` as
		 * dependencies.
		 *
		 * @since 1.7.0
		 *
		 * @param string $surface `screen` or `editor`.
		 */
		do_action( 'albert/changes/enqueue_assets', 'screen' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function capability(): string {
		return ChangesController::view_capability();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function asset_key(): string {
		return 'changes';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function menu_position(): int {
		return Menu::POSITION_CHANGES;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function screen_title(): string {
		return __( 'Changes', 'albert-ai-butler' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function root_id(): string {
		return 'albert-changes-root';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function js_global(): string {
		return 'albertChanges';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function rest_suffix(): string {
		return 'changes';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function stylesheet(): array {
		return [
			'handle' => 'albert-changes',
			'path'   => 'assets/css/admin-changes.css',
		];
	}

	/**
	 * {@inheritDoc}
	 */
	protected function script_data(): array {
		return self::settings();
	}

	/**
	 * What the Changes app reads from `window.albertChanges` besides its REST
	 * base, on the screen and in the block editor.
	 *
	 * @return array<string, mixed>
	 * @since 1.7.0
	 */
	public static function settings(): array {
		return [
			'seesAll'      => current_user_can( ChangesController::SEE_ALL_CAPABILITY ),
			'adminUrl'     => admin_url(),
			'timezone'     => wp_timezone_string(),
			'locale'       => str_replace( '_', '-', get_user_locale() ),
			// The preview frame shows site content, in the site's language.
			'siteLanguage' => str_replace( '_', '-', get_locale() ),
			'types'        => self::types(),
			'typeIcons'    => self::TYPE_ICONS,
		];
	}

	/**
	 * Name and Dashicon of every post type and taxonomy, so a row says "Page"
	 * with the icon the admin menu uses for it.
	 *
	 * @return array{post: array<string, array{label: string, icon: string}>, term: array<string, array{label: string, icon: string}>}
	 */
	private static function types(): array {
		$types = [
			'post' => [],
			'term' => [],
		];

		foreach ( get_post_types( [], 'objects' ) as $name => $type ) {
			$icon = is_string( $type->menu_icon ) && str_starts_with( $type->menu_icon, 'dashicons-' ) ? substr( $type->menu_icon, 10 ) : null;

			$types['post'][ $name ] = [
				'label' => (string) $type->labels->singular_name,
				'icon'  => $icon ?? ( $name === 'attachment' ? 'admin-media' : ( self::TYPE_ICONS[ $name ] ?? 'admin-post' ) ),
			];
		}

		foreach ( get_taxonomies( [], 'objects' ) as $name => $taxonomy ) {
			$types['term'][ $name ] = [
				'label' => (string) $taxonomy->labels->singular_name,
				'icon'  => self::TYPE_ICONS[ $name ] ?? 'category',
			];
		}

		return $types;
	}
}
