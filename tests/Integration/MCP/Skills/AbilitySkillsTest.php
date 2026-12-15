<?php
/**
 * Integration tests for skills delivered with their abilities.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP\Skills;

use Albert\Context\SkillIndex;
use Albert\Core\AbilitiesState;
use Albert\MCP\Server;
use Albert\MCP\Skills\AbilitySkills;
use Albert\MCP\Skills\SkillRegistry;
use Albert\Tests\TestCase;
use WP\MCP\Core\McpServer;

/**
 * Inline under the threshold, a pointer over it, names past the budget, in a fixed order.
 *
 * @covers \Albert\MCP\Skills\AbilitySkills
 */
class AbilitySkillsTest extends TestCase {

	/**
	 * The ability every test skill links to.
	 *
	 * @var string
	 */
	private const ABILITY = 'albert/find-posts';

	/**
	 * Skills each test registers.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $skills = [];

	/**
	 * Register the test skills through the registry filter.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// Writing is off by default, and a skill about abilities that are all off is not offered.
		update_option( AbilitiesState::SAVED_OPTION, true );
		SkillRegistry::reset_cache();
		add_filter( 'albert/skills/registry', fn( array $skills ): array => $skills + $this->skills );
	}

	/**
	 * Reset the registry.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		SkillRegistry::reset_cache();
		parent::tear_down();
	}

	/**
	 * A short skill comes inline; a long one as one line pointing at get-skill.
	 *
	 * @return void
	 */
	public function test_short_inline_long_as_a_pointer(): void {
		$this->link( 'short-guide', str_repeat( 'a', 100 ) );
		$this->link( 'long-guide', str_repeat( 'b', AbilitySkills::INLINE_MAX + 1 ) );

		$text = AbilitySkills::render( self::ABILITY );

		$this->assertStringContainsString( "## Skill: short-guide\n\n" . str_repeat( 'a', 100 ), $text );
		$this->assertStringContainsString( 'Read the `long-guide` skill with albert/get-skill before calling this: {"slug": "long-guide"}.', $text );
		$this->assertStringNotContainsString( 'bbbb', $text );
	}

	/**
	 * What to do with a conflicting skill is said once, and only when a skill comes along.
	 *
	 * @return void
	 */
	public function test_the_conflict_rule_comes_once_with_the_skills(): void {
		$this->link( 'a-first', 'One.' );
		$this->link( 'b-second', 'Two.' );

		$text = AbilitySkills::render( self::ABILITY );

		$this->assertStringStartsWith( SkillIndex::CONFLICT_RULE, $text );
		$this->assertSame( 1, substr_count( $text, SkillIndex::CONFLICT_RULE ) );
		$this->assertSame( '', AbilitySkills::render( 'albert/no-linked-skills' ) );
	}

	/**
	 * Priority first, then slug, and the same text on every call.
	 *
	 * @return void
	 */
	public function test_order_is_priority_then_slug(): void {
		$this->link( 'c-third', str_repeat( 'c', 1900 ) );
		$this->link( 'b-second', str_repeat( 'b', 1900 ) );
		$this->link( 'a-first', str_repeat( 'a', 1900 ), 1 );

		$text = AbilitySkills::render( self::ABILITY );

		$this->assertLessThan( strpos( $text, 'b-second' ), strpos( $text, 'a-first' ) );
		$this->assertLessThan( strpos( $text, 'c-third' ), strpos( $text, 'b-second' ) );
		$this->assertStringContainsString( '## Skill: b-second', $text );
		$this->assertStringContainsString( 'Read the `c-third` skill', $text );
		$this->assertSame( $text, AbilitySkills::render( self::ABILITY ) );
	}

	/**
	 * Once one skill becomes a pointer, the shorter ones after it do too.
	 *
	 * @return void
	 */
	public function test_no_inline_after_a_pointer(): void {
		$this->link( 'a-first', str_repeat( 'a', 1900 ) );
		$this->link( 'b-second', str_repeat( 'b', 1900 ) );
		$this->link( 'c-third', str_repeat( 'c', 1900 ) );
		$this->link( 'd-fourth', str_repeat( 'd', 100 ) );

		$text = AbilitySkills::render( self::ABILITY );

		$this->assertStringContainsString( 'Read the `c-third` skill', $text );
		$this->assertStringContainsString( 'Read the `d-fourth` skill', $text );
		$this->assertStringNotContainsString( '## Skill: d-fourth', $text );
	}

	/**
	 * The limits count characters, so a skill in another script is not cut short.
	 *
	 * @return void
	 */
	public function test_limits_count_characters(): void {
		$this->link( 'greek-guide', str_repeat( 'α', AbilitySkills::INLINE_MAX ) );

		$this->assertStringContainsString( '## Skill: greek-guide', AbilitySkills::render( self::ABILITY ) );
	}

