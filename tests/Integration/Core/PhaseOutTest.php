<?php
/**
 * Integration tests for phasing out the abilities core's extended queries replace.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Core;

use Albert\Abilities\WordPress\Pages\FindPages;
use Albert\Abilities\WordPress\Pages\ViewPage;
use Albert\Abilities\WordPress\Posts\FindPosts;
use Albert\Abilities\WordPress\Posts\ViewPost;
use Albert\Abilities\WordPress\Users\FindUsers;
use Albert\Abstracts\BaseAbility;
use Albert\Admin\AbilitiesPayload;
use Albert\Core\AbilitiesManager;
use Albert\Core\AbilitiesState;
use Albert\Core\CoreAbilityOverlap;
use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;

/**
 * Find Users, Find Posts, Find Pages, View Post and View Page are phased out where core's query, as Albert extends it, does their job.
 *
 * @covers \Albert\Core\CoreAbilityOverlap::phase_out
 * @covers \Albert\Core\CoreAbilityOverlap::phase_out_covers
 * @covers \Albert\Core\CoreAbilityOverlap::would_prefer_core
 * @covers \Albert\Core\Deprecation
 * @covers \Albert\Core\Deprecations
 */
class PhaseOutTest extends TestCase {

	/**
	 * The phased-out abilities, by id.
	 *
	 * @var array<string, class-string<BaseAbility>>
	 */
	private const ABILITIES = [
		'albert/find-users' => FindUsers::class,
		'albert/find-posts' => FindPosts::class,
		'albert/find-pages' => FindPages::class,
		'albert/view-post'  => ViewPost::class,
		'albert/view-page'  => ViewPage::class,
	];

	/**
	 * Core abilities registered here, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $registered = [];

	/**
	 * As an administrator, on a single site.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) || is_multisite() ) {
			$this->markTestSkipped( 'Needs the Abilities API on a single site.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Remove core's queries and close any connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->registered as $id ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
		}
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Where core's query covers it and is switched on, every message points there, naming Albert's connection.
	 *
	 * @dataProvider abilities
	 *
	 * @param string $id The ability.
	 *
	 * @return void
	 */
	public function test_points_to_core_through_albert( string $id ): void {
		$this->with_core();
		$this->register_albert( $id );

		$deprecation = Deprecations::get( $id );
		$this->assertNotNull( $deprecation );
		$this->assertTrue( $deprecation->steers() );
		$replacement = CoreAbilityOverlap::PHASED_OUT[ $id ]['core'];
		$this->assertStringEndsWith( "Deprecated: it will be removed in a future release. Use {$replacement} instead, as Albert's MCP connection offers it.", $this->described( $id ) );
		$this->assertStringContainsString( 'through Albert\'s connection it does everything this ability does', AbilitiesPayload::row( $id )['deprecated']['message'] );

		ConnectionContext::set( 'client-1' );
		$this->assertStringContainsString( 'as Albert\'s MCP connection offers it', $this->call( $id )['notice'] );
	}

