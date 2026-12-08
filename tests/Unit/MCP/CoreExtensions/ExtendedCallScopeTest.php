<?php
/**
 * Unit tests for ExtendedCallScope.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\MCP\CoreExtensions;

require_once dirname( __DIR__, 2 ) . '/stubs/wordpress.php';

use Albert\MCP\CoreExtensions\ExtendedCallScope;
use Albert\MCP\Server;
use PHPUnit\Framework\TestCase;
use WP\MCP\Core\McpServer;

/**
 * Albert's server and the adapter's default server are extended; any other server is not.
 *
 * @covers \Albert\MCP\CoreExtensions\ExtendedCallScope
 */
class ExtendedCallScopeTest extends TestCase {

	/**
	 * Server ids and whether their calls are extended.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function servers(): array {
		return [
			'Albert\'s server'          => [ Server::SERVER_ID, true ],
			'the adapter\'s default'   => [ ExtendedCallScope::DEFAULT_SERVER_ID, true ],
			'another plugin\'s server' => [ 'woocommerce-mcp', false ],
		];
	}

	/**
	 * Decided by the server id.
	 *
	 * @dataProvider servers
	 *
	 * @param string $id       Server id.
	 * @param bool   $extended Whether its calls are extended.
	 *
	 * @return void
	 */
	public function test_by_server( string $id, bool $extended ): void {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $id );

		$this->assertSame( $extended, ( new ExtendedCallScope() )->applies( $server ) );
	}

	/**
	 * No server, as for REST or a direct execute(), is never extended.
	 *
	 * @return void
	 */
	public function test_no_server_is_not_extended(): void {
		$this->assertFalse( ( new ExtendedCallScope() )->applies( null ) );
		$this->assertFalse( ( new ExtendedCallScope() )->applies( new \stdClass() ) );
	}
}