	/**
	 * What each of Albert's own skills becomes, so the claim cannot drift from the text.
	 *
	 * @return void
	 */
	public function test_bundled_skills_inline_or_pointer(): void {
		$expected = [
			'block-editor'   => 'pointer',
			'media-alt-text' => 'inline',
			'menus'          => 'inline',
		];

		foreach ( $expected as $slug => $mode ) {
			$skill = SkillRegistry::get( $slug );
			$this->assertNotNull( $skill, $slug );
			$this->assertSame( $mode, mb_strlen( $skill->body() ) <= AbilitySkills::INLINE_MAX ? 'inline' : 'pointer', $slug );
		}
	}

	/**
	 * With the budget spent on inline bodies, the rest are listed by name only.
	 *
	 * @return void
	 */
	public function test_past_the_budget_only_names(): void {
		$half = intdiv( AbilitySkills::BUDGET, 2 ) - 10;
		$this->link( 'a-inline', str_repeat( 'a', $half ) );
		$this->link( 'b-inline', str_repeat( 'b', $half ) );
		$this->link( 'c-named', 'Short, but over the budget.' );
		$this->link( 'd-named', str_repeat( 'd', AbilitySkills::INLINE_MAX + 1 ) );

		$text = AbilitySkills::render( self::ABILITY );

		$this->assertStringContainsString( '## Skill: b-inline', $text );
		$this->assertStringNotContainsString( 'Read the `', $text );
		$this->assertStringEndsWith( 'More skills for this ability, read with albert/get-skill: c-named, d-named.', $text );
	}

	/**
	 * At the same priority, Albert's skills come before an add-on's, whatever the slug or the add-on's name.
	 *
	 * @return void
	 */
	public function test_albert_before_an_add_on(): void {
		foreach ( [ 'a-addon', 'a-posing' ] as $slug ) {
			$this->skills[ $slug ] = [
				'body'      => 'Add-on.',
				'abilities' => 'albert/add-menu-item',
				'source'    => $slug === 'a-posing' ? 'Albert' : 'Some Add-on',
			];
		}

		$slugs = array_map( static fn( $skill ): string => $skill->slug(), AbilitySkills::for_ability( 'albert/add-menu-item' ) );

		$this->assertSame( [ 'menus', 'a-addon', 'a-posing' ], array_values( array_intersect( $slugs, [ 'menus', 'a-addon', 'a-posing' ] ) ) );
	}

	/**
	 * A skill for other abilities, or one that is not available, is not delivered; the filter cannot bring it back.
	 *
	 * @return void
	 */
	public function test_only_available_linked_skills(): void {
		$this->link( 'mine', 'Mine.' );
		$this->skills['elsewhere'] = [
			'body'      => 'Other.',
			'abilities' => 'albert/find-pages',
		];
		$this->skills['unmet']     = [
			'body'      => 'Unmet.',
			'abilities' => self::ABILITY,
			'requires'  => 'nobody_defines_this',
		];
		add_filter( 'albert/skills/ability_links', static fn( array $slugs ): array => array_merge( $slugs, [ 'unmet', 'elsewhere' ] ) );

		$slugs = array_map( static fn( $skill ): string => $skill->slug(), AbilitySkills::for_ability( self::ABILITY ) );

		$this->assertContains( 'mine', $slugs );
		$this->assertContains( 'elsewhere', $slugs, 'The filter may add an available skill.' );
		$this->assertNotContains( 'unmet', $slugs );
	}

	/**
	 * The info result gains `skills` on Albert's server only, and each delivery is announced.
	 *
	 * @return void
	 */
	public function test_info_result_gains_skills(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->link( 'mine', 'Mine.' );
		$served = [];
		add_action(
			'albert/skills/served',
			static function ( string $slug, string $route ) use ( &$served ): void {
				$served[] = "{$route}:{$slug}";
			},
			10,
			2
		);

		$albert = $this->createMock( McpServer::class );
		$albert->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$other = $this->createMock( McpServer::class );
		$other->method( 'get_server_id' )->willReturn( 'someone-else' );

		$args    = [ 'ability_name' => self::ABILITY ];
		$result  = apply_filters( 'mcp_adapter_tool_call_result', [ 'name' => self::ABILITY ], $args, 'mcp-adapter-get-ability-info', null, $albert );
		$foreign = apply_filters( 'mcp_adapter_tool_call_result', [ 'name' => self::ABILITY ], $args, 'mcp-adapter-get-ability-info', null, $other );

		$this->assertStringContainsString( 'Mine.', $result['skills'] );
		$this->assertArrayNotHasKey( 'skills', $foreign );
		$this->assertContains( 'ability_info:mine', $served );
	}

	/**
	 * Link a test skill to the test ability.
	 *
	 * @param string   $slug     The slug.
	 * @param string   $body     The body.
	 * @param int|null $priority Its priority.
	 *
	 * @return void
	 */
	private function link( string $slug, string $body, ?int $priority = null ): void {
		$this->skills[ $slug ] = [
			'body'      => $body,
			'abilities' => self::ABILITY,
			'priority'  => $priority,
			'source'    => 'Albert',
		];
	}
}
