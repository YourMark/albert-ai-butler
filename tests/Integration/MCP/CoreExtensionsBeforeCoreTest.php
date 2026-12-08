<?php
/**
 * Integration tests for Albert's core extensions where core has no queries.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\MCP\Server;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;

/**
 * Without core's queries, as on WordPress 7.1 or where a host removed them, the extensions do nothing.
 *
 * @covers \Albert\MCP\CoreExtensions\Extensions
 */
class CoreExtensionsBeforeCoreTest extends TestCase {

	/**
	 * Skip where core's user query is registered.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_has_ability' ) || wp_has_ability( 'core/users-query' ) ) {
			$this->markTestSkipped( 'Needs a site without core\'s user query.' );
		}
	}

	/**
	 * A call naming the missing ability passes through untouched, for the adapter to report.
	 *
	 * @return void
	 */
	public function test_a_call_passes_through_untouched(): void {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$args = [
			'ability_name' => 'core/users-query',
			'parameters'   => [ 'where' => [ 'search' => 'Jane' ] ],
		];

		$this->assertSame( $args, apply_filters( 'mcp_adapter_pre_tool_call', $args, 'mcp-adapter-execute-ability', null, $server ) );

		$info = [ 'error' => 'not found' ];
		$this->assertSame( $info, apply_filters( 'mcp_adapter_tool_call_result', $info, [ 'ability_name' => 'core/users-query' ], 'mcp-adapter-get-ability-info', null, $server ) );
	}
}
