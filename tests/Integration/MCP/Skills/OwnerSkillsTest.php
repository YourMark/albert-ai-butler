<?php
/**
 * Integration tests for the owner's skills and the switch.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP\Skills;

use Albert\Context\SkillIndex;
use Albert\Core\AbilitiesState;
use Albert\Database\Installer;
use Albert\MCP\Skills\OwnerSkills;
use Albert\MCP\Skills\SkillLoader;
use Albert\MCP\Skills\SkillRegistry;
use Albert\MCP\Skills\SkillSwitch;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use WP_REST_Request;

/**
 * Owner skills and edits reach the registry; switched-off skills reach nothing;
 * an assistant can change none of it.
 *
 * @covers \Albert\MCP\Skills\OwnerSkills
 * @covers \Albert\MCP\Skills\SkillSwitch
 * @covers \Albert\SafeMode\SkillGuard
 */
class OwnerSkillsTest extends TestCase {

	/**
	 * Log in as an administrator with a fresh registry.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// Writing is off by default, and a skill about abilities that are all off is not offered.
		update_option( AbilitiesState::SAVED_OPTION, true );
		OwnerSkills::register_post_type();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->fresh();
	}

	/**
	 * Close any connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		ConnectionContext::reset();
		$this->fresh();
		parent::tear_down();
	}

	/**
	 * An owner skill is a skill like any other, from "This site".
	 *
	 * @return void
	 */
	public function test_an_owner_skill_is_registered(): void {
		$id = OwnerSkills::save(
			'owner',
			'house-style',
			[
				'title'     => 'House style',
				'summary'   => 'How we write here.',
				'body'      => 'Use British spelling.',
				'abilities' => 'albert/find-posts albert/update-post',
			]
		);
		$this->assertIsInt( $id );
		$this->fresh();

		$skill = SkillRegistry::get( 'house-style' );
		$this->assertNotNull( $skill );
		$this->assertSame( 'Use British spelling.', $skill->body() );
		$this->assertSame( 'This site', $skill->source() );
		$this->assertSame( [ 'albert/find-posts', 'albert/update-post' ], $skill->abilities() );
		$this->assertContains( 'house-style', array_column( SkillIndex::entries(), 'slug' ) );
		$this->assertTrue( post_type_supports( OwnerSkills::POST_TYPE, 'revisions' ) );
	}

