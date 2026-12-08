<?php
/**
 * Integration tests for what Albert adds to the output of WordPress 7.2's user and content queries.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\MCP;

use Albert\Abilities\WordPress\Pages\ViewPage;
use Albert\Abilities\WordPress\Posts\FindPosts;
use Albert\Abilities\WordPress\Posts\ViewPost;
use Albert\Core\AbilitiesState;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;

/**
 * Core's queries return what Find Users, Find Posts, Find Pages, View Post and View Page do, when asked.
 *
 * Runs core's real abilities, so it needs WordPress 7.2.
 *
 * @covers \Albert\MCP\CoreExtensions\Extensions
 * @covers \Albert\MCP\CoreExtensions\UsersQueryPaging
 * @covers \Albert\MCP\CoreExtensions\ContentQueryFields
 * @covers \Albert\Privacy\ConnectedResultRedactor::redact_added
 */
class CoreExtensionsOutputTest extends TestCase {

	use CoreAbilityCalls;

	/**
	 * Three top-level blocks, the second with a child.
	 *
	 * @var string
	 */
	private const CONTENT = "<!-- wp:paragraph -->\n<p>One cinnamon</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Two inner</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->\n\n<!-- wp:paragraph -->\n<p>Three <strong>bold</strong></p>\n<!-- /wp:paragraph -->";

	/**
	 * Register core's real queries, as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WP_Abilities_Users' ) || ! class_exists( 'WP_Abilities_Content' ) ) {
			$this->markTestSkipped( 'Needs WordPress 7.2\'s core abilities.' );
		}

		$this->register_core();
		AbilitiesState::set_enabled( 'core/content-query', true );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'albert_privacy_mode', 'off' );
	}

	/**
	 * Remove core's queries and close any connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->registered as $id ) {
			wp_unregister_ability( $id );
		}
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * Get-ability-info describes the extra input and the extra item fields.
	 *
	 * @return void
	 */
	public function test_info_describes_the_extra_input_and_item_fields(): void {
		$content = $this->info( 'core/content-query', Server::SERVER_ID );
		$this->assertArrayHasKey( 'include', $content['input_schema']['properties'] );
		$this->assertArrayHasKey( 'block_window', $content['input_schema']['properties'] );
		$this->assertArrayHasKey( 'blocks', $content['output_schema']['properties']['items']['items']['properties'] );
		$this->assertArrayHasKey( 'id', $content['output_schema']['properties']['items']['items']['properties'], 'Core\'s own item fields stay.' );
		$this->assertStringContainsString( '`include`', $content['description'] );

		$users = $this->info( 'core/users-query', Server::SERVER_ID );
		$this->assertArrayHasKey( 'empty_past_end', $users['input_schema']['properties']['pagination']['properties'] );

		$other = $this->info( 'core/content-query', 'woocommerce-mcp' );
		$this->assertArrayNotHasKey( 'include', $other['input_schema']['properties'] );
		$this->assertArrayNotHasKey( 'blocks', $other['output_schema']['properties']['items']['items']['properties'] );
	}

	/**
	 * A page past the last is an empty page with the totals when asked, as in Find Users; an error otherwise.
	 *
	 * @return void
	 */
	public function test_users_past_the_last_page(): void {
		self::factory()->user->create_many( 3 );
		$total = count( get_users( [ 'fields' => 'ID' ] ) );

		$past = $this->call(
			'core/users-query',
			[
				'pagination' => [
					'page'           => 50,
					'per_page'       => 2,
					'empty_past_end' => true,
				],
			],
			Server::SERVER_ID
		);
		$this->assertTrue( $past['success'] );
		$this->assertSame( [], $past['data']['items'] );
		$this->assertSame( $total, $past['data']['pagination']['total'] );
		$this->assertSame( (int) ceil( $total / 2 ), $past['data']['pagination']['total_pages'] );

		$this->assertFalse( $this->call( 'core/users-query', [ 'pagination' => [ 'page' => 50 ] ], Server::SERVER_ID )['success'], 'Without asking, core\'s error stays.' );

		$first  = $this->call(
			'core/users-query',
			[
				'pagination' => [
					'per_page'       => 2,
					'empty_past_end' => true,
				],
			],
			Server::SERVER_ID
		);
		$direct = wp_get_ability( 'core/users-query' )->execute( [ 'pagination' => [ 'per_page' => 2 ] ] );
		$this->assertSame( wp_json_encode( $direct ), wp_json_encode( $first['data'] ), 'A page that exists is core\'s.' );
		$this->assertFalse( $this->has_closure( 'pre_get_users' ) );
	}

