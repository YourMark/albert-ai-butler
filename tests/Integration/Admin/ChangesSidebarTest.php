<?php
/**
 * Integration tests for the block editor's Changes sidebar.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\ChangesSidebar;
use Albert\Tests\TestCase;
use WP_Screen;

/**
 * When the sidebar's assets load.
 *
 * @covers \Albert\Admin\ChangesSidebar
 */
class ChangesSidebarTest extends TestCase {

	/**
	 * The build's asset manifest.
	 *
	 * @var string
	 */
	private const ASSET_FILE = ALBERT_PLUGIN_DIR . 'assets/build/js/changes-editor.asset.php';

	/**
	 * Whether this test wrote a stand-in manifest, for a checkout without a build.
	 *
	 * @var bool
	 */
	private bool $stubbed = false;

	/**
	 * Surfaces `albert/changes/enqueue_assets` fired for.
	 *
	 * @var string[]
	 */
	private array $surfaces = [];

	/**
	 * A built bundle and a clean script queue.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! file_exists( self::ASSET_FILE ) ) {
			wp_mkdir_p( dirname( self::ASSET_FILE ) );
			file_put_contents( self::ASSET_FILE, "<?php return array( 'dependencies' => array(), 'version' => 'test' );\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
			$this->stubbed = true;
		}

		$GLOBALS['wp_scripts'] = new \WP_Scripts();
		$this->surfaces        = [];
		add_action( 'albert/changes/enqueue_assets', [ $this, 'heard' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		get_userdata( get_current_user_id() )->add_cap( 'albert_connect' );
	}

	/**
	 * Remove the stand-in manifest and the screen.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( $this->stubbed ) {
			wp_delete_file( self::ASSET_FILE );
		}
		remove_action( 'albert/changes/enqueue_assets', [ $this, 'heard' ] );
		$GLOBALS['current_screen'] = null;
		parent::tear_down();
	}

	/**
	 * Record a surface the add-on hook fired for.
	 *
	 * @param string $surface The surface.
	 *
	 * @return void
	 */
	public function heard( string $surface ): void {
		$this->surfaces[] = $surface;
	}

	/**
	 * The post editor of a page, for someone who can see the changes.
	 *
	 * @return void
	 */
	public function test_it_loads_in_the_block_editor(): void {
		$this->screen( 'page', 'post', true );

		( new ChangesSidebar() )->enqueue_assets();

		$this->assertTrue( wp_script_is( ChangesSidebar::HANDLE, 'enqueued' ) );
		$this->assertContains( 'wp-plugins', wp_scripts()->registered[ ChangesSidebar::HANDLE ]->deps );
		$this->assertTrue( wp_style_is( ChangesSidebar::HANDLE, 'enqueued' ) );
		$this->assertSame( [ 'editor' ], $this->surfaces );
	}

	/**
	 * Any post type the history covers gets it, not only posts and pages.
	 *
	 * @return void
	 */
	public function test_it_loads_for_a_custom_post_type(): void {
		register_post_type(
			'albert_book',
			[
				'public'       => true,
				'show_in_rest' => true,
			]
		);
		$this->screen( 'albert_book', 'post', true );

		$this->assertTrue( ChangesSidebar::applies( get_current_screen() ) );

		unregister_post_type( 'albert_book' );
	}

	/**
	 * Without the view capability nothing loads.
	 *
	 * @return void
	 */
	public function test_it_does_not_load_without_the_view_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->screen( 'post', 'post', true );

		( new ChangesSidebar() )->enqueue_assets();

		$this->assertFalse( wp_script_is( ChangesSidebar::HANDLE, 'enqueued' ) );
		$this->assertSame( [], $this->surfaces );
	}

	/**
	 * The capability filter decides, as it does for the screen.
	 *
	 * @return void
	 */
	public function test_it_follows_the_view_capability_filter(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->screen( 'post', 'post', true );
		$edit_posts = static fn(): string => 'edit_posts';
		add_filter( 'albert/changes/view_capability', $edit_posts );

		$applies = ChangesSidebar::applies( get_current_screen() );

		remove_filter( 'albert/changes/view_capability', $edit_posts );
		$this->assertTrue( $applies );
	}

	/**
	 * The classic editor, the site editor and the widgets editor are left out.
	 *
	 * @return void
	 */
	public function test_it_stays_out_of_other_editors(): void {
		$this->screen( 'post', 'post', false );
		$this->assertFalse( ChangesSidebar::applies( get_current_screen() ), 'Classic editor' );

		$this->screen( '', 'site-editor', true );
		$this->assertFalse( ChangesSidebar::applies( get_current_screen() ), 'Site editor' );

		$this->screen( '', 'widgets', true );
		$this->assertFalse( ChangesSidebar::applies( get_current_screen() ), 'Widgets' );

		$this->assertFalse( ChangesSidebar::applies( null ), 'No screen' );
	}

	/**
	 * Make a screen current.
	 *
	 * @param string $post_type    Post type.
	 * @param string $base         Screen base.
	 * @param bool   $block_editor Whether it is the block editor.
	 *
	 * @return void
	 */
	private function screen( string $post_type, string $base, bool $block_editor ): void {
		$screen            = WP_Screen::get( $base === 'post' ? $post_type : $base );
		$screen->base      = $base;
		$screen->post_type = $post_type;
		$screen->is_block_editor( $block_editor );

		$GLOBALS['current_screen'] = $screen;
	}
}
