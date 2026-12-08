<?php
/**
 * Integration tests for the scripts a React admin screen loads.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\AbilitiesPage;
use Albert\Admin\Assets;
use Albert\Admin\Menu;
use Albert\Tests\TestCase;

/**
 * React page asset tests.
 *
 * @covers \Albert\Admin\AbstractReactPage::enqueue_assets
 */
class ReactPageAssetsTest extends TestCase {

	/**
	 * Leave no enqueued screen behind for the next test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$GLOBALS['wp_scripts'] = null;
		$GLOBALS['wp_styles']  = null;

		parent::tear_down();
	}

	/**
	 * The shared data-views chunk holds translatable strings, so it loads its
	 * own translations, like the screen script.
	 *
	 * @return void
	 */
	public function test_shared_chunk_loads_translations(): void {
		if ( ! file_exists( ALBERT_PLUGIN_DIR . 'assets/build/js/dataviews.asset.php' ) ) {
			$this->markTestSkipped( 'Needs the JS build.' );
		}

		( new AbilitiesPage() )->enqueue_assets( Menu::PARENT_SLUG . '_page_' . AbilitiesPage::PAGE_SLUG );

		$scripts = wp_scripts()->registered;

		$this->assertSame( 'albert-ai-butler', $scripts['albert-abilities-app']->textdomain );
		$this->assertSame( 'albert-ai-butler', $scripts[ Assets::DATAVIEWS_HANDLE ]->textdomain );
	}
}
