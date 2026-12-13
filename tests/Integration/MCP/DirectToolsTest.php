<?php
/**
 * Abilities offered as their own MCP tool.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\MCP\DirectTools;
use Albert\MCP\Server;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;
use WP_Error;

/**
 * View Image is a tool of its own: listed for who may use it, refused through execute-ability.
 *
 * @covers \Albert\MCP\DirectTools
 */
class DirectToolsTest extends TestCase {

	/**
	 * Log in as an editor with every ability switched on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [] );
	}

	/**
	 * The server lists View Image beside the meta-tools.
	 *
	 * @return void
	 */
	public function test_view_image_is_a_server_tool(): void {
		$this->assertSame( [ 'albert/view-image' ], DirectTools::registered() );
	}

	/**
	 * Both spellings of the tool name lead to the ability; other tools to nothing.
	 *
	 * @return void
	 */
	public function test_tool_names_in_either_spelling(): void {
		$this->assertSame( 'albert/view-image', DirectTools::ability_for( 'albert-view-image' ) );
		$this->assertSame( 'albert/view-image', DirectTools::ability_for( 'albert/view-image' ) );
		$this->assertNull( DirectTools::ability_for( 'albert-view-media' ) );
		$this->assertNull( DirectTools::ability_for( 'mcp-adapter-execute-ability' ) );
	}

	/**
	 * Listed when switched on and permitted; not when switched off or for a subscriber.
	 *
	 * @return void
	 */
	public function test_listed_only_when_usable(): void {
		$this->assertTrue( DirectTools::is_listed( 'albert/view-image' ) );

		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );
		$this->assertFalse( DirectTools::is_listed( 'albert/view-image' ) );

		update_option( 'albert_disabled_abilities', [] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( DirectTools::is_listed( 'albert/view-image' ) );
	}

	/**
	 * Through execute-ability the image would arrive as text, so the call names the tool instead.
	 *
	 * @return void
	 */
	public function test_execute_ability_names_the_tool(): void {
		$tools = new DirectTools();

		foreach ( [ 'mcp-adapter-execute-ability', 'mcp-adapter/execute-ability' ] as $tool ) {
			$result = $tools->refuse_through_execute( [ 'ability_name' => 'albert/view-image' ], $tool, null, $this->server() );

			$this->assertInstanceOf( WP_Error::class, $result, $tool );
			$this->assertStringContainsString( 'albert-view-image', $result->get_error_message() );
		}
	}

	/**
	 * Other abilities, get-info and other servers pass.
	 *
	 * @return void
	 */
	public function test_everything_else_passes(): void {
		$tools = new DirectTools();
		$args  = [ 'ability_name' => 'albert/view-media' ];
		$image = [ 'ability_name' => 'albert/view-image' ];

		$this->assertSame( $args, $tools->refuse_through_execute( $args, 'mcp-adapter-execute-ability', null, $this->server() ) );
		$this->assertSame( $image, $tools->refuse_through_execute( $image, 'mcp-adapter-get-ability-info', null, $this->server() ) );
		$this->assertSame( $image, $tools->refuse_through_execute( $image, 'mcp-adapter-execute-ability', null, $this->server( 'someone-else' ) ) );
	}

	/**
	 * An MCP server with the given id.
	 *
	 * @param string $id Server id.
	 *
	 * @return McpServer
	 */
	private function server( string $id = Server::SERVER_ID ): McpServer {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $id );

		return $server;
	}
}