	/**
	 * The empty page replaces core's error inside core's execution: core validates it and every observer sees a success.
	 *
	 * @return void
	 */
	public function test_an_empty_page_past_the_end_runs_as_a_success(): void {
		$finished = [];
		$failed   = 0;
		add_action(
			'wp_after_execute_ability',
			static function ( string $name, $input, $result ) use ( &$finished ): void {
				$finished[ $name ] = $result;
			},
			10,
			3
		);
		add_action(
			'albert/logging/ability_failed',
			static function () use ( &$failed ): void {
				++$failed;
			}
		);

		$this->call(
			'core/users-query',
			[
				'pagination' => [
					'page'           => 50,
					'empty_past_end' => true,
				],
			],
			Server::SERVER_ID
		);

		$this->assertSame( [], $finished['core/users-query']['items'] ?? null, 'Core finished with the empty page.' );
		$this->assertSame( 0, $failed );
	}

	/**
	 * Only core's past-the-end error is replaced.
	 *
	 * @return void
	 */
	public function test_other_errors_are_kept(): void {
		$paging = new \Albert\MCP\CoreExtensions\UsersQueryPaging();
		$paging->start( [ 'empty_past_end' => true ], [] );
		new \WP_User_Query( [ 'paged' => 50 ] );

		$this->assertNull( $paging->recover( [ 'empty_past_end' => true ], new \WP_Error( 'users_cannot_filter_by_role', 'No.' ) ) );
	}

	/**
	 * More than two content representations need a small page.
	 *
	 * @return void
	 */
	public function test_many_representations_need_a_small_page(): void {
		$include = [ 'include' => [ 'blocks', 'markdown', 'html' ] ];

		$refused = $this->call(
			'core/content-query',
			[
				'where'      => [ 'type' => 'post' ],
				'pagination' => [ 'per_page' => 50 ],
			] + $include,
			Server::SERVER_ID
		);
		$this->assertWPError( $refused );
		$this->assertStringContainsString( 'per_page', $refused->get_error_message() );

		$slugs = $this->call(
			'core/content-query',
			[
				'where' => [
					'type'  => 'post',
					'slugs' => [ 'a' ],
				],
			] + $include,
			Server::SERVER_ID
		);
		$this->assertWPError( $slugs, 'Slugs page to 100 by default.' );

		foreach ( [
			[ 'where' => [ 'type' => 'post' ] ],
			[
				'where'      => [ 'type' => 'post' ],
				'pagination' => [ 'per_page' => 20 ],
			],
		] as $input ) {
			$this->assertTrue( $this->call( 'core/content-query', $input + $include, Server::SERVER_ID )['success'] );
		}
		$two = [ 'include' => [ 'blocks', 'plaintext' ] ];
		$this->assertTrue(
			$this->call(
				'core/content-query',
				[
					'where'      => [ 'type' => 'post' ],
					'pagination' => [ 'per_page' => 100 ],
				] + $two,
				Server::SERVER_ID
			)['success']
		);
	}

	/**
	 * Find Users' fields come from core with `fields`; past the end it matches Find Users too.
	 *
	 * @return void
	 */
	public function test_users_query_returns_what_find_users_does(): void {
		$jane = self::factory()->user->create(
			[
				'user_login'   => 'jane_login',
				'user_email'   => 'jane@albert.test',
				'display_name' => 'Jane Doe',
				'user_url'     => 'https://jane.test',
				'description'  => 'Writes.',
				'role'         => 'editor',
			]
		);

		$find = wp_get_ability( 'albert/find-users' );
		if ( $find === null ) {
			$this->markTestSkipped( 'Find Users is not registered.' );
		}
		$albert = $find->execute( [ 'id' => $jane ] )['users'][0];
		$core   = $this->call(
			'core/users-query',
			[
				'where'  => [ 'ids' => [ $jane ] ],
				'fields' => [ 'id', 'username', 'name', 'email', 'roles', 'url', 'description' ],
			],
			Server::SERVER_ID
		)['data']['items'][0];

		ksort( $albert );
		ksort( $core );
		$this->assertSame( $albert, $core );
	}

