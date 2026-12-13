<?php
/**
 * Integration tests for the overlap with WordPress 7.2's core abilities.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Core;

use Albert\Abilities\WordPress\Users\FindUsers;
use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\Admin\AbilitiesPage;
use Albert\Core\AbilitiesManager;
use Albert\Core\AbilitiesRegistry;
use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use Albert\Core\CoreAbilityOverlap;
use Albert\Tests\TestCase;

/**
 * One tool per job: core's user query replaces `view-user`, and `content-query` starts off.
 *
 * Core's abilities are unhooked in WordPress's test suite, so stand-ins with
 * their ids are registered: what is tested is how Albert treats those ids.
 *
 * @covers \Albert\Core\CoreAbilityOverlap
 * @covers \Albert\Core\AbilitiesManager::reconcile_new_abilities
 * @covers \Albert\Core\AbilitiesRegistry::get_default_disabled_abilities
 * @covers \Albert\Abilities\WordPress\Users\FindUsers::prepare_input_schema
 */
class CoreAbilityOverlapTest extends TestCase {

	/**
	 * The core ids this test registers.
	 *
	 * @var list<string>
	 */
	private const CORE_IDS = [ 'core/users-query', 'core/content-query' ];

	/**
	 * Stand-ins registered here, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $registered = [];

	/**
	 * Register the stand-ins.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API is not available.' );
		}

		$this->during( 'wp_abilities_api_init', [ $this, 'register_stand_ins' ] );
	}

	/**
	 * Register a stand-in for each core id the site does not have.
	 *
	 * @return void
	 */
	public function register_stand_ins(): void {
		foreach ( self::CORE_IDS as $id ) {
			if ( wp_has_ability( $id ) ) {
				continue;
			}
			wp_register_ability(
				$id,
				[
					'label'               => $id,
					'description'         => 'Core stand-in.',
					'category'            => 'site',
					'execute_callback'    => '__return_empty_array',
					'permission_callback' => '__return_true',
					'meta'                => [
						'annotations' => [
							'readonly'    => true,
							'destructive' => false,
						],
						'mcp'         => [ 'public' => true ],
					],
				]
			);
			$this->registered[] = $id;
		}
	}

