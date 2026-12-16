<?php
/**
 * Abilities the connected user may not run, on Albert's MCP server.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Core\Plugin;
use Albert\Database\Installer;
use Albert\Logging\Repository;
use Albert\MCP\DiscoveryContext;
use Albert\MCP\PermittedAbilities;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;
use WP_Ability;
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
	 * Each role discovers what it may run.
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
	 * WooCommerce's abilities for one product or order are listed for who runs the shop, not for a customer.
	 *
	 * Their permission check refuses everyone when asked without an ID.
	 *
	 * @return void
	 */
	public function test_woocommerce_abilities_for_one_item_stay_listed(): void {
		$names = [ 'woocommerce/product-update', 'woocommerce/product-delete', 'woocommerce/order-add-note', 'woocommerce/order-update-status' ];
		if ( ! class_exists( 'WooCommerce' ) || ! wp_has_ability( $names[0] ) ) {
			$this->markTestSkipped( 'WooCommerce does not register its abilities here.' );
		}

		$this->connect_as( 'administrator' );
		foreach ( $names as $name ) {
			$this->assertTrue( PermittedAbilities::permits( $name ), $name );
		}

		// A rule of Albert Premium is an answer.
		$deny = static fn() => new \WP_Error( 'albert_permission_denied', 'No.' );
		add_filter( 'albert/abilities/check_permission', $deny );
		$this->assertFalse( PermittedAbilities::permits( $names[0] ) );
		remove_filter( 'albert/abilities/check_permission', $deny );

		$this->connect_as( 'subscriber' );
		foreach ( $names as $name ) {
			$this->assertFalse( PermittedAbilities::permits( $name ), $name );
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
	 * Get-info answers by name as in 1.6.0, even for an ability left out of this user's discovery.
	 *
	 * @return void
	 */
	public function test_get_info_answers_a_hidden_ability_as_before(): void {
		$this->require_meta_tool();
		$this->connect_as( self::READER_ROLE );

		$this->assertNotContains( self::EDIT, $this->discover() );

		$hidden = $this->meta( 'mcp-adapter/get-ability-info', self::EDIT );
		add_filter( 'albert/mcp/hide_unauthorized_tools', '__return_false' );
		$this->assertSame( $this->meta( 'mcp-adapter/get-ability-info', self::EDIT ), $hidden );
	}

	/**
	 * An unknown name is not answered with abilities this user may not run.
	 *
	 * @return void
	 */
	public function test_suggestions_leave_out_hidden_abilities(): void {
		$this->require_meta_tool();
		$this->connect_as( self::READER_ROLE );

		$unknown = $this->meta( 'mcp-adapter/get-ability-info', 'other-plugin/edit-thing' );

		$this->assertSame( 'ability_not_found', $unknown->get_error_code() );
		$this->assertNotContains( self::EDIT, $unknown->get_error_data()['suggestions'] );

		$this->connect_as( 'administrator' );
		$this->assertContains( self::EDIT, $this->meta( 'mcp-adapter/get-ability-info', 'other-plugin/edit-thing' )->get_error_data()['suggestions'] );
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
	 * A check that cannot answer without input is listed for who works on the site.
	 * Hidden from anyone else, where `albert/mcp/ability_visible` can show it.
	 *
	 * @return void
	 */
	public function test_a_check_that_needs_input_is_listed_for_staff_and_by_filter(): void {
		foreach ( [ 'administrator', 'author' ] as $role ) {
			$this->connect_as( $role );
			$this->assertTrue( PermittedAbilities::permits( self::NEEDS_ID ), $role );
		}

		$this->connect_as( 'subscriber' );
		$this->assertFalse( PermittedAbilities::permits( self::NEEDS_ID ) );

		$show = static fn( bool $visible, string $name ): bool => $name === self::NEEDS_ID ? true : $visible;
		add_filter( 'albert/mcp/ability_visible', $show, 10, 2 );
		$this->assertTrue( PermittedAbilities::permits( self::NEEDS_ID ) );
		remove_filter( 'albert/mcp/ability_visible', $show, 10 );
	}

	/**
	 * The 1.3.0 opt-out filter lists every ability.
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
	 * A check that reads input is asked without it, like any other.
	 *
	 * @return void
	 */
	public function test_a_check_that_reads_input_is_asked_without_it(): void {
		$this->connect_as( 'subscriber' );
		$this->assertFalse( PermittedAbilities::permits( self::EDIT_ONE ) );

		$this->connect_as( 'author' );
		$this->assertTrue( PermittedAbilities::permits( self::EDIT_ONE ) );
	}

	/**
	 * Albert's permission wrapper, which every ability gets, does not keep an ability shown.
	 *
	 * @return void
	 */
	public function test_albert_permission_wrapper_does_not_keep_abilities_shown(): void {
		$manager = Plugin::get_instance()->get_abilities_manager();
		$this->assertNotNull( $manager );

		$wrap  = [ $manager, 'wrap_permission_callback' ];
		$added = ! has_filter( 'wp_register_ability_args', $wrap );
		if ( $added ) {
			add_filter( 'wp_register_ability_args', $wrap, 20, 2 );
		}

		$wrapped_edit     = 'other-plugin/wrapped-edit';
		$wrapped_edit_one = 'other-plugin/wrapped-edit-one';

		// A schema, as Albert's own abilities have, so no other wrapper replaces Albert's.
		$schema = [
			'type'       => 'object',
			'properties' => [ 'id' => [ 'type' => 'integer' ] ],
		];

		try {
			$this->during(
				'wp_abilities_api_init',
				static function () use ( $wrapped_edit, $wrapped_edit_one, $schema ): void {
					wp_register_ability( $wrapped_edit, self::args( static fn(): bool => current_user_can( 'edit_posts' ), $schema ) );
					wp_register_ability(
						$wrapped_edit_one,
						self::args(
							static fn( $input = null ): bool => isset( $input['id'] )
								? current_user_can( 'edit_post', (int) $input['id'] )
								: current_user_can( 'edit_posts' ),
							$schema
						)
					);
				}
			);

			$this->connect_as( 'subscriber' );
			$this->assertFalse( PermittedAbilities::permits( $wrapped_edit ) );
			$this->assertFalse( PermittedAbilities::permits( $wrapped_edit_one ) );

			$this->connect_as( 'editor' );
			$this->assertTrue( PermittedAbilities::permits( $wrapped_edit ) );
			$this->assertTrue( PermittedAbilities::permits( $wrapped_edit_one ) );
		} finally {
			foreach ( [ $wrapped_edit, $wrapped_edit_one ] as $id ) {
				if ( wp_has_ability( $id ) ) {
					wp_unregister_ability( $id );
				}
			}

			if ( $added ) {
				remove_filter( 'wp_register_ability_args', $wrap, 20 );
			}
		}
	}

	/**
	 * An ability that declares only `required_capabilities` is hidden from a user without them.
	 *
	 * @return void
	 */
	public function test_required_capabilities_alone_are_asked(): void {
		if ( ! method_exists( WP_Ability::class, 'get_required_capabilities' ) ) {
			$this->markTestSkipped( 'Required capabilities arrived in WordPress 7.2.' );
		}

		$name = 'other-plugin/capabilities-only';

		try {
			$this->during(
				'wp_abilities_api_init',
				static function () use ( $name ): void {
					$args = self::args(
						'__return_true',
						[
							'type'       => 'object',
							'properties' => [ 'fields' => [ 'type' => 'array' ] ],
						]
					);
					unset( $args['permission_callback'] );
					$args['required_capabilities'] = [ 'edit_posts' ];

					wp_register_ability( $name, $args );
				}
			);

			$this->connect_as( 'subscriber' );
			$this->assertFalse( PermittedAbilities::permits( $name ) );

			$this->connect_as( 'editor' );
			$this->assertTrue( PermittedAbilities::permits( $name ) );
		} finally {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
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

		$this->assertSame( $denied, $this->gate->filter_suggestions( $denied, 'mcp-adapter/execute-ability', [ 'ability_name' => self::EDIT ] ) );
		$this->assertTrue( $this->gate->filter_suggestions( true, 'mcp-adapter/get-ability-info', [ 'ability_name' => self::EDIT ] ) );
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
