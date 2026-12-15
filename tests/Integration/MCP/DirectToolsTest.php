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
	 * The refusal is logged like any other refused call.
	 *
	 * @return void
	 */
	public function test_the_refusal_is_logged(): void {
		$logged = [];
		add_action(
			'albert/abilities/after_execute',
			static function ( $ability, $args, $result ) use ( &$logged ): void {
				$logged[] = [ $ability, $args, $result ];
			},
			10,
			3
		);

		( new DirectTools() )->refuse_through_execute(
			[
				'ability_name' => 'albert/view-image',
				'parameters'   => [ 'id' => 5 ],
			],
			'mcp-adapter-execute-ability',
			null,
			$this->server()
		);

		$this->assertCount( 1, $logged );
		$this->assertSame( 'albert/view-image', $logged[0][0] );
		$this->assertSame( [ 'id' => 5 ], $logged[0][1] );
		$this->assertSame( 'albert_direct_tool', $logged[0][2]->get_error_code() );
	}

	/**
	 * The server's tools/list keeps the tool while usable and drops it when switched off.
	 *
	 * @return void
	 */
	public function test_server_lists_the_tool_while_usable(): void {
		$tools = [ $this->tool( 'mcp-adapter-execute-ability' ), $this->tool( 'albert-view-image' ) ];

		$names = fn(): array => array_map( static fn( $tool ): string => $tool->getName(), ( new Server() )->hide_unauthorized_tools( $tools, $this->server() ) );

		$this->assertSame( [ 'mcp-adapter-execute-ability', 'albert-view-image' ], $names() );

		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );
		$this->assertSame( [ 'mcp-adapter-execute-ability' ], $names() );
	}

	/**
	 * A switched-off tool stays out of tools/list when a site lists tools it may not run.
	 *
	 * @return void
	 */
	public function test_a_switched_off_tool_is_not_listed_when_permission_filtering_is_off(): void {
		add_filter( 'albert/mcp/hide_unauthorized_tools', '__return_false' );
		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );

		$listed = ( new Server() )->hide_unauthorized_tools( [ $this->tool( 'mcp-adapter-execute-ability' ), $this->tool( 'albert-view-image' ) ], $this->server() );

		$this->assertSame( [ 'mcp-adapter-execute-ability' ], array_map( static fn( $tool ): string => $tool->getName(), $listed ) );
	}

	/**
	 * Calling a switched-off tool is refused before it runs, and the refusal has its log row.
	 *
	 * @return void
	 */
	public function test_a_switched_off_tool_is_refused(): void {
		$tools = new DirectTools();
		$args  = [ 'id' => 5 ];

		$this->assertSame( $args, $tools->refuse_switched_off( $args, 'albert-view-image', null, $this->server() ) );

		update_option( 'albert_disabled_abilities', [ 'albert/view-image' ] );
		DirectTools::take_reported();

		$refused = $tools->refuse_switched_off( $args, 'albert-view-image', null, $this->server() );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'ability_disabled', $refused->get_error_code() );
		$this->assertSame( $args, $tools->refuse_switched_off( $args, 'albert-view-image', null, $this->server( 'someone-else' ) ) );
	}

	/**
	 * Discovery and ability info tell the assistant to call the tool itself; other abilities and servers are left alone.
	 *
	 * @return void
	 */
	public function test_discovery_names_the_tool(): void {
		$tools = new DirectTools();
		$hint  = 'Call it as its own tool, albert-view-image, not through execute-ability.';
		$found = [
			'abilities' => [
				[
					'name'        => 'albert/view-image',
					'label'       => 'View Image',
					'description' => 'See an image.',
				],
				[
					'name'        => 'albert/list-posts',
					'label'       => 'List Posts',
					'description' => 'List posts.',
				],
			],
		];

		$listed = $tools->name_the_tool( $found, [], 'mcp-adapter-discover-abilities', null, $this->server() );
		$this->assertSame( 'See an image. ' . $hint, $listed['abilities'][0]['description'] );
		$this->assertSame( 'List posts.', $listed['abilities'][1]['description'] );

		$info = $tools->name_the_tool( $found['abilities'][0], [], 'mcp-adapter/get-ability-info', null, $this->server() );
		$this->assertSame( 'See an image. ' . $hint, $info['description'] );

		$this->assertSame( $found, $tools->name_the_tool( $found, [], 'mcp-adapter-discover-abilities', null, $this->server( 'other-server' ) ) );
		$this->assertSame( $found, $tools->name_the_tool( $found, [], 'mcp-adapter-execute-ability', null, $this->server() ) );
	}

	/**
	 * A tool as the adapter lists it.
	 *
	 * @param string $name Tool name.
	 *
	 * @return object
	 */
	private function tool( string $name ): object {
		return new class( $name ) {
			/**
			 * Constructor.
			 *
			 * @param string $name Tool name.
			 */
			public function __construct( private string $name ) {}

			/**
			 * The tool name.
			 *
			 * @return string
			 */
			public function getName(): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- The adapter's DTO method.
				return $this->name;
			}
		};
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
