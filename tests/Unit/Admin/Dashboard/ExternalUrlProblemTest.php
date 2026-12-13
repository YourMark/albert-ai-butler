<?php
/**
 * Unit tests for the reason an endpoint address set in code is refused.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Admin\Dashboard;

require_once dirname( __DIR__, 2 ) . '/stubs/wordpress.php';

use Albert\Admin\Dashboard\Attention;
use PHPUnit\Framework\TestCase;

/**
 * Each check `wp_http_validate_url()` makes, said in words an owner can act on.
 *
 * @covers \Albert\Admin\Dashboard\Attention::external_url_problem
 */
class ExternalUrlProblemTest extends TestCase {

	/**
	 * One reason per refused address, checked in the validator's order.
	 *
	 * @dataProvider refused_addresses
	 *
	 * @param string $url    The refused address.
	 * @param string $reason What the owner reads.
	 *
	 * @return void
	 */
	public function test_names_the_reason( string $url, string $reason ): void {
		$this->assertSame( $reason, Attention::external_url_problem( $url ) );
	}

	/**
	 * A port the site allows through `http_allowed_safe_ports` is not the reason.
	 *
	 * @return void
	 */
	public function test_follows_the_filtered_ports(): void {
		$GLOBALS['albert_test_filter_returns']['http_allowed_safe_ports'] = [ 80, 443, 3000 ];

		try {
			$this->assertSame( 'WordPress does not accept it as a safe web address', Attention::external_url_problem( 'http://8.8.8.8:3000' ) );
			$this->assertSame( 'it uses port 8080', Attention::external_url_problem( 'http://8.8.8.8:8080' ) );
		} finally {
			unset( $GLOBALS['albert_test_filter_returns']['http_allowed_safe_ports'] );
		}
	}

	/**
	 * Refused addresses and their reasons. None needs a DNS lookup.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_addresses(): array {
		return [
			'no scheme'              => [ 'tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'other scheme'           => [ 'ftp://tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'nothing after scheme'   => [ 'https://', 'it is not a complete web address' ],
			'port out of range'      => [ 'https://example.com:99999', 'its port is not a valid port number' ],
			'port not a number'      => [ 'https://example.com:abc/path', 'its port is not a valid port number' ],
			'credentials'            => [ 'https://user:secret@tunnel.example.com', 'it contains a user name or password' ],
			'ipv6'                   => [ 'http://[::1]/', 'it is an IPv6 address' ],
			'unsupported port'       => [ 'http://8.8.8.8:3000', 'it uses port 3000' ],
			'private address'        => [ 'http://10.0.0.5', 'its host name points to a private or local network address' ],
			'private before port'    => [ 'http://10.0.0.5:3000', 'its host name points to a private or local network address' ],
			'loopback, port 80'      => [ 'http://127.0.0.1:80', 'its host name points to a private or local network address' ],
			'documentation range'    => [ 'http://203.0.113.10', 'its host name points to a private or local network address' ],
			'public, something else' => [ 'http://8.8.8.8/?a=1&amp;b=2', 'WordPress does not accept it as a safe web address' ],
		];
	}
}
