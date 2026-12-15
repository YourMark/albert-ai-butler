<?php
/**
 * Unit tests for OAuthDiscovery .well-known routing.
 *
 * Covers the trailing-slash hardening: parse_request interception and
 * URL-based canonical redirect suppression. These two pieces make the
 * OAuth discovery endpoints reachable when the request arrives with a
 * trailing slash (as some hosts add at the edge) regardless of whether
 * the stored rewrite_rules option contains the optional-slash pattern.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\OAuth;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';

use Albert\OAuth\Endpoints\OAuthDiscovery;
use PHPUnit\Framework\TestCase;
use WP;

/**
 * OAuthDiscovery routing tests.
 *
 * @covers \Albert\OAuth\Endpoints\OAuthDiscovery
 */
class OAuthDiscoveryTest extends TestCase {

	/**
	 * Subject under test.
	 *
	 * @var OAuthDiscovery
	 */
	private OAuthDiscovery $discovery;

	/**
	 * Reset transient state before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->discovery        = new OAuthDiscovery();
		$_SERVER['REQUEST_URI'] = '/';
	}

	/**
	 * Clean up $_SERVER state.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $GLOBALS['albert_test_home_url'] );
		parent::tearDown();
	}

	/**
	 * Run maybe_intercept_well_known against a request URI.
	 *
	 * @param string $request_uri Value to place in $_SERVER['REQUEST_URI'].
	 *
	 * @return WP The WP instance after the callback ran.
	 */
	private function intercept( string $request_uri ): WP {
		$_SERVER['REQUEST_URI'] = $request_uri;
		$wp                     = new WP();

		$this->discovery->maybe_intercept_well_known( $wp );

		return $wp;
	}

	// ─── maybe_intercept_well_known ───────────────────────────────────

