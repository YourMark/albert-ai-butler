<?php
/**
 * Abilities the connected user may not run, on Albert's MCP server.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Database\Installer;
use Albert\Logging\Repository;
use Albert\MCP\DiscoveryContext;
use Albert\MCP\PermittedAbilities;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;
use WP_Error;

/**
 * Discovery, get-info and execute agree on what a user may run, per role.
 *
 * @covers \Albert\MCP\PermittedAbilities
 */
class PermittedAbilitiesTest extends TestCase {

	private const TEST_CATEGORY = 'albert-test';
	private const READER_ROLE   = 'albert_test_reader';

	/**
	 * Needs `edit_posts`.
	 */
	private const EDIT = 'other-plugin/edit-things';

	/**
	 * Needs `list_users`: what a read-only role is for.
	 */
	private const PEOPLE = 'other-plugin/list-people';

	/**
	 * Needs `edit_posts`, and `edit_post` on the post it is given.
	 */
	private const EDIT_ONE = 'other-plugin/edit-one';

	/**
	 * Under test.
	 *
	 * @var PermittedAbilities
	 */
	private PermittedAbilities $gate;

	/**
	 * Register the abilities and a read-only role, and open a connection.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		$this->gate = new PermittedAbilities();
		PermittedAbilities::reset();

		add_role(
			self::READER_ROLE,
			'Reader',
			[
				'read'       => true,
				'list_users' => true,
			]
		);

		if ( ! wp_has_ability_category( self::TEST_CATEGORY ) ) {
			$this->during(
				'wp_abilities_api_categories_init',
				static function (): void {
					wp_register_ability_category(
						self::TEST_CATEGORY,
						[
							'label'       => 'Albert Test',
							'description' => 'Test-only category.',
						]
					);
				}
			);
		}

		$this->during(
			'wp_abilities_api_init',
			static function (): void {
				wp_register_ability( self::EDIT, self::args( static fn(): bool => current_user_can( 'edit_posts' ) ) );
				wp_register_ability( self::PEOPLE, self::args( static fn(): bool => current_user_can( 'list_users' ) ) );
				wp_register_ability(
					self::EDIT_ONE,
					self::args(
						static fn( $input = null ): bool => isset( $input['id'] )
							? current_user_can( 'edit_post', (int) $input['id'] )
							: current_user_can( 'edit_posts' ),
						[
							'type'       => 'object',
							'properties' => [ 'id' => [ 'type' => 'integer' ] ],
						]
					)
				);
			}
		);

		ConnectionContext::set( 'client-1' );
	}

	/**
	 * Unregister everything and close the connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( [ self::EDIT, self::PEOPLE, self::EDIT_ONE ] as $id ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
		}

		remove_role( self::READER_ROLE );
		PermittedAbilities::reset();
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Each role discovers exactly what it may run.
	 *
	 * @return void
	 */
	public function test_each_role_discovers_what_it_may_run(): void {
		$expected = [
			'administrator'   => [ self::EDIT, self::PEOPLE, self::EDIT_ONE ],
			'editor'          => [ self::EDIT, self::EDIT_ONE ],
			self::READER_ROLE => [ self::PEOPLE ],
			'subscriber'      => [],
		];

		foreach ( $expected as $role => $visible ) {
			$this->connect_as( $role );

			$this->assertSame( $visible, $this->discover(), $role );
		}
	}

	/**
	 * The meta-tools stay listed: an assistant needs them to do anything.
	 *
	 * @return void
	 */
	public function test_the_meta_tools_stay_listed(): void {
		$this->connect_as( 'subscriber' );

		$result = $this->gate->hide_from_discovery(
			[ 'abilities' => [ [ 'name' => 'mcp-adapter/execute-ability' ] ] ],
			[],
			'mcp-adapter-discover-abilities',
			null,
			$this->server()
		);

		$this->assertSame( [ [ 'name' => 'mcp-adapter/execute-ability' ] ], $result['abilities'] );
	}

	/**
	 * Get-info answers "not found" for what discovery hid, in either spelling.
	 *
	 * @return void
	 */
	public function test_get_info_does_not_describe_a_hidden_ability(): void {
		$this->connect_as( self::READER_ROLE );

		foreach ( [ 'mcp-adapter/get-ability-info', 'mcp-adapter-get-ability-info' ] as $tool ) {
			$refused = $this->gate->refuse_info( [ 'ability_name' => self::EDIT ], $tool, null, $this->server() );

			$this->assertInstanceOf( WP_Error::class, $refused, $tool );
			$this->assertSame( 'ability_not_found', $refused->get_error_code() );
		}

		$args = [ 'ability_name' => self::PEOPLE ];
		$this->assertSame( $args, $this->gate->refuse_info( $args, 'mcp-adapter/get-ability-info', null, $this->server() ) );
	}

