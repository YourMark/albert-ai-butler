<?php
/**
 * Integration tests for what the Changes screen reads beyond the list.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_REST_Request;

/**
 * Scoping, before and after text, live revert state, conversations,
 * the rendered preview and calls that were not recorded.
 *
 * @covers \Albert\Admin\Rest\ChangesController
 * @covers \Albert\Undo\History
 * @covers \Albert\Undo\Revert\BlockPlanner::diff
 */
class ChangesScreenApiTest extends TestCase {

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * An editor who may reach the screen.
	 *
	 * @var int
	 */
	private int $editor;

	/**
	 * Fresh tables, signed in as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		$this->admin  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->editor = self::factory()->user->create( [ 'role' => 'editor' ] );
		wp_set_current_user( $this->admin );
		add_filter( 'albert/changes/view_capability', [ $this, 'edit_posts' ] );
	}

	/**
	 * Close anything left open.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		remove_filter( 'albert/changes/view_capability', [ $this, 'edit_posts' ] );
		parent::tear_down();
	}

	/**
	 * Lets editors reach the screen, as `albert_connect` does for allowed users.
	 *
	 * @return string
	 */
	public function edit_posts(): string {
		return 'edit_posts';
	}

	/**
	 * Someone who is not an administrator sees only their own connections' changes.
	 *
	 * @return void
	 */
	public function test_an_editor_sees_only_their_own_changes(): void {
		$mine   = self::factory()->post->create( [ 'post_title' => 'Team' ] );
		$theirs = self::factory()->post->create( [ 'post_title' => 'About' ] );
		$this->record( $mine, [ 'post_title' => 'Our team' ], $this->editor );
		$other = $this->record( $theirs, [ 'post_title' => 'About us' ], $this->admin );

		wp_set_current_user( $this->editor );

		$list = $this->get( '/albert/v1/changes' )->get_data();
		$this->assertSame( [ "post:{$mine}" ], array_column( $list['things'], 'key' ) );
		$this->assertFalse( $list['viewer']['sees_all'] );
		$this->assertSame( 404, $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$theirs}" ] )->get_status() );
		$this->assertSame( 404, $this->post( "/albert/v1/changes/{$other}/revert/preview", [ 'thing' => "post:{$theirs}" ] )->get_status() );
	}

	/**
	 * An administrator sees everyone's.
	 *
	 * @return void
	 */
	public function test_an_administrator_sees_every_connection(): void {
		$one = self::factory()->post->create();
		$two = self::factory()->post->create();
		$this->record( $one, [ 'post_title' => 'One' ], $this->editor );
		$this->record( $two, [ 'post_title' => 'Two' ], $this->admin );

		$this->assertCount( 2, $this->get( '/albert/v1/changes' )->get_data()['things'] );
	}

	/**
	 * A dot carries the field's text before and after the change, and a list
	 * row says what its latest change did.
	 *
	 * @return void
	 */
	public function test_a_dot_shows_before_and_after(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans and prices' ] );
		$this->record( $post_id, [ 'post_title' => 'Plans and pricing' ], $this->admin );

		$dot = $this->dots( $post_id )[0];
		$this->assertSame( 'Title', $dot['diff'][0]['label'] );
		$this->assertSame( 'Plans and prices', $dot['diff'][0]['was'] );
		$this->assertSame( 'Plans and pricing', $dot['diff'][0]['now'] );
		$this->assertSame( 'albert/update-post', $dot['ability'] );

		$row = $this->get( '/albert/v1/changes' )->get_data()['things'][0];
		$this->assertSame( 'Changed the title', $row['latest']['label'] );
		$this->assertSame( 'revertable', $row['latest']['revert']['state'] );
	}

