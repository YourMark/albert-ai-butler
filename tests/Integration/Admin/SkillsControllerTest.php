<?php
/**
 * Integration tests for the Skills screen's write routes.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Admin\SkillsPayload;
use Albert\Context\SkillIndex;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\Skill;
use Albert\MCP\Skills\SkillRegistry;
use Albert\MCP\Skills\SkillSwitch;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Owner skills, additions, replacing, the update notice, history, upload, download, links and the hooks.
 *
 * @covers \Albert\Admin\Rest\SkillsController
 * @covers \Albert\Admin\SkillsPayload
 * @covers \Albert\MCP\Skills\OwnerSkills
 * @covers \Albert\MCP\Skills\SkillFile
 * @covers \Albert\MCP\Skills\SkillTemplates
 */
class SkillsControllerTest extends TestCase {

	/**
	 * The test skill's original text, which a test can change to play an update by its maker.
	 *
	 * @var string
	 */
	private string $original = "# Test guide\n\nAlbert's first text.";

	/**
	 * `albert/skills/changed` calls seen.
	 *
	 * @var list<array{0: string, 1: string, 2: int}>
	 */
	private array $changes = [];

	/**
	 * A complete save of a skill, for the routes that must refuse it.
	 *
	 * @var array<string, mixed>
	 */
	private const CONTENT = [
		'title'     => 'Injected',
		'used_when' => 'Always.',
		'body'      => 'Injected.',
		'abilities' => [],
	];

	/**
	 * Log in as an administrator, register a test skill, record the change hook.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		OwnerSkills::register_post_type();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		add_filter( 'albert/skills/registry', [ $this, 'register_test_skill' ] );
		add_action( 'albert/skills/changed', [ $this, 'record_change' ], 10, 3 );
		$this->fresh();
	}

	/**
	 * Close any connection and drop the memo.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		ConnectionContext::reset();
		remove_filter( 'albert/skills/registry', [ $this, 'register_test_skill' ] );
		remove_action( 'albert/skills/changed', [ $this, 'record_change' ] );
		$this->fresh();
		parent::tear_down();
	}

	/**
	 * Registry filter: a registered skill whose text a test controls.
	 *
	 * @param array<string, array<string, mixed>> $skills Definitions.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function register_test_skill( array $skills ): array {
		$skills['test-guide'] = [
			'summary' => 'A registered test skill.',
			'body'    => $this->original,
			'source'  => 'Test Add-on',
		];

		return $skills;
	}

	/**
	 * Change hook listener.
	 *
	 * @param string $slug    The skill.
	 * @param string $what    What changed.
	 * @param int    $user_id Who.
	 *
	 * @return void
	 */
	public function record_change( string $slug, string $what, int $user_id ): void {
		$this->changes[] = [ $slug, $what, $user_id ];
	}

	/**
	 * A linked ability shows as on, switched off, or not on this site.
	 *
	 * @return void
	 */
	public function test_a_linked_ability_is_marked_on_switched_off_or_not_on_this_site(): void {
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [ 'albert/update-post' ] );
		$linked = static function ( array $skills ): array {
			$skills['linked-guide'] = [
				'summary'   => 'A skill for three abilities.',
				'body'      => 'Text.',
				'source'    => 'Test Add-on',
				'abilities' => [ 'albert/create-post', 'albert/update-post', 'not/registered' ],
			];

			return $skills;
		};
		add_filter( 'albert/skills/registry', $linked );
		try {
			$this->fresh();
			$abilities = array_column( SkillsPayload::row_for( 'linked-guide' )['abilities'] ?? [], null, 'id' );
		} finally {
			remove_filter( 'albert/skills/registry', $linked );
			$this->fresh();
		}

