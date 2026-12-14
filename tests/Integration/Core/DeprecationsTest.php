<?php
/**
 * Integration tests for deprecated abilities.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Core;

use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\Admin\AbilitiesPayload;
use Albert\Admin\Dashboard\Attention;
use Albert\Admin\Dashboard\Dismissed;
use Albert\Core\AbilitiesManager;
use Albert\Core\AbilitiesState;
use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;

/**
 * View User is phased out where core's user query replaces it, and keeps working as in 1.6.0.
 *
 * Core's abilities are unhooked in WordPress's test suite, so a stand-in takes
 * `core/users-query`'s id: what is tested is how Albert treats that id.
 *
 * @covers \Albert\Core\Deprecations
 * @covers \Albert\Core\Deprecation
 * @covers \Albert\Abilities\WordPress\Users\ViewUser::deprecation
 * @covers \Albert\Admin\AbilitiesPayload::row
 * @covers \Albert\Admin\Dashboard\Attention::items
 * @covers \Albert\Admin\Dashboard\Dismissed
 */
class DeprecationsTest extends TestCase {

	/**
	 * Whether this test registered the stand-in.
	 *
	 * @var bool
	 */
	private bool $stand_in = false;

	/**
	 * Register the stand-in and View User afresh, as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) || is_multisite() ) {
			$this->markTestSkipped( 'Needs the Abilities API on a single site.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->register_stand_in();
		$this->register_view_user();
	}

	/**
	 * Remove the stand-in and close any connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		if ( $this->stand_in ) {
			wp_unregister_ability( 'core/users-query' );
		}
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Where core's user query replaces it, every message points there.
	 *
	 * @return void
	 */
	public function test_points_to_core_where_core_replaces_it(): void {
		$deprecation = Deprecations::get( 'albert/view-user' );

		$this->assertNotNull( $deprecation );
		$this->assertTrue( $deprecation->steers() );
		$this->assertArrayHasKey( 'albert/view-user', Deprecations::active() );
		$this->assertStringEndsWith( 'Deprecated: it will be removed in a future release. Use core/users-query instead.', $this->described( 'albert/view-user' ) );
		$this->assertStringNotContainsString( 'core/users-query', $this->warning()['detail'], 'Each ability\'s advice is in its fly-in.' );

		ConnectionContext::set( 'client-1' );
		$this->assertStringContainsString( 'will be removed in a future release. Use core/users-query instead.', $this->call()['notice'] );
	}

	/**
	 * Without core's user query, as before WordPress 7.2, it is announced and says what brings the replacement.
	 *
	 * @return void
	 */
	public function test_says_what_brings_the_replacement_before_core_has_it(): void {
		$this->remove_core();

		if ( is_wp_version_compatible( '7.2' ) ) {
			$this->assertNull( Deprecations::get( 'albert/view-user' ), 'On 7.2 without core\'s query nothing is deprecated.' );
			return;
		}

		$deprecation = Deprecations::get( 'albert/view-user' );
		$this->assertNotNull( $deprecation );
		$this->assertSame( Deprecation::UPCOMING, $deprecation->state() );

		$this->assertSame( 'deprecated', AbilitiesPayload::row( 'albert/view-user' )['badges'][0]['id'] );
		$this->assertStringContainsString( 'WordPress 7.2', AbilitiesPayload::row( 'albert/view-user' )['deprecated']['message'] );
		$this->only_view_user();
		$this->assertSame( '1 ability is deprecated', $this->warning()['title'] );
		$this->assertSame( 'It keeps working, and will be removed in a future release. WordPress 7.2 will have a replacement for it.', $this->warning()['detail'] );

		// The assistant hears nothing: there is nothing to switch to yet.
		$this->assertStringNotContainsString( 'Deprecated', $this->described( 'albert/view-user' ) );
		ConnectionContext::set( 'client-1' );
		$this->assertArrayNotHasKey( 'notice', $this->call() );
	}

