<?php
/**
 * Integration tests for the one skill registry and the folder format.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP\Skills;

use Albert\Context\PayloadRenderer;
use Albert\Context\SkillIndex;
use Albert\Core\AbilitiesState;
use Albert\MCP\Skills\Skill;
use Albert\MCP\Skills\SkillCheck;
use Albert\MCP\Skills\SkillLoader;
use Albert\MCP\Skills\SkillRegistry;
use Albert\Tests\TestCase;

/**
 * Bundled folders, add-on registrations and 1.6.0 skill files all land in one registry,
 * and the prompts list is the index.
 *
 * @covers \Albert\MCP\Skills\SkillRegistry
 * @covers \Albert\MCP\Skills\SkillLoader
 * @covers \Albert\MCP\Skills\Skill
 */
class SkillRegistryTest extends TestCase {

	/**
	 * Files written by a test.
	 *
	 * @var list<string>
	 */
	private array $files = [];

	/**
	 * Start from a fresh registry.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// Writing is off by default, and a skill about abilities that are all off is not offered.
		update_option( AbilitiesState::SAVED_OPTION, true );
		SkillRegistry::reset_cache();
		SkillIndex::reset_cache();
	}

	/**
	 * Remove written files and reset the registry.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		SkillRegistry::reset_cache();
		SkillIndex::reset_cache();
		parent::tear_down();
	}

	/**
	 * Every bundled skill is a valid Agent Skills folder: named as its folder, described, with a body,
	 * known preconditions and links only to Albert abilities that exist.
	 *
	 * The entry-point test: a broken file fails here instead of quietly disappearing.
	 *
	 * @return void
	 */
	public function test_every_bundled_skill_is_valid(): void {
		$folders = glob( ALBERT_PLUGIN_DIR . 'skills/*', GLOB_ONLYDIR );
		$this->assertNotEmpty( $folders );
		$this->assertSame( [], glob( ALBERT_PLUGIN_DIR . 'skills/*.md' ), 'Skills live in folders.' );

		foreach ( $folders as $folder ) {
			$slug = basename( $folder );

			$this->assertSame( [], SkillCheck::problems( $folder . '/SKILL.md' ), $slug );
			$skill = SkillRegistry::get( $slug );
			$this->assertNotNull( $skill, "{$slug}: not in the registry." );
			$this->assertNotSame( $skill->summary(), $skill->used_when(), "{$slug}: no used_when for people." );
			$this->assertMatchesRegularExpression( '/^(When|Before) it .+\.$/', $skill->used_when(), "{$slug}: the list turns this form into \"Used when your assistant…\"." );
			$this->assertNotSame( [], $skill->abilities(), "{$slug}: link the abilities it is for in `metadata.abilities`; that is how it reaches the assistant and when it is offered." );
		}
	}

	/**
	 * The index names, per skill, the linked abilities the user can run now, and a direct tool as that tool.
	 *
	 * @return void
	 */
	public function test_the_index_names_the_usable_abilities(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [ 'albert/update-media' ] );
		SkillIndex::reset_cache();

		$entries = array_column( SkillIndex::entries(), 'abilities', 'slug' );
		$this->assertSame( [ 'albert/update-image-alt', 'albert/view-image' ], $entries['media-alt-text'] );

		$rendered = ( new PayloadRenderer() )->render_skills( SkillIndex::entries() );
		$this->assertStringContainsString( 'Uses: albert/update-image-alt, albert-view-image (a tool of its own).', $rendered );