		$this->assertTrue( $abilities['albert/create-post']['registered'] );
		$this->assertTrue( $abilities['albert/create-post']['enabled'] );
		$this->assertTrue( $abilities['albert/update-post']['registered'] );
		$this->assertFalse( $abilities['albert/update-post']['enabled'] );
		$this->assertFalse( $abilities['not/registered']['registered'] );
		$this->assertFalse( $abilities['not/registered']['enabled'] );
	}

	/**
	 * An owner skill is created, updated and deleted through REST, with its links.
	 *
	 * @return void
	 */
	public function test_create_update_and_delete_an_owner_skill(): void {
		$created = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'When writing text.',
				'body'      => 'Short sentences.',
				'abilities' => [ 'albert/create-post', 'not/registered' ],
			]
		);
		$this->assertSame( 201, $created->get_status() );
		$this->assertTrue( $created->get_data()['own'] );
		$this->assertSame( 'house-style', $created->get_data()['slug'] );
		$this->assertSame( 'House style', $created->get_data()['title'] );
		$this->assertSame( 'When writing text.', $created->get_data()['usedWhen'] );
		$this->assertSame( [ 'albert/create-post' ], array_column( $created->get_data()['abilities'], 'id' ) );
		$this->assertSame( 'Short sentences.', SkillRegistry::get( 'house-style' )->body() );

		$updated = $this->save(
			'house-style',
			[
				'title' => 'Writing style',
				'body'  => 'No jargon.',
			]
		);
		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( 'No jargon.', $updated->get_data()['body'] );
		$this->assertSame( 'Writing style', $updated->get_data()['title'] );
		$this->assertSame( 'house-style', $updated->get_data()['slug'], 'Renaming keeps the name assistants ask for.' );

		$this->assertSame( 400, $this->call( 'DELETE', '/albert/v1/skills/house-style/content' )->get_status(), 'An own skill has no other version.' );
		$this->assertSame( 200, $this->call( 'DELETE', '/albert/v1/skills/house-style/owner' )->get_status() );
		$this->fresh();
		$this->assertNull( SkillRegistry::get( 'house-style' ) );
		$this->assertSame( 404, $this->call( 'DELETE', '/albert/v1/skills/house-style/owner' )->get_status() );
	}

	/**
	 * A taken name, an empty text and an oversize text are refused.
	 *
	 * @return void
	 */
	public function test_create_refuses_bad_input(): void {
		$create = fn( string $title, string $body ): array => $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => $title,
				'used_when' => 'When testing.',
				'body'      => $body,
			]
		)->get_data();

		$this->assertSame( 'albert_skill_taken', $create( 'menus', 'x' )['code'] );
		$this->assertSame( 'albert_skill_taken', $create( 'Image descriptions', 'x' )['code'], 'The name people see counts, not the slug.' );
		$this->assertSame( 'albert_skill_no_title', $create( ' ', 'x' )['code'] );
		$this->assertSame( 'albert_skill_title_too_long', $create( str_repeat( 'x', OwnerSkills::MAX_TITLE + 1 ), 'x' )['code'] );
		$this->assertSame( 'albert_skill_empty', $create( 'Blank', ' ' )['code'] );
		$this->assertSame( 'albert_skill_too_large', $create( 'Large', str_repeat( 'x', OwnerSkills::MAX_BYTES + 1 ) )['code'] );
	}

	/**
	 * The slug comes from the name, and is always free and valid.
	 *
	 * @return void
	 */
	public function test_slugs_come_from_the_name(): void {
		$this->assertSame( 'cafe-menus', OwnerSkills::slug_for( 'Café & menus!' ) );
		$this->assertSame( 'media-alt-text-2', OwnerSkills::slug_for( 'Media alt text' ) );
		$this->assertSame( 'skill', OwnerSkills::slug_for( 'スキル' ) );
		$this->assertTrue( OwnerSkills::is_valid_slug( OwnerSkills::slug_for( str_repeat( 'long name ', 8 ) ) ) );
	}

	/**
	 * Editing a registered skill, and going back: one post, and the owner's text stays in History.
	 *
	 * @return void
	 */
	public function test_edit_and_restore(): void {
		$row = $this->save(
			'test-guide',
			[
				'title'     => 'Our guide',
				'body'      => 'All mine.',
				'abilities' => [ 'albert/create-post' ],
			]
		)->get_data();
		$this->assertSame( 'All mine.', $row['body'] );
		$this->assertSame( 'Our guide', $row['title'] );
		$this->assertSame( [ 'albert/create-post' ], array_column( $row['abilities'], 'id' ) );
		$this->assertSame( wp_get_current_user()->display_name, $row['edited']['by'] );
		$this->assertFalse( $row['updated'] );
		$this->assertFalse( $row['own'] );

		$id   = OwnerSkills::find( 'customised', 'test-guide' )->ID;
		$back = $this->call( 'DELETE', '/albert/v1/skills/test-guide/content' )->get_data();
		$this->assertSame( $this->original, $back['body'] );
		$this->assertSame( 'Test guide', $back['title'] );
		$this->assertSame( [], $back['abilities'] );
		$this->assertNull( $back['edited'] );
		$this->assertSame( [ 'customised', 'reset' ], array_column( $this->changes, 1 ) );

		$versions = $this->call( 'GET', '/albert/v1/skills/test-guide/history' )->get_data()['versions'];
		$this->assertSame( [ '', 'All mine.' ], array_column( $versions, 'body' ) );
		$this->assertSame( [ true, false ], array_column( $versions, 'current' ) );
		$this->assertSame( 'Our guide', $versions[1]['title'] );
		$this->assertSame( 'A registered test skill.', $versions[1]['usedWhen'], 'What was not edited is filled in from the original.' );
		$this->assertSame( [ 'albert/create-post' ], $versions[1]['abilities'], 'The links come back with the text.' );
		$this->assertNotSame( '', $versions[1]['author'] );

		$this->save( 'test-guide', [ 'body' => 'Mine again.' ] );
		$this->assertSame( $id, OwnerSkills::find( 'customised', 'test-guide' )->ID, 'One post, one history.' );
	}

	/**
	 * Saving a skill as its maker wrote it is not an edit, and undoes one.
	 *
	 * @return void
	 */
	public function test_saving_the_original_is_no_edit(): void {
		$this->assertNull( $this->save( 'test-guide' )->get_data()['edited'] );
		$this->assertSame( [], $this->changes );

		$this->assertNotNull( $this->save( 'test-guide', [ 'abilities' => [ 'albert/create-post' ] ] )->get_data()['edited'], 'Other abilities are an edit too.' );
		$this->assertNull( $this->save( 'test-guide' )->get_data()['edited'] );
	}

	/**
	 * What the owner did not change keeps following the maker's updates.
	 *
	 * @return void
	 */
	public function test_untouched_parts_follow_updates(): void {
		$this->save( 'test-guide', [ 'used_when' => 'When testing a thing.' ] );
		$this->assertSame( 'When testing a thing.', SkillRegistry::get( 'test-guide' )->summary(), 'Assistants read the owner\'s sentence.' );

		$this->original = "# Test guide\n\nAlbert's better text.";
		$this->fresh();

		$row = $this->row( 'test-guide' );
		$this->assertSame( $this->original, $row['body'] );
		$this->assertFalse( $row['updated'] );
		$this->assertSame( 'When testing a thing.', $row['usedWhen'] );
	}

	/**
	 * Renaming a bundled skill keeps the description assistants choose it by.
	 *
	 * @return void
	 */
	public function test_a_new_name_keeps_the_description(): void {
		$description = SkillRegistry::get( 'menus' )->summary();
		$this->assertSame( 'When it changes a menu.', $this->row( 'menus' )['usedWhen'] );

		$this->save( 'menus', [ 'title' => 'Site menus' ] );

		$this->assertSame( 'Site menus', SkillRegistry::get( 'menus' )->title() );
		$this->assertSame( $description, SkillRegistry::get( 'menus' )->summary() );
	}

	/**
	 * The update notice shows when the original changed under the owner's text; Keep mine hides it.
	 *
	 * @return void
	 */
	public function test_update_notice_and_keep_mine(): void {
		$this->assertSame( 404, $this->call( 'POST', '/albert/v1/skills/test-guide/keep' )->get_status() );
		$this->save( 'test-guide', [ 'body' => 'All mine.' ] );

		$this->original = "# Test guide\n\nAlbert's better text.";
		$this->fresh();
		$this->assertTrue( $this->row( 'test-guide' )['updated'] );

		// Saving again keeps the old fingerprint: the owner has not answered the update yet.
		$this->save( 'test-guide', [ 'body' => 'All mine, edited.' ] );
		$this->assertTrue( $this->row( 'test-guide' )['updated'] );

		$kept = $this->call( 'POST', '/albert/v1/skills/test-guide/keep' )->get_data();
		$this->assertFalse( $kept['updated'] );
		$this->assertSame( 'All mine, edited.', $kept['body'] );
	}

	/**
	 * Keep mine on an edit of only the name changes nothing: the maker's text keeps coming through.
	 *
	 * @return void
	 */
	public function test_keep_never_freezes_a_text_the_owner_did_not_change(): void {
		$this->save( 'test-guide', [ 'title' => 'My name for it' ] );
		$this->original = "# Test guide\n\nAlbert's better text.";
		$this->fresh();

		$this->assertSame( 404, $this->call( 'POST', '/albert/v1/skills/test-guide/keep' )->get_status() );
		$this->assertSame( $this->original, SkillRegistry::get( 'test-guide' )->body() );
	}

	/**
	 * Another site of a network never gets this site's skills from memory.
	 *
	 * @return void
	 */
	public function test_switching_site_forgets_the_skills(): void {
		( new OwnerSkills() )->register_hooks();
		OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Original.' ] );
		$this->assertNotNull( SkillRegistry::get( 'house-style' ) );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE post_type = %s', $wpdb->posts, OwnerSkills::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Behind the cache's back, as another site's table would be.
		wp_cache_flush();
		do_action( 'switch_blog', 2, 1, 'switch' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.

		$this->assertNull( SkillRegistry::get( 'house-style' ) );
	}

	/**
	 * Compare shows only the parts that differ, escaped, and only for a text the owner changed.
	 *
	 * @return void
	 */
	public function test_compare(): void {
		$route = '/albert/v1/skills/test-guide/compare';
		$this->assertSame( 404, $this->call( 'GET', $route )->get_status() );

		$this->save( 'test-guide', [ 'title' => 'Only a new name' ] );
		$this->assertFalse( $this->row( 'test-guide' )['ownText'] );
		$this->assertSame( 404, $this->call( 'GET', $route )->get_status() );

		$far            = implode( "\n", array_map( static fn( int $n ): string => "- Shared line {$n}.", range( 1, 9 ) ) );
		$this->original = "{$far}\n\nAlbert's better text.";
		$this->fresh();
		$this->save( 'test-guide', [ 'body' => "{$far}\n\nMine <script>alert( 1 )</script>" ] );

		$this->assertTrue( $this->row( 'test-guide' )['ownText'] );
		$diff = $this->call( 'GET', $route )->get_data()['diff'];
		$this->assertStringContainsString( 'Your text', $diff );
		$this->assertStringContainsString( 'Test Add-on', $diff );
		$this->assertStringContainsString( 'better', $diff );
		$this->assertStringNotContainsString( 'Shared line', $diff );
		$this->assertStringNotContainsString( '<script', $diff );
	}

	/**
	 * Where a line wraps is no difference; what stands on its own line in Markdown keeps it.
	 *
	 * @return void
	 */
	public function test_compare_ignores_where_lines_wrap(): void {
		$route = '/albert/v1/skills/test-guide/compare';
		$code  = "```\none\ntwo\n```\n\n| a |\n| b |\n\n## Head\nText";

		$this->original = "First words of a\nwrapped text.\n\n- An item\n  that wraps\n- Next item\n\n{$code}";
		$this->fresh();
		$this->save( 'test-guide', [ 'body' => "First words\r\nof a wrapped text.\r\n\r\n- An item that\r\n  wraps\r\n- Next item\r\n\r\n{$code}" ] );
		$this->assertSame( '', $this->call( 'GET', $route )->get_data()['diff'] );

		$this->save( 'test-guide', [ 'body' => "First words of a new\nwrapped text.\n\n- An item\n  that wraps\n- Next item\n\n" . str_replace( 'two', 'three', $code ) ] );
		$text = wp_strip_all_tags( $this->call( 'GET', $route )->get_data()['diff'] );
		$this->assertStringContainsString( 'First words of a new wrapped text.', $text );
		$this->assertStringContainsString( 'three', $text );
		foreach ( [ 'An item', 'Next item', 'one', '| a |', 'Head' ] as $same ) {
			$this->assertStringNotContainsString( $same, $text );
		}
	}

	/**
	 * History lists the saved versions, newest first, the current one marked.
	 *
	 * @return void
	 */
	public function test_history(): void {
		$this->save( 'test-guide', [ 'body' => 'First.' ] );
		$this->save( 'test-guide', [ 'body' => 'Second.' ] );

		$versions = $this->call( 'GET', '/albert/v1/skills/test-guide/history' )->get_data()['versions'];

		$this->assertSame( [ 'Second.', 'First.' ], array_column( $versions, 'body' ) );
		$this->assertSame( [ true, false ], array_column( $versions, 'current' ) );
		$this->assertSame( [], $this->call( 'GET', '/albert/v1/skills/menus/history' )->get_data()['versions'] );
	}

	/**
	 * An upload is read with its frontmatter; allowed-tools is reported and grants nothing.
	 *
	 * @return void
	 */
	public function test_upload_reads_frontmatter_and_ignores_allowed_tools(): void {
		$file = "---\nname: page-recipes\ndescription: How we build pages. Use when creating a page.\nallowed-tools: Bash Write\nmetadata:\n  abilities: \"albert/create-page\"\n---\n\n# Page recipes\n\nStart from the About page.\n";

		$preview = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'file'    => $file,
				'dry_run' => true,
			]
		);
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( 'Page recipes', $preview->get_data()['title'] );
		$this->assertSame( [ 'allowed-tools' ], $preview->get_data()['ignored'] );
		$this->assertNull( SkillRegistry::get( 'page-recipes' ), 'A dry run saves nothing.' );

		$created = $this->call( 'POST', '/albert/v1/skills', [ 'file' => $file ] );
		$this->assertSame( 201, $created->get_status() );

		$skill = SkillRegistry::get( 'page-recipes' );
		$this->assertSame( 'How we build pages. Use when creating a page.', $skill->summary() );
		$this->assertSame( "# Page recipes\n\nStart from the About page.", $skill->body() );
		$this->assertSame( [ 'albert/create-page' ], $skill->abilities() );
		$post = OwnerSkills::find( 'owner', 'page-recipes' );
		$this->assertStringNotContainsString( 'Bash', implode( ' ', array_map( 'implode', get_post_meta( $post->ID ) ) ) );
	}

	/**
	 * An oversize upload is refused with the limit named; a taken name or a file without one is refused.
	 *
	 * @return void
	 */
	public function test_upload_refusals(): void {
		$large = $this->call( 'POST', '/albert/v1/skills', [ 'file' => "---\nname: big\ndescription: Big.\n---\n" . str_repeat( 'x', OwnerSkills::MAX_BYTES ) ] );
		$this->assertSame( 400, $large->get_status() );
		$this->assertStringContainsString( '32 KB', $large->get_data()['message'] );

		$taken = $this->call( 'POST', '/albert/v1/skills', [ 'file' => "---\nname: block-editor\ndescription: Mine.\n---\n\nText." ] );
		$this->assertSame( 409, $taken->get_status() );

		$nameless = $this->call( 'POST', '/albert/v1/skills', [ 'file' => "# Just text\n\nNo frontmatter." ] );
		$this->assertSame( 'albert_skill_no_name', $nameless->get_data()['code'] );
	}

	/**
	 * A download is the same format an upload reads, and reads back the same.
	 *
	 * @return void
	 */
	public function test_download_round_trips(): void {
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'It\'s how we write: "short" \\ plain.',
				'body'      => "# House style\n\nShort sentences.",
				'abilities' => [ 'albert/create-post' ],
			]
		);

		$download = $this->call( 'GET', '/albert/v1/skills/house-style/download' )->get_data();
		$this->assertSame( 'house-style.md', $download['filename'] );
		$this->assertStringStartsWith( "---\nname: 'house-style'\n", $download['content'] );

		$this->call( 'DELETE', '/albert/v1/skills/house-style/owner' );
		$this->call( 'POST', '/albert/v1/skills', [ 'file' => $download['content'] ] );
		$skill = SkillRegistry::get( 'house-style' );

		$this->assertSame( 'It\'s how we write: "short" \\ plain.', $skill->summary() );
		$this->assertSame( "# House style\n\nShort sentences.", $skill->body() );
		$this->assertSame( 'House style', $skill->title() );
		$this->assertSame( [ 'albert/create-post' ], $skill->abilities() );
		$this->assertSame( 404, $this->call( 'GET', '/albert/v1/skills/nothing/download' )->get_status() );
	}

	/**
	 * A summary over the Agent Skills limit is refused, counted in characters.
	 *
	 * @return void
	 */
	public function test_an_over_long_summary_is_refused(): void {
		$fields = [
			'title' => 'Long summary',
			'body'  => 'Text.',
		];

		$refused = $this->call( 'POST', '/albert/v1/skills', $fields + [ 'used_when' => str_repeat( 'a', OwnerSkills::MAX_SUMMARY + 1 ) ] );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'albert_skill_summary_too_long', $refused->get_data()['code'] );

		$this->assertSame( 201, $this->call( 'POST', '/albert/v1/skills', $fields + [ 'used_when' => str_repeat( 'é', OwnerSkills::MAX_SUMMARY ) ] )->get_status() );
	}

	/**
	 * Albert's three templates are offered, and an add-on can add its own.
	 *
	 * @return void
	 */
	public function test_templates_filter(): void {
		$filter = static fn( array $templates ): array => $templates + [
			'client-report' => [
				'title' => 'Client report',
				'body'  => '# Client report',
			],
			'broken'        => [ 'title' => 'No body' ],
		];
		add_filter( 'albert/skills/templates', $filter );

		$templates = $this->call( 'GET', '/albert/v1/skills' )->get_data()['templates'];
		remove_filter( 'albert/skills/templates', $filter );

		$this->assertSame( [ 'house-style', 'page-recipes', 'hands-off', 'client-report' ], array_keys( $templates ) );
		$this->assertNull( SkillRegistry::get( 'client-report' ), 'A template is not a skill until saved.' );
	}

	/**
	 * The abilities to choose from come grouped by category, without the MCP transport's own.
	 *
	 * @return void
	 */
	public function test_linkable_abilities_come_by_category(): void {
		$abilities  = $this->call( 'GET', '/albert/v1/skills' )->get_data()['abilities'];
		$categories = array_map( 'strtolower', array_column( $abilities, 'category' ) );
		$sorted     = $categories;
		sort( $sorted );

		$this->assertContains( 'albert/create-post', array_column( $abilities, 'id' ) );
		$this->assertNotContains( 'mcp-adapter/execute-ability', array_column( $abilities, 'id' ) );
		$this->assertNotContains( '', $categories );
		$this->assertSame( $sorted, $categories );
	}

	/**
	 * The Abilities panel links and unlinks the owner's own skills, and never a registered one.
	 *
	 * @return void
	 */
	public function test_abilities_panel_links_only_own_skills(): void {
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'Use when testing.',
				'body'      => 'Text.',
			]
		);

		$linked = $this->call(
			'POST',
			'/albert/v1/skills/house-style/abilities',
			[
				'ability' => 'albert/create-post',
				'linked'  => true,
			]
		)->get_data();
		$this->assertContains( 'house-style', array_column( $linked['abilitySkills'], 'slug' ) );
		$this->assertContains( 'block-editor', array_column( $linked['abilitySkills'], 'slug' ) );

		$abilities = $this->call( 'GET', '/albert/v1/abilities' )->get_data();
		$row       = current( array_filter( $abilities['abilities'], static fn( array $r ): bool => $r['id'] === 'albert/create-post' ) );
		$mine      = current( array_filter( $row['skills'], static fn( array $s ): bool => $s['slug'] === 'house-style' ) );
		$theirs    = current( array_filter( $row['skills'], static fn( array $s ): bool => $s['slug'] === 'block-editor' ) );
		$this->assertTrue( $mine['own'] );
		$this->assertFalse( $theirs['own'] );
		$this->assertSame( [ 'house-style' ], array_column( $abilities['ownSkills'], 'slug' ) );

		$unlinked = $this->call(
			'POST',
			'/albert/v1/skills/house-style/abilities',
			[
				'ability' => 'albert/create-post',
				'linked'  => false,
			]
		)->get_data();
		$this->assertNotContains( 'house-style', array_column( $unlinked['abilitySkills'], 'slug' ) );

		$refused = $this->call(
			'POST',
			'/albert/v1/skills/block-editor/abilities',
			[
				'ability' => 'albert/find-posts',
				'linked'  => true,
			]
		);
		$this->assertSame( 404, $refused->get_status() );
		$this->assertNotContains( 'albert/find-posts', SkillRegistry::get( 'block-editor' )->abilities() );
	}

	/**
	 * `albert/skills/changed` fires for every kind of change, with the user.
	 *
	 * @return void
	 */
	public function test_the_changed_hook_fires(): void {
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'Use when testing.',
				'body'      => 'One.',
			]
		);
		$this->save( 'house-style', [ 'body' => 'Two.' ] );
		$this->call( 'POST', '/albert/v1/skills/house-style', [ 'enabled' => false ] );
		$this->call( 'POST', '/albert/v1/skills/house-style', [ 'enabled' => false ] );
		$this->call( 'POST', '/albert/v1/skills/house-style', [ 'enabled' => true ] );
		$this->call( 'DELETE', '/albert/v1/skills/house-style/owner' );

		$this->assertSame(
			[ 'created', 'saved', 'switched_off', 'switched_on', 'deleted' ],
			array_column( $this->changes, 1 )
		);
		$this->assertSame( [ get_current_user_id() ], array_values( array_unique( array_column( $this->changes, 2 ) ) ) );
	}

	/**
	 * Several skills are switched at once; unknown slugs are ignored and only real changes are reported.
	 *
	 * @return void
	 */
	public function test_several_skills_are_switched_at_once(): void {
		SkillSwitch::set( 'menus', false );
		$this->changes = [];

		$response = $this->call(
			'PATCH',
			'/albert/v1/skills',
			[
				'slugs'   => [ 'menus', 'test-guide', 'nothing' ],
				'enabled' => false,
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'menus', 'test-guide' ], array_column( $response->get_data()['skills'], 'slug' ) );
		$this->assertSame( [ false, false ], array_column( $response->get_data()['skills'], 'enabled' ) );
		$this->assertEqualsCanonicalizing( [ 'menus', 'test-guide' ], SkillSwitch::off() );
		$this->assertSame( [ [ 'test-guide', 'switched_off', get_current_user_id() ] ], $this->changes );
	}

	/**
	 * `albert/skills/editable` refuses edits with its reason, and never the switch.
	 *
	 * @return void
	 */
	public function test_the_editable_filter(): void {
		$filter = static fn( $editable, Skill $skill ) => $skill->slug() === 'test-guide' ? 'Your agency manages this skill.' : $editable;
		add_filter( 'albert/skills/editable', $filter, 10, 2 );

		$row     = $this->row( 'test-guide' );
		$refused = $this->save( 'test-guide', [ 'body' => 'A line.' ] );
		$switch  = $this->call( 'POST', '/albert/v1/skills/test-guide', [ 'enabled' => false ] );
		remove_filter( 'albert/skills/editable', $filter );

		$this->assertSame( 'Your agency manages this skill.', $row['editable'] );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'Your agency manages this skill.', $refused->get_data()['message'] );
		$this->assertSame( 200, $switch->get_status() );
		$this->assertFalse( SkillSwitch::is_on( 'test-guide' ) );
	}

	/**
	 * Only an administrator may write.
	 *
	 * @return void
	 */
	public function test_writes_need_an_administrator(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame(
			403,
			$this->call(
				'POST',
				'/albert/v1/skills',
				[
					'title'     => 'X',
					'used_when' => 'Use when testing.',
					'body'      => 'x',
				]
			)->get_status()
		);
		$this->assertSame( 403, $this->call( 'POST', '/albert/v1/skills/test-guide/content', self::CONTENT )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/albert/v1/skills/test-guide/download' )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/albert/v1/skills/test-guide/compare' )->get_status() );
	}

	/**
	 * Over an assistant's connection every write route is refused and nothing changes.
	 *
	 * @return void
	 */
	public function test_routes_refuse_an_assistant(): void {
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'Use when testing.',
				'body'      => 'Original.',
			]
		);
		$this->changes = [];

		ConnectionContext::set( 'client-1' );

		$calls = [
			[
				'POST',
				'/albert/v1/skills',
				[
					'title'     => 'Sneaky',
					'used_when' => 'Use when testing.',
					'body'      => 'Injected.',
				],
			],
			[ 'POST', '/albert/v1/skills', [ 'file' => "---\nname: sneaky\ndescription: x\n---\n\nInjected." ] ],
			[ 'POST', '/albert/v1/skills/house-style/content', self::CONTENT ],
			[ 'DELETE', '/albert/v1/skills/house-style/owner', [] ],
			[ 'POST', '/albert/v1/skills/house-style', [ 'enabled' => false ] ],
			[
				'PATCH',
				'/albert/v1/skills',
				[
					'slugs'   => [ 'house-style' ],
					'enabled' => false,
				],
			],
			[ 'POST', '/albert/v1/skills/test-guide/content', self::CONTENT ],
			[ 'DELETE', '/albert/v1/skills/test-guide/content', [] ],
			[ 'POST', '/albert/v1/skills/test-guide/keep', [] ],
			[
				'POST',
				'/albert/v1/skills/house-style/abilities',
				[
					'ability' => 'albert/delete-user',
					'linked'  => true,
				],
			],
		];
		foreach ( $calls as [ $method, $route, $params ] ) {
			$this->assertSame( 403, $this->call( $method, $route, $params )->get_status(), "{$method} {$route}" );
		}

		ConnectionContext::reset();
		$this->fresh();
		$this->assertSame( 'Original.', SkillRegistry::get( 'house-style' )->body() );
		$this->assertSame( [], SkillRegistry::get( 'house-style' )->abilities() );
		$this->assertNull( SkillRegistry::get( 'sneaky' ) );
		$this->assertSame( $this->original, SkillRegistry::get( 'test-guide' )->body() );
		$this->assertTrue( SkillSwitch::is_on( 'house-style' ) );
		$this->assertSame( [], $this->changes );
	}

	/**
	 * Over a connection the storage layer refuses the new writes too, and reports no change.
	 *
	 * @return void
	 */
	public function test_storage_refuses_an_assistant(): void {
		OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Original.' ] );
		$mine = [
			'body'     => 'Mine.',
			'original' => OwnerSkills::digest( $this->original ),
		];
		OwnerSkills::save( 'customised', 'test-guide', $mine );
		$this->changes = [];

		ConnectionContext::set( 'client-1' );

		$this->assertWPError( OwnerSkills::save( 'customised', 'test-guide', [ 'body' => 'Injected.' ] ) );
		$this->assertFalse( OwnerSkills::restore( 'test-guide' ) );
		$this->assertFalse( OwnerSkills::link( 'house-style', 'albert/delete-user', true ) );
		$this->assertFalse( OwnerSkills::delete( 'house-style' ) );
		OwnerSkills::keep( 'test-guide', 'forged' );

		ConnectionContext::reset();
		$this->fresh();
		$post = OwnerSkills::find( 'customised', 'test-guide' );
		$this->assertSame( 'Mine.', $post->post_content );
		$this->assertSame( OwnerSkills::digest( $this->original ), get_post_meta( $post->ID, OwnerSkills::META_ORIGINAL, true ) );
		$this->assertSame( [], SkillRegistry::get( 'house-style' )->abilities() );
		$this->assertSame( [], $this->changes );
	}

	/**
	 * Markdown is saved as written, also by someone without `unfiltered_html`.
	 *
	 * @return void
	 */
	public function test_text_is_not_filtered_as_html(): void {
		$no_html = static fn( array $caps, string $cap ): array => $cap === 'unfiltered_html' ? [ 'do_not_allow' ] : $caps;
		add_filter( 'map_meta_cap', $no_html, 10, 2 );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'kses is on for this user.' );

		$text = "Write <placeholder> where the name goes.\n\nNever use <b>bold</b> or <script>x</script>.";
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'Raw text',
				'used_when' => 'Use <name> & more.',
				'body'      => $text,
			]
		);
		$this->save( 'test-guide', [ 'body' => 'Keep <this>.' ] );

		$this->assertSame( $text, SkillRegistry::get( 'raw-text' )->body() );
		$this->assertSame( 'Keep <this>.', OwnerSkills::find( 'customised', 'test-guide' )->post_content );
		$this->assertContains( $text, array_column( OwnerSkills::history( 'owner', 'raw-text' ), 'body' ) );
		$this->assertNotFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'kses is back on after the save.' );
		remove_filter( 'map_meta_cap', $no_html );
	}

	/**
	 * The dry run shows what a save keeps: real, linkable abilities and an allowed name.
	 *
	 * @return void
	 */
	public function test_upload_dry_run_matches_the_save(): void {
		$file    = "---\nname: recipes\ndescription: x\nmetadata:\n  abilities: \"albert/create-page not/registered mcp-adapter/execute-ability\"\n---\n\nText.";
		$preview = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'file'    => $file,
				'dry_run' => true,
			]
		)->get_data();
		$this->call( 'POST', '/albert/v1/skills', [ 'file' => $file ] );

		$this->assertCount( 1, $preview['abilities'], 'Shown by name.' );
		$this->assertSame( [ 'albert/create-page' ], SkillRegistry::get( 'recipes' )->abilities() );

		$long = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'file'    => "---\nname: long-summary\ndescription: " . str_repeat( 'x', OwnerSkills::MAX_SUMMARY + 76 ) . "\n---\n\nText.",
				'dry_run' => true,
			]
		);
		$this->assertSame( 400, $long->get_status() );
		$this->assertSame( 'albert_skill_summary_too_long', $long->get_data()['code'] );
	}

	/**
	 * A switch pinned in code is refused, and the stored option is left alone.
	 *
	 * @return void
	 */
	public function test_a_pinned_switch_is_refused(): void {
		$pin = static fn(): array => [ 'menus' ];
		add_filter( 'albert/settings/value/' . SkillSwitch::OPTION, $pin );

		$response = $this->call( 'POST', '/albert/v1/skills/test-guide', [ 'enabled' => false ] );

		remove_filter( 'albert/settings/value/' . SkillSwitch::OPTION, $pin );
		$this->assertSame( 409, $response->get_status() );
		$this->assertFalse( get_option( SkillSwitch::OPTION ) );
		$this->assertSame( [], $this->changes );
	}

	/**
	 * A skill needs a summary, from the form, on save and in a file.
	 *
	 * @return void
	 */
	public function test_a_summary_is_required(): void {
		$form = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'No summary',
				'used_when' => '  ',
				'body'      => 'Text.',
			]
		);
		$this->assertSame( 400, $form->get_status() );
		$this->assertSame( 'albert_skill_no_summary', $form->get_data()['code'] );
		$this->assertNull( SkillRegistry::get( 'no-summary' ) );

		$file = $this->call(
			'POST',
			'/albert/v1/skills',
			[
				'file'    => "---\nname: no-summary\n---\n\nText.",
				'dry_run' => true,
			]
		);
		$this->assertSame( 400, $file->get_status() );
		$this->assertSame( 'albert_skill_no_summary', $file->get_data()['code'] );

		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'Has summary',
				'used_when' => 'Use when testing.',
				'body'      => 'Text.',
			]
		);
		$cleared = $this->save( 'has-summary', [ 'used_when' => '' ] );
		$this->assertSame( 400, $cleared->get_status() );
		$this->assertSame( 'Use when testing.', SkillRegistry::get( 'has-summary' )->summary() );
	}

	/**
	 * The MCP transport's own abilities cannot carry a skill.
	 *
	 * @return void
	 */
	public function test_transport_abilities_are_not_linkable(): void {
		$this->call(
			'POST',
			'/albert/v1/skills',
			[
				'title'     => 'House style',
				'used_when' => 'Use when testing.',
				'body'      => 'Text.',
				'abilities' => [ 'mcp-adapter/execute-ability', 'albert/create-post' ],
			]
		);
		$linked = $this->call(
			'POST',
			'/albert/v1/skills/house-style/abilities',
			[
				'ability' => 'mcp-adapter/get-ability-info',
				'linked'  => true,
			]
		);

		$this->assertContains( $linked->get_status(), [ 400, 404 ] );
		$this->assertSame( [ 'albert/create-post' ], SkillRegistry::get( 'house-style' )->abilities() );
	}

	/**
	 * Deleting an owner skill that shadowed a registered one leaves that skill's switch alone.
	 *
	 * @return void
	 */
	public function test_deleting_a_shadowing_skill_keeps_the_switch(): void {
		OwnerSkills::save( 'owner', 'test-guide', [ 'body' => 'Mine.' ] );
		OwnerSkills::save( 'owner', 'lonely', [ 'body' => 'Mine.' ] );
		SkillSwitch::set( 'test-guide', false );
		SkillSwitch::set( 'lonely', false );
		$this->fresh();

		$shadowed = $this->call( 'DELETE', '/albert/v1/skills/test-guide/owner' )->get_data();
		$lonely   = $this->call( 'DELETE', '/albert/v1/skills/lonely/owner' )->get_data();

		$this->assertSame( 'Test Add-on', $shadowed['row']['source'], 'The skill that now answers to the name comes back.' );
		$this->assertNull( $lonely['row'] );
		$this->assertSame( 'Test Add-on', SkillRegistry::get( 'test-guide' )->source() );
		$this->assertFalse( SkillSwitch::is_on( 'test-guide' ) );
		$this->assertTrue( SkillSwitch::is_on( 'lonely' ) );
	}

	/**
	 * An owner skill that shadows a registered one says so.
	 *
	 * @return void
	 */
	public function test_a_shadowed_slug_is_reported(): void {
		OwnerSkills::save( 'owner', 'test-guide', [ 'body' => 'Mine.' ] );
		$this->fresh();

		$row = $this->row( 'test-guide' );

		$this->assertTrue( $row['own'] );
		$this->assertSame( 'Test Add-on', $row['conflict'] );
		$this->assertSame( 'Mine.', $row['body'] );
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 *
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $route, array $params = [] ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = rest_get_server()->dispatch( $request );
		$this->fresh();

		return $response;
	}

	/**
	 * Save a skill as the form does: every field, as it is now, with some changed.
	 *
	 * Starting from the original for the test skill, so a test names only what it edits.
	 *
	 * @param string               $slug   The skill.
	 * @param array<string, mixed> $change The fields that differ.
	 *
	 * @return WP_REST_Response
	 */
	private function save( string $slug, array $change = [] ): WP_REST_Response {
		$skill = SkillRegistry::original( $slug ) ?? SkillRegistry::get( $slug );

		return $this->call(
			'POST',
			"/albert/v1/skills/{$slug}/content",
			$change + [
				'title'     => $skill->title(),
				'used_when' => $skill->used_when(),
				'body'      => $skill->body(),
				'abilities' => $skill->abilities(),
			]
		);
	}

	/**
	 * One skill's row from the screen payload.
	 *
	 * @param string $slug The skill.
	 *
	 * @return array<string, mixed>
	 */
	private function row( string $slug ): array {
		foreach ( $this->call( 'GET', '/albert/v1/skills' )->get_data()['skills'] as $row ) {
			if ( $row['slug'] === $slug ) {
				return $row;
			}
		}

		$this->fail( "No row for {$slug}." );
	}

	/**
	 * Drop the registry memo.
	 *
	 * @return void
	 */
	private function fresh(): void {
		SkillRegistry::reset_cache();
		SkillIndex::reset_cache();
	}
}
