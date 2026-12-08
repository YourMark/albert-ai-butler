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
	 * Requires an id, and checks `edit_post` on it: cannot answer without input.
	 */
	private const NEEDS_ID = 'other-plugin/edit-by-id';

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

		// Non-readonly abilities start switched off on a fresh install.
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [] );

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
				wp_register_ability(
					self::NEEDS_ID,
					self::args(
						static fn( $input ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
						[
							'type'       => 'object',
							'properties' => [ 'id' => [ 'type' => 'integer' ] ],
							'required'   => [ 'id' ],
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
		foreach ( [ self::EDIT, self::PEOPLE, self::EDIT_ONE, self::NEEDS_ID ] as $id ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
		}

		remove_role( self::READER_ROLE );
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Each role discovers what it may run, and every ability whose check reads input.
	 *
	 * @return void
	 */
	public function test_each_role_discovers_what_it_may_run(): void {
		$expected = [
			'administrator'   => [ self::EDIT, self::PEOPLE, self::EDIT_ONE ],
			'editor'          => [ self::EDIT, self::EDIT_ONE ],
			self::READER_ROLE => [ self::PEOPLE, self::EDIT_ONE ],
			'subscriber'      => [ self::EDIT_ONE ],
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
	 * Get-info, through the real meta-tool, describes only what the user may run.
	 *
	 * @return void
	 */
	public function test_get_info_does_not_describe_a_hidden_ability(): void {
		$this->require_meta_tool();
		$this->connect_as( self::READER_ROLE );

		$refused = $this->meta( 'mcp-adapter/get-ability-info', self::EDIT );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'ability_not_found', $refused->get_error_code() );
		$this->assertTrue( $this->meta( 'mcp-adapter/get-ability-info', self::PEOPLE ) );
	}

	/**
	 * A hidden ability reads exactly like an unknown name: same wording, no hidden suggestions.
	 *
	 * @return void
	 */
	public function test_a_hidden_ability_reads_like_an_unknown_one(): void {
		$this->require_meta_tool();
		$this->connect_as( self::READER_ROLE );

		$hidden  = $this->meta( 'mcp-adapter/get-ability-info', self::EDIT );
		$unknown = $this->meta( 'mcp-adapter/get-ability-info', 'other-plugin/edit-thing' );

		$this->assertSame( 'ability_not_found', $unknown->get_error_code() );
		$this->assertStringStartsWith( "Ability 'other-plugin/edit-things' not found on this WordPress site", $hidden->get_error_message() );

		foreach ( [ $hidden, $unknown ] as $error ) {
			$this->assertNotContains( self::EDIT, $error->get_error_data()['suggestions'] );
		}

		$this->connect_as( 'administrator' );
		$this->assertContains( self::EDIT, $this->meta( 'mcp-adapter/get-ability-info', 'other-plugin/edit-thing' )->get_error_data()['suggestions'] );
	}

	/**
	 * Get-info on a switched-off ability the user may not run does not give away that it exists.
	 *
	 * @return void
	 */
	public function test_a_hidden_switched_off_ability_is_not_found_not_switched_off(): void {
		$this->require_meta_tool();
		update_option( 'albert_disabled_abilities', [ self::EDIT ] );
		$this->connect_as( self::READER_ROLE );

		$this->assertSame( 'ability_not_found', $this->meta( 'mcp-adapter/get-ability-info', self::EDIT )->get_error_code() );
	}

	/**
	 * Execute refuses a hidden ability with its own permission error, as in 1.6.0, and logs it as Blocked.
	 *
	 * @return void
	 */
	public function test_execute_refuses_a_hidden_ability_with_its_own_error(): void {
		$this->require_meta_tool();
		Installer::install();
		$repository = new Repository();
		$repository->truncate();

		$this->connect_as( self::READER_ROLE );

		// The test ability's callback says false; the adapter passes that on unchanged.
		$this->assertFalse( $this->meta( 'mcp-adapter/execute-ability', self::EDIT ) );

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

		$result = $this->meta( 'mcp-adapter/execute-ability', self::EDIT_ONE, [ 'id' => $post_id ] );

		$this->assertNotTrue( $result );
		$this->assertFalse( is_wp_error( $result ) && $result->get_error_code() === 'ability_not_found' );
	}

	/**
	 * A third-party check that needs required input cannot answer without it, so it stays shown.
	 *
	 * Execute still runs the check with the real input. A site can hide it with a filter.
	 *
	 * @return void
	 */
	public function test_a_check_that_needs_input_leaves_the_ability_shown(): void {
		$this->require_meta_tool();
		$this->connect_as( 'administrator' );
		$this->assertTrue( PermittedAbilities::permits( self::NEEDS_ID ), 'An administrator must not lose it.' );

		$this->connect_as( 'subscriber' );
		$this->assertTrue( PermittedAbilities::permits( self::NEEDS_ID ) );

		$result = $this->meta( 'mcp-adapter/execute-ability', self::NEEDS_ID, [ 'id' => self::factory()->post->create() ] );
		$this->assertNotTrue( $result, 'Execute still refuses.' );

		$hide = static fn( bool $visible, string $name ): bool => $name === self::NEEDS_ID ? false : $visible;
		add_filter( 'albert/mcp/ability_visible', $hide, 10, 2 );
		$this->assertFalse( PermittedAbilities::permits( self::NEEDS_ID ) );
		remove_filter( 'albert/mcp/ability_visible', $hide, 10 );
	}

	/**
	 * The 1.3.0 opt-out filter lists every ability and leaves get-info as the adapter answers it.
	 *
	 * @return void
	 */
	public function test_the_opt_out_filter_switches_hiding_off(): void {
		$this->require_meta_tool();
		add_filter( 'albert/mcp/hide_unauthorized_tools', '__return_false' );
		$this->connect_as( 'subscriber' );

		$this->assertSame( [ self::EDIT, self::PEOPLE, self::EDIT_ONE ], $this->discover() );
		$this->assertTrue( $this->meta( 'mcp-adapter/get-ability-info', self::EDIT ) );
	}

	/**
	 * A check that takes input stays shown even without required input; one that cannot read input is asked.
	 *
	 * @return void
	 */
	public function test_only_a_check_that_cannot_read_input_hides(): void {
		$this->connect_as( 'subscriber' );

		$this->assertTrue( PermittedAbilities::permits( self::EDIT_ONE ) );
		$this->assertFalse( PermittedAbilities::permits( self::EDIT ) );
	}

	/**
	 * Without an Albert connection, the meta-tools' answers are not Albert's to change.
	 *
	 * @return void
	 */
	public function test_meta_tools_are_left_alone_without_a_connection(): void {
		$this->connect_as( 'subscriber' );
		ConnectionContext::reset();

		$denied = new WP_Error( 'denied', 'No.' );

		$this->assertSame( $denied, $this->gate->refuse_hidden( $denied, 'mcp-adapter/execute-ability', [ 'ability_name' => self::EDIT ] ) );
		$this->assertTrue( $this->gate->refuse_hidden( true, 'mcp-adapter/get-ability-info', [ 'ability_name' => self::EDIT ] ) );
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
	}

	/**
	 * An empty list explains itself only when abilities were hidden for this user.
	 *
	 * @return void
	 */
	public function test_an_empty_discovery_explains_itself_only_when_abilities_were_hidden(): void {
		$this->connect_as( 'subscriber' );
		$hidden = $this->gate->hide_from_discovery( [ 'abilities' => [ [ 'name' => self::EDIT ], [ 'name' => self::PEOPLE ] ] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );
		$this->assertSame( [], $hidden['abilities'] );

		$result = ( new DiscoveryContext() )->add_context( [ 'abilities' => [] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );
		$this->assertStringContainsString( 'cannot use any abilities', $result['notice'] ?? '' );

		// Everything switched off: nothing was hidden for lack of permission.
		$this->connect_as( 'administrator' );
		$this->gate->hide_from_discovery( [ 'abilities' => [] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );

		$result = ( new DiscoveryContext() )->add_context( [ 'abilities' => [] ], [], 'mcp-adapter/discover-abilities', null, $this->server() );
		$this->assertStringNotContainsString( 'cannot use any abilities', $result['notice'] ?? '' );
	}

	/**
	 * Check a meta-tool's permission the way the adapter does before a call.
	 *
	 * @param string               $tool         The meta-tool.
	 * @param string               $ability_name The ability it targets.
	 * @param array<string, mixed> $parameters   Parameters for execute.
	 *
	 * @return bool|WP_Error
	 */
	private function meta( string $tool, string $ability_name, array $parameters = [] ): bool|WP_Error {
		$input = [ 'ability_name' => $ability_name ];

		if ( $tool === 'mcp-adapter/execute-ability' ) {
			$input['parameters'] = $parameters;
		}

		return wp_get_ability( $tool )->check_permissions( $input );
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
