<?php
/**
 * Integration tests for Switch: from deprecated abilities to their replacement.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\AbilitiesPayload;
use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use Albert\Core\AbilitySwitch;
use Albert\Core\CoreAbilityOverlap;
use Albert\Core\Deprecation;
use Albert\Core\EnvironmentPolicy;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\SkillRegistry;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The abilities/switch route, the group it switches, its hooks and the row's `switch`.
 *
 * Core's abilities are unhooked in WordPress's test suite, so stand-ins take
 * their ids: what is tested is how Albert treats those ids.
 *
 * @covers \Albert\Core\AbilitySwitch
 * @covers \Albert\Admin\Rest\AbilitiesController::switch_to_replacement
 * @covers \Albert\Admin\Rest\AbilitiesController::switch_offer
 * @covers \Albert\Admin\AbilitiesPayload::row
 * @covers \Albert\MCP\Skills\SwitchSkills
 */
class AbilitiesSwitchRouteTest extends TestCase {

	/**
	 * Stand-ins registered here, to remove afterwards.
	 *
	 * @var list<string>
	 */
	private array $registered = [];

	/**
	 * What `albert/abilities/switched` received, per call.
	 *
	 * @var list<array{0: list<string>, 1: string, 2: array<string, bool>}>
	 */
	private array $switched = [];

