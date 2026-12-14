<?php
/**
 * Integration tests for the guard against the MCP Adapter's OAuth server.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\OAuth;

use Albert\OAuth\AdapterOAuthGuard;
use Albert\OAuth\Entities\AccessTokenEntity;
use Albert\OAuth\Entities\ClientEntity;
use Albert\OAuth\Server\KeyManager;
use Albert\Tests\TestCase;
use DateTimeImmutable;
use League\OAuth2\Server\CryptKey;
use ReflectionProperty;

/**
 * The adapter's OAuth server stays off, and never claims Albert's route.
 *
 * Runs against the hook names of WordPress/mcp-adapter#437 as the adapter
 * would call them.
 *
 * @covers \Albert\OAuth\AdapterOAuthGuard
 */
class AdapterOAuthGuardTest extends TestCase {

	/**
	 * The guard remembers its switch for the request; each test is a new one.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		self::forget_switch();
	}

	/**
	 * Leave no switch behind for later test classes.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		self::forget_switch();
		parent::tear_down();
	}

	/**
	 * Clear the guard's per-request memory.
	 *
	 * @return void
	 */
	private static function forget_switch(): void {
		( new ReflectionProperty( AdapterOAuthGuard::class, 'switched_off' ) )->setValue( null, false );
	}

	/**
	 * The main plugin file registers the guard, so it is in place before `plugins_loaded`.
	 *
	 * @return void
	 */
	public function test_the_adapter_server_is_off_by_default(): void {
		$this->assertFalse( apply_filters( 'oauth_server_enabled', true ) );
	}

	/**
	 * A site can let it run, through Albert's filter or the adapter's own.
	 *
	 * @return void
	 */
	public function test_a_site_can_turn_it_back_on(): void {
		add_filter( 'albert/oauth/disable_adapter_oauth_server', '__return_false' );
		$this->assertTrue( apply_filters( 'oauth_server_enabled', true ) );
		remove_filter( 'albert/oauth/disable_adapter_oauth_server', '__return_false' );

		add_filter( 'oauth_server_enabled', '__return_true' );
		$this->assertTrue( apply_filters( 'oauth_server_enabled', true ) );
	}

	/**
	 * Site Health names the switch only when the adapter asked and stayed off.
	 *
	 * @return void
	 */
	public function test_site_health_says_so_when_the_server_was_switched_off(): void {
		apply_filters( 'oauth_server_enabled', true );
		$tests = apply_filters( 'site_status_tests', [ 'direct' => [] ] );

		$this->assertArrayHasKey( 'albert_adapter_oauth_server', $tests['direct'] );
		$this->assertSame( 'good', call_user_func( $tests['direct']['albert_adapter_oauth_server']['test'] )['status'] );

		add_filter( 'oauth_server_enabled', '__return_true' );
		apply_filters( 'oauth_server_enabled', true );
		$tests = apply_filters( 'site_status_tests', [ 'direct' => [] ] );

		$this->assertArrayNotHasKey( 'albert_adapter_oauth_server', $tests['direct'], 'The site turned it back on.' );
	}

	/**
	 * A site without the adapter's server never sees the note.
	 *
	 * @return void
	 */
	public function test_no_site_health_result_when_the_adapter_never_asked(): void {
		$tests = apply_filters( 'site_status_tests', [ 'direct' => [] ] );

		$this->assertArrayNotHasKey( 'albert_adapter_oauth_server', $tests['direct'] );
	}

	/**
	 * Albert's MCP route is never one the adapter protects, also when the site lets its server run; others stay.
	 *
	 * @return void
	 */
	public function test_albert_routes_are_not_protected_by_the_adapter(): void {
		$routes = [ '/albert/v1/mcp', 'albert/v1/mcp/', '/mcp/mcp-adapter-default-server', '/albert-other/route' ];
		$others = [ '/mcp/mcp-adapter-default-server', '/albert-other/route' ];

		$this->assertSame( $others, apply_filters( 'oauth_server_protected_resources', $routes ) );

		add_filter( 'albert/oauth/disable_adapter_oauth_server', '__return_false' );
		$this->assertSame( $others, apply_filters( 'oauth_server_protected_resources', $routes ) );
	}

	/**
	 * The adapter's bearer check reads only tokens with its own prefix, so a running adapter server leaves Albert's alone.
	 *
	 * @return void
	 */
	public function test_albert_tokens_never_look_like_the_adapters(): void {
		$client = new ClientEntity();
		$client->setIdentifier( 'client' );

		$token = new AccessTokenEntity();
		$token->setIdentifier( 'token' );
		$token->setClient( $client );
		$token->setUserIdentifier( '1' );
		$token->setExpiryDateTime( new DateTimeImmutable( '+1 hour' ) );
		$token->setPrivateKey( new CryptKey( KeyManager::get_private_key(), null, false ) );

		$this->assertDoesNotMatchRegularExpression( '/^wpoa_(at|rt)_/', $token->toString() );
	}
}