	/**
	 * The abilities phased out.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function abilities(): array {
		return array_combine( array_keys( self::ABILITIES ), array_map( static fn( string $id ): array => [ $id ], array_keys( self::ABILITIES ) ) );
	}

	/**
	 * The deprecation line is for Albert's connections only: the registry, REST and other servers keep 1.6.0's description.
	 *
	 * @return void
	 */
	public function test_only_albert_connections_read_the_deprecation_line(): void {
		$this->with_core();
		$this->register_albert( 'albert/find-posts' );

		$registry = wp_get_ability( 'albert/find-posts' )->get_description();
		$this->assertSame( ( new FindPosts() )->get_description(), $registry );
		$this->assertStringNotContainsString( 'Deprecated', $registry );

		$this->assertStringContainsString( 'Deprecated', $this->described( 'albert/find-posts' ) );
		$this->assertStringContainsString( 'Deprecated', $this->described( 'albert/find-posts', \Albert\MCP\CoreExtensions\ExtendedCallScope::DEFAULT_SERVER_ID ) );
		$this->assertSame( $registry, $this->described( 'albert/find-posts', 'woocommerce-mcp' ) );

		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$discovered = apply_filters(
			'mcp_adapter_tool_call_result',
			[
				'abilities' => [
					[
						'name'        => 'albert/find-posts',
						'description' => $registry,
					],
				],
			],
			[],
			'mcp-adapter-discover-abilities',
			null,
			$server
		);
		$this->assertStringContainsString( 'Deprecated', $discovered['abilities'][0]['description'] );

		$rest = rest_do_request( new \WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/albert/find-posts' ) );
		if ( $rest->get_status() === 200 ) {
			$this->assertStringNotContainsString( 'Deprecated', $rest->get_data()['description'] );
		}
	}

	/**
	 * Find Users is judged for the user an MCP call authenticates, not for nobody while the registry was built.
	 *
	 * @return void
	 */
	public function test_find_users_is_judged_for_the_authenticated_user(): void {
		wp_set_current_user( 0 );
		$this->with_core();
		$this->register_albert( 'albert/find-users' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertStringContainsString( 'Deprecated', $this->described( 'albert/find-users' ) );
		$this->assertStringContainsString( 'Deprecated', $this->discovered( 'albert/find-users' ) );
		ConnectionContext::set( 'client-admin' );
		$this->assertArrayHasKey( 'notice', $this->call( 'albert/find-users' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringNotContainsString( 'Deprecated', $this->described( 'albert/find-users' ) );
		$this->assertStringNotContainsString( 'Deprecated', $this->discovered( 'albert/find-users' ) );
		ConnectionContext::set( 'client-editor' );
		$this->assertArrayNotHasKey( 'notice', $this->call( 'albert/find-users' ) );
	}

	/**
	 * The description discover-abilities gives for one ability on Albert's server.
	 *
	 * @param string $id The ability.
	 *
	 * @return string
	 */
	private function discovered( string $id ): string {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$result = [
			'abilities' => [
				[
					'name'        => $id,
					'description' => wp_get_ability( $id )->get_description(),
				],
			],
		];

		return apply_filters( 'mcp_adapter_tool_call_result', $result, [], 'mcp-adapter-discover-abilities', null, $server )['abilities'][0]['description'];
	}

	/**
	 * The assistant's note comes once per connection per ability per interval, never on every call.
	 *
	 * @dataProvider abilities
	 *
	 * @param string $id The ability.
	 *
	 * @return void
	 */
	public function test_the_note_is_periodic( string $id ): void {
		$this->with_core();
		$other = $id === 'albert/view-post' ? 'albert/find-posts' : 'albert/view-post';

		ConnectionContext::set( 'client-1' );
		$this->assertArrayHasKey( 'notice', $this->call( $id ), 'The first call carries the note.' );
		$this->assertArrayNotHasKey( 'notice', $this->call( $id ), 'Not again within the interval.' );
		$this->assertArrayHasKey( 'notice', $this->call( $other ), 'Another deprecated ability has its own note.' );
		$this->assertArrayNotHasKey( 'notice', $this->call( $other ) );

		ConnectionContext::set( 'client-2' );
		$this->assertArrayHasKey( 'notice', $this->call( $id ), 'Another connection is told once.' );
		$this->assertArrayNotHasKey( 'notice', $this->call( $id ) );

		// 31 days later.
		set_transient( Deprecations::notice_key( 'client-1', $id ), time() - 31 * DAY_IN_SECONDS, DAY_IN_SECONDS );

		ConnectionContext::set( 'client-1' );
		$this->assertArrayHasKey( 'notice', $this->call( $id ), 'Back after the interval.' );
		$this->assertArrayNotHasKey( 'notice', $this->call( $id ) );
		$this->assertArrayNotHasKey( 'notice', $this->call( $other ), 'The other ability\'s interval runs on its own.' );
	}

	/**
	 * Core's content query is off for connections by default: the owner is asked to switch it on, the assistant told nothing to use.
	 *
	 * @return void
	 */
	public function test_asks_the_owner_to_switch_core_on(): void {
		$this->with_core();
		AbilitiesState::set_enabled( 'core/content-query', false );
		$this->register_albert( 'albert/find-posts' );

		$deprecation = Deprecations::get( 'albert/find-posts' );
		$this->assertNotNull( $deprecation );
		$this->assertSame( Deprecation::SWITCH_ON, $deprecation->state() );
		$this->assertSame( '', $deprecation->advice() );
		$this->assertStringContainsString( 'Switch on Query Content (core/content-query) and use it instead.', Deprecations::owner_message( $deprecation ) );
	}

	/**
	 * The assistant hears of the deprecation only where it can switch: core's query there and switched on.
	 *
	 * @return void
	 */
	public function test_the_assistant_hears_only_where_it_can_switch(): void {
		$this->with_core();
		$this->register_albert( 'albert/find-posts' );
		ConnectionContext::set( 'client-off' );

		// The environment policy may switch reads on; the filter has the last word.
		$off = static fn( array $disabled ): array => array_merge( $disabled, [ 'core/content-query' ] );
		add_filter( 'albert/abilities/disabled_list', $off );
		$this->assertStringNotContainsString( 'Deprecated', $this->described( 'albert/find-posts' ) );
		$this->assertStringNotContainsString( 'Deprecated', $this->discovered( 'albert/find-posts' ) );
		$this->assertArrayNotHasKey( 'notice', $this->call( 'albert/find-posts' ) );

		remove_filter( 'albert/abilities/disabled_list', $off );
		$this->assertStringContainsString( 'Deprecated', $this->described( 'albert/find-posts' ) );
		$this->assertStringContainsString( 'Deprecated', $this->discovered( 'albert/find-posts' ) );
		$this->assertArrayHasKey( 'notice', $this->call( 'albert/find-posts' ), 'The switch-off did not use up the note.' );
		$this->assertArrayNotHasKey( 'notice', $this->call( 'albert/find-posts' ) );
	}

	/**
	 * Before WordPress 7.2 it is announced to the owner with what brings the replacement, and the assistant hears nothing; on 7.2 without core's query nothing is deprecated.
	 *
	 * @dataProvider abilities
	 *
	 * @param string $id The ability.
	 *
	 * @return void
	 */
	public function test_says_what_brings_the_replacement_before_core_has_it( string $id ): void {
		foreach ( [ 'core/users-query', 'core/content-query' ] as $core ) {
			if ( wp_has_ability( $core ) ) {
				wp_unregister_ability( $core );
			}
		}
		$this->register_albert( $id );

		if ( is_wp_version_compatible( '7.2' ) ) {
			$this->assertNull( Deprecations::get( $id ) );
			return;
		}

		$deprecation = Deprecations::get( $id );
		$this->assertNotNull( $deprecation );
		$this->assertSame( Deprecation::UPCOMING, $deprecation->state() );
		$this->assertStringContainsString( 'Once the site runs WordPress 7.2 or later', Deprecations::owner_message( $deprecation ) );
		$this->assertStringNotContainsString( 'Deprecated', $this->described( $id ) );
		ConnectionContext::set( 'client-71' );
		$this->assertArrayNotHasKey( 'notice', $this->call( $id ) );
	}

	/**
	 * Find Users stays as it is for a caller core would show less of.
	 *
	 * @return void
	 */
	public function test_find_users_stays_for_a_caller_who_cannot_edit_every_user(): void {
		$this->with_core();
		add_role( 'albert_lister', 'Lister', [ 'list_users' => true ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'albert_lister' ] ) );

		$this->assertNull( Deprecations::get( 'albert/find-users' ), 'Core leaves out the email and roles Find Users returns here.' );
		$this->assertNotNull( Deprecations::get( 'albert/find-posts' ) );

		remove_role( 'albert_lister' );
	}

	/**
	 * On a network, Find Users stays for a site administrator and goes only for a network administrator.
	 *
	 * @return void
	 */
	public function test_find_users_on_a_network(): void {
		if ( ! is_multisite() ) {
			$this->assertTrue( CoreAbilityOverlap::phase_out_covers( 'albert/find-users' ), 'A single-site administrator sees every field.' );
			return;
		}

		$this->assertFalse( CoreAbilityOverlap::phase_out_covers( 'albert/find-users' ) );
		grant_super_admin( get_current_user_id() );
		$this->assertTrue( CoreAbilityOverlap::phase_out_covers( 'albert/find-users' ) );
	}

	/**
	 * A post type core's query does not expose keeps its abilities.
	 *
	 * @return void
	 */
	public function test_a_post_type_core_does_not_expose_keeps_its_abilities(): void {
		$this->with_core();
		global $wp_post_types;
		$wp_post_types['page']->show_in_abilities = false;
		try {
			$this->register_core( 'core/content-query', 'WP_Abilities_Content' );

			$this->assertNull( Deprecations::get( 'albert/find-pages' ) );
			$this->assertNull( Deprecations::get( 'albert/view-page' ) );
			$this->assertNotNull( Deprecations::get( 'albert/view-post' ) );
		} finally {
			$wp_post_types['page']->show_in_abilities = true;
		}
	}

	/**
	 * Albert Premium rules on the ability, or the site's opt-out, keep the pointer back.
	 *
	 * @dataProvider blockers
	 *
	 * @param string $blocker Which blocker.
	 *
	 * @return void
	 */
	public function test_a_blocker_keeps_the_pointer_back( string $blocker ): void {
		$this->with_core();
		if ( $blocker === 'opt-out' ) {
			add_filter( 'albert/core_overlap/prefer_core', '__return_false' );
		} else {
			update_option(
				CoreAbilityOverlap::PREMIUM_RULES_OPTION,
				[
					'albert/view-post' => [
						'mode'  => 'custom',
						'rules' => [],
					],
				]
			);
		}

		$deprecation = Deprecations::get( 'albert/view-post' );
		$this->assertNotNull( $deprecation, 'Still announced.' );
		$this->assertSame( Deprecation::NONE, $deprecation->state() );
		$this->assertSame( '', $deprecation->advice() );
		$this->assertStringNotContainsString( 'core/content-query', Deprecations::owner_message( $deprecation ) );

		if ( $blocker === 'rules' ) {
			$this->assertFalse( Deprecations::get( 'albert/find-posts' )->steers(), 'Core\'s query would do View Post\'s job past its rules, so it is not pointed to for Find Posts either.' );
			$this->assertSame( Deprecation::NONE, Deprecations::get( 'albert/find-posts' )->state() );
		}
	}

	/**
	 * Rules on Find Users keep View User from handing its job, and its switch, to core's user query.
	 *
	 * @return void
	 */
	public function test_rules_on_a_sibling_keep_view_user(): void {
		if ( is_multisite() || class_exists( CoreAbilityOverlap::PREMIUM_SUPERSEDED_RULES ) ) {
			$this->markTestSkipped( 'Needs a single site without the carry-over.' );
		}
		$this->with_core();
		$this->assertSame( 'core/users-query', CoreAbilityOverlap::replacement( 'albert/view-user' ) );

		update_option(
			CoreAbilityOverlap::PREMIUM_RULES_OPTION,
			[
				'albert/find-users' => [
					'mode'  => 'custom',
					'rules' => [
						[
							'action'   => 'disable',
							'subject'  => 'role',
							'operator' => 'is',
							'values'   => [ 'shop_manager' ],
						],
					],
				],
			]
		);

		$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ) );
		$this->assertFalse( CoreAbilityOverlap::would_prefer_core( 'albert/find-users' ) );
		$this->assertTrue( CoreAbilityOverlap::off_by_default( 'core/users-query' ), 'Core\'s query starts off until the toggles are saved.' );
	}

	/**
	 * The blockers.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function blockers(): array {
		return [
			'Premium rules' => [ 'rules' ],
			'opt-out'       => [ 'opt-out' ],
		];
	}

	/**
	 * An older Albert Premium, which does not rule on core's abilities, keeps the pointer back.
	 *
	 * @return void
	 */
	public function test_premium_too_old_keeps_the_pointer_back(): void {
		$this->assertFalse( CoreAbilityOverlap::premium_allows( '1.1.0', false ) );
		$this->assertTrue( CoreAbilityOverlap::premium_allows( null ) );
		$this->assertTrue( CoreAbilityOverlap::premium_allows( '1.2.0', true ) );
	}

	/**
	 * Each keeps working as before.
	 *
	 * @return void
	 */
	public function test_they_keep_working(): void {
		$this->with_core();
		$post_id = self::factory()->post->create( [ 'post_content' => '<!-- wp:paragraph --><p>Kept</p><!-- /wp:paragraph -->' ] );

		foreach ( [ 'albert/view-post', 'albert/find-posts' ] as $id ) {
			$this->register_albert( $id );
		}
		$view = wp_get_ability( 'albert/view-post' )->execute( [ 'id' => $post_id ] );
		$find = wp_get_ability( 'albert/find-posts' )->execute( [] );

		$this->assertSame( ( new ViewPost() )->execute( [ 'id' => $post_id ] ), $view );
		$this->assertSame( $post_id, $find['posts'][0]['id'] );
	}

	/**
	 * Core's two queries, as WordPress 7.2 registers them, switched on for connections.
	 *
	 * @return void
	 */
	private function with_core(): void {
		if ( ! class_exists( 'WP_Abilities_Users' ) || ! class_exists( 'WP_Abilities_Content' ) ) {
			$this->markTestSkipped( 'Needs WordPress 7.2\'s core abilities.' );
		}

		$this->during(
			'wp_abilities_api_categories_init',
			static function (): void {
				foreach ( [ 'user', 'content' ] as $slug ) {
					if ( ! wp_has_ability_category( $slug ) ) {
						wp_register_ability_category(
							$slug,
							[
								'label'       => ucfirst( $slug ),
								'description' => 'Test category.',
							]
						);
					}
				}
			}
		);
		$this->register_core( 'core/users-query', 'WP_Abilities_Users' );
		$this->register_core( 'core/content-query', 'WP_Abilities_Content' );
		AbilitiesState::set_enabled( 'core/content-query', true );
		AbilitiesState::set_enabled( 'core/users-query', true );
	}

	/**
	 * Register one of core's classes afresh.
	 *
	 * @param string $id         The ability it registers.
	 * @param string $core_class The core class.
	 *
	 * @return void
	 */
	private function register_core( string $id, string $core_class ): void {
		if ( wp_has_ability( $id ) ) {
			wp_unregister_ability( $id );
		}
		$this->during(
			'wp_abilities_api_init',
			static function () use ( $core_class ): void {
				( new $core_class() )->register();
			}
		);
		$this->registered[] = $id;
	}

	/**
	 * Register one of Albert's abilities afresh, so its description reflects the current state.
	 *
	 * @param string $id The ability.
	 *
	 * @return void
	 */
	private function register_albert( string $id ): void {
		if ( wp_has_ability( $id ) ) {
			wp_unregister_ability( $id );
		}

		$class   = self::ABILITIES[ $id ];
		$manager = new AbilitiesManager();
		$manager->add_ability( new $class() );
		$this->during( 'wp_abilities_api_init', [ $manager, 'register_abilities' ] );
	}

	/**
	 * The execute-ability result for an ability, through the result filter.
	 *
	 * @param string $id The ability.
	 *
	 * @return array<string, mixed>
	 */
	private function call( string $id ): array {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$result = [
			'success' => true,
			'data'    => [],
		];

		return apply_filters( 'mcp_adapter_tool_call_result', $result, [ 'ability_name' => $id ], 'mcp-adapter-execute-ability', null, $server );
	}

	/**
	 * The description get-ability-info gives on a server.
	 *
	 * @param string $id        The ability.
	 * @param string $server_id The server's id.
	 *
	 * @return string
	 */
	private function described( string $id, string $server_id = Server::SERVER_ID ): string {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $server_id );
		$result = [ 'description' => wp_get_ability( $id )->get_description() ];

		return apply_filters( 'mcp_adapter_tool_call_result', $result, [ 'ability_name' => $id ], 'mcp-adapter-get-ability-info', null, $server )['description'];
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
}