	/**
	 * Without core's query, the site's opt-out, which a WordPress update does not lift, gets the plain message.
	 *
	 * @return void
	 */
	public function test_promises_nothing_the_opt_out_would_break(): void {
		add_filter( 'albert/core_overlap/prefer_core', '__return_false' );
		$this->remove_core();

		if ( is_wp_version_compatible( '7.2' ) ) {
			$this->assertNull( Deprecations::get( 'albert/view-user' ), 'On 7.2 without core\'s query nothing is deprecated.' );
			return;
		}

		$deprecation = Deprecations::get( 'albert/view-user' );
		$this->assertNotNull( $deprecation );
		$this->assertSame( Deprecation::NONE, $deprecation->state() );
		$this->assertSame( 'It keeps working, and will be removed in a future release.', Deprecations::owner_message( $deprecation ) );
		$this->assertStringNotContainsString( 'WordPress 7.2', $this->warning()['detail'] );
	}

	/**
	 * Remove core's user query, as before WordPress 7.2, and register View User afresh.
	 *
	 * @return void
	 */
	private function remove_core(): void {
		if ( wp_has_ability( 'core/users-query' ) ) {
			wp_unregister_ability( 'core/users-query' );
		}
		$this->stand_in = false;
		$this->register_view_user();
	}

	/**
	 * Where core has it but Albert keeps View User the one to use, it is announced without pointing anywhere.
	 *
	 * @return void
	 */
	public function test_points_nowhere_while_view_user_is_preferred(): void {
		add_filter( 'albert/core_overlap/prefer_core', '__return_false' );
		$this->register_view_user();

		$deprecation = Deprecations::get( 'albert/view-user' );
		$this->assertNotNull( $deprecation );
		$this->assertSame( '', $deprecation->advice() );
		$this->assertStringNotContainsString( 'Deprecated', $this->described( 'albert/view-user' ), 'The assistant hears only of what it can switch to.' );
		$this->assertStringNotContainsString( 'core/users-query', $this->warning()['detail'] );

		ConnectionContext::set( 'client-1' );
		$this->assertArrayNotHasKey( 'notice', $this->call() );
	}

	/**
	 * Switched off, it shows neither badge nor warning.
	 *
	 * @return void
	 */
	public function test_nothing_shows_while_switched_off(): void {
		AbilitiesState::set_enabled( 'albert/view-user', false );

		$row = AbilitiesPayload::row( 'albert/view-user' );
		$this->assertSame( [], $row['badges'] );
		$this->assertNull( $row['deprecated'] );
		$this->assertNull( $this->warning() );
	}

	/**
	 * It runs and answers exactly as before.
	 *
	 * @return void
	 */
	public function test_it_keeps_working_as_before(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );

		$deprecated = wp_get_ability( 'albert/view-user' )->execute( [ 'id' => $user_id ] );
		$before     = ( new ViewUser() )->execute( [ 'id' => $user_id ] );