	/**
	 * A block change is labelled by its block and shows its text before and after.
	 *
	 * @return void
	 */
	public function test_a_block_change_is_shown_per_block(): void {
		$heading = '<!-- wp:heading --><h2 class="wp-block-heading">Plans</h2><!-- /wp:heading -->';
		$post_id = self::factory()->post->create( [ 'post_content' => $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free and upgrade later.</p><!-- /wp:paragraph -->' ] );
		$this->record( $post_id, [ 'post_content' => $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free, move up when you add people.</p><!-- /wp:paragraph -->' ], $this->admin );

		$dot = $this->dots( $post_id )[0];
		$this->assertStringStartsWith( 'Changed the Paragraph block “Start free', $dot['label'] );
		$this->assertCount( 1, $dot['diff'] );
		$this->assertSame( 'Start free and upgrade later.', $dot['diff'][0]['was'] );
		$this->assertSame( 'Start free, move up when you add people.', $dot['diff'][0]['now'] );
	}

	/**
	 * A part a person changed since shows as changed since, with the reason.
	 *
	 * @return void
	 */
	public function test_a_change_edited_since_stays(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$this->record( $post_id, [ 'post_title' => 'Pricing' ], $this->admin );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna',
			]
		);

		$assistant = array_values( array_filter( $this->dots( $post_id ), static fn( $dot ) => $dot['kind'] === 'assistant' ) )[0];
		$this->assertSame( 'stays', $assistant['revert']['state'] );
		$this->assertSame( 'changed_since', $assistant['revert']['reason'] );
		$this->assertNotEmpty( $assistant['revert']['message'] );
	}

	/**
	 * A later assistant change on the same part makes the earlier one
	 * revertable together with it.
	 *
	 * @return void
	 */
	public function test_a_later_change_is_offered_with_it(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'One' ] );
		$first   = $this->record( $post_id, [ 'post_title' => 'Two' ], $this->admin );
		$this->record( $post_id, [ 'post_title' => 'Three' ], $this->admin );

		$dots = array_column( $this->dots( $post_id ), null, 'id' );
		$this->assertSame( 'revertable', $dots[ "c:{$first}" ]['revert']['state'] );
		$this->assertSame( 1, $dots[ "c:{$first}" ]['revert']['later_count'] );
	}

	/**
	 * When the later change is another user's, someone who sees only their
	 * own cannot revert theirs.
	 *
	 * @return void
	 */
	public function test_another_users_later_change_blocks_an_editor(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Team' ] );
		$mine    = $this->record( $post_id, [ 'post_title' => 'Our team' ], $this->editor );
		$this->record( $post_id, [ 'post_title' => 'Our whole team' ], $this->admin );

		wp_set_current_user( $this->editor );

		$dots = array_column( $this->dots( $post_id ), null, 'id' );
		$this->assertSame( 'stays', $dots[ "c:{$mine}" ]['revert']['state'] );
		$this->assertSame( 'others_change', $dots[ "c:{$mine}" ]['revert']['reason'] );

		$preview = $this->post(
			"/albert/v1/changes/{$mine}/revert/preview",
			[
				'thing'         => "post:{$post_id}",
				'include_later' => true,
			]
		)->get_data();
		$this->assertFalse( $preview['can']['revert'] );
		$this->assertSame( 'others_change', $preview['can']['reason'] );
	}

	/**
	 * The rendered preview shows the page now and after reverting.
	 *
	 * @return void
	 */
	public function test_the_preview_renders_the_page(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->' ] );
		$change  = $this->record( $post_id, [ 'post_content' => '<!-- wp:paragraph --><p>After<script>x()</script></p><!-- /wp:paragraph -->' ], $this->admin );

		$preview = $this->post(
			"/albert/v1/changes/{$change}/revert/preview",
			[
				'thing'  => "post:{$post_id}",
				'render' => true,
			]
		)->get_data()['preview'];

		$this->assertStringContainsString( 'After', $preview['now']['html'] );
		$this->assertStringNotContainsString( '<script', $preview['now']['html'] );
		$this->assertStringContainsString( 'Before', $preview['after']['html'] );
	}