	/**
	 * Remove the stand-ins.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->registered as $id ) {
			wp_unregister_ability( $id );
		}

		parent::tear_down();
	}

	/**
	 * Where core has the user query it is preferred over `view-user`; where it does not, nothing changes.
	 *
	 * @return void
	 */
	public function test_core_replaces_view_user_when_it_is_there(): void {
		if ( is_multisite() ) {
			$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ), 'On a network view-user stays.' );
			return;
		}

		$this->assertSame( 'core/users-query', CoreAbilityOverlap::replacement( 'albert/view-user' ) );
		$this->assertNull( CoreAbilityOverlap::replacement( 'albert/find-users' ) );

		wp_unregister_ability( 'core/users-query' );
		$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ) );
		$this->registered = array_values( array_diff( $this->registered, [ 'core/users-query' ] ) );
	}

	/**
	 * View-user stays registered and callable next to core's, pointing to core's, as a 1.6.0 caller expects.
	 *
	 * @return void
	 */
	public function test_view_user_stays_callable_next_to_core(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On a network view-user is never steered.' );
		}

		$user_id = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$ability = $this->register_view_user();
		$this->assertNotNull( $ability );
		$this->assertStringEndsWith( 'Deprecated: it will be removed in a future release. Use core/users-query instead.', $ability->get_description() );
		$this->assertSame( [ 'id' ], $ability->get_input_schema()['required'] );

		$result = wp_get_ability( 'albert/view-user' )->execute( [ 'id' => $user_id ] );
		$this->assertIsArray( $result );
		$this->assertSame( $user_id, $result['user']['id'] );

		$manager = new AbilitiesManager();
		$manager->add_ability( new ViewUser() );
		$abilities = $manager->add_wordpress_abilities_to_settings( [] );
		$this->assertArrayHasKey( 'albert/view-user', $abilities, 'Its switch stays on the Abilities screen.' );
	}

	/**
	 * A site that keeps Albert's tool as the one to use turns the steering off.
	 *
	 * @return void
	 */
	public function test_a_site_can_keep_view_user_as_the_one_to_use(): void {
		add_filter( 'albert/core_overlap/prefer_core', '__return_false' );

		$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ) );
		$this->assertSame( 'Retrieve a single WordPress user by ID. Deprecated: it will be removed in a future release.', $this->register_view_user()->get_description() );
		$this->assertStringEndsWith( 'use albert/view-user.', $this->registered_id_description( new FindUsers() ) );
	}

	/**
	 * An Albert Premium that cannot carry View User's rules over keeps View User the one to use, as in 1.6.0.
	 *
	 * @return void
	 */
	public function test_an_older_premium_keeps_view_user_the_one_to_use(): void {
		$this->assertTrue( CoreAbilityOverlap::premium_allows( null ), 'Without Premium.' );
		$this->assertFalse( CoreAbilityOverlap::premium_allows( '1.0.0' ) );
		$this->assertFalse( CoreAbilityOverlap::premium_allows( '1.1.0' ) );
		$this->assertFalse( CoreAbilityOverlap::premium_allows( '1.2.0' ), 'A version without the carry-over class.' );
		$this->assertTrue( CoreAbilityOverlap::premium_allows( '1.2.0', true ) );
		$this->assertTrue( CoreAbilityOverlap::premium_allows( '1.2.0', true, true ) );
		$this->assertFalse( CoreAbilityOverlap::premium_allows( null, false, true ), 'Rules stored by an inactive Premium wait for it.' );
	}

	/**
	 * A Premium rule stored on View User keeps it the one to use while nothing carries the rule over.
	 *
	 * @return void
	 */
	public function test_a_stored_premium_rule_keeps_view_user_the_one_to_use(): void {
		if ( is_multisite() || class_exists( CoreAbilityOverlap::PREMIUM_SUPERSEDED_RULES ) ) {
			$this->markTestSkipped( 'Needs a single site without the carry-over.' );
		}

		$this->assertSame( 'core/users-query', CoreAbilityOverlap::replacement( 'albert/view-user' ) );

		update_option(
			CoreAbilityOverlap::PREMIUM_RULES_OPTION,
			[
				'albert/view-user' => [
					'mode'  => 'custom',
					'rules' => [],
				],
			]
		);
		add_filter( 'albert/core_overlap/prefer_core', '__return_true' );

		$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ), 'Not even a filter can point past the rule.' );
		$this->assertSame( 'Retrieve a single WordPress user by ID. Deprecated: it will be removed in a future release.', $this->register_view_user()->get_description() );
	}

	/**
	 * Premium 1.2.0 carries over only an entry of disable rules that leaves everyone else to the ability's own check.
	 *
	 * Premium copies disable rules alone and lets everyone they do not name
	 * through. An entry that lets only named users in (an enable rule), or
	 * refuses everyone no rule names (as every entry before 1.2.0 does),
	 * would leave core's query open to users the owner kept out.
	 *
	 * @dataProvider premium_entries
	 *
	 * @param array<string, mixed> $entry       The stored entry.
	 * @param bool                 $stay_behind Whether its rules stay behind.
	 *
	 * @return void
	 */
	public function test_only_disable_rules_that_leave_the_rest_carry_over( array $entry, bool $stay_behind ): void {
		$this->assertFalse( CoreAbilityOverlap::premium_rules_stay_behind( 'albert/view-user' ), 'No rules.' );

		update_option( CoreAbilityOverlap::PREMIUM_RULES_OPTION, [ 'albert/view-user' => $entry ] );

		$this->assertSame( $stay_behind, CoreAbilityOverlap::premium_rules_stay_behind( 'albert/view-user' ) );
		if ( $stay_behind ) {
			$this->assertFalse( CoreAbilityOverlap::would_prefer_core( 'albert/view-user' ) );
			$this->assertNull( CoreAbilityOverlap::replacement( 'albert/view-user' ) );
		}
	}

	/**
	 * Stored Premium entries for View User.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool}>
	 */
	public static function premium_entries(): array {
		$rule = static fn( string $action ): array => [
			'action'   => $action,
			'subject'  => 'user',
			'operator' => 'is',
			'values'   => [ 1 ],
		];

		return [
			'disable rules, the rest left to the ability' => [
				[
					'mode'      => 'custom',
					'rules'     => [ $rule( 'disable' ) ],
					'unmatched' => 'default',
				],
				false,
			],
			'disable rules, the rest refused'             => [
				[
					'mode'  => 'custom',
					'rules' => [ $rule( 'disable' ) ],
				],
				true,
			],
			'an enable rule'                              => [
				[
					'mode'      => 'custom',
					'rules'     => [ $rule( 'disable' ), $rule( 'enable' ) ],
					'unmatched' => 'default',
				],
				true,
			],
			'no rules'                                    => [
				[
					'mode'      => 'custom',
					'rules'     => [],
					'unmatched' => 'default',
				],
				true,
			],
		];
	}

	/**
	 * Before the toggles are first saved, Premium rules on View User keep core's user query off.
	 *
	 * Readonly abilities are on by default, so without this an assistant could
	 * list users through core's query past the rules on View User.
	 *
	 * @return void
	 */
	public function test_premium_rules_keep_the_replacement_off_by_default(): void {
		delete_option( 'albert_abilities_saved' );
		delete_option( AbilitiesPage::DISABLED_ABILITIES_OPTION );
		$this->assertTrue( AbilitiesState::is_enabled( 'core/users-query' ), 'On by default, as a readonly ability.' );

		update_option(
			CoreAbilityOverlap::PREMIUM_RULES_OPTION,
			[
				'albert/view-user' => [
					'mode'  => 'custom',
					'rules' => [],
				],
			]
		);

		$this->assertFalse( AbilitiesState::is_enabled( 'core/users-query' ) );
	}

	/**
	 * Register view-user afresh.
	 *
	 * @return \WP_Ability|null
	 */
	private function register_view_user(): ?\WP_Ability {
		if ( wp_has_ability( 'albert/view-user' ) ) {
			wp_unregister_ability( 'albert/view-user' );
		}

		$manager = new AbilitiesManager();
		$manager->add_ability( new ViewUser() );
		$this->during( 'wp_abilities_api_init', [ $manager, 'register_abilities' ] );

		return wp_get_ability( 'albert/view-user' );
	}

	/**
	 * Find Users' `id` description stays as in 1.6.0, whether or not core has the user query.
	 *
	 * @return void
	 */
	public function test_find_users_keeps_its_id_description_when_core_has_it(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On a network view-user stays.' );
		}

		wp_unregister_ability( 'core/users-query' );
		$this->registered = array_values( array_diff( $this->registered, [ 'core/users-query' ] ) );
		$find_users       = new FindUsers();
		$this->during( 'wp_abilities_api_init', [ $this, 'register_stand_ins' ] );

		$this->assertSame( 'Return only the user with this ID, as a one-item list. For all of one user\'s details use albert/view-user.', $this->registered_id_description( $find_users ), 'The 1.6.0 text stays.' );

		wp_unregister_ability( 'core/users-query' );
		$this->registered = array_values( array_diff( $this->registered, [ 'core/users-query' ] ) );

		$this->assertStringEndsWith( 'use albert/view-user.', $this->registered_id_description( new FindUsers() ) );
	}

	/**
	 * Register Find Users afresh and read back its `id` description.
	 *
	 * @param FindUsers $find_users The instance to register.
	 *
	 * @return string
	 */
	private function registered_id_description( FindUsers $find_users ): string {
		if ( wp_has_ability( 'albert/find-users' ) ) {
			wp_unregister_ability( 'albert/find-users' );
		}
		$this->during( 'wp_abilities_api_init', [ $find_users, 'register_ability' ] );

		return wp_get_ability( 'albert/find-users' )->get_input_schema()['properties']['id']['description'];
	}

	/**
	 * Core's abilities keep the descriptions core gives them: Albert's lines go to its own MCP calls only.
	 *
	 * @return void
	 */
	public function test_core_descriptions_stay_as_core_ships_them(): void {
		$this->assertSame( 'Core stand-in.', wp_get_ability( 'core/users-query' )->get_description() );
		$this->assertSame( 'Core stand-in.', wp_get_ability( 'core/content-query' )->get_description() );
	}

	/**
	 * On a fresh install the content query starts off for connections; the user query starts on.
	 *
	 * @return void
	 */
	public function test_content_query_is_off_on_a_fresh_install(): void {
		$defaults = AbilitiesRegistry::get_default_disabled_abilities();

		$this->assertContains( 'core/content-query', $defaults );
		$this->assertNotContains( 'core/users-query', $defaults );
	}

	/**
	 * The user query takes over view-user's switch when it is new to the site, and keeps a switch the owner has seen.
	 *
	 * @dataProvider viewUserStates
	 *
	 * @param bool $view_user_on Whether view-user was on before the update.
	 * @param bool $core_known   Whether WordPress 7.2 came first, so the user query is already known and off.
	 *
	 * @return void
	 */
	public function test_the_user_query_takes_over_view_users_switch( bool $view_user_on, bool $core_known ): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On a network view-user stays, so nothing is carried over.' );
		}

		$registered = array_map( static fn( $ability ) => $ability->get_name(), AbilitiesRegistry::get_all_raw() );
		$known      = array_values( array_diff( $registered, self::CORE_IDS ) );
		$known[]    = 'albert/view-user';
		$disabled   = $view_user_on ? [] : [ 'albert/view-user' ];
		if ( $core_known ) {
			$known[]    = 'core/users-query';
			$disabled[] = 'core/users-query';
		}

		update_option( 'albert_abilities_saved', 1 );
		update_option( 'albert_known_abilities', array_values( array_unique( $known ) ) );
		update_option( AbilitiesPage::DISABLED_ABILITIES_OPTION, $disabled );
		delete_transient( 'albert_new_abilities_disabled' );

		( new AbilitiesManager() )->reconcile_new_abilities();

		$after = (array) get_option( AbilitiesPage::DISABLED_ABILITIES_OPTION );
		// Already known, the owner's earlier choice (here: off) stands.
		$this->assertSame( $core_known || ! $view_user_on, in_array( 'core/users-query', $after, true ) );
		$this->assertContains( 'core/content-query', $after, 'A new core ability without an Albert twin still starts off.' );
		$this->assertContains( 'core/users-query', (array) get_option( 'albert_known_abilities' ) );

		// Once: the owner's later choice stands.
		update_option( AbilitiesPage::DISABLED_ABILITIES_OPTION, $view_user_on ? [ 'core/users-query' ] : [] );
		( new AbilitiesManager() )->reconcile_new_abilities();
		$this->assertSame( $view_user_on, in_array( 'core/users-query', (array) get_option( AbilitiesPage::DISABLED_ABILITIES_OPTION ), true ) );
	}

	/**
	 * With Find Users off, View User's "on" does not hand out the user query, which also does Find Users' job.
	 *
	 * @return void
	 */
	public function test_the_user_query_stays_off_while_find_users_is_off(): void {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On a network view-user stays, so nothing is carried over.' );
		}

		$registered = array_map( static fn( $ability ) => $ability->get_name(), AbilitiesRegistry::get_all_raw() );
		update_option( 'albert_abilities_saved', 1 );
		update_option( 'albert_known_abilities', array_values( array_unique( array_merge( array_diff( $registered, self::CORE_IDS ), [ 'albert/view-user' ] ) ) ) );
		update_option( AbilitiesPage::DISABLED_ABILITIES_OPTION, [ 'albert/find-users' ] );

		( new AbilitiesManager() )->reconcile_new_abilities();

		$this->assertContains( 'core/users-query', (array) get_option( AbilitiesPage::DISABLED_ABILITIES_OPTION ) );
		$this->assertArrayHasKey( 'core/users-query', AbilityReview::pending() );
	}

	/**
	 * View-user on and off, with Albert or WordPress updated first.
	 *
	 * @return array<string, array{bool, bool}>
	 */
	public static function viewUserStates(): array {
		return [
			'was on, Albert first'     => [ true, false ],
			'was off, Albert first'    => [ false, false ],
			'was on, WordPress first'  => [ true, true ],
			'was off, WordPress first' => [ false, true ],
		];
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