	/**
	 * Execute refuses a hidden ability as not found, and the denial is still logged as Blocked.
	 *
	 * @return void
	 */
	public function test_execute_refuses_a_hidden_ability_as_not_found(): void {
		$this->require_meta_tool();
		Installer::install();
		$repository = new Repository();
		$repository->truncate();

		$this->connect_as( self::READER_ROLE );

		$result = wp_get_ability( 'mcp-adapter/execute-ability' )->check_permissions(
			[
				'ability_name' => self::EDIT,
				'parameters'   => [],
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_not_found', $result->get_error_code() );

		$row = $repository->latest_for_ability( self::EDIT );
		$this->assertNotNull( $row, 'The owner still sees the attempt.' );
		$this->assertSame( 'warning', $row->status );
		$this->assertNotSame( 'ability_not_found', $row->error_code, 'The log keeps the real reason.' );
	}

	/**
	 * An ability the user may use, refused for one object, keeps its own reason.
	 *
	 * @return void
	 */
	public function test_a_refusal_for_one_object_is_not_called_not_found(): void {
		$this->require_meta_tool();

		$owner   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$post_id = self::factory()->post->create( [ 'post_author' => $owner ] );

		$this->connect_as( 'author' );
		$this->assertSame( [ self::EDIT, self::EDIT_ONE ], $this->discover() );

		$result = wp_get_ability( 'mcp-adapter/execute-ability' )->check_permissions(
			[
				'ability_name' => self::EDIT_ONE,
				'parameters'   => [ 'id' => $post_id ],
			]
		);

		$this->assertNotTrue( $result );
		$this->assertFalse( is_wp_error( $result ) && $result->get_error_code() === 'ability_not_found' );
	}

	/**
	 * Without an Albert connection, execute's answer is not Albert's to change.
	 *
	 * @return void
	 */
	public function test_execute_is_left_alone_without_a_connection(): void {
		$this->connect_as( 'subscriber' );
		ConnectionContext::reset();

		$denied = new WP_Error( 'denied', 'No.' );

		$this->assertSame( $denied, $this->gate->refuse_execute( $denied, 'mcp-adapter/execute-ability', [ 'ability_name' => self::EDIT ] ) );
	}

	/**
	 * Another plugin's MCP server is not Albert's to filter.
	 *
	 * @return void
	 */
	public function test_another_server_is_left_alone(): void {
		$this->connect_as( 'subscriber' );

		$result = [ 'abilities' => [ [ 'name' => self::EDIT ] ] ];
		$this->assertSame( $result, $this->gate->hide_from_discovery( $result, [], 'mcp-adapter/discover-abilities', null, $this->server( 'someone-else' ) ) );

		$args = [ 'ability_name' => self::EDIT ];
		$this->assertSame( $args, $this->gate->refuse_info( $args, 'mcp-adapter/get-ability-info', null, $this->server( 'someone-else' ) ) );
	}

	/**
	 * A user who may run nothing is told why, not handed a bare empty list.
	 *
	 * @return void
	 */
	public function test_an_empty_discovery_explains_itself(): void {
		$result = ( new DiscoveryContext() )->add_context( [ 'abilities' => [] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );

		$this->assertStringContainsString( 'cannot use any abilities', $result['notice'] ?? '' );

		$result = ( new DiscoveryContext() )->add_context( [ 'abilities' => [ [ 'name' => self::EDIT ] ] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );

		$this->assertStringNotContainsString( 'cannot use any abilities', $result['notice'] ?? '' );
	}

	/**
	 * Albert's server wires the gate onto the adapter's filters.
	 *
	 * @return void
	 */
	public function test_the_server_registers_the_gate(): void {
		( new Server() )->register_hooks();
		$this->connect_as( 'subscriber' );

		$result = apply_filters( 'mcp_adapter_pre_tool_call', [ 'ability_name' => self::EDIT ], 'mcp-adapter/get-ability-info', null, $this->server() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ability_not_found', $result->get_error_code() );
	}

	/**
	 * The test abilities discovery leaves in for the current user.
	 *
	 * @return array<int, string>
	 */
	private function discover(): array {
		$result = $this->gate->hide_from_discovery(
			[
				'abilities' => [
					[ 'name' => self::EDIT ],
					[ 'name' => self::PEOPLE ],
					[ 'name' => self::EDIT_ONE ],
				],
			],
			[],
			'mcp-adapter-discover-abilities',
			null,
			$this->server()
		);

		return array_column( $result['abilities'], 'name' );
	}

	/**
	 * Act as a new user with the given role.
	 *
	 * @param string $role The role.
	 *
	 * @return void
	 */
	private function connect_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
	}

	/**
	 * Skip when the adapter's execute meta-tool is not registered.
	 *
	 * @return void
	 */
	private function require_meta_tool(): void {
		if ( ! wp_has_ability( 'mcp-adapter/execute-ability' ) ) {
			$this->markTestSkipped( 'The MCP adapter meta-tools are not registered.' );
		}
	}

	/**
	 * Registration args for a test ability.
	 *
	 * @param callable             $permission The permission callback.
	 * @param array<string, mixed> $schema     Input schema, or [] for none.
	 *
	 * @return array<string, mixed>
	 */
	private static function args( callable $permission, array $schema = [] ): array {
		$args = [
			'label'               => 'Other plugin',
			'description'         => 'Another plugin\'s ability.',
			'category'            => self::TEST_CATEGORY,
			'execute_callback'    => static fn(): array => [ 'ok' => true ],
			'permission_callback' => $permission,
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		];

		if ( $schema !== [] ) {
			$args['input_schema'] = $schema;
		}

		return $args;
	}

	/**
	 * Run a callback while the given one-shot action reports as in progress.
	 *
	 * @param string   $action   Action name.
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private function during( string $action, callable $callback ): void {
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = $action;

		try {
			$callback();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * A mocked MCP server with a given id.
	 *
	 * @param string $id The server id.
	 *
	 * @return McpServer
	 */
	private function server( string $id = Server::SERVER_ID ): McpServer {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $id );

		return $server;
	}
}