		SkillIndex::reset_cache();
	}

	/**
	 * The check names what is wrong with a broken file.
	 *
	 * @return void
	 */
	public function test_the_check_names_problems(): void {
		$file = $this->write( "---\nname: Not Valid\nmetadata:\n  requires: nobody_defines_this\n  abilities: albert/does-not-exist\n---\n" );

		$problems = implode( ' ', SkillCheck::problems( $file ) );

		$this->assertStringContainsString( 'lowercase', $problems );
		$this->assertStringContainsString( 'no description', $problems );
		$this->assertStringContainsString( 'body is empty', $problems );
		$this->assertStringContainsString( 'nobody_defines_this', $problems );
		$this->assertStringContainsString( 'albert/does-not-exist', $problems );
	}

	/**
	 * A plugin can withhold a skill from a user or connection, never add one Albert does not offer.
	 *
	 * @return void
	 */
	public function test_the_available_filter_only_narrows(): void {
		add_filter( 'albert/skills/available', static fn( bool $available, $skill ): bool => $skill->slug() !== 'menus', 10, 2 );
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'unmet' => [
					'body'     => 'B',
					'requires' => 'nobody_defines_this',
				],
			]
		);
		add_filter( 'albert/skills/available', '__return_true', 20 );

		$available = SkillRegistry::available();

		$this->assertArrayNotHasKey( 'unmet', $available );
		$this->assertArrayHasKey( 'block-editor', $available );
	}

	/**
	 * Each bundled skill comes only with abilities that cannot be used well without it.
	 *
	 * Every link costs the assistant context each time it looks the ability up,
	 * so reading, and whatever an ability already explains itself, has none.
	 *
	 * @return void
	 */
	public function test_bundled_skills_link_only_where_needed(): void {
		$expected = [
			'block-editor'   => [ 'albert/create-post', 'albert/update-post', 'albert/create-page', 'albert/update-page', 'albert/add-post-block', 'albert/edit-post-block', 'albert/add-page-block', 'albert/edit-page-block', 'albert/create-pattern', 'albert/update-pattern' ],
			'menus'          => [ 'albert/add-menu-item', 'albert/update-menu-item', 'albert/move-menu-item', 'albert/remove-menu-item' ],
			'media-alt-text' => [ 'albert/update-image-alt', 'albert/update-media', 'albert/view-image' ],
		];

		foreach ( $expected as $slug => $abilities ) {
			$this->assertSame( $abilities, SkillRegistry::get( $slug )->abilities(), $slug );
		}
	}

	/**
	 * A bundled skill never changes without a new version, or owners are not told.
	 *
	 * Failing? Raise `version` in the skill's metadata, say what changed in
	 * `changed`, and update the line here. Until the version listed here is
	 * released, updating the hash alone is enough.
	 *
	 * @return void
	 */
	public function test_bundled_skills_change_only_with_a_new_version(): void {
		$recorded = [
			'block-editor'   => [ '1', 'c339aac8bfcdaaacec04925b0e70d00b8e704306858f1d19def22e32d1486d0d' ],
			'media-alt-text' => [ '1', '29989b60f12498d6dd84d10efe71818b830bd976afc1264edd4e406b6a3bba58' ],
			'menus'          => [ '1', '627c92acde5f0699fdcadee0e8b7b60582ce391bf6eab9e1a8d2ba0bc3cfbfd4' ],
		];

		$found = [];
		foreach ( (array) glob( ALBERT_PLUGIN_DIR . 'skills/*/SKILL.md' ) as $file ) {
			$slug           = basename( dirname( (string) $file ) );
			$skill          = SkillRegistry::get( $slug );
			$found[ $slug ] = [ $skill->version(), hash_file( 'sha256', (string) $file ) ];

			if ( $skill->version() !== '1' ) {
				$this->assertNotSame( '', $skill->changed(), "{$slug}: say what version {$skill->version()} changed in `metadata.changed`; the owner reads it." );
			}
		}

		$this->assertSame( $recorded, $found );
	}

	/**
	 * The prompts list names exactly the skills the index names.
	 *
	 * @return void
	 */
	public function test_prompts_are_the_index(): void {
		$prompts = array_map( static fn( $prompt ): string => $prompt->get_name(), ( new SkillLoader() )->prompts() );
		$index   = array_column( SkillIndex::entries(), 'slug' );

		sort( $prompts );
		sort( $index );

		$this->assertNotEmpty( $prompts );
		$this->assertSame( $index, $prompts );
	}

	/**
	 * A registered skill is a prompt too, with its arguments.
	 *
	 * @return void
	 */
	public function test_a_registered_skill_is_a_prompt(): void {
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'shop-voice' => [
					'summary'   => 'How we write.',
					'body'      => 'Short sentences.',
					'arguments' => [ [ 'name' => 'topic' ] ],
				],
			]
		);

		$prompts = [];
		foreach ( ( new SkillLoader() )->prompts() as $prompt ) {
			$prompts[ $prompt->get_name() ] = $prompt;
		}

		$this->assertArrayHasKey( 'shop-voice', $prompts );
		$this->assertTrue( $prompts['shop-voice']->check_permission( [] ) );
		$this->assertSame( 'Short sentences.', $prompts['shop-voice']->execute( [] )['messages'][0]['content']['text'] );
		$this->assertSame( 'topic', $prompts['shop-voice']->get_protocol_record( \WP\McpSchema\Schemas::create()->forVersion( \WP\McpSchema\Schemas::V2025_11_25 ) )->getArguments()[0]->getName() );
	}

	/**
	 * A 1.6.0 skill file is read into the registry, with a deprecation notice.
	 *
	 * @return void
	 */
	public function test_a_legacy_skill_file_joins_the_registry(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$file = $this->write( "---\nname: legacy-guide\ndescription: An old file.\n---\nOld body." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $file ] ) );

		$skill = SkillRegistry::get( 'legacy-guide' );

		$this->assertNotNull( $skill );
		$this->assertSame( 'Old body.', $skill->body() );
		$this->assertContains( 'legacy-guide', array_column( SkillIndex::entries(), 'slug' ) );
	}

	/**
	 * A file whose skill is also registered by slug is not doubled.
	 *
	 * @return void
	 */
	public function test_a_legacy_file_also_registered_is_not_doubled(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$file = $this->write( "---\nname: both-ways\n---\nFrom the file." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $file ] ) );
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'both-ways' => [
					'summary' => 'Registered.',
					'file'    => $file,
				],
			]
		);

		$this->assertSame( 'Registered.', SkillRegistry::get( 'both-ways' )->summary() );
		$this->assertCount( 1, array_filter( array_keys( SkillRegistry::all() ), static fn( $slug ): bool => $slug === 'both-ways' ) );
	}

	/**
	 * Without a callback on `albert/skills/files` there is no deprecation notice.
	 *
	 * @return void
	 */
	public function test_an_unused_files_filter_is_quiet(): void {
		$this->assertNotNull( SkillRegistry::get( 'block-editor' ) );
		// WP_UnitTestCase fails the test on an unexpected deprecation.
	}

	/**
	 * The files filter starts from Albert's own skills at their 1.6.0 paths, as 1.6.0 did.
	 *
	 * @return void
	 */
	public function test_the_files_filter_receives_the_bundled_files_at_their_old_paths(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$received = null;
		add_filter(
			'albert/skills/files',
			static function ( array $files ) use ( &$received ): array {
				$received = $files;
				return $files;
			}
		);

		SkillRegistry::all();

		$this->assertContains( ALBERT_PLUGIN_DIR . 'skills/block-editor.md', $received );
		$this->assertContains( ALBERT_PLUGIN_DIR . 'skills/menus.md', $received );
		$this->assertNotNull( SkillRegistry::get( 'block-editor' ), 'Passed back unchanged, the skill stays.' );
	}

	/**
	 * Removing a bundled 1.6.0 path withholds the skill; a file with its name in its place replaces it.
	 *
	 * @return void
	 */
	public function test_removing_or_replacing_a_bundled_file_still_works(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$remove = static fn( array $files ): array => array_values( array_diff( $files, [ ALBERT_PLUGIN_DIR . 'skills/block-editor.md' ] ) );
		add_filter( 'albert/skills/files', $remove );

		$this->assertNull( SkillRegistry::get( 'block-editor' ) );
		$this->assertNotContains( 'block-editor', array_map( static fn( $prompt ): string => $prompt->get_name(), ( new SkillLoader() )->prompts() ) );
		$this->assertNotNull( SkillRegistry::get( 'menus' ) );

		SkillRegistry::reset_cache();
		$own = $this->write( "---\nname: block-editor\ndescription: Ours.\n---\nOur house style." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $own ] ) );

		$this->assertSame( 'Our house style.', SkillRegistry::get( 'block-editor' )->body() );
	}

	/**
	 * An extra file is offered as in 1.6.0, whatever `requires` or links it declares.
	 *
	 * @return void
	 */
	public function test_an_extra_file_is_not_refused_for_its_requires(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$file = $this->write( "---\nname: picky-guide\nrequires: nobody_defines_this\nmetadata:\n  abilities: \"albert/does-not-exist\"\n---\nBody." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $file ] ) );

		$this->assertArrayHasKey( 'picky-guide', SkillRegistry::available() );
	}

	/**
	 * A file without a name is skipped.
	 *
	 * @return void
	 */
	public function test_a_nameless_file_is_skipped(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$before = count( SkillRegistry::all() );
		SkillRegistry::reset_cache();

		$file = $this->write( "---\ndescription: No name.\n---\nBody." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $file ] ) );

		$this->assertCount( $before, SkillRegistry::all() );
	}

	/**
	 * An oversize or empty-bodied file is skipped, and the rest still load.
	 *
	 * @return void
	 */
	public function test_oversize_and_empty_files_are_skipped(): void {
		$this->setExpectedDeprecated( 'albert/skills/files' );
		$big   = $this->write( "---\nname: too-big\n---\n" . str_repeat( 'x', Skill::MAX_BODY_BYTES + 1 ) );
		$empty = $this->write( "---\nname: no-body\n---\n   " );
		$good  = $this->write( "---\nname: fine\n---\nBody." );
		add_filter( 'albert/skills/files', static fn( array $files ): array => array_merge( $files, [ $big, $empty, $good ] ) );

		$this->assertNull( SkillRegistry::get( 'too-big' ) );
		$this->assertNull( SkillRegistry::get( 'no-body' ) );
		$this->assertNotNull( SkillRegistry::get( 'fine' ) );
	}

	/**
	 * An add-on's own condition works; an unknown one still fails closed; Albert's cannot be replaced.
	 *
	 * @return void
	 */
	public function test_add_on_conditions(): void {
		add_filter(
			'albert/skills/conditions',
			static fn( array $conditions ): array => $conditions + [
				'always_here' => [
					'check'       => '__return_true',
					'requirement' => 'Always',
					'active'      => 'Always here',
				],
				'woocommerce' => [ 'check' => '__return_true' ],
			]
		);
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'with-addon'   => [
					'body'     => 'B',
					'requires' => 'always_here',
				],
				'with-unknown' => [
					'body'     => 'B',
					'requires' => 'nobody_defines_this',
				],
				'with-woo'     => [
					'body'     => 'B',
					'requires' => 'woocommerce',
				],
			]
		);

		$this->assertTrue( SkillRegistry::get( 'with-addon' )->is_available() );
		$this->assertFalse( SkillRegistry::get( 'with-unknown' )->is_available() );
		$this->assertSame( class_exists( 'WooCommerce' ), SkillRegistry::get( 'with-woo' )->is_available() );
	}

	/**
	 * A skill linked only to abilities nobody can use is not offered; one usable link is enough.
	 *
	 * @return void
	 */
	public function test_links_decide_availability(): void {
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'dead-links' => [
					'body'      => 'B',
					'abilities' => 'albert/does-not-exist',
				],
				'one-live'   => [
					'body'      => 'B',
					'abilities' => [ 'albert/does-not-exist', 'albert/find-posts' ],
				],
			]
		);

		$this->assertFalse( SkillRegistry::get( 'dead-links' )->is_available() );
		$this->assertTrue( SkillRegistry::get( 'one-live' )->is_available() );
	}

	/**
	 * The server's prompts are registered before authentication; the user's filter decides at list and get time.
	 *
	 * @return void
	 */
	public function test_server_prompts_follow_the_authenticated_user(): void {
		$user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		add_filter( 'albert/skills/available', static fn( bool $available, $skill, int $user ): bool => $skill->slug() !== 'menus' || $user === 0, 10, 3 );
		add_filter( 'albert/skills/available', static fn( bool $available, $skill, int $user ): bool => $available && ( $skill->slug() !== 'block-editor' || $user !== 0 ), 10, 3 );

		wp_set_current_user( 0 );
		$prompts = [];
		foreach ( ( new SkillLoader() )->server_prompts() as $prompt ) {
			$prompts[ $prompt->get_name() ] = $prompt;
		}
		wp_set_current_user( $user_id );

		$this->assertArrayHasKey( 'block-editor', $prompts, 'Registered even though user 0 may not see it.' );
		$this->assertTrue( $prompts['block-editor']->check_permission( [] ) );
		$this->assertNotTrue( $prompts['menus']->check_permission( [] ) );

		$schema = \WP\McpSchema\Schemas::create()->forVersion( \WP\McpSchema\Schemas::V2025_11_25 );
		$listed = array_map(
			static fn( $record ): string => $record->getName(),
			SkillLoader::visible( array_map( static fn( $prompt ) => $prompt->get_protocol_record( $schema ), array_values( $prompts ) ) )
		);
		$this->assertContains( 'block-editor', $listed );
		$this->assertNotContains( 'menus', $listed );
	}

	/**
	 * A REST request for another route skips the skills; Albert's MCP route gets them.
	 *
	 * @return void
	 */
	public function test_only_the_mcp_route_builds_prompts(): void {
		$prompts = new \ReflectionMethod( \Albert\MCP\Server::class, 'get_prompts' );
		$prompts->setAccessible( true );
		$wp = $GLOBALS['wp'] ?? null;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the parsed request.
		$GLOBALS['wp']                           = new \WP();
		$GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/posts';
		$other                                   = $prompts->invoke( new \Albert\MCP\Server() );
		$GLOBALS['wp']->query_vars['rest_route'] = '/albert/v1/mcp';
		$albert                                  = $prompts->invoke( new \Albert\MCP\Server() );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global.
		$GLOBALS['wp'] = $wp;

		$this->assertSame( [], $other );
		$this->assertNotEmpty( $albert );
	}

	/**
	 * The alt text skill asks View Media for placements, which it leaves out by default.
	 *
	 * @return void
	 */
	public function test_the_alt_text_skill_asks_for_placements(): void {
		$this->assertStringContainsString( '`include_usage: true`', SkillRegistry::get( 'media-alt-text' )->body() );
	}

	/**
	 * Albert's own skills are known by their definition, not by an add-on calling itself "Albert".
	 *
	 * @return void
	 */
	public function test_only_bundled_skills_are_albert(): void {
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => [
				'menus'  => [
					'body'   => 'Replaced.',
					'source' => 'Albert',
				],
				'posing' => [
					'body'   => 'B',
					'source' => 'Albert',
				],
			] + $skills
		);

		$this->assertTrue( SkillRegistry::get( 'block-editor' )->is_albert() );
		$this->assertFalse( SkillRegistry::get( 'menus' )->is_albert() );
		$this->assertFalse( SkillRegistry::get( 'posing' )->is_albert() );
	}

	/**
	 * A loader built the 1.6.0 way, with a parser, still returns the prompts.
	 *
	 * @return void
	 */
	public function test_a_loader_built_with_a_parser_still_works(): void {
		$prompts = ( new SkillLoader( new \Albert\MCP\Skills\SkillFileParser() ) )->prompts();

		$this->assertSame( count( ( new SkillLoader() )->prompts() ), count( $prompts ) );
	}

	/**
	 * Write a temporary skill file.
	 *
	 * @param string $contents File contents.
	 *
	 * @return string Its path.
	 */
	private function write( string $contents ): string {
		$file = get_temp_dir() . 'albert-skill-' . wp_generate_password( 8, false ) . '.md';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $file, $contents );
		$this->files[] = $file;

		return $file;
	}
}