	/**
	 * The block tree, text and editor are View Post's, built by the same code, with absolute paths in a window.
	 *
	 * @return void
	 */
	public function test_view_post_output_through_core(): void {
		$category = self::factory()->category->create( [ 'name' => 'News & Views' ] );
		$image    = self::factory()->attachment->create();
		$post_id  = self::factory()->post->create(
			[
				'post_content'   => self::CONTENT,
				'post_category'  => [ $category ],
				'comment_status' => 'closed',
			]
		);
		update_post_meta( $post_id, '_thumbnail_id', $image );
		stick_post( $post_id );
		set_post_format( $post_id, 'aside' );

		$view = ( new ViewPost() )->execute(
			[
				'id'     => $post_id,
				'format' => [ 'blocks', 'plaintext', 'markdown' ],
				'offset' => 1,
				'limit'  => 1,
			]
		)['post'];

		$item = $this->content_item(
			$post_id,
			[
				'include'      => [ 'blocks', 'plaintext', 'markdown', 'editor', 'terms', 'featured_image', 'template', 'sticky', 'format', 'comment_status' ],
				'block_window' => [
					'offset' => 1,
					'limit'  => 1,
				],
			]
		);

		foreach ( [ 'blocks', 'plaintext', 'markdown', 'editor', 'has_blocks', 'categories', 'tags', 'featured_image', 'template', 'sticky', 'format', 'comment_status' ] as $key ) {
			$this->assertSame( $view[ $key ], $item[ $key ], $key );
		}
		$this->assertSame( $view['_meta'], $item['block_window'] );
		$this->assertSame( [ 1 ], $item['blocks'][0]['path'], 'The window\'s first block is the post\'s second.' );
		$this->assertSame( [ 1, 0 ], $item['blocks'][0]['innerBlocks'][0]['path'] );
		$this->assertSame( 2, $item['block_window']['next_offset'] );
		$this->assertSame(
			[
				'id'   => $category,
				'name' => 'News & Views',
			],
			$item['categories'][0]
		);
		$this->assertSame( $image, $item['featured_image'] );
		$this->assertTrue( $item['sticky'] );
		$this->assertSame( 'aside', $item['format'] );
	}