	/**
	 * Register core's stand-ins and act as an administrator on saved toggles.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_register_ability' ) || is_multisite() ) {
			$this->markTestSkipped( 'Needs the Abilities API on a single site.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->during( 'wp_abilities_api_init', [ $this, 'register_stand_ins' ] );

		update_option( AbilitiesState::SAVED_OPTION, true );
		update_option( AbilitiesState::OPTION, [ 'core/users-query', 'core/content-query' ] );

		add_action(
			'albert/abilities/switched',
			function ( array $from_ids, string $to_id, array $choices ): void {
				$this->switched[] = [ $from_ids, $to_id, $choices ];
			},
			10,
			3
		);
	}

	/**
	 * Remove the stand-ins and close any connection.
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
	 * Stand-ins for core's queries; the content query exposes posts only.
	 *
	 * @return void
	 */
	public function register_stand_ins(): void {
		$schemas = [
			'core/users-query'   => [ 'type' => 'object' ],
			'core/content-query' => [
				'type'       => 'object',
				'properties' => [
					'where' => [
						'type'       => 'object',
						'properties' => [
							'type' => [
								'type' => 'string',
								'enum' => [ 'post' ],
							],
						],
					],
				],
			],
		];

		foreach ( $schemas as $id => $schema ) {
			if ( wp_has_ability( $id ) ) {
				wp_unregister_ability( $id );
			}
			wp_register_ability(
				$id,
				[
					'label'               => $id === 'core/users-query' ? 'Query Users' : 'Query Content',
					'description'         => 'Core stand-in.',
					'category'            => 'site',
					'input_schema'        => $schema,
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
			$this->registered[] = $id;
		}
	}

	/**
	 * A POST to the route.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 * @param string               $method HTTP method.
	 *
	 * @return WP_REST_Response
	 */
	private function post( array $params, string $method = 'POST' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/albert/v1/abilities/switch' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Switching from View User switches the user query on and View User and Find Users off, in one request.
	 *
	 * @return void
	 */
	public function test_switches_the_replacement_on_and_the_group_off(): void {
		$response = $this->post( [ 'from' => 'albert/view-user' ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( AbilitiesState::is_enabled( 'core/users-query' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'albert/view-user' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'albert/find-users' ) );
		$this->assertTrue( AbilitiesState::is_enabled( 'albert/find-posts' ), 'Another replacement\'s group is left alone.' );

		$this->assertSame( [ 'core/users-query', 'albert/view-user', 'albert/find-users' ], array_column( $response->get_data()['abilities'], 'id' ) );
		$this->assertSame( [ true, false, false ], array_column( $response->get_data()['abilities'], 'enabled' ) );
		$this->assertFalse( $response->get_data()['wasOn'] );
		$this->assertSame( [], $response->get_data()['notCarried'] );
		$this->assertSame( [ [ [ 'albert/view-user', 'albert/find-users' ], 'core/users-query', [] ] ], $this->switched );
	}

	/**
	 * After Switch, a call to a switched-off ability is told to use the replacement; before, it is not.
	 *
	 * @return void
	 */
	public function test_the_refusal_names_the_replacement_once_it_is_on(): void {
		$server = $this->createMock( \WP\MCP\Core\McpServer::class );
		$server->method( 'get_server_id' )->willReturn( \Albert\MCP\Server::SERVER_ID );
		$refuse = static fn(): \WP_Error => ( new \Albert\MCP\DisabledAbilities() )->refuse( [ 'ability_name' => 'albert/view-user' ], 'mcp-adapter-get-ability-info', null, $server );

		AbilitiesState::set_enabled( 'albert/view-user', false );
		$this->assertStringNotContainsString( 'core/users-query', $refuse()->get_error_message(), 'The replacement is off too.' );

		AbilitiesState::set_enabled( 'albert/view-user', true );
		$this->post( [ 'from' => 'albert/view-user' ] );

		$this->assertSame( 'The ability "albert/view-user" is switched off on this site. Use core/users-query instead.', $refuse()->get_error_message() );
	}

	/**
	 * An ability already off is not in the group; one core's query does not cover is not either.
	 *
	 * @return void
	 */
	public function test_the_group_holds_only_what_the_replacement_takes_over_and_is_on(): void {
		AbilitiesState::set_enabled( 'albert/view-post', false );

		$group = AbilitySwitch::group( 'albert/find-posts' );

		$this->assertSame( 'core/content-query', $group['to'] );
		$this->assertContains( 'albert/find-posts', $group['from'] );
		$this->assertNotContains( 'albert/view-post', $group['from'], 'Switched off already.' );
		$this->assertNotContains( 'albert/find-pages', $group['from'], 'Core\'s query does not expose pages here.' );
		$this->assertNull( AbilitySwitch::group( 'albert/find-pages' ) );
	}

	/**
	 * An explicit switch wins over the replacement starting off: the content query, and the user query while Premium rules exist.
	 *
	 * @return void
	 */
	public function test_wins_over_off_by_default(): void {
		delete_option( AbilitiesState::SAVED_OPTION );
		delete_option( AbilitiesState::OPTION );
		update_option(
			CoreAbilityOverlap::PREMIUM_RULES_OPTION,
			[
				'albert/find-users' => [
					'mode'  => 'custom',
					'rules' => [],
				],
			]
		);
		$this->assertFalse( AbilitiesState::is_enabled( 'core/content-query' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'core/users-query' ) );

		$this->assertSame( 200, $this->post( [ 'from' => 'albert/find-posts' ] )->get_status() );
		$this->assertSame( 200, $this->post( [ 'from' => 'albert/find-users' ] )->get_status() );

		$this->assertTrue( AbilitiesState::is_enabled( 'core/content-query' ) );
		$this->assertTrue( AbilitiesState::is_enabled( 'core/users-query' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'albert/find-posts' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'albert/find-users' ) );
		$this->assertTrue( CoreAbilityOverlap::off_by_default( 'core/content-query' ), 'Still the default, for a fresh install.' );
	}

	/**
	 * The dialog reads the offer as it stands, not as the row had it at page load.
	 *
	 * @return void
	 */
	public function test_get_returns_the_offer_as_it_is_now(): void {
		$at_load = AbilitySwitch::offer( 'albert/view-user' );
		AbilitiesState::set_enabled( 'albert/find-users', false );

		$response = $this->post( [ 'from' => 'albert/view-user' ], 'GET' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'albert/view-user', 'albert/find-users' ], array_column( $at_load['from'], 'id' ) );
		$this->assertSame( [ true, true ], array_column( $at_load['from'], 'perUser' ), 'Core shows less to some roles, so the dialog says both go off for everyone.' );
		$this->assertSame( [ 'albert/view-user' ], array_column( $response->get_data()['from'], 'id' ) );
		$this->assertSame( 404, $this->post( [ 'from' => 'albert/find-users' ], 'GET' )->get_status(), 'Switched off: nothing to switch.' );
	}

	/**
	 * A replacement `albert/abilities/disabled_list` keeps off is not offered; the message then says to switch it on.
	 *
	 * Beside a Switch button the message is the deprecation alone.
	 *
	 * @return void
	 */
	public function test_no_switch_to_a_replacement_forced_off(): void {
		$this->assertSame( 'It keeps working, and will be removed in a future release.', AbilitiesPayload::row( 'albert/view-user' )['deprecated']['message'] );

		$force_off = static fn( array $disabled ): array => [ ...$disabled, 'core/users-query' ];
		add_filter( 'albert/abilities/disabled_list', $force_off );

		$this->assertNull( AbilitySwitch::group( 'albert/view-user' ) );
		$row = AbilitiesPayload::row( 'albert/view-user' );
		$this->assertNull( $row['switch'] );
		$this->assertStringContainsString( 'Switch on Query Users (core/users-query)', $row['deprecated']['message'] );
		$this->assertSame( 404, $this->post( [ 'from' => 'albert/view-user' ] )->get_status() );

		remove_filter( 'albert/abilities/disabled_list', $force_off );
		$this->assertNotNull( AbilitySwitch::group( 'albert/view-user' ) );
	}

	/**
	 * Add-ons' items reach the offer and the action; a choice left out, or for an item with nothing to copy, is false.
	 *
	 * @return void
	 */
	public function test_items_reach_the_row_and_the_choices_the_action(): void {
		add_filter(
			'albert/abilities/switch_items',
			static function ( array $items, array $from_ids, string $to_id ): array {
				foreach ( $from_ids as $id ) {
					$items[] = [
						'id'      => 'rules:' . $id,
						'label'   => "Copy {$id} to {$to_id}",
						'ability' => $id,
						'detail'  => 'One rule.',
						'checked' => true,
						'manual'  => [ 'Editors differ.', 3 ],
					];
				}
				$items[] = [
					'id'      => 'note',
					'label'   => 'Nothing to copy.',
					'copy'    => false,
					'checked' => true,
				];
				$items[] = [ 'label' => 'No id: dropped.' ];

				return $items;
			},
			10,
			3
		);

		$this->assertSame(
			[
				'to'      => 'core/users-query',
				'toLabel' => 'Query Users',
			],
			AbilitiesPayload::row( 'albert/view-user' )['switch'],
			'The row only says where Switch leads.'
		);
		$offer = AbilitySwitch::offer( 'albert/view-user' );
		$this->assertSame( 'core/users-query', $offer['to'] );
		$this->assertSame( 'Query Users', $offer['toLabel'] );
		$this->assertSame( [ 'albert/view-user', 'albert/find-users' ], array_column( $offer['from'], 'id' ) );
		$this->assertSame( [ 'rules:albert/view-user', 'rules:albert/find-users', 'note' ], array_column( $offer['items'], 'id' ) );
		$this->assertSame( [ 'Editors differ.' ], $offer['items'][0]['manual'] );
		$this->assertSame( [ 'albert/view-user', 'albert/find-users', '' ], array_column( $offer['items'], 'ability' ) );
		$this->assertSame( [ true, true, false ], array_column( $offer['items'], 'copy' ) );
		$this->assertFalse( $offer['items'][2]['checked'], 'Nothing to copy: never ticked.' );
		$this->assertNull( $offer['rulesNotCopied'] );

		$this->post(
			[
				'from'    => 'albert/view-user',
				'choices' => [
					'rules:albert/find-users' => true,
					'note'                    => true,
					'unknown'                 => true,
				],
			]
		);

		$this->assertSame(
			[
				'rules:albert/view-user'  => false,
				'rules:albert/find-users' => true,
				'note'                    => false,
			],
			$this->switched[0][2]
		);
	}

	/**
	 * The owner's skills on the group are offered for the replacement, ticked; others get a note.
	 *
	 * @return void
	 */
	public function test_offers_to_link_the_owners_skills_to_the_replacement(): void {
		OwnerSkills::save(
			'owner',
			'house-style',
			[
				'title'     => 'House style',
				'body'      => 'Short sentences.',
				'abilities' => [ 'albert/find-users', 'albert/create-post' ],
			]
		);
		OwnerSkills::save(
			'owner',
			'already-there',
			[
				'body'      => 'Linked to both.',
				'abilities' => [ 'albert/view-user', 'core/users-query' ],
			]
		);
		$addon = static function ( array $skills ): array {
			$skills['team-guide'] = [
				'title'     => 'Team guide',
				'summary'   => 'An add-on skill.',
				'body'      => 'Guide.',
				'source'    => 'Test Add-on',
				'abilities' => 'albert/view-user',
			];
			return $skills;
		};
		add_filter( 'albert/skills/registry', $addon );
		SkillRegistry::reset_cache();
		OwnerSkills::reset_cache();

		try {
			$items = array_column( AbilitySwitch::offer( 'albert/view-user' )['items'], null, 'id' );

			$this->assertSame( [ 'albert/skill:house-style', 'albert/skill:team-guide' ], array_keys( $items ), 'A skill already linked to the replacement is left out.' );
			$this->assertTrue( $items['albert/skill:house-style']['copy'] );
			$this->assertTrue( $items['albert/skill:house-style']['checked'] );
			$this->assertStringContainsString( 'Query Users', $items['albert/skill:house-style']['label'] );
			$this->assertFalse( $items['albert/skill:team-guide']['copy'], 'An add-on skill cannot be relinked here.' );

			$this->post(
				[
					'from'    => 'albert/view-user',
					'choices' => [
						'albert/skill:house-style' => true,
						'albert/skill:team-guide'  => true,
					],
				]
			);
			SkillRegistry::reset_cache();

			$this->assertSame( [ 'albert/find-users', 'albert/create-post', 'core/users-query' ], SkillRegistry::get( 'house-style' )->abilities(), 'Linked to the replacement; its links stay.' );
			$this->assertSame( [ 'albert/view-user' ], SkillRegistry::get( 'team-guide' )->abilities() );
		} finally {
			remove_filter( 'albert/skills/registry', $addon );
			SkillRegistry::reset_cache();
		}
	}

	/**
	 * Ticked items that did not carry over are named; unticked and unknown ones are not.
	 *
	 * @return void
	 */
	public function test_names_what_did_not_carry_over(): void {
		add_filter(
			'albert/abilities/switch_items',
			static fn( array $items ): array => [
				...$items,
				[
					'id'    => 'rules',
					'label' => 'Copy the rules',
				],
				[
					'id'    => 'other',
					'label' => 'Copy something else',
				],
			]
		);
		add_filter( 'albert/abilities/switch_failures', static fn( array $failed ): array => [ ...$failed, 'rules', 'other', 'unknown' ] );

		$response = $this->post(
			[
				'from'    => 'albert/view-user',
				'choices' => [ 'rules' => true ],
			]
		);

		$this->assertSame( [ 'Copy the rules' ], $response->get_data()['notCarried'] );
	}

	/**
	 * A skill that could not be linked is named.
	 *
	 * @return void
	 */
	public function test_names_a_skill_that_was_not_linked(): void {
		OwnerSkills::save(
			'owner',
			'house-style',
			[
				'title'     => 'House style',
				'body'      => 'Short sentences.',
				'abilities' => [ 'albert/find-users' ],
			]
		);
		SkillRegistry::reset_cache();
		add_filter( 'update_post_metadata', static fn( $check, int $post_id, string $key ) => $key === OwnerSkills::META_ABILITIES ? false : $check, 10, 3 );

		$response = $this->post(
			[
				'from'    => 'albert/view-user',
				'choices' => [ 'albert/skill:house-style' => true ],
			]
		);

		$this->assertCount( 1, $response->get_data()['notCarried'] );
		$this->assertStringContainsString( 'House style', $response->get_data()['notCarried'][0] );
	}

	/**
	 * A listener that throws leaves nothing switched: the replacement could be on without its rules.
	 *
	 * @return void
	 */
	public function test_a_listener_that_throws_puts_the_switches_back(): void {
		update_option( AbilityReview::OPTION, [ 'core/users-query' => 1000 ] );
		$before = AbilitiesState::disabled();
		add_action(
			'albert/abilities/switched',
			static function (): void {
				throw new \RuntimeException( 'Copy failed.' );
			}
		);

		$response = $this->post( [ 'from' => 'albert/view-user' ] );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'switch_failed', $response->get_data()['code'] );
		$this->assertEqualsCanonicalizing( $before, AbilitiesState::disabled() );
		$this->assertSame( [ 'core/users-query' => 1000 ], AbilityReview::pending() );
	}

	/**
	 * On a site that never saved its switches, a failed switch leaves them following the defaults.
	 *
	 * @return void
	 */
	public function test_a_listener_that_throws_leaves_unsaved_switches_unsaved(): void {
		delete_option( AbilitiesState::OPTION );
		delete_option( AbilitiesState::SAVED_OPTION );
		add_action(
			'albert/abilities/switched',
			static function (): void {
				throw new \RuntimeException( 'Copy failed.' );
			}
		);

		$this->assertSame( 'switch_failed', $this->post( [ 'from' => 'albert/view-user' ] )->get_data()['code'] );
		$this->assertFalse( get_option( AbilitiesState::OPTION ) );
		$this->assertFalse( get_option( AbilitiesState::SAVED_OPTION ) );
	}

	/**
	 * Under an environment policy the screen is told which core queries the policy leaves off for Premium rules.
	 *
	 * @return void
	 */
	public function test_the_policy_names_what_misses_premium_rules(): void {
		add_filter( 'albert/abilities/environment_policy', static fn(): string => EnvironmentPolicy::ALL );
		update_option( CoreAbilityOverlap::PREMIUM_RULES_OPTION, [ 'albert/view-user' => [ 'mode' => 'custom' ] ] );

		$this->assertSame( [ wp_get_ability( 'core/users-query' )->get_label() ], AbilitiesPayload::build()['policy']['missesRules'] );
		$this->assertFalse( AbilitiesState::is_enabled( 'core/users-query' ) );
	}

	/**
	 * An unticked skill is not linked.
	 *
	 * @return void
	 */
	public function test_an_unticked_skill_is_not_linked(): void {
		OwnerSkills::save(
			'owner',
			'house-style',
			[
				'body'      => 'Short sentences.',
				'abilities' => [ 'albert/find-users' ],
			]
		);
		SkillRegistry::reset_cache();

		$this->post( [ 'from' => 'albert/view-user' ] );
		SkillRegistry::reset_cache();

		$this->assertSame( [ 'albert/find-users' ], SkillRegistry::get( 'house-style' )->abilities() );
	}

	/**
	 * Premium rules in the group that nothing copies are named, whatever other add-ons add.
	 *
	 * Albert Premium is not loaded here, so its rules are those of an inactive Premium.
	 *
	 * @return void
	 */
	public function test_says_when_rules_are_not_copied(): void {
		$this->assertNull( AbilitySwitch::offer( 'albert/view-user' )['rulesNotCopied'] );

		update_option(
			CoreAbilityOverlap::PREMIUM_RULES_OPTION,
			[
				'albert/find-users' => [
					'mode'  => 'custom',
					'rules' => [],
				],
			]
		);

		add_filter(
			'albert/abilities/switch_items',
			static fn( array $items ): array => [
				...$items,
				[
					'id'    => 'other-add-on',
					'label' => 'Another add-on\'s item.',
				],
			]
		);

		$this->assertSame( 'inactive', AbilitySwitch::offer( 'albert/view-user' )['rulesNotCopied'] );
	}

	/**
	 * An add-on's own deprecation gets Switch too.
	 *
	 * @return void
	 */
	public function test_an_add_ons_deprecation_switches_too(): void {
		$this->during(
			'wp_abilities_api_init',
			function (): void {
				foreach ( [ 'acme/old-orders', 'acme/orders' ] as $id ) {
					wp_register_ability(
						$id,
						[
							'label'               => $id,
							'description'         => 'Add-on stand-in.',
							'category'            => 'site',
							'execute_callback'    => '__return_empty_array',
							'permission_callback' => '__return_true',
						]
					);
					$this->registered[] = $id;
				}
			}
		);
		AbilitiesState::set_enabled( 'acme/old-orders', true );
		add_filter(
			'albert/abilities/deprecated',
			static function ( array $deprecations ): array {
				$deprecations['acme/old-orders'] = new Deprecation( replacement: 'acme/orders', since: '2.0.0' );

				return $deprecations;
			}
		);

		$this->assertSame( 200, $this->post( [ 'from' => 'acme/old-orders' ] )->get_status() );
		$this->assertTrue( AbilitiesState::is_enabled( 'acme/orders' ) );
		$this->assertFalse( AbilitiesState::is_enabled( 'acme/old-orders' ) );
	}

	/**
	 * Nothing to switch to, no permission, or a connection: refused, and nothing changes.
	 *
	 * @return void
	 */
	public function test_refusals(): void {
		$this->assertSame( 404, $this->post( [ 'from' => 'albert/create-post' ] )->get_status(), 'Not deprecated.' );

		wp_unregister_ability( 'core/users-query' );
		$this->assertSame( 404, $this->post( [ 'from' => 'albert/view-user' ] )->get_status(), 'The replacement is not registered.' );
		$this->during( 'wp_abilities_api_init', [ $this, 'register_stand_ins' ] );

		ConnectionContext::set( 'client-1' );
		$this->assertSame( 403, $this->post( [ 'from' => 'albert/view-user' ] )->get_status(), 'Not over a connection.' );
		$this->assertSame( 403, $this->post( [ 'from' => 'albert/view-user' ], 'GET' )->get_status(), 'Not over a connection.' );
		ConnectionContext::reset();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, $this->post( [ 'from' => 'albert/view-user' ] )->get_status() );
		$this->assertSame( 403, $this->post( [ 'from' => 'albert/view-user' ], 'GET' )->get_status() );

		$this->assertFalse( AbilitiesState::is_enabled( 'core/users-query' ) );
		$this->assertTrue( AbilitiesState::is_enabled( 'albert/view-user' ) );
		$this->assertSame( [], $this->switched );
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
