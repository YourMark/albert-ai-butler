<?php
/**
 * Integration tests for the path-insertion form of the discovery URLs.
 *
 * No rewrite rule covers this form, so only a request through WordPress shows
 * that it is served without the 404 WordPress set for it.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\OAuth;

use Albert\Tests\TestCase;

/**
 * Path-insertion discovery tests.
 *
 * @covers \Albert\OAuth\Endpoints\OAuthDiscovery
 */
class PathInsertionDiscoveryTest extends TestCase {

	/**
	 * Use pretty permalinks.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * This site's own issuer path is served, not a 404.
	 *
	 * @return void
	 */
	public function test_own_issuer_path_is_served(): void {
		$this->go_to( home_url( '/.well-known/oauth-authorization-server/wp-json/albert/v1/oauth' ) );

		$this->assertSame( 'authorization-server', get_query_var( 'albert_oauth_discovery' ) );
		$this->assertFalse( is_404() );
	}

	/**
	 * The issuer path of an install in a subdirectory is a 404.
	 *
	 * @return void
	 */
	public function test_other_install_issuer_path_is_a_404(): void {
		$this->go_to( home_url( '/.well-known/oauth-authorization-server/payment-demo/wp-json/albert/v1/oauth' ) );

		$this->assertSame( '', get_query_var( 'albert_oauth_discovery' ) );
		$this->assertTrue( is_404() );
	}
}
