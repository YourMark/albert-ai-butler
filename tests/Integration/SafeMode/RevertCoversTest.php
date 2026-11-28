<?php
/**
 * Integration tests for the calls safe mode lets through because Revert covers them.
 *
 * Every call goes through the real MCP adapter's `tools/call` handler with safe
 * mode on, so the gate, the journal and the revert are the ones a site runs.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\SafeMode;

use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\MCP\Server;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Support\WpCompat;
use Albert\Tests\TestCase;
use Albert\Undo\Journal;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Window;
use WP\MCP\Core\McpRequestContext;
use WP\MCP\Core\McpServer;
use WP\MCP\Domain\Tools\McpTool;
use WP\MCP\Handlers\Tools\ToolsHandler;
use WP\MCP\Infrastructure\ErrorHandling\NullMcpErrorHandler;
use WP\McpSchema\Record\CallToolRequest;
use WP\McpSchema\Schemas;

/**
 * Restore-revision and moderate-comment: run unheld, recorded, reverted.
 *
 * @covers \Albert\SafeMode\Gate::revert_covers
 */
class RevertCoversTest extends TestCase {

	/**
	 * The administrator the connection runs as.
	 *
	 * @var int
	 */
	private int $user;

	/**
	 * Fresh tables, a connection, safe mode on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! WpCompat::supports_execution_lifecycle() ) {
			$this->markTestSkipped( 'Safe mode needs WordPress 7.1.' );
		}

		Installer::install();

		global $wpdb;
		foreach ( [ Tables::changes(), Tables::change_items(), Tables::pending_actions() ] as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test reset.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}

		$this->user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->user );
		delete_option( 'albert_disabled_abilities' );
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_safe_mode', 'on' );
		ConnectionContext::set( 'client-acme' );

		if ( ! has_filter( 'mcp_adapter_pre_tool_call' ) ) {
			( new Journal() )->register_hooks();
		}
	}

	/**
	 * Close anything left open and forget the connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		ConnectionContext::reset();
		parent::tear_down();
	}

	/**
	 * A restore runs unheld, is recorded, and Revert puts the title and content back.
	 *
	 * @return void
	 */
	public function test_a_restore_runs_and_reverts(): void {
		[ $post_id, $old ] = $this->revised_post();

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );

		$result = $this->revert( $this->only_change( 'albert/restore-revision' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertTrue( $result->verified );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
		$this->assertSame( self::paragraph( 'New' ), get_post( $post_id )->post_content );
	}

	/**
	 * A title a person changed after the restore stays; the content comes back.
	 *
	 * @return void
	 */
	public function test_a_persons_edit_after_a_restore_stays(): void {
		[ $post_id, $old ] = $this->revised_post();

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );
		$change = $this->only_change( 'albert/restore-revision' );

		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna\'s title',
			]
		);

		$result = $this->revert( $change );
		$parts  = array_column( $result->parts, null, 'key' );

		$this->assertSame( RevertPlan::STAYS, $parts['post:post_title']['outcome'] );
		$this->assertSame( Reason::CHANGED_SINCE, $parts['post:post_title']['reason'] );
		$this->assertSame( RevertPlan::BACK, $parts['post:post_content']['outcome'] );
		$this->assertSame( 'Anna\'s title', get_post( $post_id )->post_title );
		$this->assertSame( self::paragraph( 'New' ), get_post( $post_id )->post_content );
	}

	/**
	 * Without the journal's hooks nothing would record the restore, so it is held.
	 *
	 * @return void
	 */
	public function test_a_restore_is_held_when_the_journal_is_off(): void {
		[ $post_id, $old ] = $this->revised_post();
		remove_all_filters( 'mcp_adapter_pre_tool_call' );

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * Without the journal's tables nothing would record the restore, so it is held.
	 *
	 * @return void
	 */
	public function test_a_restore_is_held_when_the_journal_tables_are_missing(): void {
		[ $post_id, $old ] = $this->revised_post();

		// Answers the gate's table check as a site without the table would, without a schema change.
		add_filter(
			'query',
			static fn( $query ) => is_string( $query ) && str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'items' )
				? "SHOW TABLES LIKE 'albert_missing'"
				: $query
		);

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * Hold and spam run unheld, are recorded, and Revert sets the status back.
	 *
	 * @dataProvider provideRevertedStatuses
	 *
	 * @param string $status The status the assistant sets.
	 * @param string $stored What WordPress stores for it.
	 * @return void
	 */
	public function test_a_moderation_runs_and_reverts( string $status, string $stored ): void {
		[ $first, $second ] = $this->approved_comments();

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first, $second ],
				'status'      => $status,
			]
		);

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( $stored, get_comment( $first )->comment_approved );

		$result = $this->revert( $this->only_change( 'albert/moderate-comment' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->parts ) );
		$this->assertTrue( $result->verified );
		$this->assertSame( '1', get_comment( $first )->comment_approved );
		$this->assertSame( '1', get_comment( $second )->comment_approved );
	}

	/**
	 * A person's moderation after the assistant's stays.
	 *
	 * @return void
	 */
	public function test_a_persons_moderation_after_the_assistants_stays(): void {
		[ $first ] = $this->approved_comments();

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first ],
				'status'      => 'hold',
			]
		);
		$change = $this->only_change( 'albert/moderate-comment' );

		wp_spam_comment( $first );

		$result = $this->revert( $change );

		$this->assertSame( RevertPlan::STAYS, $result->outcome() );
		$this->assertSame( 'spam', get_comment( $first )->comment_approved );
	}

	/**
	 * Approving publishes a visitor's text at once, so it stays held, batch or not.
	 *
	 * @return void
	 */
	public function test_approving_stays_held(): void {
		$post_id = self::factory()->post->create();
		$ids     = self::factory()->comment->create_many(
			2,
			[
				'comment_post_ID'  => $post_id,
				'comment_approved' => '0',
			]
		);

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => $ids,
				'status'      => 'approved',
			]
		);

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( '0', get_comment( $ids[0] )->comment_approved );
	}

	/**
	 * The add-on filter can still hold a released call.
	 *
	 * @return void
	 */
	public function test_an_add_on_can_still_hold_a_released_call(): void {
		[ $first ] = $this->approved_comments();
		add_filter( 'albert/safe_mode/should_hold', '__return_true' );

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first ],
				'status'      => 'spam',
			]
		);

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( '1', get_comment( $first )->comment_approved );
	}

	/**
	 * Statuses Revert takes back, and what WordPress stores for each.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provideRevertedStatuses(): array {
		return [
			'hold' => [ 'hold', '0' ],
			'spam' => [ 'spam', 'spam' ],
		];
	}

	/**
	 * Call an ability as an MCP tool, as an assistant does.
	 *
	 * @param string               $ability   Ability id.
	 * @param array<string, mixed> $arguments Its input.
	 * @return void
	 */
	private function call( string $ability, array $arguments ): void {
		$tool   = McpTool::fromAbility( wp_get_ability( $ability ) );
		$server = $this->createMock( McpServer::class );
		$server->method( 'get_server_id' )->willReturn( Server::SERVER_ID );
		$server->method( 'get_mcp_tool' )->willReturn( $tool );
		$server->method( 'get_error_handler' )->willReturn( new NullMcpErrorHandler() );

		$schema  = Schemas::create()->forVersion( Schemas::V2025_11_25 );
		$request = $schema->fromValue(
			CallToolRequest::class,
			(object) [
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => (object) [
					'name'      => str_replace( '/', '-', $ability ),
					'arguments' => (object) $arguments,
				],
			]
		);

		( new ToolsHandler( $server ) )->call_tool( $request, new McpRequestContext( $schema, new \stdClass(), null, 'test' ) );
	}

	/**
	 * A post titled Pricing with an older revision titled Plans.
	 *
	 * @return array{0: int, 1: int} The post and the older revision.
	 */
	private function revised_post(): array {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Draft' ] );
		$this->save( $post_id, 'Plans', self::paragraph( 'Old' ) );
		$revision = (int) array_key_first( wp_get_post_revisions( $post_id ) );
		$this->save( $post_id, 'Pricing', self::paragraph( 'New' ) );

		return [ $post_id, $revision ];
	}

	/**
	 * Save a post's title and content.
	 *
	 * @param int    $post_id The post.
	 * @param string $title   Its title.
	 * @param string $content Its content.
	 * @return void
	 */
	private function save( int $post_id, string $title, string $content ): void {
		wp_update_post(
			wp_slash(
				[
					'ID'           => $post_id,
					'post_title'   => $title,
					'post_content' => $content,
				]
			)
		);
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Its text.
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Two approved comments on a post.
	 *
	 * @return array<int, int>
	 */
	private function approved_comments(): array {
		return self::factory()->comment->create_many(
			2,
			[
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_approved' => '1',
			]
		);
	}

	/**
	 * The one journal entry, which must be the given ability's.
	 *
	 * @param string $ability Ability id.
	 * @return int
	 */
	private function only_change( string $ability ): int {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, ability_name FROM %i', Tables::changes() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
		$this->assertCount( 1, $rows, 'The call was recorded once.' );
		$this->assertSame( $ability, $rows[0]['ability_name'] );

		return (int) $rows[0]['id'];
	}

	/**
	 * Plan and execute a revert of one change.
	 *
	 * @param int $change The change.
	 * @return RevertResult
	 */
	private function revert( int $change ): RevertResult {
		$reverter = new Reverter();
		$plan     = $reverter->plan_changes( [ $change ] );
		$this->assertInstanceOf( RevertPlan::class, $plan, is_wp_error( $plan ) ? $plan->get_error_message() : '' );

		$result = $reverter->execute( $plan, $this->user );
		$this->assertInstanceOf( RevertResult::class, $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * How many calls are waiting for approval.
	 *
	 * @return int
	 */
	private function pending_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Tables::pending_actions() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Assertion read.
	}
}
