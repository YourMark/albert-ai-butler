<?php
/**
 * Unit tests for which plugins find-plugins shows on a network.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Abilities;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';
require_once dirname( __DIR__ ) . '/stubs/wordpress-site.php';
require_once __DIR__ . '/find-plugins-stubs.php';

use Albert\Abilities\WordPress\Plugins\FindPlugins;
use PHPUnit\Framework\TestCase;

/**
 * Find Plugins visibility tests.
 *
 * @covers \Albert\Abilities\WordPress\Plugins\FindPlugins
 */
class FindPluginsTest extends TestCase {

	/**
	 * A network with a site plugin, a network-active one and an inactive network-only one.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['albert_test_hooks']           = [];
		$GLOBALS['albert_test_site']            = [ 'multisite' => true ];
		$GLOBALS['albert_test_plugins']         = [
			'site/site.php'       => [ 'Name' => 'Site' ],
			'network/network.php' => [ 'Name' => 'Network active' ],
			'only/only.php'       => [
				'Name'    => 'Network only',
				'Network' => true,
			],
			'only-on/only-on.php' => [
				'Name'    => 'Network only, active here',
				'Network' => true,
			],
		];
		$GLOBALS['albert_test_active_plugins']  = [ 'site/site.php', 'only-on/only-on.php' ];
		$GLOBALS['albert_test_network_plugins'] = [ 'network/network.php' ];
	}

	/**
	 * Clear the globals this test set.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset(
			$GLOBALS['albert_test_site'],
			$GLOBALS['albert_test_caps'],
			$GLOBALS['albert_test_filter_returns'],
			$GLOBALS['albert_test_plugins'],
			$GLOBALS['albert_test_active_plugins'],
			$GLOBALS['albert_test_network_plugins']
		);
		parent::tearDown();
	}

	/**
	 * The plugin files the ability lists.
	 *
	 * @return list<string>
	 */
	private function listed(): array {
		$result = ( new FindPlugins() )->execute( [] );

		return array_column( $result['plugins'], 'plugin' );
	}

	/**
	 * A site administrator sees what the Plugins screen shows them: no network plugins.
	 *
	 * @return void
	 */
	public function test_a_site_administrator_does_not_see_network_plugins(): void {
		$GLOBALS['albert_test_caps'] = [ 'activate_plugins' ];

		$this->assertSame( [ 'site/site.php', 'only-on/only-on.php' ], $this->listed() );
	}

	/**
	 * A network administrator sees every plugin.
	 *
	 * @return void
	 */
	public function test_a_network_administrator_sees_every_plugin(): void {
		$GLOBALS['albert_test_caps'] = [ 'activate_plugins', 'manage_network_plugins' ];

		$this->assertCount( 4, $this->listed() );
	}

	/**
	 * The network can show its plugins to site administrators, as on the Plugins screen.
	 *
	 * @return void
	 */
	public function test_the_network_can_show_its_plugins(): void {
		$GLOBALS['albert_test_caps'] = [ 'activate_plugins' ];
		$GLOBALS['albert_test_filter_returns']['show_network_active_plugins'] = true;

		$this->assertCount( 4, $this->listed() );
	}

	/**
	 * A single site lists everything.
	 *
	 * @return void
	 */
	public function test_a_single_site_lists_every_plugin(): void {
		$GLOBALS['albert_test_site'] = [ 'multisite' => false ];
		$GLOBALS['albert_test_caps'] = [ 'activate_plugins' ];

		$this->assertCount( 4, $this->listed() );
	}

	/**
	 * A plugin hidden from the Plugins screen through `all_plugins` stays hidden.
	 *
	 * @return void
	 */
	public function test_honours_all_plugins(): void {
		$GLOBALS['albert_test_site']                          = [ 'multisite' => false ];
		$GLOBALS['albert_test_filter_returns']['all_plugins'] = [ 'site/site.php' => [ 'Name' => 'Site' ] ];

		$this->assertSame( [ 'site/site.php' ], $this->listed() );
	}
}