	/**
	 * A path read through core addresses the block the block-edit abilities change.
	 *
	 * @return void
	 */
	public function test_a_window_path_edits_the_block_read(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => self::CONTENT ] );
		$item    = $this->content_item(
			$post_id,
			[
				'include'      => [ 'blocks' ],
				'block_window' => [ 'offset' => 2 ],
			]
		);
		$block   = $item['blocks'][0];
		$this->assertSame( [ 2 ], $block['path'] );

		$edit = wp_get_ability( 'albert/edit-post-block' );
		if ( $edit === null ) {
			$this->markTestSkipped( 'Edit Post Block is not registered.' );
		}
		$result = $edit->execute(
			[
				'id'    => $post_id,
				'path'  => $block['path'],
				'block' => [
					'name'       => 'core/paragraph',
					'attributes' => [],
					'html'       => '<p>Three <strong>changed</strong></p>',
				],
			]
		);
		$this->assertNotWPError( $result );
		$this->assertStringContainsString( 'Three <strong>changed</strong>', get_post( $post_id )->post_content );
		$this->assertStringContainsString( 'One cinnamon', get_post( $post_id )->post_content );
	}

	/**
	 * Find Posts' representations and term ids, per item, on a list.
	 *
	 * @return void
	 */
	public function test_find_posts_output_through_core(): void {
		$category = self::factory()->category->create();
		$ids      = self::factory()->post->create_many( 2, [ 'post_content' => self::CONTENT ] );
		wp_set_post_categories( $ids[0], [ $category ] );

		$find = ( new FindPosts() )->execute( [ 'format' => [ 'content', 'blocks', 'plaintext', 'html' ] ] )['posts'];
		$core = $this->call(
			'core/content-query',
			[
				'where'   => [ 'type' => 'post' ],
				'include' => [ 'markup', 'blocks', 'plaintext', 'html', 'editor', 'terms' ],
			],
			Server::SERVER_ID
		)['data']['items'];

		$this->assertSame( array_column( $find, 'id' ), array_column( $core, 'id' ) );
		foreach ( $find as $i => $post ) {
			$this->assertSame( $post['content'], $core[ $i ]['markup'] );
			$this->assertSame( $post['blocks'], $core[ $i ]['blocks'] );
			$this->assertSame( $post['plaintext'], $core[ $i ]['plaintext'] );
			$this->assertSame( $post['html'], $core[ $i ]['html'] );
			$this->assertSame( $post['editor'], $core[ $i ]['editor'] );
			$this->assertSame( $post['categories'], array_column( $core[ $i ]['categories'], 'id' ) );
			$this->assertSame( $post['tags'], array_column( $core[ $i ]['tags'], 'id' ) );
			$this->assertArrayNotHasKey( 'block_window', $core[ $i ], 'Whole, as Find Posts reads it.' );
		}
	}

	/**
	 * A page's order and template, as View Page returns them.
	 *
	 * @return void
	 */
	public function test_view_page_output_through_core(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => self::CONTENT,
				'menu_order'   => 4,
			]
		);
		update_post_meta( $page_id, '_wp_page_template', 'wide.php' );

		$view = ( new ViewPage() )->execute( [ 'id' => $page_id ] )['page'];
		$item = $this->content_item( $page_id, [ 'include' => [ 'menu_order', 'template', 'blocks' ] ], 'page' );

		$this->assertSame( $view['menu_order'], $item['menu_order'] );
		$this->assertSame( $view['template'], $item['template'] );
		$this->assertSame( $view['blocks'], $item['blocks'] );
	}

	/**
	 * A password-protected post's content stays withheld from a reader who cannot edit it.
	 *
	 * @return void
	 */
	public function test_protected_content_stays_withheld(): void {
		$post_id = self::factory()->post->create(
			[
				'post_content'  => self::CONTENT,
				'post_password' => 'secret',
			]
		);
		$include = [ 'include' => [ 'blocks', 'markup', 'plaintext', 'markdown', 'html', 'editor' ] ];

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$item = $this->content_item( $post_id, $include );
		$this->assertSame( [], $item['blocks'] );
		$this->assertSame( '', $item['markup'] );
		$this->assertSame( '', $item['plaintext'] );
		$this->assertStringNotContainsString( 'cinnamon', (string) wp_json_encode( $item ) );
		$this->assertFalse( $item['has_blocks'] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertStringContainsString( 'cinnamon', $this->content_item( $post_id, $include )['plaintext'] );
	}

	/**
	 * A post core leaves out gets nothing, and only core's items are added to.
	 *
	 * @return void
	 */
	public function test_unreadable_posts_get_nothing(): void {
		$draft = self::factory()->post->create(
			[
				'post_content' => self::CONTENT,
				'post_status'  => 'draft',
				'post_author'  => self::factory()->user->create( [ 'role' => 'editor' ] ),
			]
		);
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$result = $this->call(
			'core/content-query',
			[
				'where'   => [
					'type' => 'post',
					'ids'  => [ $draft ],
				],
				'include' => [ 'blocks', 'plaintext' ],
			],
			Server::SERVER_ID
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( [], $result['data']['items'] );
		$this->assertStringNotContainsString( 'cinnamon', (string) wp_json_encode( $result ) );
	}

	/**
	 * Privacy mode masks what Albert adds, as it masks View Post.
	 *
	 * @return void
	 */
	public function test_added_output_is_masked(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => '<!-- wp:albert-test/contact {"email":"jane@albert.test","phone":"+31612345678"} /-->' ] );
		update_option( 'albert_privacy_mode', 'strict' );
		ConnectionContext::set( 'client-1' );

		$item = $this->content_item( $post_id, [ 'include' => [ 'blocks' ] ] );

		$attributes = $item['blocks'][0]['attributes'];
		$this->assertNotSame( 'jane@albert.test', $attributes['email'] );
		$this->assertNotSame( '+31612345678', $attributes['phone'] );
	}

	/**
	 * Without `include`, nothing is added and no query runs beyond core's.
	 *
	 * @return void
	 */
	public function test_without_include_nothing_is_added_and_no_query_runs(): void {
		global $wpdb;

		self::factory()->post->create_many( 2, [ 'post_content' => self::CONTENT ] );
		$input = [ 'where' => [ 'type' => 'post' ] ];

		wp_get_ability( 'core/content-query' )->execute( $input );
		$before = $wpdb->num_queries;
		$direct = wp_get_ability( 'core/content-query' )->execute( $input );
		$core   = $wpdb->num_queries - $before;

		$before = $wpdb->num_queries;
		$mcp    = $this->call( 'core/content-query', $input, Server::SERVER_ID );
		$this->assertSame( $core, $wpdb->num_queries - $before );
		$this->assertSame( wp_json_encode( $direct ), wp_json_encode( $mcp['data'] ) );

		$with = $this->call( 'core/content-query', $input + [ 'include' => [ 'blocks' ] ], Server::SERVER_ID );
		foreach ( $with['data']['items'] as $i => $item ) {
			$this->assertSame( $direct['items'][ $i ], array_intersect_key( $item, $direct['items'][ $i ] ), 'Core\'s own fields are untouched.' );
		}
	}

	/**
	 * Terms for a whole page of posts are read in one query, not one per post.
	 *
	 * @return void
	 */
	public function test_terms_are_read_once_for_the_page(): void {
		global $wpdb;

		self::factory()->post->create_many( 5, [ 'post_content' => self::CONTENT ] );
		$input = [
			'where'   => [ 'type' => 'post' ],
			'include' => [ 'terms', 'featured_image' ],
		];

		$this->call( 'core/content-query', $input, Server::SERVER_ID );
		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->call( 'core/content-query', $input, Server::SERVER_ID );
		$with_terms = $wpdb->num_queries - $before;

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->call( 'core/content-query', [ 'where' => [ 'type' => 'post' ] ], Server::SERVER_ID );
		$without = $wpdb->num_queries - $before;

		$this->assertLessThanOrEqual( $without + 3, $with_terms );
	}

	/**
	 * A block window without content to window is refused.
	 *
	 * @return void
	 */
	public function test_a_block_window_needs_content(): void {
		$result = $this->call(
			'core/content-query',
			[
				'where'        => [ 'type' => 'post' ],
				'include'      => [ 'terms' ],
				'block_window' => [],
			],
			Server::SERVER_ID
		);

		$this->assertWPError( $result );
		$this->assertSame( 'content_invalid_filter', $result->get_error_code() );
	}

	/**
	 * An item field core or another plugin already declares is theirs.
	 *
	 * @return void
	 */
	public function test_backs_off_when_core_items_have_the_field(): void {
		$claimed = static function ( array $args, string $name ): array {
			if ( $name === 'core/content-query' ) {
				$args['output_schema']['properties']['items']['items']['properties']['blocks'] = [ 'type' => 'array' ];
			}
			return $args;
		};
		add_filter( 'wp_register_ability_args', $claimed, 10, 2 );
		$this->reregister( 'core/content-query', 'WP_Abilities_Content' );
		remove_filter( 'wp_register_ability_args', $claimed, 10 );

		$post_id = self::factory()->post->create( [ 'post_content' => self::CONTENT ] );
		$item    = $this->content_item( $post_id, [ 'include' => [ 'blocks', 'plaintext' ] ] );

		$this->assertArrayNotHasKey( 'blocks', $item );
		$this->assertArrayHasKey( 'plaintext', $item );
	}

	/**
	 * The one item core returns for a post, with the extra input.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $extra   The extra input.
	 * @param string               $type    The post type.
	 *
	 * @return array<string, mixed>
	 */
	private function content_item( int $post_id, array $extra, string $type = 'post' ): array {
		$result = $this->call(
			'core/content-query',
			[
				'where' => [
					'type' => $type,
					'ids'  => [ $post_id ],
				],
			] + $extra,
			Server::SERVER_ID
		);
		$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
		$this->assertCount( 1, $result['data']['items'] );

		return $result['data']['items'][0];
	}
}
