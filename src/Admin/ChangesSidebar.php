<?php
/**
 * Changes sidebar in the block editor
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.7.0
 */

namespace Albert\Admin;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\Rest\ChangesController;
use Albert\Contracts\Interfaces\Hookable;
use Albert\Core\Plugin;
use WP_Screen;

/**
 * The post's change history as a "Changes" sidebar in the post editor, from
 * the same components and REST routes as the Changes screen. Loaded only for
 * people with the changes view capability; the routes still decide whose
 * changes they see.
 *
 * @since 1.7.0
 */
class ChangesSidebar implements Hookable {

	/**
	 * Public script handle; add-ons depend on it to fill the JS seams.
	 *
	 * @var string
	 */
	public const HANDLE = 'albert-changes-editor';

	/**
	 * The build's asset manifest, below the plugin directory.
	 *
	 * @var string
	 */
	private const ASSET_FILE = 'assets/build/js/changes-editor.asset.php';

	/**
	 * The webpack runtime the bundle runs under.
	 *
	 * @var string
	 */
	private const RUNTIME_FILE = 'assets/build/js/runtime.asset.php';

	/**
	 * Editor packages the bundle reads from the `wp` globals rather than
	 * imports, so the build cannot list them.
	 *
	 * @var string[]
	 */
	private const EDITOR_HANDLES = [ 'wp-block-editor', 'wp-blocks', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-plugins' ];

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_assets' ] );
	}

	/**
	 * Whether the sidebar belongs on this screen for the current user: the
	 * block editor of a single post, of any type, and the view capability.
	 * The site editor and the widgets editor fire the same hook and are left out.
	 *
	 * @param WP_Screen|null $screen The current screen.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function applies( ?WP_Screen $screen ): bool {
		if ( ! $screen instanceof WP_Screen || $screen->base !== 'post' || ! $screen->is_block_editor() ) {
			return false;
		}

		return post_type_exists( $screen->post_type ) && current_user_can( ChangesController::view_capability() );
	}

	/**
	 * Enqueue the sidebar's script and styles.
	 *
	 * @return void
	 * @since 1.7.0
	 */
	public function enqueue_assets(): void {
		if ( ! self::applies( get_current_screen() ) || ! file_exists( ALBERT_PLUGIN_DIR . self::ASSET_FILE ) ) {
			return;
		}

		$asset        = require ALBERT_PLUGIN_DIR . 'assets/build/js/changes-editor.asset.php';
		$dependencies = array_merge( $asset['dependencies'] ?? [], self::EDITOR_HANDLES );

		if ( file_exists( ALBERT_PLUGIN_DIR . self::RUNTIME_FILE ) ) {
			$runtime = require ALBERT_PLUGIN_DIR . 'assets/build/js/runtime.asset.php';
			wp_register_script( Assets::RUNTIME_HANDLE, ALBERT_PLUGIN_URL . 'assets/build/js/runtime.js', $runtime['dependencies'] ?? [], $runtime['version'] ?? ALBERT_VERSION, true );
			$dependencies[] = Assets::RUNTIME_HANDLE;
		}

		// This hook runs before `admin_enqueue_scripts`, where the shared styles are registered.
		( new Assets() )->register_shared_styles();

		wp_enqueue_style( 'albert-changes', ALBERT_PLUGIN_URL . 'assets/css/admin-changes.css', [ Assets::PRIMITIVES_HANDLE, 'wp-components' ], Assets::version( 'assets/css/admin-changes.css' ) );
		wp_enqueue_style( self::HANDLE, ALBERT_PLUGIN_URL . 'assets/css/editor-changes.css', [ 'albert-changes' ], Assets::version( 'assets/css/editor-changes.css' ) );

		wp_enqueue_script( self::HANDLE, ALBERT_PLUGIN_URL . 'assets/build/js/changes-editor.js', $dependencies, $asset['version'] ?? ALBERT_VERSION, true );
		wp_add_inline_script(
			self::HANDLE,
			'window.albertChanges = ' . wp_json_encode(
				[
					'restBase'   => Plugin::rest_namespace() . '/changes',
					'changesUrl' => admin_url( 'admin.php?page=' . ChangesPage::PAGE_SLUG ),
				] + ChangesPage::settings()
			) . ';',
			'before'
		);
		wp_set_script_translations( self::HANDLE, 'albert-ai-butler' );

		/** This action is documented in src/Admin/ChangesPage.php */
		do_action( 'albert/changes/enqueue_assets', 'editor' );
	}
}
