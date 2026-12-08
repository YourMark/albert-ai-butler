<?php
/**
 * Unit tests for the reason an endpoint address set in code is refused.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Admin\Dashboard;

use Albert\Admin\Dashboard\Attention;
use PHPUnit\Framework\TestCase;

/**
 * Each check `wp_http_validate_url()` makes, said in words an owner can act on.
 *
 * @covers \Albert\Admin\Dashboard\Attention::external_url_problem
 */
class ExternalUrlProblemTest extends TestCase {

	/**
	 * One reason per refused address, in the order the validator checks.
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
	 * Refused addresses and their reasons. None needs a DNS lookup.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused_addresses(): array {
		return [
			'no scheme'         => [ 'tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'other scheme'      => [ 'ftp://tunnel.example.com', 'it doesn\'t start with http:// or https://' ],
			'no host'           => [ 'https://', 'it has no host name' ],
			'credentials'       => [ 'https://user:secret@tunnel.example.com', 'it contains a user name or password' ],
			'ipv6'              => [ 'http://[::1]/', 'it is an IPv6 address' ],
			'unsupported port'  => [ 'http://203.0.113.10:3000', 'it uses port 3000' ],
			'private address'   => [ 'http://10.0.0.5', 'its host name points to a private or local network address' ],
			'loopback, port 80' => [ 'http://127.0.0.1:80', 'its host name points to a private or local network address' ],
		];
	}
}