	/**
	 * A conversation lists its changes with how many can come back, and
	 * reverts as one after its preview.
	 *
	 * @return void
	 */
	public function test_a_conversation_reverts_together(): void {
		$one = self::factory()->post->create( [ 'post_title' => 'One' ] );
		$two = self::factory()->post->create( [ 'post_title' => 'Two' ] );
		$a   = $this->record( $one, [ 'post_title' => 'One changed' ], $this->admin, 'chat-1' );
		$this->record( $two, [ 'post_title' => 'Two changed' ], $this->admin, 'chat-1' );
		$this->record( $two, [ 'post_content' => 'Elsewhere' ], $this->admin, 'chat-2' );

		$conversation = $this->get( '/albert/v1/changes/conversation', [ 'change' => $a ] )->get_data();
		$this->assertCount( 2, $conversation['changes'] );
		$this->assertSame( 2, $conversation['coverage']['back'] );
		$this->assertSame( 'One changed', $conversation['changes'][1]['thing']['label'] );

		$preview = $this->post( '/albert/v1/changes/conversation/revert/preview', [ 'change' => $a ] )->get_data();
		$result  = $this->post(
			'/albert/v1/changes/conversation/revert',
			[
				'change' => $a,
				'token'  => $preview['token'],
			]
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'One', get_post( $one )->post_title );
		$this->assertSame( 'Two', get_post( $two )->post_title );
		$this->assertSame( 'Elsewhere', get_post( $two )->post_content );
	}

	/**
	 * A token from one conversation does not revert another.
	 *
	 * @return void
	 */
	public function test_a_conversation_token_is_bound_to_it(): void {
		$one   = self::factory()->post->create();
		$two   = self::factory()->post->create();
		$a     = $this->record( $one, [ 'post_title' => 'A' ], $this->admin, 'chat-1' );
		$b     = $this->record( $two, [ 'post_title' => 'B' ], $this->admin, 'chat-2' );
		$token = $this->post( '/albert/v1/changes/conversation/revert/preview', [ 'change' => $a ] )->get_data()['token'];

		$result = $this->post(
			'/albert/v1/changes/conversation/revert',
			[
				'change' => $b,
				'token'  => $token,
			]
		);

		$this->assertSame( 400, $result->get_status() );
	}

	/**
	 * A call the journal could not record is listed with its reason.
	 *
	 * @return void
	 */
	public function test_a_call_not_recorded_is_listed(): void {
		( new Repository() )->not_recorded( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $this->admin, 'client-acme', 'Acme' ) );

		$list = $this->get( '/albert/v1/changes' )->get_data();

		$this->assertSame( 1, $list['not_recorded']['count'] );
		$this->assertSame( 'record_failed', $list['not_recorded']['rows'][0]['reason'] );
		$this->assertNotEmpty( $list['not_recorded']['rows'][0]['message'] );
	}

	/**
	 * A revert of a create says the post is in the trash.
	 *
	 * @return void
	 */
	public function test_reverting_a_create_moves_it_to_the_trash(): void {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/create-post', $this->admin, 'client-acme', 'Acme' ) );
		$post_id = self::factory()->post->create( [ 'post_title' => 'Summer offer' ] );
		$change  = (int) Window::close();

		$token  = $this->post( "/albert/v1/changes/{$change}/revert/preview", [ 'thing' => "post:{$post_id}" ] )->get_data()['token'];
		$result = $this->post(
			"/albert/v1/changes/{$change}/revert",
			[
				'thing' => "post:{$post_id}",
				'token' => $token,
			]
		)->get_data();

		$this->assertSame( [ "post:{$post_id}" ], $result['trashed'] );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
	}

	/**
	 * The dots of a post's history.
	 *
	 * @param int $post_id The post.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function dots( int $post_id ): array {
		return $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$post_id}" ] )->get_data()['dots'];
	}

	/**
	 * Record an assistant changing a post.
	 *
	 * @param int                  $post_id The post.
	 * @param array<string, mixed> $fields  Fields to write.
	 * @param int                  $user_id Who authorised the connection.
	 * @param string|null          $session The MCP session.
	 *
	 * @return int The change.
	 */
	private function record( int $post_id, array $fields, int $user_id, ?string $session = null ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $user_id, 'client-' . $user_id, 'Acme', null, $session ) );
		wp_update_post( [ 'ID' => $post_id ] + $fields );

		return (int) Window::close();
	}

	/**
	 * A GET request.
	 *
	 * @param string               $route  The route.
	 * @param array<string, mixed> $params Query parameters.
	 *
	 * @return \WP_REST_Response
	 */
	private function get( string $route, array $params = [] ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * A POST request.
	 *
	 * @param string               $route The route.
	 * @param array<string, mixed> $body  Body parameters.
	 *
	 * @return \WP_REST_Response
	 */
	private function post( string $route, array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}
}
