<?php
/**
 * Integration tests that execute every ability and validate output against schema.
 *
 * For each ability, the test:
 * 1. Creates the necessary fixtures (posts, users, terms, etc.)
 * 2. Runs as an administrator
 * 3. Calls execute() with valid input
 * 4. Asserts the result is not a WP_Error
 * 5. Validates the result against the ability's output_schema
 *
 * WooCommerce abilities are skipped when WooCommerce is not active.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Blocks\CreatePattern;
use Albert\Abilities\WordPress\Blocks\DeletePattern;
use Albert\Abilities\WordPress\Blocks\UpdatePattern;
use Albert\Abilities\WordPress\Comments\DeleteComment;
use Albert\Abilities\WordPress\Comments\FindComments;
use Albert\Abilities\WordPress\Comments\ViewComment;
use Albert\Abilities\WordPress\Comments\ModerateComment;
use Albert\Abilities\WordPress\Comments\ReplyToComment;
use Albert\Abilities\WordPress\Media\CreateUploadLink;
use Albert\Abilities\WordPress\Media\DeleteMedia;
use Albert\Abilities\WordPress\Menus\AddMenuItem;
use Albert\Abilities\WordPress\Menus\AssignMenuLocation;
use Albert\Abilities\WordPress\Menus\ViewMenu;
use Albert\Abilities\WordPress\Menus\UnassignMenuLocation;
use Albert\Abilities\WordPress\Menus\CreateMenu;
use Albert\Abilities\WordPress\Menus\DeleteMenu;
use Albert\Abilities\WordPress\Menus\FindMenus;
use Albert\Abilities\WordPress\Menus\MoveMenuItem;
use Albert\Abilities\WordPress\Menus\RemoveMenuItem;
use Albert\Abilities\WordPress\Menus\UpdateMenuItem;
use Albert\Abilities\WordPress\Media\FindMedia;
use Albert\Abilities\WordPress\Media\SetFeaturedImage;
use Albert\Abilities\WordPress\Media\UpdateMedia;
use Albert\Abilities\WordPress\Media\UploadMedia;
use Albert\Abilities\WordPress\Media\ViewMedia;
use Albert\Abilities\WordPress\Pages\Create as CreatePage;
use Albert\Abilities\WordPress\Pages\Delete as DeletePage;
use Albert\Abilities\WordPress\Pages\FindPages;
use Albert\Abilities\WordPress\Pages\ReplaceText as ReplacePageText;
use Albert\Abilities\WordPress\Pages\Update as UpdatePage;
use Albert\Abilities\WordPress\Pages\ViewPage;
use Albert\Abilities\WordPress\Posts\AddTerms as AddPostTerms;
use Albert\Abilities\WordPress\Posts\Create as CreatePost;
use Albert\Abilities\WordPress\Posts\Delete as DeletePost;
use Albert\Abilities\WordPress\Posts\FindPosts;
use Albert\Abilities\WordPress\Posts\RemoveTerms as RemovePostTerms;
use Albert\Abilities\WordPress\Posts\ReplaceText as ReplacePostText;
use Albert\Abilities\WordPress\Posts\Update as UpdatePost;
use Albert\Abilities\WordPress\Posts\ViewPost;
use Albert\Abilities\WordPress\Search\SearchContent;
use Albert\Abilities\WordPress\SiteHealth\ViewSiteHealth;
use Albert\Abilities\WordPress\Plugins\FindPlugins;
use Albert\Abilities\WordPress\Revisions\FindRevisions;
use Albert\Abilities\WordPress\Revisions\ViewRevision;
use Albert\Abilities\WordPress\Revisions\RestoreRevision;
use Albert\Abilities\WordPress\Taxonomies\CreateTerm;
use Albert\Abilities\WordPress\Taxonomies\DeleteTerm;
use Albert\Abilities\WordPress\Taxonomies\FindTaxonomies;
use Albert\Abilities\WordPress\Taxonomies\FindTerms;
use Albert\Abilities\WordPress\Taxonomies\UpdateTerm;
use Albert\Abilities\WordPress\Taxonomies\ViewTerm;
use Albert\Abilities\WordPress\Users\Create as CreateUser;
use Albert\Abilities\WordPress\Users\Delete as DeleteUser;
use Albert\Abilities\WordPress\Users\FindUsers;
use Albert\Abilities\WordPress\Users\Update as UpdateUser;
use Albert\Abilities\WordPress\Users\ViewUser;
use Albert\Abilities\WordPress\Changes\FindChanges;
use Albert\Abilities\WordPress\Changes\RevertChange;
use Albert\Abstracts\BaseAbility;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Execute + schema validation tests for all abilities.
 *
 * @covers \Albert\Abstracts\BaseAbility::execute
 */
class ExecuteSchemaTest extends TestCase {

	/**
	 * Administrator user ID for test execution.
	 *
	 * @var int
	 */
	private int $admin_id;

