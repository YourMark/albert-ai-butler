<?php
/**
 * Unit tests for the reason an endpoint address set in code is refused.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\MCP;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';

use Albert\MCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Each check `wp_http_validate_url()` makes, said in words an owner can act on.
 *
 * @covers \Albert\MCP\Server::external_url_reason
 */
class ExternalUrlReasonTest extends TestCase {

	/**
	 * Start without cached reasons or filter overrides.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['albert_test_transients']     = [];
		$GLOBALS['albert_test_filter_returns'] = [];
	}

	/**
	 * Clean up the globals.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['albert_test_transients'], $GLOBALS['albert_test_filter_returns'] );
		parent::tearDown();
	}

	/**
	 * One reason per refused address, checked in WordPress's order.
	 *
	 * @dataProvider refused_addresses
	 *
	 * @param string $url    The refused address.
	 * @param string $reason What the owner reads.
	 *
	 * @return void
	 */
	public function test_names_the_reason( string $url, string $reason ): void {
		$this->assertSame( $reason, Server::external_url_reason( $url ) );
	}

	/**
	 * Refused addresses and their reasons. None needs a DNS lookup.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_addresses(): array {
		return [
			'no scheme'            => [ 'tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'other scheme'         => [ 'ftp://tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'nothing after scheme' => [ 'https://', 'it is not a valid web address' ],
			'port out of range'    => [ 'https://example.com:99999', 'it is not a valid web address' ],
			'no host'              => [ 'https:///path', 'it is not a valid web address' ],
			'credentials'          => [ 'https://user:secret@tunnel.example.com', 'it contains a user name or password' ],
			'ipv6'                 => [ 'http://[::1]/', 'it is an IPv6 address' ],
			'bad character'        => [ 'https://exa[mple.com', 'its host name contains a character a host name can\'t have' ],
			'private address'      => [ 'http://10.0.0.5', 'it points to a private or local network address' ],
			'loopback, port 80'    => [ 'http://127.0.0.1:80', 'it points to a private or local network address' ],
			'private before port'  => [ 'http://10.0.0.5:3000', 'it points to a private or local network address' ],
			'public, port refused' => [ 'http://8.8.8.8:3000', 'it uses port 3000, which WordPress doesn\'t allow' ],
			'public, port allowed' => [ 'http://8.8.8.8:8080', 'WordPress doesn\'t accept it as a safe address' ],
		];
	}

	/**
	 * A site that allows another port gets no port complaint.
	 *
	 * @return void
	 */
	public function test_reads_the_allowed_ports_filter(): void {
		$GLOBALS['albert_test_filter_returns']['http_allowed_safe_ports'] = [ 80, 443, 3000 ];

		$this->assertSame( 'WordPress doesn\'t accept it as a safe address', Server::external_url_reason( 'http://8.8.8.8:3000' ) );
	}

	/**
	 * A host a site marks external is not called private.
	 *
	 * @return void
	 */
	public function test_reads_the_host_is_external_filter(): void {
		$GLOBALS['albert_test_filter_returns']['http_request_host_is_external'] = true;

		$this->assertSame( 'it uses port 3000, which WordPress doesn\'t allow', Server::external_url_reason( 'http://10.0.0.5:3000' ) );
	}

	/**
	 * The answer is kept as a code, so the DNS lookup is not repeated on every
	 * load and each reader gets the reason in their own language.
	 *
	 * @return void
	 */
	public function test_caches_the_reason(): void {
		Server::external_url_reason( 'http://10.0.0.5' );

		$this->assertSame( [ 'albert_external_url_reason_' . md5( 'http://10.0.0.5' ) ], array_keys( $GLOBALS['albert_test_transients'] ) );
		$this->assertSame( [ 'private' ], array_values( $GLOBALS['albert_test_transients'] ) );
	}
}
