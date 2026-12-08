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
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reverter;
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
 * @covers \Albert\Undo\Revert\BlockPlanner::path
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
		remove_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
		parent::tear_down();
	}

	/**
	 * Register a policy that keeps every session, for the tests about
	 * several sessions on one thing: Free keeps only the last.
	 *
	 * @param Registrar $registrar The registrar.
	 *
	 * @return void
	 */
	public function keep_every_session( Registrar $registrar ): void {
		$registrar->register(
			new class() implements RetentionPolicy {

				/**
				 * {@inheritDoc}
				 */
				public function max_age_days(): int {
					return 0;
				}

				/**
				 * {@inheritDoc}
				 */
				public function sessions_per_item(): int {
					return 0;
				}
			}
		);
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
	 * A block line says where its block is in the saved content now, so the
	 * editor can highlight it, also after a person added a block above it.
	 *
	 * @return void
	 */
	public function test_a_block_line_points_at_its_block_now(): void {
		$heading = '<!-- wp:heading --><h2 class="wp-block-heading">Plans</h2><!-- /wp:heading -->';
		$post_id = self::factory()->post->create( [ 'post_content' => $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free.</p><!-- /wp:paragraph -->' ] );
		$after   = $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free, move up later.</p><!-- /wp:paragraph -->';
		$this->record( $post_id, [ 'post_content' => $after ], $this->admin );

		$this->assertSame( [ 1 ], $this->dots( $post_id )[0]['diff'][0]['block']['path'] );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => '<!-- wp:paragraph --><p>New intro.</p><!-- /wp:paragraph -->' . "\n\n" . $after,
			]
		);

		$assistant = array_values( array_filter( $this->dots( $post_id ), static fn( $dot ) => $dot['kind'] === 'assistant' ) )[0];
		$this->assertSame( [ 2 ], $assistant['diff'][0]['block']['path'] );
	}

	/**
	 * A block that is no longer in the content, or that a change only took
	 * out, points nowhere.
	 *
	 * @return void
	 */
	public function test_a_block_that_is_gone_has_no_path(): void {
		$heading = '<!-- wp:heading --><h2 class="wp-block-heading">Plans</h2><!-- /wp:heading -->';
		$post_id = self::factory()->post->create( [ 'post_content' => $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free.</p><!-- /wp:paragraph -->' ] );
		$edited  = $this->record( $post_id, [ 'post_content' => $heading . "\n\n" . '<!-- wp:paragraph --><p>Start free, move up later.</p><!-- /wp:paragraph -->' ], $this->admin );
		$removed = $this->record( $post_id, [ 'post_content' => '<!-- wp:paragraph --><p>Start free, move up later.</p><!-- /wp:paragraph -->' ], $this->admin );

		$this->assertNull( $this->block_path( $post_id, $removed ), 'The heading was only taken out.' );
		$this->assertSame( [ 0 ], $this->block_path( $post_id, $edited ) );

		wp_update_post(
			[
				'ID'           => $post_id,
				'post_content' => '<!-- wp:paragraph --><p>Anna wrote this.</p><!-- /wp:paragraph -->',
			]
		);

		$this->assertNull( $this->block_path( $post_id, $edited ), 'Anna rewrote the paragraph.' );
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
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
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
	 * A revert whose plan moved answers 409 with the fresh plan, scoped like
	 * a preview: another user's later change is only an id and a time.
	 *
	 * @return void
	 */
	public function test_a_moved_plan_hides_another_users_change(): void {
		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Plans',
				'post_excerpt' => 'e0',
			]
		);
		$mine    = $this->record(
			$post_id,
			[
				'post_title'   => 'Pricing',
				'post_excerpt' => 'e1',
			],
			$this->editor
		);

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $this->admin, 'client-admin', 'Admin tool', null, null, null, 'admin secret note' ) );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Secret launch',
			]
		);
		Window::close();

		wp_set_current_user( $this->editor );
		$preview = $this->post( "/albert/v1/changes/{$mine}/revert/preview", [ 'thing' => "post:{$post_id}" ] )->get_data();
		$this->assertNotEmpty( $preview['token'] );

		// The editor's own edit moves the plan.
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_excerpt' => 'mine now',
			]
		);

		$response = $this->post(
			"/albert/v1/changes/{$mine}/revert",
			[
				'thing' => "post:{$post_id}",
				'token' => $preview['token'],
			]
		);

		$this->assertSame( 409, $response->get_status() );
		$plan = $response->get_data()['data']['plan'];
		$this->assertSame( [ 'id', 'at' ], array_keys( $plan['later'][0] ) );
		$this->assertFalse( $plan['can']['revert'] );
		$this->assertSame( 'others_change', $plan['can']['reason'] );
		$encoded = (string) wp_json_encode( $response->get_data() );
		$this->assertStringNotContainsString( 'admin secret note', $encoded );
		$this->assertStringNotContainsString( 'client-admin', $encoded );
	}

	/**
	 * Under Free three newer conversations on a post replace the oldest
	 * one's changes to it: only the newer dots are left, and the older user
	 * no longer sees the post.
	 *
	 * @return void
	 */
	public function test_three_newer_conversations_replace_the_oldest_one(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Team' ] );
		$mine    = $this->record( $post_id, [ 'post_title' => 'Our team' ], $this->editor );
		$theirs  = [];
		foreach ( [ 'chat-1', 'chat-2', 'chat-3' ] as $n => $chat ) {
			$theirs[] = "c:{$this->record( $post_id, [ 'post_title' => 'Our whole team ' . $n ], $this->admin, $chat )}";
			if ( $n === 1 ) {
				$this->assertNotNull( ( new Repository() )->entry( $mine ), 'Two newer conversations: Free still keeps it.' );
			}
		}

		$this->assertSame( $theirs, array_column( array_filter( $this->dots( $post_id ), static fn( $dot ) => $dot['kind'] === 'assistant' ), 'id' ) );
		$this->assertNull( ( new Repository() )->entry( $mine ) );

		wp_set_current_user( $this->editor );
		$this->assertSame( [], $this->get( '/albert/v1/changes' )->get_data()['things'] );
	}

	/**
	 * Once the history is emptied (Site Health's action) there is nothing to
	 * list or revert, and the screen gets what it needs for its empty state.
	 *
	 * @return void
	 */
	public function test_an_emptied_history_lists_nothing(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Team' ] );
		$this->record( $post_id, [ 'post_title' => 'Our team' ], $this->admin );

		( new Repository() )->delete_all();

		$list = $this->get( '/albert/v1/changes' )->get_data();
		$this->assertSame( [], $list['things'] );
		$this->assertSame( 0, $list['not_recorded']['count'] );
		$this->assertSame( 14, $list['not_recorded']['days'] );
		$this->assertSame( 0, $list['retention']['days'] );
		$this->assertNull( $list['retention']['oldest_at'] );
		$this->assertSame( 404, $this->get( '/albert/v1/changes/history', [ 'thing' => "post:{$post_id}" ] )->get_status() );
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
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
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
	 * A revert made on this screen is the person's: not counted as an
	 * assistant's change, and not credited to one.
	 *
	 * @return void
	 */
	public function test_a_persons_revert_is_theirs(): void {
		$post_id  = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change   = $this->record( $post_id, [ 'post_title' => 'Pricing' ], $this->admin, 'chat-1' );
		$reverter = new Reverter();
		$reverter->execute( $reverter->plan( "post:{$post_id}", [ $change ] ), $this->admin );

		$row = $this->get( '/albert/v1/changes' )->get_data()['things'][0];

		$this->assertSame( 1, $row['changes']['assistant'] );
		$this->assertSame( 1, $row['changes']['reverts'] );
		$this->assertSame( 'revert', $row['latest']['kind'] );
		$this->assertSame( 'person', $row['latest']['actor']['type'] );
	}

	/**
	 * A deleted post keeps its name, and its history shows what would come back.
	 *
	 * @return void
	 */
	public function test_a_deleted_post_keeps_its_name(): void {
		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Spring sale',
				'post_content' => 'Ten percent off',
			]
		);
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, 'client-acme', 'Acme' ) );
		wp_delete_post( $post_id, true );
		Window::close();

		$row = $this->get( '/albert/v1/changes' )->get_data()['things'][0];
		$this->assertSame( 'Spring sale', $row['label'] );

		$dot = ( new \Albert\Undo\History() )->for_thing( "post:{$post_id}" )['dots'][0];
		$this->assertContains( 'Spring sale', array_column( $dot['diff'], 'was' ) );
	}

	/**
	 * A conversation longer than one page of the list is read whole.
	 *
	 * @return void
	 */
	public function test_a_long_conversation_is_not_cut_off(): void {
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
		$ids = [];
		for ( $i = 0; $i <= \Albert\Undo\ChangeQuery::MAX_PER_PAGE + 4; $i++ ) {
			$ids[] = $this->record( self::factory()->post->create(), [ 'post_title' => "Changed {$i}" ], $this->admin, 'chat-long' );
		}

		$conversation = ( new \Albert\Undo\History() )->conversation( $ids[0] );

		$this->assertEqualsCanonicalizing( $ids, $conversation['change_ids'] );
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
	 * In Strict mode an administrator on the screen sees the real values:
	 * privacy mode is about what an assistant reads back.
	 *
	 * @return void
	 */
	public function test_an_administrator_sees_real_values_in_strict_mode(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		[ $user_id, $change ] = $this->change_email( $this->admin );

		$history = (string) wp_json_encode( $this->get( '/albert/v1/changes/history', [ 'thing' => "user:{$user_id}" ] )->get_data() );
		$plan    = (string) wp_json_encode( $this->post( "/albert/v1/changes/{$change}/revert/preview", [ 'thing' => "user:{$user_id}" ] )->get_data() );

		$this->assertStringContainsString( 'samuel.t@example.org', $history );
		$this->assertStringContainsString( 'sam.taylor@example.com', $plan );

		delete_option( 'albert_privacy_mode' );
	}

	/**
	 * In Strict mode someone who sees only their own changes gets the values
	 * masked, in the history and in a plan's parts.
	 *
	 * @return void
	 */
	public function test_a_scoped_user_gets_masked_values_in_strict_mode(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		add_filter( 'map_meta_cap', [ $this, 'editors_edit_users' ], 10, 2 );
		[ $user_id, $change ] = $this->change_email( $this->editor );

		wp_set_current_user( $this->editor );

		$history = (string) wp_json_encode( $this->get( '/albert/v1/changes/history', [ 'thing' => "user:{$user_id}" ] )->get_data() );
		$plan    = (string) wp_json_encode( $this->post( "/albert/v1/changes/{$change}/revert/preview", [ 'thing' => "user:{$user_id}" ] )->get_data() );

		remove_filter( 'map_meta_cap', [ $this, 'editors_edit_users' ], 10 );
		delete_option( 'albert_privacy_mode' );

		foreach ( [ $history, $plan ] as $json ) {
			$this->assertStringNotContainsString( 'sam.taylor', $json );
			$this->assertStringNotContainsString( 'samuel.t', $json );
		}
		$this->assertStringContainsString( 'example.org', $history );
		$this->assertStringContainsString( 's***@', $plan, 'The plan was read, its values masked.' );
	}

	/**
	 * The assistant lane is masked for an administrator too.
	 *
	 * @return void
	 */
	public function test_the_assistant_lane_is_masked_for_an_administrator(): void {
		update_option( 'albert_privacy_mode', 'strict' );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'contact_email', 'sales@example.com' );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $this->admin, 'client-acme', 'Acme' ) );
		update_post_meta( $post_id, 'contact_email', 'anna.lee@example.com' );
		$change = (int) Window::close();

		$lane   = ( new Reverter() )->plan_changes( [ $change ], new PlanOptions( false, true, $this->admin, true ) );
		$screen = ( new Reverter() )->plan_changes( [ $change ], new PlanOptions( false, true, $this->admin ) );

		ConnectionContext::set( 'client-acme' );
		$over_mcp = ( new Reverter() )->plan_changes( [ $change ], new PlanOptions( false, true, $this->admin ) );
		ConnectionContext::reset();
		delete_option( 'albert_privacy_mode' );

		$this->assertStringNotContainsString( 'anna.lee', (string) wp_json_encode( $lane->to_array() ) );
		$this->assertStringNotContainsString( 'anna.lee', (string) wp_json_encode( $over_mcp->to_array() ) );
		$this->assertStringContainsString( 'anna.lee@example.com', (string) wp_json_encode( $screen->to_array() ) );
	}

	/**
	 * Lets editors edit users, so a scoped user can preview a user change.
	 *
	 * @param array<int, string> $caps Primitive capabilities.
	 * @param string             $cap  Meta capability.
	 *
	 * @return array<int, string>
	 */
	public function editors_edit_users( array $caps, string $cap ): array {
		return $cap === 'edit_user' ? [ 'edit_posts' ] : $caps;
	}

	/**
	 * Record an assistant changing a user's email address.
	 *
	 * @param int $authorised_by Who authorised the connection.
	 *
	 * @return array{0: int, 1: int} The user and the change.
	 */
	private function change_email( int $authorised_by ): array {
		$user_id = self::factory()->user->create( [ 'user_email' => 'sam.taylor@example.com' ] );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-user', $authorised_by, 'client-acme', 'Acme' ) );
		wp_update_user(
			[
				'ID'         => $user_id,
				'user_email' => 'samuel.t@example.org',
			]
		);

		return [ $user_id, (int) Window::close() ];
	}

	/**
	 * With privacy mode off the values show as stored.
	 *
	 * @return void
	 */
	public function test_values_show_with_privacy_mode_off(): void {
		update_option( 'albert_privacy_mode', 'off' );
		$user_id = self::factory()->user->create( [ 'user_email' => 'sam.taylor@example.com' ] );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-user', $this->admin, 'client-acme', 'Acme' ) );
		wp_update_user(
			[
				'ID'         => $user_id,
				'user_email' => 'samuel.t@example.org',
			]
		);
		Window::close();

		$this->assertStringContainsString( 'samuel.t@example.org', (string) wp_json_encode( $this->get( '/albert/v1/changes/history', [ 'thing' => "user:{$user_id}" ] )->get_data() ) );

		delete_option( 'albert_privacy_mode' );
	}

	/**
	 * A row names only the user's own connections.
	 *
	 * @return void
	 */
	public function test_a_row_names_only_the_users_own_connections(): void {
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
		$post_id = self::factory()->post->create();
		$this->record( $post_id, [ 'post_title' => 'Mine' ], $this->editor, null, 'EditorBot' );
		$this->record( $post_id, [ 'post_excerpt' => 'Theirs' ], $this->admin, null, 'AdminBot' );

		wp_set_current_user( $this->editor );

		$this->assertSame( [ 'EditorBot' ], $this->get( '/albert/v1/changes' )->get_data()['things'][0]['changes']['last_clients'] );
	}

	/**
	 * A preview that reaches another user's later change says when it was,
	 * never who made it or what it wrote.
	 *
	 * @return void
	 */
	public function test_a_scoped_preview_hides_another_users_change(): void {
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
		$post_id = self::factory()->post->create( [ 'post_title' => 'Team' ] );
		$mine    = $this->record( $post_id, [ 'post_title' => 'Our team' ], $this->editor );
		$theirs  = $this->record( $post_id, [ 'post_title' => 'Secret plan' ], $this->admin );

		wp_set_current_user( $this->editor );

		$preview = $this->post(
			"/albert/v1/changes/{$mine}/revert/preview",
			[
				'thing'         => "post:{$post_id}",
				'include_later' => true,
				'render'        => true,
			]
		)->get_data();

		$other = array_values( array_filter( $preview['changes'], static fn( $change ) => $change['id'] === $theirs ) )[0];
		$this->assertSame( [ 'id', 'at' ], array_keys( $other ) );
		$this->assertStringNotContainsString( 'Secret plan', (string) wp_json_encode( $preview ) );
		$this->assertArrayNotHasKey( 'preview', $preview );
	}

	/**
	 * The history pages with a cursor, scoped users included.
	 *
	 * @return void
	 */
	public function test_the_history_pages(): void {
		add_action( 'albert/undo/register_retention_policy', [ $this, 'keep_every_session' ] );
		$post_id = self::factory()->post->create( [ 'post_title' => 'A' ] );
		$first   = $this->record( $post_id, [ 'post_title' => 'B' ], $this->editor );
		$this->record( $post_id, [ 'post_title' => 'C' ], $this->admin );
		$third = $this->record( $post_id, [ 'post_title' => 'D' ], $this->editor );

		wp_set_current_user( $this->editor );

		$page = $this->get(
			'/albert/v1/changes/history',
			[
				'thing' => "post:{$post_id}",
				'limit' => 1,
			]
		)->get_data();
		$this->assertSame( [ "c:{$third}" ], array_column( array_filter( $page['dots'], static fn( $dot ) => $dot['kind'] === 'assistant' ), 'id' ) );
		$this->assertSame( $third, $page['next_before_id'] );

		$next = $this->get(
			'/albert/v1/changes/history',
			[
				'thing'     => "post:{$post_id}",
				'before_id' => $page['next_before_id'],
			]
		)->get_data();
		$this->assertSame( [ "c:{$first}" ], array_values( array_column( array_filter( $next['dots'], static fn( $dot ) => $dot['kind'] === 'assistant' ), 'id' ) ) );
		$this->assertNull( $next['next_before_id'] );
	}

	/**
	 * A change the user may not revert is held, not offered.
	 *
	 * @return void
	 */
	public function test_a_change_the_user_cannot_make_is_held(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$post_id     = self::factory()->post->create(
			[
				'post_title'  => 'Home',
				'post_author' => $this->admin,
			]
		);
		$change      = $this->record( $post_id, [ 'post_title' => 'Welcome' ], $contributor );

		wp_set_current_user( $contributor );

		$dot = array_column( $this->dots( $post_id ), null, 'id' )[ "c:{$change}" ];
		$this->assertSame( 'stays', $dot['revert']['state'] );
		$this->assertSame( 'no_permission', $dot['revert']['reason'] );
		$this->assertFalse( $dot['revert']['permitted'] );
	}

	/**
	 * A block that fails to render leaves the preview standing.
	 *
	 * @return void
	 */
	public function test_a_failing_block_does_not_break_the_preview(): void {
		register_block_type(
			'albert-test/broken',
			[
				'render_callback' => static function (): string {
					throw new \RuntimeException( 'Broken block' );
				},
			]
		);

		$post_id = self::factory()->post->create( [ 'post_content' => '<!-- wp:albert-test/broken /-->' . "\n\n" . '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->' ] );
		$change  = $this->record( $post_id, [ 'post_content' => '<!-- wp:albert-test/broken /-->' . "\n\n" . '<!-- wp:paragraph --><p>After</p><!-- /wp:paragraph -->' ], $this->admin );

		$response = $this->post(
			"/albert/v1/changes/{$change}/revert/preview",
			[
				'thing'  => "post:{$post_id}",
				'render' => true,
			]
		);

		unregister_block_type( 'albert-test/broken' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Before', $response->get_data()['preview']['after']['html'] );
	}

	/**
	 * The `block.path` of a change's first line.
	 *
	 * @param int $post_id   The post.
	 * @param int $change_id The change.
	 *
	 * @return array<int, int>|null
	 */
	private function block_path( int $post_id, int $change_id ): ?array {
		$dot = array_values( array_filter( $this->dots( $post_id ), static fn( $dot ) => ( $dot['change_id'] ?? null ) === $change_id ) )[0];

		return $dot['diff'][0]['block']['path'];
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
	 * @param string               $client  The connection's name.
	 *
	 * @return int The change.
	 */
	private function record( int $post_id, array $fields, int $user_id, ?string $session = null, string $client = 'Acme' ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $user_id, 'client-' . $user_id, $client, null, $session ) );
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