	/**
	 * Ability classes actually executed by this run, keyed by class name.
	 *
	 * Static because the coverage gate is one test method reasoning about what
	 * every other test method in the class did, and PHPUnit builds a fresh
	 * instance per method. Populated by {@see self::assert_execute_matches_schema()},
	 * which is the only route by which an ability gets run here.
	 *
	 * @var array<class-string, true>
	 */
	private static array $executed = [];

	/**
	 * Set up — authenticate as administrator, enable all abilities.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_id );

		delete_option( 'albert_disabled_abilities' );
		update_option( 'albert_abilities_saved', true );
	}

	/**
	 * Get the output schema from an ability via reflection.
	 *
	 * @param BaseAbility $ability Ability instance.
	 *
	 * @return array<string, mixed>
	 */
	private function get_output_schema( BaseAbility $ability ): array {
		$reflection = new \ReflectionClass( $ability );
		$prop       = $reflection->getProperty( 'output_schema' );

		return $prop->getValue( $ability );
	}

	/**
	 * Assert that execute() returns a valid result matching the output schema.
	 *
	 * Validated with `rest_validate_value_from_schema()` — the function core
	 * itself calls from `WP_Ability::validate_output()` — so what passes here
	 * is what passes in production. This used to run a hand-written validator
	 * covering "the subset of JSON Schema that Albert abilities actually use",
	 * which meant the suite could agree with itself while disagreeing with the
	 * only validator whose opinion reaches a user. It knew nothing of `enum`,
	 * `format`, `minimum`/`maximum` or `additionalProperties`, and read
	 * `integer` more strictly than core does.
	 *
	 * @param BaseAbility          $ability Ability instance.
	 * @param array<string, mixed> $args    Execute arguments.
	 * @param string               $label   Human-readable label for failure messages.
	 *
	 * @return array<string, mixed> The result (for further assertions by the caller).
	 */
	private function assert_execute_matches_schema( BaseAbility $ability, array $args, string $label ): array {
		// Recorded before the assertions, not after: an ability whose output is
		// wrong was still exercised, and reporting it as uncovered on top of the
		// failure would only bury the failure that matters.
		self::$executed[ $ability::class ] = true;

		$result = $ability->execute( $args );

		$this->assertNotInstanceOf(
			WP_Error::class,
			$result,
			sprintf(
				'%s returned WP_Error: %s',
				$label,
				$result instanceof WP_Error ? $result->get_error_message() : ''
			)
		);

		$this->assertIsArray( $result, sprintf( '%s should return an array.', $label ) );

		$schema = $this->get_output_schema( $ability );
		$valid  = rest_validate_value_from_schema( $result, $schema, 'output' );

		$this->assertNotWPError(
			$valid,
			sprintf(
				'%s output schema violations: %s',
				$label,
				$valid instanceof WP_Error ? $valid->get_error_message() : ''
			)
		);

		return $result;
	}

	// ─── Posts ──────────────────────────────────────────────────────

	/**
	 * FindPosts returns posts matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_posts_output_matches_schema(): void {
		self::factory()->post->create_many( 3 );

		$this->assert_execute_matches_schema(
			new FindPosts(),
			[ 'per_page' => 10 ],
			'FindPosts'
		);
	}

	/**
	 * ViewPost returns a post matching the output schema.
	 *
	 * @return void
	 */
	public function test_view_post_output_matches_schema(): void {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->assert_execute_matches_schema(
			new ViewPost(),
			[ 'id' => $post_id ],
			'ViewPost'
		);
	}

