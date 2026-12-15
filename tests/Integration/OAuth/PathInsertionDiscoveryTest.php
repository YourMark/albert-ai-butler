<?php
/**
 * Integration tests for the path-insertion form of the discovery URLs.
 *
 * No rewrite rule covers this form, so only a request through WordPress shows
 * that it is served without the 404 WordPress set for it, or sent on.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\OAuth;

use Albert\MCP\Server;
use Albert\OAuth\ServerMetadata;
use Albert\Tests\TestCase;
use RuntimeException;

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
	 * A language folder WPML adds to a bare `home_url()` stays out of the metadata,
	 * and the connector URL's own discovery path is still served.
	 *
	 * @return void
	 */
	public function test_language_folder_in_home_url_does_not_change_the_resource(): void {
		$root     = home_url();
		$endpoint = Server::get_endpoint_url();

		add_filter(
			'home_url',
			static fn( string $url, $path ): string => trim( (string) $path, '/' ) === '' ? rtrim( $url, '/' ) . '/pt/' : $url,
			10,
			2
		);

		$this->assertSame( $endpoint, ServerMetadata::protected_resource()['resource'] );
		$this->assertSame( $root . '/wp-json/albert/v1/oauth', ServerMetadata::issuer_url() );

		$this->go_to( $root . '/.well-known/oauth-protected-resource/wp-json/albert/v1/mcp' );

		$this->assertSame( 'protected-resource', get_query_var( 'albert_oauth_discovery' ) );
	}

	/**
	 * Requests for another Albert address on the domain, and where each is sent.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function other_addresses(): array {
		$as = '/.well-known/oauth-authorization-server/';
		$pr = '/.well-known/oauth-protected-resource/';

		return [
			'subdirectory issuer'          => [ $as . 'payment-demo/wp-json/albert/v1/oauth', '/payment-demo/wp-json/albert/v1/oauth/metadata' ],
			'subdirectory issuer, slash'   => [ $as . 'payment-demo/wp-json/albert/v1/oauth/', '/payment-demo/wp-json/albert/v1/oauth/metadata' ],
			'subdirectory resource'        => [ $pr . 'payment-demo/wp-json/albert/v1/mcp', '/payment-demo/wp-json/albert/v1/oauth/resource' ],
			'language, issuer by endpoint' => [ $as . 'nl/wp-json/albert/v1/mcp', '/nl/wp-json/albert/v1/oauth/metadata' ],
			'encoded directory name'       => [ $as . 'caf%C3%A9/wp-json/albert/v1/oauth', '/caf%C3%A9/wp-json/albert/v1/oauth/metadata' ],
			'another host in the path'     => [ $as . '/evil.test/wp-json/albert/v1/oauth', '/evil.test/wp-json/albert/v1/oauth/metadata' ],
		];
	}

	/**
	 * Another Albert address is sent to its own document, on this domain.
	 *
	 * @dataProvider other_addresses
	 *
	 * @param string $uri      The request URI.
	 * @param string $expected The path redirected to.
	 *
	 * @return void
	 */
	public function test_other_address_is_redirected_to_its_own_document( string $uri, string $expected ): void {
		// Stops before the exit that follows the redirect.
		add_filter(
			'wp_redirect',
			static function ( string $location ): never {
				throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Read by the test.
			}
		);

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessageMatches( '#^' . preg_quote( home_url( $expected ), '#' ) . '$#' );

		$this->go_to( home_url( $uri ) );
	}

	/**
	 * A redirect a filter empties falls through to a 404, not an empty 200.
	 *
	 * @return void
	 */
	public function test_emptied_redirect_falls_through_to_a_404(): void {
		add_filter( 'wp_redirect', '__return_empty_string' );

		$this->go_to( home_url( '/.well-known/oauth-authorization-server/payment-demo/wp-json/albert/v1/oauth' ) );

		$this->assertTrue( is_404() );
	}

	/**
	 * A path with a dot segment is not redirected.
	 *
	 * @return void
	 */
	public function test_dot_segment_is_not_redirected(): void {
		add_filter(
			'wp_redirect',
			static function (): never {
				throw new RuntimeException( 'Redirected' );
			}
		);

		$this->go_to( home_url( '/.well-known/oauth-authorization-server/shop/%2e%2e/wp-json/albert/v1/oauth' ) );

		$this->assertTrue( is_404() );
	}

	/**
	 * A path that is not an Albert address is a 404.
	 *
	 * @return void
	 */
	public function test_path_that_is_not_alberts_is_a_404(): void {
		$this->go_to( home_url( '/.well-known/oauth-authorization-server/shop/issuer' ) );

		$this->assertSame( '', get_query_var( 'albert_oauth_discovery' ) );
		$this->assertTrue( is_404() );
	}
}