		$this->assertSame( $before, $deprecated );
	}

	/**
	 * The Abilities screen row carries a badge and the details.
	 *
	 * @return void
	 */
	public function test_the_row_has_a_badge_and_details(): void {
		$row = AbilitiesPayload::row( 'albert/view-user' );

		$this->assertSame( 'deprecated', $row['badges'][0]['id'] );
		$this->assertSame( 'warning', $row['badges'][0]['tone'] );
		$this->assertArrayNotHasKey( 'removal', $row['deprecated'] );
		$this->assertStringContainsString( 'will be removed in a future release', $row['deprecated']['message'] );
		$this->assertStringContainsString( 'core/users-query', $row['deprecated']['message'] );
		$this->assertSame( 'core/users-query', $row['switch']['to'], 'Switch also when the replacement is on: it switches View User off.' );
	}

	/**
	 * The row offers Switch only where the assistant could be pointed to the replacement.
	 *
	 * @return void
	 */
	public function test_the_row_offers_switch_only_where_it_helps(): void {
		AbilitiesState::set_enabled( 'core/users-query', false );
		$this->assertSame( 'core/users-query', AbilitiesPayload::row( 'albert/view-user' )['switch']['to'] );

		add_filter( 'albert/core_overlap/prefer_core', '__return_false' );
		$this->assertNull( AbilitiesPayload::row( 'albert/view-user' )['switch'], 'Not where the site opted out.' );
		remove_filter( 'albert/core_overlap/prefer_core', '__return_false' );

		$this->remove_core();
		$this->assertNull( AbilitiesPayload::row( 'albert/view-user' )['switch'], 'Not before core has it.' );
	}

	/**
	 * An add-on's deprecation, without a WordPress version, shows while its replacement is switched off, so the owner can switch.
	 *
	 * @return void
	 */
	public function test_an_add_on_deprecation_shows_while_its_replacement_is_off(): void {
		$this->during(
			'wp_abilities_api_init',
			static function (): void {
				foreach ( [ 'acme/old-thing', 'acme/new-thing' ] as $id ) {
					wp_register_ability(
						$id,
						[
							'label'               => $id,
							'description'         => 'Stand-in.',
							'category'            => 'site',
							'execute_callback'    => '__return_true',
							'permission_callback' => '__return_true',
						]
					);
				}
			}
		);
		add_filter(
			'albert/abilities/deprecated',
			static function ( array $deprecations ): array {
				$deprecations['acme/old-thing'] = new Deprecation( 'acme/new-thing', '2.0.0' );
				return $deprecations;
			}
		);
		AbilitiesState::set_enabled( 'acme/old-thing', true );
		AbilitiesState::set_enabled( 'acme/new-thing', false );

		$row     = AbilitiesPayload::row( 'acme/old-thing' );
		$warning = null;
		foreach ( ( new Attention() )->items() as $item ) {
			if ( $item['id'] === Attention::DEPRECATED_ID ) {
				$warning = $item;
			}
		}
		$described = $this->described( 'acme/old-thing' );
		wp_unregister_ability( 'acme/old-thing' );
		wp_unregister_ability( 'acme/new-thing' );

		$this->assertSame( 'deprecated', $row['badges'][0]['id'] );
		$this->assertSame( 'acme/new-thing', $row['switch']['to'] );
		$this->assertNotNull( $warning );
		$this->assertContains( 'acme/old-thing', $warning['fingerprint'], 'Not marked ready: the replacement is off.' );
		$this->assertStringNotContainsString( 'Deprecated', $described, 'The assistant is not pointed to a replacement it cannot use.' );
	}

	/**
	 * One warning while it is switched on; none once it is off.
	 *
	 * @return void
	 */
	public function test_warns_while_switched_on(): void {
		$this->only_view_user();

		$item = $this->warning();
		$this->assertNotNull( $item );
		$this->assertSame( 'deprecated-abilities', $item['id'] );
		$this->assertSame( 'warning', $item['tone'] );
		$this->assertTrue( $item['dismissible'] );
		$this->assertSame( [ 'albert/view-user:ready' ], $item['fingerprint'], 'Marked ready: core\'s query can be used.' );
		$this->assertSame( 'It keeps working, and will be removed in a future release. WordPress has a replacement for it.', $item['detail'] );
		$this->assertSame( 'Review deprecated ability', $item['action']['label'] );
		$this->assertSame( admin_url( 'admin.php?page=albert-abilities&review=deprecated' ), $item['action']['url'] );

		AbilitiesState::set_enabled( 'albert/view-user', false );
		$this->assertNull( $this->warning() );
	}

	/**
	 * The replacement sentence is said only when it holds for every ability in the warning.
	 *
	 * @return void
	 */
	public function test_the_detail_names_replacements_only_when_true_for_all(): void {
		$this->only_view_user();
		AbilitiesState::set_enabled( 'core/users-query', false );
		$this->assertStringEndsWith( 'WordPress has a replacement for it.', $this->warning()['detail'], 'Switched off still counts: it is there to switch on.' );

		add_filter( 'albert/core_overlap/prefer_core', '__return_false' );
		$this->assertSame( 'It keeps working, and will be removed in a future release.', $this->warning()['detail'], 'Blocked: nothing promised.' );
	}

	/**
	 * Dismissed while the replacement is still to come, the warning returns once it can be used.
	 *
	 * @return void
	 */
	public function test_a_dismissal_returns_once_the_replacement_is_ready(): void {
		$this->only_view_user();
		AbilitiesState::set_enabled( 'core/users-query', false );
		$this->assertSame( [ 'albert/view-user' ], $this->warning()['fingerprint'] );
		Dismissed::dismiss( $this->warning() );
		$this->assertNull( $this->warning() );

		AbilitiesState::set_enabled( 'core/users-query', true );
		$this->assertNotNull( $this->warning(), 'Ready now: worth a look again.' );
	}

	/**
	 * One warning for every switched-on deprecated ability, counted.
	 *
	 * @return void
	 */
	public function test_one_warning_counts_them_all(): void {
		$this->only_view_user();
		$this->during(
			'wp_abilities_api_init',
			static function (): void {
				wp_register_ability(
					'acme/old-thing',
					[
						'label'               => 'Old thing',
						'description'         => 'Stand-in.',
						'category'            => 'site',
						'execute_callback'    => '__return_true',
						'permission_callback' => '__return_true',
					]
				);
			}
		);
		add_filter(
			'albert/abilities/deprecated',
			static function ( array $deprecations ): array {
				$deprecations['acme/old-thing'] = new Deprecation( 'albert/view-user', '2.0.0' );
				return $deprecations;
			}
		);

		$item = $this->warning();
		wp_unregister_ability( 'acme/old-thing' );

		$this->assertCount( 1, array_filter( ( new Attention() )->items(), static fn( array $i ): bool => $i['id'] === Attention::DEPRECATED_ID ) );
		$this->assertSame( '2 abilities are deprecated', $item['title'] );
		$this->assertEqualsCanonicalizing( [ 'acme/old-thing:ready', 'albert/view-user:ready' ], $item['fingerprint'] );
		$this->assertSame( 'They keep working, and will be removed in a future release. WordPress has replacements for them.', $item['detail'] );
		$this->assertSame( 'Review deprecated abilities', $item['action']['label'] );
	}

	/**
	 * Dismissed, it stays away while abilities leave the set and returns when one is switched on again.
	 *
	 * @return void
	 */
	public function test_a_dismissal_holds_until_an_ability_is_switched_on_again(): void {
		$covered = array_keys( array_filter( Deprecations::active(), static fn( $d, string $id ): bool => AbilitiesState::is_enabled( $id ), ARRAY_FILTER_USE_BOTH ) );
		if ( count( $covered ) < 2 ) {
			$this->markTestSkipped( 'Needs two switched-on deprecated abilities.' );
		}
		[ $first, $second ] = $covered;

		Dismissed::dismiss( $this->warning() );
		$this->assertNull( $this->warning(), 'Dismissed.' );

		AbilitiesState::set_enabled( $second, false );
		$this->assertNull( $this->warning(), 'One switched off keeps it dismissed.' );

		AbilitiesState::set_enabled( $second, true );
		$this->assertNotNull( $this->warning(), 'Switched on again, it returns.' );
		$this->assertNotEmpty( preg_grep( '/^' . preg_quote( $first, '/' ) . '(:ready)?$/', $this->warning()['fingerprint'] ) );
	}

	/**
	 * The assistant gets a note once per connection per interval, on Albert's server only.
	 *
	 * @return void
	 */
	public function test_the_assistant_is_told_once_per_connection(): void {
		ConnectionContext::set( 'client-1' );
		$this->assertArrayHasKey( 'notice', $this->call() );
		$this->assertArrayNotHasKey( 'notice', $this->call(), 'Not again within 30 days.' );

		ConnectionContext::set( 'client-2' );
		$notice = $this->call()['notice'];
		$this->assertStringContainsString( 'core/users-query', $notice );
		$this->assertStringContainsString( 'will be removed in a future release', $notice );

		$this->assertArrayNotHasKey( 'notice', $this->call( 'woocommerce-mcp' ) );

		ConnectionContext::set( 'client-3' );
		$this->assertArrayNotHasKey( 'notice', $this->call( Server::SERVER_ID, false ), 'A refused call does not use up the note.' );
		$this->assertArrayHasKey( 'notice', $this->call() );

		add_filter( 'albert/abilities/deprecation_notice_interval', '__return_zero' );
		ConnectionContext::set( 'client-1' );
		$this->assertArrayHasKey( 'notice', $this->call(), 'An interval of 0 tells every call.' );
	}

	/**
	 * A note recorded by an earlier request holds, though the time comes back from the database as a string.
	 *
	 * @return void
	 */
	public function test_a_note_told_in_an_earlier_request_holds(): void {
		ConnectionContext::set( 'client-4' );
		set_transient( Deprecations::notice_key( 'client-4', 'albert/view-user' ), (string) time(), DAY_IN_SECONDS );

		$this->assertArrayNotHasKey( 'notice', $this->call() );
	}

	/**
	 * The meta-tool's output schema declares the note, for clients that validate it.
	 *
	 * @return void
	 */
	public function test_the_execute_tool_declares_the_note(): void {
		$execute = wp_get_ability( 'mcp-adapter/execute-ability' );
		if ( $execute === null ) {
			$this->markTestSkipped( 'The adapter\'s execute-ability is not registered.' );
		}

		$this->assertArrayHasKey( 'notice', $execute->get_output_schema()['properties'] );
	}

	/**
	 * Another plugin's ability can be declared deprecated through the filter.
	 *
	 * @return void
	 */
	public function test_a_plugin_declares_its_own(): void {
		add_filter(
			'albert/abilities/deprecated',
			static function ( array $deprecations ): array {
				$deprecations['acme/old-users'] = new Deprecation( 'core/users-query', '2.3.0' );
				return $deprecations;
			}
		);

		$this->assertSame( '2.3.0', Deprecations::get( 'acme/old-users' )->since );
		$this->assertArrayNotHasKey( 'acme/old-users', Deprecations::active(), 'Only registered abilities are listed.' );
	}

	/**
	 * The notification center's warning about View User, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	private function warning(): ?array {
		foreach ( ( new Attention() )->items() as $item ) {
			if ( $item['id'] === Attention::DEPRECATED_ID && preg_grep( '#^albert/view-user(:ready)?$#', (array) $item['fingerprint'] ) !== [] ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Switch off every other deprecated ability, so the warning covers View User alone.
	 *
	 * @return void
	 */
	private function only_view_user(): void {
		$others = array_diff( array_keys( Deprecations::declared() ), [ 'albert/view-user' ] );
		AbilitiesState::set_enabled_bulk( array_values( $others ), false );
	}

	/**
	 * The execute-ability result for View User, through the result filter.
	 *
	 * @param string $server_id The server's id.
	 * @param bool   $success   Whether the call succeeded.
	 *
	 * @return array<string, mixed>
	 */
	private function call( string $server_id = Server::SERVER_ID, bool $success = true ): array {
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( $server_id );
		$result = $success ? [
			'success' => true,
			'data'    => [ 'user' => [ 'id' => 1 ] ],
		] : [
			'success' => false,
			'error'   => 'Denied.',
		];

		return apply_filters( 'mcp_adapter_tool_call_result', $result, [ 'ability_name' => 'albert/view-user' ], 'mcp-adapter-execute-ability', null, $server );
	}

	/**
	 * Register a stand-in for core's user query, if the site has none.
	 *
	 * @return void
	 */
	private function register_stand_in(): void {
		if ( wp_has_ability( 'core/users-query' ) ) {
			return;
		}

		$this->during(
			'wp_abilities_api_init',
			static function (): void {
				wp_register_ability(
					'core/users-query',
					[
						'label'               => 'Query Users',
						'description'         => 'Core stand-in.',
						'category'            => 'site',
						'execute_callback'    => '__return_empty_array',
						'permission_callback' => '__return_true',
						'meta'                => [
							'annotations' => [
								'readonly'    => true,
								'destructive' => false,
							],
						],
					]
				);
			}
		);
		$this->stand_in = true;
	}

	/**
	 * Register View User afresh, so its description reflects the current state.
	 *
	 * @return void
	 */
	private function register_view_user(): void {
		if ( wp_has_ability( 'albert/view-user' ) ) {
			wp_unregister_ability( 'albert/view-user' );
		}

		$manager = new AbilitiesManager();
		$manager->add_ability( new ViewUser() );
		$this->during( 'wp_abilities_api_init', [ $manager, 'register_abilities' ] );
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