	/**
	 * CreatePost returns new post data matching the output schema.
	 *
	 * @return void
	 */
	public function test_create_post_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new CreatePost(),
			[
				'title'   => 'Schema Test Post',
				'content' => 'Test content',
				'status'  => 'draft',
			],
			'CreatePost'
		);
	}

	/**
	 * UpdatePost returns updated post data matching the output schema.
	 *
	 * @return void
	 */
	public function test_update_post_output_matches_schema(): void {
		$post_id = self::factory()->post->create();

		$this->assert_execute_matches_schema(
			new UpdatePost(),
			[
				'id'    => $post_id,
				'title' => 'Updated Title',
			],
			'UpdatePost'
		);
	}

	/**
	 * AddPostTerms returns the post's terms matching the output schema.
	 *
	 * @return void
	 */
	public function test_add_post_terms_output_matches_schema(): void {
		$post_id = self::factory()->post->create();

		$this->assert_execute_matches_schema(
			new AddPostTerms(),
			[
				'post_id'  => $post_id,
				'taxonomy' => 'post_tag',
				'terms'    => [ 'schema-tag' ],
			],
			'AddPostTerms'
		);
	}

	/**
	 * RemovePostTerms returns the post's terms matching the output schema.
	 *
	 * @return void
	 */
	public function test_remove_post_terms_output_matches_schema(): void {
		$post_id = self::factory()->post->create();
		wp_set_post_tags( $post_id, [ 'schema-tag' ] );

		$this->assert_execute_matches_schema(
			new RemovePostTerms(),
			[
				'post_id'  => $post_id,
				'taxonomy' => 'post_tag',
				'terms'    => [ 'schema-tag' ],
			],
			'RemovePostTerms'
		);
	}

	/**
	 * ReplacePostText returns the replacement count matching the output schema.
	 *
	 * @return void
	 */
	public function test_replace_post_text_output_matches_schema(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => '<!-- wp:paragraph --><p>Old words</p><!-- /wp:paragraph -->' ] );

		$this->assert_execute_matches_schema(
			new ReplacePostText(),
			[
				'post_id' => $post_id,
				'search'  => 'Old',
				'replace' => 'New',
			],
			'ReplacePostText'
		);
	}

	/**
	 * ReplacePageText returns the replacement count matching the output schema.
	 *
	 * @return void
	 */
	public function test_replace_page_text_output_matches_schema(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:paragraph --><p>Old words</p><!-- /wp:paragraph -->',
			]
		);

		$this->assert_execute_matches_schema(
			new ReplacePageText(),
			[
				'page_id' => $page_id,
				'search'  => 'Old',
				'replace' => 'New',
			],
			'ReplacePageText'
		);
	}

	/**
	 * DeletePost returns deletion result matching the output schema.
	 *
	 * @return void
	 */
	public function test_delete_post_output_matches_schema(): void {
		$post_id = self::factory()->post->create();

		$this->assert_execute_matches_schema(
			new DeletePost(),
			[
				'id'    => $post_id,
				'force' => true,
			],
			'DeletePost'
		);
	}

	// ─── Pages ──────────────────────────────────────────────────────

	/**
	 * FindPages returns pages matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_pages_output_matches_schema(): void {
		self::factory()->post->create_many( 2, [ 'post_type' => 'page' ] );

		$this->assert_execute_matches_schema(
			new FindPages(),
			[ 'per_page' => 10 ],
			'FindPages'
		);
	}

	/**
	 * ViewPage returns a page matching the output schema.
	 *
	 * @return void
	 */
	public function test_view_page_output_matches_schema(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);

		$this->assert_execute_matches_schema(
			new ViewPage(),
			[ 'id' => $page_id ],
			'ViewPage'
		);
	}

	/**
	 * CreatePage returns new page data matching the output schema.
	 *
	 * @return void
	 */
	public function test_create_page_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new CreatePage(),
			[
				'title'   => 'Schema Test Page',
				'content' => 'Page content',
				'status'  => 'draft',
			],
			'CreatePage'
		);
	}

	/**
	 * UpdatePage returns updated page data matching the output schema.
	 *
	 * @return void
	 */
	public function test_update_page_output_matches_schema(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$this->assert_execute_matches_schema(
			new UpdatePage(),
			[
				'id'    => $page_id,
				'title' => 'Updated Page',
			],
			'UpdatePage'
		);
	}

	/**
	 * DeletePage returns deletion result matching the output schema.
	 *
	 * @return void
	 */
	public function test_delete_page_output_matches_schema(): void {
		$page_id = self::factory()->post->create( [ 'post_type' => 'page' ] );

		$this->assert_execute_matches_schema(
			new DeletePage(),
			[
				'id'    => $page_id,
				'force' => true,
			],
			'DeletePage'
		);
	}

	// ─── Users ──────────────────────────────────────────────────────

	/**
	 * FindUsers returns users matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_users_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new FindUsers(),
			[ 'per_page' => 10 ],
			'FindUsers'
		);
	}

	/**
	 * ViewUser returns a user matching the output schema.
	 *
	 * @return void
	 */
	public function test_view_user_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new ViewUser(),
			[ 'id' => $this->admin_id ],
			'ViewUser'
		);
	}

	/**
	 * CreateUser returns new user data matching the output schema.
	 *
	 * @return void
	 */
	public function test_create_user_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new CreateUser(),
			[
				'username' => 'schematest',
				'email'    => 'schematest@albert.test',
			],
			'CreateUser'
		);
	}

	/**
	 * UpdateUser returns updated user data matching the output schema.
	 *
	 * @return void
	 */
	public function test_update_user_output_matches_schema(): void {
		$user_id = self::factory()->user->create( [ 'user_email' => 'before-schema@albert.test' ] );

		$this->assert_execute_matches_schema(
			new UpdateUser(),
			[
				'id'         => $user_id,
				'first_name' => 'Schema',
			],
			'UpdateUser'
		);
	}

	/**
	 * DeleteUser returns deletion result matching the output schema.
	 *
	 * @return void
	 */
	public function test_delete_user_output_matches_schema(): void {
		$victim = self::factory()->user->create( [ 'role' => 'subscriber' ] );

		$this->assert_execute_matches_schema(
			new DeleteUser(),
			[
				'id'       => $victim,
				'reassign' => $this->admin_id,
			],
			'DeleteUser'
		);
	}

	// ─── Media ──────────────────────────────────────────────────────

	/**
	 * FindMedia returns media items matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_media_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new FindMedia(),
			[ 'per_page' => 10 ],
			'FindMedia'
		);
	}

	/**
	 * ViewMedia returns a media item matching the output schema.
	 *
	 * @return void
	 */
	public function test_view_media_output_matches_schema(): void {
		if ( ! defined( 'DIR_TESTDATA' ) ) {
			$this->markTestSkipped( 'DIR_TESTDATA not defined.' );
		}

		// phpcs:ignore PHPCompatibility.Constants.NewConstants
		$attachment_id = self::factory()->attachment->create_upload_object(
			DIR_TESTDATA . '/images/canola.jpg'
		);

		$this->assert_execute_matches_schema(
			new ViewMedia(),
			[ 'id' => $attachment_id ],
			'ViewMedia'
		);
	}

	/**
	 * UpdateMedia returns the saved media matching the output schema.
	 *
	 * @return void
	 */
	public function test_update_media_output_matches_schema(): void {
		$attachment_id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		$this->assert_execute_matches_schema(
			new UpdateMedia(),
			[
				'id'       => $attachment_id,
				'alt_text' => 'A test image',
			],
			'UpdateMedia'
		);
	}

	/**
	 * DeleteMedia returns a deletion result matching the output schema.
	 *
	 * @return void
	 */
	public function test_delete_media_output_matches_schema(): void {
		$attachment_id = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );

		$this->assert_execute_matches_schema(
			new DeleteMedia(),
			[ 'id' => $attachment_id ],
			'DeleteMedia'
		);
	}

	/**
	 * The menu abilities return results matching their output schemas.
	 *
	 * @return void
	 */
	public function test_menu_abilities_output_matches_schema(): void {
		global $_wp_registered_nav_menus;
		$registered = $_wp_registered_nav_menus;
		register_nav_menus( [ 'albert-test' => 'Albert test' ] );

		$this->assert_execute_matches_schema( new FindMenus(), [], 'FindMenus' );

		$menu = $this->assert_execute_matches_schema( new CreateMenu(), [ 'name' => 'Schema menu' ], 'CreateMenu' );
		$this->assert_execute_matches_schema(
			new ViewMenu(),
			[
				'menu_id'   => $menu['id'],
				'menu_type' => 'classic',
			],
			'ViewMenu'
		);

		$first  = $this->assert_execute_matches_schema(
			new AddMenuItem(),
			[
				'menu_id' => $menu['id'],
				'title'   => 'One',
				'url'     => 'https://example.com/one',
			],
			'AddMenuItem'
		);
		$second = ( new AddMenuItem() )->execute(
			[
				'menu_id' => $menu['id'],
				'title'   => 'Two',
				'url'     => 'https://example.com/two',
			]
		);

		$this->assert_execute_matches_schema(
			new UpdateMenuItem(),
			[
				'menu_item_id' => $first['id'],
				'title'        => 'First',
			],
			'UpdateMenuItem'
		);
		$this->assert_execute_matches_schema(
			new MoveMenuItem(),
			[
				'menu_item_id' => $first['id'],
				'position'     => 2,
			],
			'MoveMenuItem'
		);
		$this->assert_execute_matches_schema(
			new AssignMenuLocation(),
			[
				'location' => 'albert-test',
				'menu_id'  => $menu['id'],
			],
			'AssignMenuLocation'
		);
		$this->assert_execute_matches_schema( new UnassignMenuLocation(), [ 'location' => 'albert-test' ], 'UnassignMenuLocation' );
		$this->assert_execute_matches_schema( new RemoveMenuItem(), [ 'menu_item_id' => $second['id'] ], 'RemoveMenuItem' );
		$this->assert_execute_matches_schema( new DeleteMenu(), [ 'menu_id' => $menu['id'] ], 'DeleteMenu' );

		$_wp_registered_nav_menus = $registered;
	}

	/**
	 * The comment abilities return results matching their output schemas.
	 *
	 * @return void
	 */
	public function test_comment_abilities_output_matches_schema(): void {
		$post_id    = self::factory()->post->create();
		$comment_id = (int) self::factory()->comment->create(
			[
				'comment_post_ID'  => $post_id,
				'comment_approved' => '0',
			]
		);

		$this->assert_execute_matches_schema( new FindComments(), [], 'FindComments' );
		$this->assert_execute_matches_schema( new ViewComment(), [ 'comment_id' => $comment_id ], 'ViewComment' );
		$this->assert_execute_matches_schema(
			new ReplyToComment(),
			[
				'comment_id' => $comment_id,
				'content'    => 'Thanks.',
			],
			'ReplyToComment'
		);
		$this->assert_execute_matches_schema(
			new ModerateComment(),
			[
				'comment_ids' => [ $comment_id ],
				'status'      => 'spam',
			],
			'ModerateComment'
		);
		$this->assert_execute_matches_schema( new DeleteComment(), [ 'comment_ids' => [ $comment_id ] ], 'DeleteComment' );
	}

	/**
	 * SearchContent returns results matching the output schema.
	 *
	 * @return void
	 */
	public function test_search_content_output_matches_schema(): void {
		self::factory()->post->create( [ 'post_title' => 'Searchable thing' ] );

		$this->assert_execute_matches_schema( new SearchContent(), [ 'search' => 'Searchable' ], 'SearchContent' );
	}

	/**
	 * ViewSiteHealth returns results matching the output schema.
	 *
	 * Limited to one cheap core test and two that end up in not_run, so the suite makes no HTTP requests.
	 *
	 * @return void
	 */
	public function test_view_site_health_output_matches_schema(): void {
		$only_timezone = static function (): array {
			return [
				'direct' => [
					'php_default_timezone' => [
						'label' => 'PHP Default Timezone',
						'test'  => 'php_default_timezone',
					],
					'broken'               => [
						'label' => 'Broken',
						'test'  => 'no_such_test_method',
					],
				],
				'async'  => [
					'background' => [
						'label'             => 'Background',
						'test'              => 'https://example.com/background',
						'async_direct_test' => static fn(): array => [],
					],
				],
			];
		};
		add_filter( 'site_status_tests', $only_timezone, 999 );

		$this->assert_execute_matches_schema( new ViewSiteHealth(), [], 'ViewSiteHealth' );

		remove_filter( 'site_status_tests', $only_timezone, 999 );
	}

	/**
	 * FindPlugins returns results matching the output schema, with and without an update check.
	 *
	 * @return void
	 */
	public function test_find_plugins_output_matches_schema(): void {
		delete_site_transient( 'update_plugins' );
		$this->assert_execute_matches_schema( new FindPlugins(), [], 'FindPlugins' );

		set_site_transient(
			'update_plugins',
			(object) [
				'last_checked' => time(),
				'checked'      => [],
				'response'     => [],
			]
		);
		$this->assert_execute_matches_schema( new FindPlugins(), [], 'FindPlugins' );

		delete_site_transient( 'update_plugins' );
	}

	/**
	 * The revision abilities return results matching their output schemas.
	 *
	 * @return void
	 */
	public function test_revision_abilities_output_matches_schema(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => 'First' ] );
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => 'Second',
			]
		);
		$revision_id = (int) array_key_last( wp_get_post_revisions( $post_id ) );

		$this->assert_execute_matches_schema( new FindRevisions(), [ 'post_id' => $post_id ], 'FindRevisions' );
		$this->assert_execute_matches_schema( new ViewRevision(), [ 'revision_id' => $revision_id ], 'ViewRevision' );
		$this->assert_execute_matches_schema( new RestoreRevision(), [ 'revision_id' => $revision_id ], 'RestoreRevision' );
	}

	/**
	 * FindChanges and RevertChange return what their output schemas say,
	 * a dry run and a real revert alike.
	 *
	 * @return void
	 */
	public function test_change_abilities_output_matches_schema(): void {
		\Albert\Database\Installer::install();
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );

		\Albert\OAuth\Server\ConnectionContext::set( 'client-schema' );
		try {
			\Albert\Undo\Window::open( new \Albert\Undo\WindowContext( \Albert\Undo\WindowContext::SOURCE_MCP, 'albert/update-post', get_current_user_id(), 'client-schema', 'Schema' ) );
			wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			);
			$change = (int) \Albert\Undo\Window::close();

			$this->assert_execute_matches_schema( new FindChanges(), [], 'FindChanges' );
			$this->assert_execute_matches_schema(
				new RevertChange(),
				[
					'change_id' => $change,
					'dry_run'   => true,
				],
				'RevertChange dry run'
			);
			$this->assert_execute_matches_schema( new RevertChange(), [ 'change_id' => $change ], 'RevertChange' );
		} finally {
			\Albert\OAuth\Server\ConnectionContext::reset();
		}
	}

	/**
	 * UploadMedia returns attachment data matching the output schema.
	 *
	 * This ability had no test at all. It counted as covered only because its
	 * class name appears in this file's `use` list — the string-matching gate
	 * could not tell an import from an execution.
	 *
	 * The download is stubbed at `pre_http_request` rather than reaching the
	 * network: `download_url()` streams to the temp path in `$args['filename']`,
	 * so the stub copies a fixture there and reports 200. Everything after that
	 * — the mime allowlist, the importer, the attachment metadata — is the real
	 * code path.
	 *
	 * @return void
	 */
	public function test_upload_media_output_matches_schema(): void {
		if ( ! defined( 'DIR_TESTDATA' ) ) {
			$this->markTestSkipped( 'DIR_TESTDATA not defined.' );
		}

		$fixture = DIR_TESTDATA . '/images/canola.jpg';

		if ( ! file_exists( $fixture ) ) {
			$this->markTestSkipped( 'Image fixture not available.' );
		}

		$stub = static function ( $preempt, $args, $url ) use ( $fixture ) {
			if ( empty( $args['filename'] ) ) {
				return $preempt;
			}

			copy( $fixture, $args['filename'] );

			return [
				'headers'  => [],
				'body'     => '',
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => $args['filename'],
			];
		};

		add_filter( 'pre_http_request', $stub, 10, 3 );

		try {
			$result = $this->assert_execute_matches_schema(
				new UploadMedia(),
				[
					'url'      => 'https://example.org/canola.jpg',
					'filename' => 'canola.jpg',
					'alt_text' => 'A field of canola',
				],
				'UploadMedia'
			);
		} finally {
			remove_filter( 'pre_http_request', $stub, 10 );
		}

		$this->assertGreaterThan( 0, $result['attachment_id'] );
		$this->assertSame( 'image/jpeg', $result['mime_type'] );
		$this->assertGreaterThan( 0, $result['file_size'] );
		$this->assertSame( 'A field of canola', get_post_meta( (int) $result['attachment_id'], '_wp_attachment_image_alt', true ) );
	}

	/**
	 * SetFeaturedImage returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_set_featured_image_output_matches_schema(): void {
		if ( ! defined( 'DIR_TESTDATA' ) ) {
			$this->markTestSkipped( 'DIR_TESTDATA not defined.' );
		}

		$post_id = self::factory()->post->create();

		// phpcs:ignore PHPCompatibility.Constants.NewConstants
		$attachment_id = self::factory()->attachment->create_upload_object(
			DIR_TESTDATA . '/images/canola.jpg',
			$post_id
		);

		$this->assert_execute_matches_schema(
			new SetFeaturedImage(),
			[
				'post_id'       => $post_id,
				'attachment_id' => $attachment_id,
			],
			'SetFeaturedImage'
		);
	}

	/**
	 * CreateUploadLink returns a link matching the output schema.
	 *
	 * @return void
	 */
	public function test_create_upload_link_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new CreateUploadLink(),
			[],
			'CreateUploadLink'
		);
	}

	// ─── Taxonomies ─────────────────────────────────────────────────

	/**
	 * FindTaxonomies returns taxonomies matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_taxonomies_output_matches_schema(): void {
		$result = $this->assert_execute_matches_schema(
			new FindTaxonomies(),
			[],
			'FindTaxonomies'
		);

		$this->assertArrayHasKey( 'taxonomies', $result );
		$this->assertArrayHasKey( 'total', $result );
		$this->assertIsArray( $result['taxonomies'] );
		$this->assertIsInt( $result['total'] );
		// Something has to come back, or the item shape goes unvalidated: an empty
		// list satisfies an `array` schema whatever its `items` say. Every site has
		// `category`.
		$this->assertNotEmpty( $result['taxonomies'] );
	}

	/**
	 * FindTerms returns terms matching the output schema.
	 *
	 * @return void
	 */
	public function test_find_terms_output_matches_schema(): void {
		self::factory()->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Schema Cat',
			]
		);

		$result = $this->assert_execute_matches_schema(
			new FindTerms(),
			[ 'taxonomy' => 'category' ],
			'FindTerms'
		);

		$this->assertArrayHasKey( 'terms', $result );
		$this->assertArrayHasKey( 'total', $result );
		$this->assertIsArray( $result['terms'] );
		$this->assertIsInt( $result['total'] );
		// The fixture above created a term, so the item schema is reached.
		$this->assertNotEmpty( $result['terms'] );
	}

	/**
	 * ViewTerm returns a term matching the output schema.
	 *
	 * @return void
	 */
	public function test_view_term_output_matches_schema(): void {
		$term_id = self::factory()->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'ViewMe',
			]
		);

		$this->assert_execute_matches_schema(
			new ViewTerm(),
			[
				'id'       => $term_id,
				'taxonomy' => 'category',
			],
			'ViewTerm'
		);
	}

	/**
	 * CreateTerm returns new term data matching the output schema.
	 *
	 * @return void
	 */
	public function test_create_term_output_matches_schema(): void {
		$this->assert_execute_matches_schema(
			new CreateTerm(),
			[
				'taxonomy' => 'category',
				'name'     => 'Schema Term',
			],
			'CreateTerm'
		);
	}

	/**
	 * UpdateTerm returns updated term data matching the output schema.
	 *
	 * @return void
	 */
	public function test_update_term_output_matches_schema(): void {
		$term_id = self::factory()->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Old Term',
			]
		);

		$this->assert_execute_matches_schema(
			new UpdateTerm(),
			[
				'taxonomy' => 'category',
				'id'       => $term_id,
				'name'     => 'New Term',
			],
			'UpdateTerm'
		);
	}

	/**
	 * DeleteTerm returns deletion result matching the output schema.
	 *
	 * @return void
	 */
	public function test_delete_term_output_matches_schema(): void {
		$term_id = self::factory()->term->create(
			[
				'taxonomy' => 'category',
				'name'     => 'Doomed',
			]
		);

		$this->assert_execute_matches_schema(
			new DeleteTerm(),
			[
				'taxonomy' => 'category',
				'id'       => $term_id,
				'force'    => true,
			],
			'DeleteTerm'
		);
	}

	// ─── WooCommerce ────────────────────────────────────────────────

	/**
	 * WooCommerce FindProducts returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_find_products_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\FindProducts(),
			[ 'per_page' => 5 ],
			'WooFindProducts'
		);
	}

	/**
	 * WooCommerce ViewProduct returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_view_product_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$product = new \WC_Product_Simple();
		$product->set_name( 'Schema Test Product' );
		$product->set_regular_price( '9.99' );
		$product->save();

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\ViewProduct(),
			[ 'id' => $product->get_id() ],
			'WooViewProduct'
		);
	}

	/**
	 * WooCommerce FindOrders returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_find_orders_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\FindOrders(),
			[ 'per_page' => 5 ],
			'WooFindOrders'
		);
	}

	/**
	 * WooCommerce ViewOrder returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_view_order_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$order = wc_create_order();
		$order->save();

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\ViewOrder(),
			[ 'id' => $order->get_id() ],
			'WooViewOrder'
		);
	}

	/**
	 * WooCommerce FindCustomers returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_find_customers_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\FindCustomers(),
			[ 'per_page' => 5 ],
			'WooFindCustomers'
		);
	}

	/**
	 * WooCommerce ViewCustomer returns result matching the output schema.
	 *
	 * @return void
	 */
	public function test_woo_view_customer_output_matches_schema(): void {
		if ( ! class_exists( 'WooCommerce' ) || ! class_exists( 'WC_Customer' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		$user_id  = self::factory()->user->create( [ 'role' => 'customer' ] );
		$customer = new \WC_Customer( $user_id );
		$customer->save();

		$this->assert_execute_matches_schema(
			new \Albert\Abilities\WooCommerce\ViewCustomer(),
			[ 'id' => $user_id ],
			'WooViewCustomer'
		);
	}

	/**
	 * Every ability that declares an output schema was executed by this file.
	 *
	 * A schema is only worth anything if something ran the ability and checked
	 * the result against it. Coverage here is per-ability and written by hand,
	 * because each one needs its own fixtures, so the failure mode is not a
	 * wrong assertion — it is a new ability quietly arriving with no assertion
	 * at all, which looks exactly like a passing suite.
	 *
	 * Coverage is measured from what ran, not from what the file mentions.
	 * Matching class names against this file's own source counted an ability as
	 * covered whenever its name appeared anywhere — including in a test that
	 * called `markTestSkipped()` a line earlier and never executed a thing. On
	 * a run without WooCommerce that was all six WooCommerce abilities: skipped,
	 * and reported as covered. What is asserted below is that
	 * {@see self::assert_execute_matches_schema()} actually saw the class.
	 *
	 * The list is the ones genuinely not covered today, and naming them is the
	 * point: adding another has to be a decision somebody writes down rather
	 * than something nobody notices. Removing one when it gains a test is the
	 * direction this should move.
	 *
	 * This method is deliberately last in the class. PHPUnit runs test methods
	 * in declaration order, and it can only judge a run it comes after.
	 *
	 * @return void
	 */
	/**
	 * CreatePattern saves a wp_block pattern and matches the output schema.
	 *
	 * @return void
	 */
	public function test_create_pattern_output_matches_schema(): void {
		$result = $this->assert_execute_matches_schema(
			new CreatePattern(),
			[
				'title'  => 'Schema Test Pattern',
				'blocks' => [
					[
						'name'       => 'core/paragraph',
						'attributes' => [ 'content' => 'Reusable body' ],
					],
				],
			],
			'CreatePattern'
		);

		$this->assertSame( 'unsynced', $result['syncStatus'] );
		$this->assertGreaterThan( 0, $result['id'] );
		$this->assertSame( 'user', ( new \Albert\Blocks\PatternCatalog() )->get( $result['name'] )['source'] );
	}

	/**
	 * UpdatePattern edits a user pattern and matches the output schema.
	 *
	 * @return void
	 */
	public function test_update_pattern_output_matches_schema(): void {
		$created = ( new CreatePattern() )->execute(
			[
				'title'  => 'Pattern To Edit',
				'blocks' => [
					[
						'name'       => 'core/paragraph',
						'attributes' => [ 'content' => 'v1' ],
					],
				],
			]
		);

		$result = $this->assert_execute_matches_schema(
			new UpdatePattern(),
			[
				'name'   => $created['name'],
				'title'  => 'Pattern Edited',
				'synced' => true,
			],
			'UpdatePattern'
		);

		$this->assertTrue( $result['updated'] );
		$this->assertSame( 'synced', $result['syncStatus'] );
	}

	/**
	 * A pattern update that sends only the name is accepted as in 1.6.0, writes nothing and says so.
	 *
	 * @return void
	 */
	public function test_update_pattern_with_only_the_name_changes_nothing(): void {
		$ability = wp_get_ability( 'albert/update-pattern' );
		if ( ! $ability ) {
			$this->markTestSkipped( 'albert/update-pattern is not registered.' );
		}

		$created = ( new CreatePattern() )->execute(
			[
				'title'  => 'Pattern Left Alone',
				'blocks' => [
					[
						'name'       => 'core/paragraph',
						'attributes' => [ 'content' => 'v1' ],
					],
				],
			]
		);

		$modified = get_post_field( 'post_modified_gmt', $created['id'] );
		$result   = $ability->execute( [ 'name' => $created['name'] ] );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertFalse( $result['updated'] );
		$this->assertStringStartsWith( 'Nothing changed.', $result['message'] );
		$this->assertSame( $modified, get_post_field( 'post_modified_gmt', $created['id'] ) );

		$changed = $ability->execute(
			[
				'name'   => $created['name'],
				'synced' => false,
			]
		);
		$this->assertTrue( $changed['updated'] );
		$this->assertArrayNotHasKey( 'message', $changed );
	}

	/**
	 * DeletePattern removes a user pattern and matches the output schema.
	 *
	 * @return void
	 */
	public function test_delete_pattern_output_matches_schema(): void {
		$created = ( new CreatePattern() )->execute(
			[
				'title'  => 'Pattern To Delete',
				'blocks' => [
					[
						'name'       => 'core/paragraph',
						'attributes' => [ 'content' => 'gone' ],
					],
				],
			]
		);

		$result = $this->assert_execute_matches_schema(
			new DeletePattern(),
			[
				'name'  => $created['name'],
				'force' => true,
			],
			'DeletePattern'
		);

		$this->assertTrue( $result['deleted'] );
		$this->assertNull( get_post( (int) $created['id'] ) );
	}

	public function test_every_ability_with_an_output_schema_is_exercised(): void {
		if ( self::$executed === [] ) {
			$this->markTestSkipped(
				'Nothing was executed before this gate ran. It measures a whole-class run; ' .
				'a --filter that selects it alone has nothing to measure.'
			);
		}

		$known_uncovered = [
			// The block manipulation abilities. They need a post with known
			// block markup as a fixture, and assertions about the markup that
			// comes back, which is a different and larger piece of work.
			'WordPress\\Pages\\AddBlock',
			'WordPress\\Pages\\EditBlock',
			'WordPress\\Pages\\MoveBlock',
			'WordPress\\Pages\\RemoveBlock',
			'WordPress\\Posts\\AddBlock',
			'WordPress\\Posts\\EditBlock',
			'WordPress\\Posts\\MoveBlock',
			'WordPress\\Posts\\RemoveBlock',
			// Read-only reflection over the block type and pattern registries.
			// Their registry contents vary across the CI matrix (per WP version
			// and theme), so they are covered by the unit tests instead.
			'WordPress\\Blocks\\GetBlockType',
			'WordPress\\Blocks\\ListBlockTypes',
			'WordPress\\Blocks\\FindPatterns',
			'WordPress\\Blocks\\ViewPattern',
			// Returns a skill body by slug; covered by the skills registry tests.
			'WordPress\\Skills\\GetSkill',
		];

		// The WooCommerce abilities have real tests, and those tests skip
		// themselves when WooCommerce is not installed. On such a run they are
		// genuinely uncovered and saying so is the honest answer — but it is not
		// a defect to fail the build over, because the CI matrix has other rows
		// where WooCommerce is present and those tests do run. Naming them here,
		// only on the runs where they cannot run, keeps the gate strict
		// everywhere else.
		if ( ! class_exists( 'WooCommerce' ) ) {
			$known_uncovered = array_merge(
				$known_uncovered,
				[
					'WooCommerce\\FindCustomers',
					'WooCommerce\\FindOrders',
					'WooCommerce\\FindProducts',
					'WooCommerce\\ViewCustomer',
					'WooCommerce\\ViewOrder',
					'WooCommerce\\ViewProduct',
				]
			);
		}

		$uncovered = [];
		$base_dir  = dirname( __DIR__, 3 ) . '/src/Abilities';
		$iterator  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base_dir, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( $file->getExtension() !== 'php' ) {
				continue;
			}

			// Stripped uniformly, against `$base_dir` alone. Stripping
			// `$base_dir . '/WordPress/'` matched nothing for anything outside
			// that subtree, so every WooCommerce ability kept its full absolute
			// path — which never matched `$known_uncovered`, and would have put
			// a local filesystem path into the failure message.
			$relative = str_replace( [ $base_dir . '/', '.php' ], '', $file->getPathname() );
			$short    = str_replace( '/', '\\', $relative );
			$class    = 'Albert\\Abilities\\' . $short;

			if ( ! class_exists( $class ) ) {
				continue;
			}

			$reflection = new \ReflectionClass( $class );

			if ( $reflection->isAbstract() || ! $reflection->isSubclassOf( BaseAbility::class ) ) {
				continue;
			}

			if ( empty( $this->get_output_schema( $reflection->newInstance() ) ) ) {
				continue;
			}

			if ( in_array( $short, $known_uncovered, true ) ) {
				continue;
			}

			if ( ! isset( self::$executed[ $class ] ) ) {
				$uncovered[] = $short;
			}
		}

		sort( $uncovered );

		$this->assertSame(
			[],
			$uncovered,
			"These abilities declare an output schema that nothing in this file ever executed:\n" .
			implode( "\n", $uncovered ) .
			"\n\nAdd an execute-and-validate test, or add it to \$known_uncovered with a reason."
		);
	}
}