	/**
	 * Path without a trailing slash sets the protected-resource query var.
	 *
	 * @return void
	 */
	public function test_intercepts_protected_resource_without_trailing_slash(): void {
		$wp = $this->intercept( '/.well-known/oauth-protected-resource' );

		$this->assertSame( 'protected-resource', $wp->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * Path with a trailing slash also sets the query var (the bug fix).
	 *
	 * @return void
	 */
	public function test_intercepts_protected_resource_with_trailing_slash(): void {
		$wp = $this->intercept( '/.well-known/oauth-protected-resource/' );

		$this->assertSame( 'protected-resource', $wp->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * Authorization-server path is intercepted with or without trailing slash.
	 *
	 * @return void
	 */
	public function test_intercepts_authorization_server_paths(): void {
		$without = $this->intercept( '/.well-known/oauth-authorization-server' );
		$with    = $this->intercept( '/.well-known/oauth-authorization-server/' );

		$this->assertSame( 'authorization-server', $without->query_vars['albert_oauth_discovery'] ?? null );
		$this->assertSame( 'authorization-server', $with->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * The RFC 8414 §3.1 path-insertion form is intercepted.
	 *
	 * A strict client looks up `/.well-known/oauth-authorization-server/<issuer
	 * path>` rather than the append form Albert also serves. This is the row the
	 * user's conformance test measured as a 404.
	 *
	 * @return void
	 */
	public function test_intercepts_authorization_server_path_insertion_form(): void {
		$wp = $this->intercept( '/.well-known/oauth-authorization-server/wp-json/albert/v1/oauth' );

		$this->assertSame( 'authorization-server', $wp->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * The RFC 9728 §3.1 path-insertion form is intercepted.
	 *
	 * @return void
	 */
	public function test_intercepts_protected_resource_path_insertion_form(): void {
		$wp = $this->intercept( '/.well-known/oauth-protected-resource/wp-json/albert/v1/mcp' );

		$this->assertSame( 'protected-resource', $wp->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * Discovery URLs per site, and the document each one gets.
	 *
	 * @return array<string, array{string, string, string|null}>
	 */
	public static function path_insertion_urls(): array {
		$root = 'https://example.test';
		$sub  = 'https://example.test/payment-demo';
		$as   = '/.well-known/oauth-authorization-server/';
		$pr   = '/.well-known/oauth-protected-resource/';

		return [
			'root, own issuer, trailing slash'     => [ $root, $as . 'wp-json/albert/v1/oauth/', 'authorization-server' ],
			'root, own resource, trailing slash'   => [ $root, $pr . 'wp-json/albert/v1/mcp/', 'protected-resource' ],
			'root, issuer looked up by endpoint'   => [ $root, $as . 'wp-json/albert/v1/mcp', 'authorization-server' ],
			'root, path that is not Albert\'s'     => [ $root, $as . 'shop/issuer', null ],
			'root, other namespace'                => [ $root, $as . 'shop/wp-json/other/v1/oauth', null ],
			'root, longer than own path'           => [ $root, $as . 'wp-json/albert/v1/oauth/extra', null ],
			'subdirectory, own issuer'             => [ $sub, $as . 'payment-demo/wp-json/albert/v1/oauth', 'authorization-server' ],
			'subdirectory, own resource'           => [ $sub, $pr . 'payment-demo/wp-json/albert/v1/mcp', 'protected-resource' ],
			'subdirectory, under its own path'     => [ $sub, '/payment-demo' . $as . 'wp-json/albert/v1/oauth', 'authorization-server' ],
			'subdirectory, encoded directory name' => [ 'https://example.test/café', $as . 'caf%C3%A9/wp-json/albert/v1/oauth', 'authorization-server' ],
		];
	}

	/**
	 * The path-insertion form is answered for this site's own paths only.
	 *
	 * @dataProvider path_insertion_urls
	 *
	 * @param string      $home     The site's home URL.
	 * @param string      $uri      The request URI.
	 * @param string|null $expected The document served, or null for none.
	 *
	 * @return void
	 */
	public function test_path_insertion_form_is_limited_to_own_paths( string $home, string $uri, ?string $expected ): void {
		$GLOBALS['albert_test_home_url'] = $home;

		$this->assertSame( $expected, $this->intercept( $uri )->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * An answered request drops the 404 WordPress set when no rewrite rule matched.
	 *
	 * @return void
	 */
	public function test_intercepting_clears_the_404(): void {
		$_SERVER['REQUEST_URI'] = '/.well-known/oauth-authorization-server/wp-json/albert/v1/oauth';
		$wp                     = new WP();
		$wp->query_vars         = [ 'error' => '404' ];

		$this->discovery->maybe_intercept_well_known( $wp );

		$this->assertSame( [ 'albert_oauth_discovery' => 'authorization-server' ], $wp->query_vars );
	}

	/**
	 * A discovery object that records redirects instead of sending them.
	 *
	 * @param string $base_url The origin redirects are built on.
	 *
	 * @return OAuthDiscovery
	 */
	private function recording_discovery( string $base_url ): OAuthDiscovery {
		return new class( $base_url ) extends OAuthDiscovery {

			/**
			 * Locations redirect() was called with.
			 *
			 * @var string[]
			 */
			public array $redirects = [];

			/**
			 * Set the origin.
			 *
			 * @param string $origin The origin redirects are built on.
			 */
			public function __construct( private string $origin ) {}

			/**
			 * Record the location.
			 *
			 * @param string $location The location.
			 *
			 * @return void
			 */
			protected function redirect( string $location ): void {
				$this->redirects[] = $location;
			}

			/**
			 * The configured origin.
			 *
			 * @return string
			 */
			protected function base_url(): string {
				return $this->origin;
			}
		};
	}

	/**
	 * Requests for another address, and where each is sent.
	 *
	 * @return array<string, array{string, string, string, string|null}>
	 */
	public static function other_address_requests(): array {
		$root = 'https://example.test';
		$sub  = 'https://example.test/blog';
		$as   = '/.well-known/oauth-authorization-server/';
		$pr   = '/.well-known/oauth-protected-resource/';
		$to   = '/wp-json/albert/v1/oauth/metadata';

		return [
			'subdirectory issuer'               => [ $root, $root, $as . 'shop/wp-json/albert/v1/oauth', $root . '/shop' . $to ],
			'subdirectory resource'             => [ $root, $root, $pr . 'shop/wp-json/albert/v1/mcp', $root . '/shop/wp-json/albert/v1/oauth/resource' ],
			'from a subdirectory site'          => [ $sub, $sub, $as . 'shop/wp-json/albert/v1/oauth', $root . '/shop' . $to ],
			'port'                              => [ $root, 'https://example.test:8443', $as . 'shop/wp-json/albert/v1/oauth', 'https://example.test:8443/shop' . $to ],
			'external URL host'                 => [ $root, 'https://tunnel.example.org/sub', $as . 'shop/wp-json/albert/v1/oauth', 'https://tunnel.example.org/shop' . $to ],
			'encoded segment'                   => [ $root, $root, $as . 'caf%C3%A9/a%3Fb/wp-json/albert/v1/oauth', $root . '/caf%C3%A9/a%3Fb' . $to ],
			'another host in the path'          => [ $root, $root, $as . '/evil.test/wp-json/albert/v1/oauth', $root . '/evil.test' . $to ],
			'dot-dot segment'                   => [ $root, $root, $as . 'shop/../wp-json/albert/v1/oauth', null ],
			'encoded dot-dot segment'           => [ $root, $root, $as . '%2e%2e/wp-json/albert/v1/oauth', null ],
			'dot segment'                       => [ $root, $root, $as . './wp-json/albert/v1/oauth', null ],
			'not an Albert path'                => [ $root, $root, $as . 'shop/issuer', null ],
			'under a subdirectory site\'s path' => [ $sub, $sub, '/blog' . $as . 'shop/wp-json/albert/v1/oauth', null ],
		];
	}

	/**
	 * Another Albert address is redirected on this origin, and nothing else is.
	 *
	 * @dataProvider other_address_requests
	 *
	 * @param string      $home     The site's home URL.
	 * @param string      $base_url The origin redirects are built on.
	 * @param string      $uri      The request URI.
	 * @param string|null $expected The location, or null for no redirect.
	 *
	 * @return void
	 */
	public function test_other_address_location( string $home, string $base_url, string $uri, ?string $expected ): void {
		$GLOBALS['albert_test_home_url'] = $home;
		$_SERVER['REQUEST_URI']          = $uri;
		$discovery                       = $this->recording_discovery( $base_url );
		$wp                              = new WP();

		$discovery->maybe_intercept_well_known( $wp );

		$this->assertSame( $expected === null ? [] : [ $expected ], $discovery->redirects );
		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $wp->query_vars );
	}

	/**
	 * A stale stored rule that set the var for a path that is not this site's is overruled.
	 *
	 * @return void
	 */
	public function test_stale_rule_var_is_dropped_for_other_paths(): void {
		$_SERVER['REQUEST_URI'] = '/.well-known/oauth-authorization-server/shop/issuer';
		$wp                     = new WP();
		$wp->query_vars         = [ 'albert_oauth_discovery' => 'authorization-server' ];

		$this->discovery->maybe_intercept_well_known( $wp );

		$this->assertSame( [ 'error' => '404' ], $wp->query_vars );
	}

	/**
	 * A root site lists each own path once.
	 *
	 * @return void
	 */
	public function test_own_paths_have_no_duplicates_for_a_root_site(): void {
		$method = new \ReflectionMethod( OAuthDiscovery::class, 'own_paths' );
		$method->setAccessible( true );

		$this->assertSame( [ 'wp-json/albert/v1/oauth', 'wp-json/albert/v1/mcp' ], $method->invoke( $this->discovery ) );
	}

	/**
	 * A query string after the path does not block interception.
	 *
	 * @return void
	 */
	public function test_intercepts_when_query_string_present(): void {
		$wp = $this->intercept( '/.well-known/oauth-protected-resource/?foo=bar' );

		$this->assertSame( 'protected-resource', $wp->query_vars['albert_oauth_discovery'] ?? null );
	}

	/**
	 * Unrelated paths (including other .well-known/* endpoints) are left alone.
	 *
	 * @return void
	 */
	public function test_does_not_intercept_unrelated_paths(): void {
		$home         = $this->intercept( '/' );
		$post         = $this->intercept( '/sample-post/' );
		$other_well   = $this->intercept( '/.well-known/acme-challenge/abc' );
		$close_but_no = $this->intercept( '/.well-known/oauth-protected-resource-extra' );

		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $home->query_vars );
		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $post->query_vars );
		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $other_well->query_vars );
		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $close_but_no->query_vars );
	}

	/**
	 * Missing $_SERVER['REQUEST_URI'] (CLI etc.) does not raise a notice.
	 *
	 * @return void
	 */
	public function test_handles_missing_request_uri(): void {
		unset( $_SERVER['REQUEST_URI'] );
		$wp = new WP();

		$this->discovery->maybe_intercept_well_known( $wp );

		$this->assertArrayNotHasKey( 'albert_oauth_discovery', $wp->query_vars );
	}

	// ─── prevent_canonical_redirect ──────────────────────────────────

	/**
	 * Canonical redirect is suppressed for both endpoints, with or without slash.
	 *
	 * @return void
	 */
	public function test_canonical_redirect_suppressed_for_well_known_endpoints(): void {
		$urls = [
			'https://example.test/.well-known/oauth-protected-resource',
			'https://example.test/.well-known/oauth-protected-resource/',
			'https://example.test/.well-known/oauth-authorization-server',
			'https://example.test/.well-known/oauth-authorization-server/',
			'https://example.test/.well-known/oauth-authorization-server/wp-json/albert/v1/oauth',
			'https://example.test/.well-known/oauth-protected-resource/wp-json/albert/v1/mcp',
			// Not Albert's: the client needs the 404, not a guessed post.
			'https://example.test/.well-known/oauth-authorization-server/shop/issuer',
			'https://example.test/.well-known/openid-configuration/wp-json/albert/v1/oauth',
		];

		foreach ( $urls as $url ) {
			$result = $this->discovery->prevent_canonical_redirect(
				'https://example.test/redirected',
				$url
			);

			$this->assertFalse(
				$result,
				sprintf( 'Expected canonical redirect to be suppressed for %s', $url )
			);
		}
	}

	/**
	 * Unrelated URLs pass through the canonical redirect filter unchanged.
	 *
	 * @return void
	 */
	public function test_canonical_redirect_untouched_for_other_urls(): void {
		$redirect = 'https://example.test/redirected';

		$result = $this->discovery->prevent_canonical_redirect(
			$redirect,
			'https://example.test/some-post/'
		);

		$this->assertSame( $redirect, $result );
	}

	/**
	 * Canonical redirect is left alone for non-Albert .well-known paths.
	 *
	 * @return void
	 */
	public function test_canonical_redirect_untouched_for_other_well_known_paths(): void {
		$redirect = 'https://example.test/redirected';

		$result = $this->discovery->prevent_canonical_redirect(
			$redirect,
			'https://example.test/.well-known/acme-challenge/abc'
		);

		$this->assertSame( $redirect, $result );
	}
}