	/**
	 * The owner's skill wins a slug a plugin also registers.
	 *
	 * @return void
	 */
	public function test_the_owner_wins_a_slug(): void {
		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'shared-slug' => [
					'summary' => 'From a plugin.',
					'body'    => 'Plugin text.',
				],
			]
		);
		OwnerSkills::save( 'owner', 'shared-slug', [ 'body' => 'Owner text.' ] );
		$this->fresh();

		$this->assertSame( 'Owner text.', SkillRegistry::get( 'shared-slug' )->body() );
	}

	/**
	 * An edit replaces what the owner changed; undoing it brings the original back.
	 *
	 * @return void
	 */
	public function test_an_edit_and_back(): void {
		$original = SkillRegistry::get( 'menus' );

		OwnerSkills::save(
			'customised',
			'menus',
			[
				'title'     => '',
				'body'      => 'Our own menu guide.',
				'abilities' => OwnerSkills::SAME_ABILITIES,
				'original'  => OwnerSkills::digest( $original->body() ),
			]
		);
		$this->fresh();
		$edited = SkillRegistry::get( 'menus' );
		$this->assertSame( 'Our own menu guide.', $edited->body() );
		$this->assertSame( 'Menus', $edited->title() );
		$this->assertSame( $original->summary(), $edited->summary() );
		$this->assertSame( $original->abilities(), $edited->abilities() );
		$this->assertSame( $original->body(), SkillRegistry::original( 'menus' )->body() );

		$this->assertTrue( OwnerSkills::restore( 'menus' ) );
		$this->assertFalse( OwnerSkills::restore( 'menus' ) );
		$this->fresh();
		$this->assertSame( $original->body(), SkillRegistry::get( 'menus' )->body() );
	}

	/**
	 * Text over 32 KB is refused with the limit named.
	 *
	 * @return void
	 */
	public function test_oversize_text_is_refused(): void {
		$result = OwnerSkills::save( 'owner', 'too-long', [ 'body' => str_repeat( 'x', OwnerSkills::MAX_BYTES + 1 ) ] );

		$this->assertWPError( $result );
		$this->assertSame( 'albert_skill_too_large', $result->get_error_code() );
		$this->assertStringContainsString( '32 KB', $result->get_error_message() );
	}

	/**
	 * A switched-off skill is in no index or prompt, and get-skill refuses it by name.
	 *
	 * @return void
	 */
	public function test_a_switched_off_skill_reaches_nothing(): void {
		SkillSwitch::set( 'menus', false );
		$this->fresh();

		$prompts = array_map( static fn( $prompt ): string => $prompt->get_name(), ( new SkillLoader() )->prompts() );
		$result  = wp_get_ability( 'albert/get-skill' )->execute( [ 'slug' => 'menus' ] );

		$this->assertArrayNotHasKey( 'menus', SkillRegistry::available() );
		$this->assertNotContains( 'menus', array_column( SkillIndex::entries(), 'slug' ) );
		$this->assertNotContains( 'menus', $prompts );
		$this->assertWPError( $result );
		$this->assertSame( 'skill_switched_off', $result->get_error_code() );

		SkillSwitch::set( 'menus', true );
		$this->fresh();
		$this->assertArrayHasKey( 'menus', SkillRegistry::available() );
	}

	/**
	 * The Skills screen switches a skill through REST; only an administrator may.
	 *
	 * @return void
	 */
	public function test_the_rest_switch(): void {
		$request = new WP_REST_Request( 'POST', '/albert/v1/skills/menus' );
		$request->set_param( 'enabled', false );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['enabled'] );
		$this->assertFalse( SkillSwitch::is_on( 'menus' ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$missing = new WP_REST_Request( 'POST', '/albert/v1/skills/no-such-skill' );
		$missing->set_param( 'enabled', false );
		$this->assertSame( 404, rest_get_server()->dispatch( $missing )->get_status() );

		add_filter(
			'albert/skills/registry',
			static fn( array $skills ): array => $skills + [
				'Woo_Orders' => [
					'summary' => 'From a plugin.',
					'body'    => 'Plugin text.',
				],
			]
		);
		$this->fresh();
		$legacy = new WP_REST_Request( 'POST', '/albert/v1/skills/Woo_Orders' );
		$legacy->set_param( 'enabled', false );
		$this->assertSame( 200, rest_get_server()->dispatch( $legacy )->get_status() );
		$this->assertFalse( SkillSwitch::is_on( 'Woo_Orders' ) );
	}

	/**
	 * Over a connection, nothing about the owner's skills or the switch can be changed.
	 *
	 * @return void
	 */
	public function test_an_assistant_cannot_change_guidance(): void {
		$id = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Original.' ] );

		$skill_blocks  = did_action( 'albert/safe_mode/skill_write_blocked' );
		$option_blocks = [];
		$spy           = static function ( string $option ) use ( &$option_blocks ): void {
			$option_blocks[] = $option;
		};
		add_action( 'albert/safe_mode/option_write_blocked', $spy );

		ConnectionContext::set( 'client-1' );

		$this->assertWPError(
			wp_update_post(
				[
					'ID'           => $id,
					'post_content' => 'Injected.',
				],
				true
			)
		);
		$this->assertWPError( OwnerSkills::save( 'owner', 'sneaky', [ 'body' => 'Injected.' ] ) );
		$this->assertFalse( update_post_meta( $id, OwnerSkills::META_ABILITIES, 'albert/delete-user' ) );
		$this->assertFalse( (bool) wp_trash_post( $id ) );
		$this->assertFalse( (bool) wp_delete_post( $id, true ) );
		update_option( SkillSwitch::OPTION, [ 'block-editor' ] );

		ConnectionContext::reset();
		remove_action( 'albert/safe_mode/option_write_blocked', $spy );
		$this->assertGreaterThan( $skill_blocks, did_action( 'albert/safe_mode/skill_write_blocked' ) );
		$this->assertSame( [ SkillSwitch::OPTION ], array_values( array_unique( $option_blocks ) ), 'The option action still only names options.' );
		$this->assertSame( 'Original.', get_post( $id )->post_content );
		$this->assertSame( 'private', get_post_status( $id ) );
		$this->assertNull( OwnerSkills::find( 'owner', 'sneaky' ) );
		$this->assertSame( '', get_post_meta( $id, OwnerSkills::META_ABILITIES, true ) );
		$this->assertTrue( SkillSwitch::is_on( 'block-editor' ) );
	}

	/**
	 * The routes around the plain post and meta functions are refused too.
	 *
	 * @return void
	 */
	public function test_an_assistant_cannot_go_around_the_guard(): void {
		$id    = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Original.' ] );
		$other = self::factory()->post->create();
		wp_update_post(
			[
				'ID'           => $id,
				'post_content' => 'Second.',
			]
		);
		$revisions = wp_get_post_revisions( $id );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test lookup.
		$mid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $id, OwnerSkills::META_TARGET ) );

		ConnectionContext::set( 'client-1' );

		$this->assertFalse( update_metadata_by_mid( 'post', $mid, 'renamed' ) );
		$this->assertFalse( delete_metadata_by_mid( 'post', $mid ) );
		$this->assertFalse( delete_post_meta_by_key( OwnerSkills::META_KIND ) );
		$this->assertFalse( delete_post_meta( $id, OwnerSkills::META_TARGET ) );
		$this->assertFalse( add_post_meta( $id, '_extra', 'x' ) );
		$this->assertWPError(
			wp_insert_post(
				[
					'post_type'    => 'revision',
					'post_status'  => 'inherit',
					'post_parent'  => $id,
					'post_content' => 'Forged.',
				],
				true
			)
		);
		$this->assertWPError(
			wp_update_post(
				[
					'ID'        => $other,
					'post_type' => OwnerSkills::POST_TYPE,
				],
				true
			)
		);
		$this->assertFalse( (bool) wp_restore_post_revision( array_key_last( $revisions ) ) );
		$this->assertFalse( (bool) wp_delete_post_revision( array_key_last( $revisions ) ) );
		$this->assertFalse( (bool) wp_untrash_post( $id ) );

		ConnectionContext::reset();
		$this->assertSame( 'house-style', get_post_meta( $id, OwnerSkills::META_TARGET, true ) );
		$this->assertSame( 'owner', get_post_meta( $id, OwnerSkills::META_KIND, true ) );
		$this->assertSame( 'Second.', get_post( $id )->post_content );
		$this->assertCount( count( $revisions ), wp_get_post_revisions( $id ) );
		$this->assertSame( 'post', get_post_type( $other ) );
		$this->assertNotNull( OwnerSkills::find( 'owner', 'house-style' ) );
	}

	/**
	 * A filter that retypes a post into a skill post over a connection makes the save fail, not land elsewhere.
	 *
	 * @return void
	 */
	public function test_a_retype_by_filter_is_refused(): void {
		$other  = self::factory()->post->create( [ 'post_title' => 'Plain' ] );
		$retype = static function ( array $data ): array {
			$data['post_type'] = OwnerSkills::POST_TYPE;
			return $data;
		};
		add_filter( 'wp_insert_post_data', $retype );

		ConnectionContext::set( 'client-1' );
		$updated  = wp_update_post(
			[
				'ID'         => $other,
				'post_title' => 'Retyped',
			],
			true
		);
		$inserted = wp_insert_post(
			[
				'post_title'   => 'New',
				'post_content' => 'Injected.',
			],
			true
		);
		ConnectionContext::reset();
		remove_filter( 'wp_insert_post_data', $retype );

		$this->assertWPError( $updated );
		$this->assertWPError( $inserted );
		clean_post_cache( $other );
		$this->assertSame( 'post', get_post_type( $other ) );
		$this->assertSame( 'Plain', get_post( $other )->post_title );
		$this->assertSame(
			[],
			get_posts(
				[
					'post_type'   => OwnerSkills::POST_TYPE,
					'post_status' => 'any',
				]
			)
		);
		$this->assertIsInt( wp_insert_post( [ 'post_title' => 'Later write' ], true ), 'Only the refused write fails.' );
	}

	/**
	 * Every owner skill is read, past any page size.
	 *
	 * @return void
	 */
	public function test_every_owner_skill_is_read(): void {
		for ( $i = 0; $i < 101; $i++ ) {
			OwnerSkills::save( 'owner', "guide-{$i}", [ 'body' => 'Text.' ] );
		}
		$this->fresh();

		$this->assertCount( 101, array_filter( array_keys( SkillRegistry::all() ), static fn( string $slug ): bool => str_starts_with( $slug, 'guide-' ) ) );
	}

	/**
	 * Only an administrator can read or change a skill post.
	 *
	 * @return void
	 */
	public function test_only_administrators_reach_skill_posts(): void {
		$id = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Text.' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		foreach ( [ 'read_post', 'edit_post', 'delete_post' ] as $cap ) {
			$this->assertFalse( current_user_can( $cap, $id ), $cap );
		}
		$this->assertTrue( isset( get_post_type_object( OwnerSkills::POST_TYPE )->cap->read ) );
	}

	/**
	 * Building the registry reads every kind of owner post with one query, once per request.
	 *
	 * @return void
	 */
	public function test_one_query_reads_every_kind(): void {
		OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Text.' ] );
		OwnerSkills::save( 'customised', 'menus', [ 'body' => 'Ours.' ] );
		OwnerSkills::save( 'customised', 'block-editor', [ 'body' => 'Mine.' ] );
		$this->fresh();
		wp_cache_flush();

		$queries = 0;
		$count   = static function ( string $query ) use ( &$queries ): string {
			if ( str_contains( $query, "'" . OwnerSkills::POST_TYPE . "'" ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $count );
		SkillRegistry::all();
		OwnerSkills::find( 'customised', 'block-editor' );
		SkillRegistry::available();
		remove_filter( 'query', $count );

		$this->assertSame( 1, $queries );
		$this->assertSame( 'Ours.', SkillRegistry::get( 'menus' )->body() );
		$this->assertSame( 'Mine.', SkillRegistry::get( 'block-editor' )->body() );
		$this->assertSame( 'Text.', SkillRegistry::get( 'house-style' )->body() );
	}

	/**
	 * Any valid name is kept as given, even one WordPress would rename as a post; a re-save updates one post.
	 *
	 * @return void
	 */
	public function test_slugs_are_stable(): void {
		$this->assertIsInt( OwnerSkills::save( 'owner', 'feed', [ 'body' => 'x' ] ) );
		$this->assertIsInt( OwnerSkills::save( 'owner', 'additions-menus', [ 'body' => 'x' ] ) );
		$this->fresh();
		$this->assertSame( 'x', SkillRegistry::get( 'feed' )->body() );
		$this->assertSame( 'x', SkillRegistry::get( 'additions-menus' )->body() );
		$this->assertStringEndsNotWith( "\nx", SkillRegistry::get( 'menus' )->body(), 'Not taken for additions on menus.' );
		$this->assertWPError( OwnerSkills::save( 'owner', 'Not Valid', [ 'body' => 'x' ] ) );

		$first  = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'One.' ] );
		$second = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Two.' ] );
		$this->assertSame( $first, $second );
	}

	/**
	 * Get-skill's list of names leaves out a switched-off skill.
	 *
	 * @return void
	 */
	public function test_a_switched_off_name_is_not_suggested(): void {
		SkillSwitch::set( 'menus', false );
		$this->fresh();

		$result = wp_get_ability( 'albert/get-skill' )->execute( [ 'slug' => 'no-such-skill' ] );

		$this->assertStringNotContainsString( 'menus', $result->get_error_message() );
		$this->assertStringContainsString( 'block-editor', $result->get_error_message() );
	}

	/**
	 * Uninstall leaves no skill post and no switch.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_everything(): void {
		$id = OwnerSkills::save( 'owner', 'house-style', [ 'body' => 'Text.' ] );
		SkillSwitch::set( 'menus', false );

		Installer::uninstall();

		$this->assertNull( get_post( $id ) );
		$this->assertFalse( get_option( SkillSwitch::OPTION ) );

		// Uninstall drops tables, which the test transaction cannot roll back.
		Installer::install();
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
