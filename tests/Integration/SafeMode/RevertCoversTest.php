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
use Albert\SafeMode\Gate;
use Albert\Support\WpCompat;
use Albert\Tests\TestCase;
use Albert\Undo\Journal;
use Albert\Undo\Retention\Registrar;
use Albert\Undo\Retention\RetentionPolicy;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP\MCP\Abilities\ExecuteAbilityAbility;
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
	 * A revision a database cleanup deletes with SQL, which no hook hears,
	 * costs the restore's revert only the content: the title still comes back.
	 *
	 * @return void
	 */
	public function test_a_restore_whose_revision_was_deleted_with_sql_still_reverts_its_title(): void {
		global $wpdb;

		[ $post_id, $old ] = $this->revised_post();

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );
		$change = $this->only_change( 'albert/restore-revision' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cleanup no hook hears.
		$revision = (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision_id FROM %i WHERE change_id = %d AND entity_type = 'post'", Tables::change_items(), $change ) );
		$this->assertGreaterThan( 0, $revision, 'The before content was left to a revision.' );
		$wpdb->delete( $wpdb->posts, [ 'ID' => $revision ] );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$result = $this->revert( $change );
		$parts  = array_column( $result->parts, null, 'key' );

		$this->assertSame( RevertPlan::BACK, $parts['post:post_title']['outcome'] );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
		$this->assertSame( Reason::REVISION_GONE, $parts['post:post_content']['reason'] );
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
	 * A site that switched the change history off keeps 1.6.0's hold on a restore.
	 *
	 * @return void
	 */
	public function test_a_restore_is_held_when_the_change_history_is_switched_off(): void {
		[ $post_id, $old ] = $this->revised_post();
		add_filter( 'albert/changes/enabled', '__return_false' );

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
	 * Content types and shapes a restore may touch, each reverted in full.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string|null, 2: string|null}>
	 */
	public static function provideRestoreShapes(): array {
		return [
			'password-protected post' => [ [ 'post_password' => 'secret' ], null, null ],
			'template'                => [
				[
					'post_type' => 'wp_template',
					'post_name' => 'acme-template',
					'tax_input' => [ 'wp_theme' => [ 'acme' ] ],
				],
				null,
				null,
			],
			'navigation'              => [
				[ 'post_type' => 'wp_navigation' ],
				'<!-- wp:navigation-link {"label":"Old","url":"/old"} /-->',
				'<!-- wp:navigation-link {"label":"New","url":"/new"} /-->',
			],
			'global styles'           => [
				[ 'post_type' => 'wp_global_styles' ],
				'{"version":3,"isGlobalStylesUserThemeJSON":true,"styles":{"color":{"text":"red"}}}',
				'{"version":3,"isGlobalStylesUserThemeJSON":true,"styles":{"color":{"text":"blue"}}}',
			],
		];
	}

	/**
	 * Each shape is restored unheld and reverted in full, verified.
	 *
	 * @dataProvider provideRestoreShapes
	 *
	 * @param array<string, mixed> $args    Extra arguments for the post.
	 * @param string|null          $old     The older content.
	 * @param string|null          $current The current content.
	 * @return void
	 */
	public function test_a_restore_of_each_shape_reverts( array $args, ?string $old, ?string $current ): void {
		[ $post_id, $revision ] = $this->revised_post( $args, $old, $current );
		$before                 = get_post( $post_id );

		$this->call( 'albert/restore-revision', [ 'revision_id' => $revision ] );

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );

		$result = $this->revert( $this->only_change( 'albert/restore-revision' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( array_map( [ RevertPlan::class, 'public_part' ], $result->parts ) ) );
		$this->assertTrue( $result->verified );
		$after = get_post( $post_id );
		$this->assertSame( $before->post_title, $after->post_title );
		$this->assertSame( $before->post_content, $after->post_content );
		$this->assertSame( $before->post_password, $after->post_password );
	}

	/**
	 * Meta core keeps in revisions comes back with the restore, and goes back with the revert.
	 *
	 * @return void
	 */
	public function test_a_restore_of_revisioned_meta_reverts(): void {
		register_post_meta(
			'post',
			'acme_subtitle',
			[
				'single'            => true,
				'type'              => 'string',
				'show_in_rest'      => true,
				'revisions_enabled' => true,
			]
		);

		try {
			[ $post_id, $revision ] = $this->revised_post(
				[],
				null,
				null,
				static fn( int $id, string $which ) => update_post_meta( $id, 'acme_subtitle', $which === 'old' ? 'Old subtitle' : 'New subtitle' )
			);

			$this->call( 'albert/restore-revision', [ 'revision_id' => $revision ] );
			$this->assertSame( 'Old subtitle', get_post_meta( $post_id, 'acme_subtitle', true ), 'Core restored the meta.' );

			$result = $this->revert( $this->only_change( 'albert/restore-revision' ) );

			$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( array_map( [ RevertPlan::class, 'public_part' ], $result->parts ) ) );
			$this->assertTrue( $result->verified );
			$this->assertSame( 'New subtitle', get_post_meta( $post_id, 'acme_subtitle', true ) );
			$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
		} finally {
			unregister_post_meta( 'post', 'acme_subtitle' );
		}
	}

	/**
	 * A featured image survives the restore and the revert.
	 *
	 * @return void
	 */
	public function test_a_restore_keeps_the_featured_image(): void {
		$image                  = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
		[ $post_id, $revision ] = $this->revised_post( [], null, null, static fn( int $id ) => update_post_meta( $id, '_thumbnail_id', $image ) );
		$this->assertSame( $image, get_post_thumbnail_id( $post_id ) );

		$this->call( 'albert/restore-revision', [ 'revision_id' => $revision ] );
		$result = $this->revert( $this->only_change( 'albert/restore-revision' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( array_map( [ RevertPlan::class, 'public_part' ], $result->parts ) ) );
		$this->assertTrue( $result->verified );
		$this->assertSame( $image, get_post_thumbnail_id( $post_id ) );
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
		$post_id            = (int) get_comment( $first )->comment_post_ID;
		$this->assertSame( '2', get_post( $post_id )->comment_count );

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first, $second ],
				'status'      => $status,
			]
		);

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( $stored, get_comment( $first )->comment_approved );
		$this->assertSame( '0', get_post( $post_id )->comment_count );

		$result = $this->revert( $this->only_change( 'albert/moderate-comment' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->parts ) );
		$this->assertTrue( $result->verified );
		$this->assertSame( '1', get_comment( $first )->comment_approved );
		$this->assertSame( '1', get_comment( $second )->comment_approved );
		$this->assertSame( '2', get_post( $post_id )->comment_count );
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
	 * Through the meta-tool, as Albert's server runs it: hold is released and reverts.
	 *
	 * @return void
	 */
	public function test_a_wrapped_hold_runs_and_reverts(): void {
		[ $first ] = $this->approved_comments();

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first ],
				'status'      => 'hold',
			],
			true
		);

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( '0', get_comment( $first )->comment_approved );

		$result = $this->revert( $this->only_change( 'albert/moderate-comment' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( '1', get_comment( $first )->comment_approved );
	}

	/**
	 * Through the meta-tool, approving is still held.
	 *
	 * @return void
	 */
	public function test_a_wrapped_approve_stays_held(): void {
		$comment = self::factory()->comment->create(
			[
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_approved' => '0',
			]
		);

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $comment ],
				'status'      => 'approved',
			],
			true
		);

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( '0', get_comment( $comment )->comment_approved );
	}

	/**
	 * Through the meta-tool, a restore is released and reverts.
	 *
	 * @return void
	 */
	public function test_a_wrapped_restore_runs_and_reverts(): void {
		[ $post_id, $old ] = $this->revised_post();

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ], true );

		$this->assertSame( 0, $this->pending_count(), 'Not held.' );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );

		$result = $this->revert( $this->only_change( 'albert/restore-revision' ) );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * With Akismet active, spam stays held: it reports the comment to its service
	 * as it happens. Hold is still released.
	 *
	 * @return void
	 */
	public function test_spam_stays_held_with_akismet(): void {
		update_option( 'active_plugins', [ 'akismet/akismet.php' ] );
		[ $first, $second ] = $this->approved_comments();

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first ],
				'status'      => 'spam',
			]
		);
		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( '1', get_comment( $first )->comment_approved );

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $second ],
				'status'      => 'hold',
			]
		);
		$this->assertSame( 1, $this->pending_count(), 'Hold is not held.' );
		$this->assertSame( '0', get_comment( $second )->comment_approved );
	}

	/**
	 * The release never depends on how long changes are kept: a registered
	 * retention policy changes nothing about it.
	 *
	 * @return void
	 */
	public function test_the_release_ignores_the_retention_policy(): void {
		$input = [
			'comment_ids' => [ 1 ],
			'status'      => 'hold',
		];
		$this->assertTrue( $this->gate_covers( 'albert/moderate-comment', $input ) );

		$policy = new class() implements RetentionPolicy {

			/**
			 * {@inheritDoc}
			 */
			public function max_age_days(): int {
				return 1;
			}

			/**
			 * {@inheritDoc}
			 */
			public function sessions_per_item(): int {
				return 1;
			}
		};
		$hook   = static fn( Registrar $registrar ) => $registrar->register( $policy );
		add_action( 'albert/undo/register_retention_policy', $hook );
		try {
			$this->assertTrue( $this->gate_covers( 'albert/moderate-comment', $input ) );
		} finally {
			remove_action( 'albert/undo/register_retention_policy', $hook );
		}
	}

	/**
	 * A released moderation stays revertable until three newer conversations
	 * change the same comment; other comments it moderated stay revertable.
	 *
	 * @return void
	 */
	public function test_a_released_moderation_stays_revertable_until_its_comment_changes_three_times(): void {
		[ $first, $second ] = $this->approved_comments();

		$this->call(
			'albert/moderate-comment',
			[
				'comment_ids' => [ $first, $second ],
				'status'      => 'hold',
			]
		);
		$change = $this->only_change( 'albert/moderate-comment' );

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/update-post', $this->user, 'client-other', 'Other' ) );
		wp_update_post(
			[
				'ID'         => self::factory()->post->create(),
				'post_title' => 'Elsewhere',
			]
		);
		Window::close();

		$this->assertSame( [ "comment:{$first}", "comment:{$second}" ], $this->comment_things( $change ), 'Another item changing keeps it.' );

		foreach ( [
			'client-one'   => 'approve',
			'client-two'   => 'hold',
			'client-three' => 'approve',
		] as $client => $status ) {
			$this->assertCount( 2, $this->comment_things( $change ), 'Fewer than three newer conversations keep it.' );

			Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/moderate-comment', $this->user, $client, 'Other' ) );
			wp_set_comment_status( $first, $status );
			Window::close();
		}

		$this->assertSame( [ "comment:{$second}" ], $this->comment_things( $change ) );

		$result = $this->revert( $change );
		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->parts ) );
		$this->assertSame( '1', get_comment( $second )->comment_approved );
	}

	/**
	 * A site can keep a released call held, never release one.
	 *
	 * @return void
	 */
	public function test_the_revert_covers_filter_only_keeps_a_call_held(): void {
		[ $post_id, $old ] = $this->revised_post();
		add_filter( 'albert/safe_mode/revert_covers', '__return_false' );

		$this->call( 'albert/restore-revision', [ 'revision_id' => $old ] );

		$this->assertSame( 1, $this->pending_count() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );

		remove_filter( 'albert/safe_mode/revert_covers', '__return_false' );
		add_filter( 'albert/safe_mode/revert_covers', '__return_true' );
		$this->assertFalse( $this->gate_covers( 'albert/reply-to-comment', [ 'comment_id' => 5 ] ) );
	}

	/**
	 * Only the exact status is released, and the input rules still hold a released call.
	 *
	 * @return void
	 */
	public function test_only_an_exact_status_is_released(): void {
		$this->assertTrue( $this->gate_covers( 'albert/moderate-comment', [ 'status' => 'hold' ] ) );

		foreach ( [ 'Hold', ' hold', [ 'hold' ], null ] as $status ) {
			$this->assertFalse( $this->gate_covers( 'albert/moderate-comment', $status === null ? [] : [ 'status' => $status ] ), wp_json_encode( $status ) );
		}

		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/moderate-comment', $this->user, 'client-acme', 'Acme' ) );
		$gate    = new Gate();
		$ability = wp_get_ability( 'albert/moderate-comment' );
		$this->assertFalse(
			$gate->must_gate(
				$ability,
				[
					'comment_ids' => [ 5 ],
					'status'      => 'spam',
				]
			)
		);
		$this->assertTrue(
			$gate->must_gate(
				$ability,
				[
					'comment_ids' => [ 5 ],
					'status'      => 'spam',
					'option'      => 'siteurl',
				]
			)
		);
	}

	/**
	 * A recording that already failed releases nothing.
	 *
	 * @return void
	 */
	public function test_a_failed_recording_releases_nothing(): void {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'albert/moderate-comment', $this->user, 'client-acme', 'Acme' ) );
		$this->assertTrue( ( new Gate() )->revert_covers( wp_get_ability( 'albert/moderate-comment' ), [ 'status' => 'hold' ] ) );

		// The entry insert fails, so the recorder gives up on this call.
		$fail = static fn( $query ) => is_string( $query ) && str_starts_with( $query, 'INSERT INTO `' . Tables::changes() . '`' ) ? '' : $query;
		add_filter( 'query', $fail, 1 );
		update_option( 'acme_touched', 'yes' );
		remove_filter( 'query', $fail, 1 );

		$this->assertTrue( Window::recorder()->is_failed() );
		$this->assertFalse( ( new Gate() )->revert_covers( wp_get_ability( 'albert/moderate-comment' ), [ 'status' => 'hold' ] ) );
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
	 * @param bool                 $wrapped   Through the adapter's `execute-ability` meta-tool, as Albert's server
	 *                                        exposes abilities, so the gate fires twice.
	 * @return void
	 */
	private function call( string $ability, array $arguments, bool $wrapped = false ): void {
		$tool_ability = $wrapped ? self::execute_ability() : $ability;
		$tool         = McpTool::fromAbility( wp_get_ability( $tool_ability ) );
		$server       = $this->createMock( McpServer::class );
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
					'name'      => str_replace( '/', '-', $tool_ability ),
					'arguments' => $wrapped
						? (object) [
							'ability_name' => $ability,
							'parameters'   => (object) $arguments,
						]
						: (object) $arguments,
				],
			]
		);

		( new ToolsHandler( $server ) )->call_tool( $request, new McpRequestContext( $schema, new \stdClass(), null, 'test' ) );
	}

	/**
	 * The adapter's `execute-ability` meta-tool, registered if the adapter has not.
	 *
	 * @return string Its ability id.
	 */
	private static function execute_ability(): string {
		global $wp_current_filter;

		$id = 'mcp-adapter/execute-ability';
		if ( wp_has_ability( $id ) ) {
			return $id;
		}

		if ( ! wp_has_ability_category( 'mcp-adapter' ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
			$wp_current_filter[] = 'wp_abilities_api_categories_init';
			try {
				wp_register_ability_category(
					'mcp-adapter',
					[
						'label'       => 'MCP Adapter',
						'description' => 'The adapter\'s own abilities.',
					]
				);
			} finally {
				array_pop( $wp_current_filter );
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WP core's own abilities tests use this pattern.
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			ExecuteAbilityAbility::register();
		} finally {
			array_pop( $wp_current_filter );
		}

		return $id;
	}

	/**
	 * Whether the gate releases a call, inside an open recording window.
	 *
	 * @param string               $ability Ability id.
	 * @param array<string, mixed> $input   Its input.
	 * @return bool
	 */
	private function gate_covers( string $ability, array $input ): bool {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, $ability, $this->user, 'client-acme', 'Acme' ) );
		try {
			return ( new Gate() )->revert_covers( wp_get_ability( $ability ), $input );
		} finally {
			Window::close();
		}
	}

	/**
	 * Content titled Pricing with an older revision titled Plans.
	 *
	 * @param array<string, mixed> $args    Extra arguments for the post.
	 * @param string|null          $old     The older content; a paragraph by default.
	 * @param string|null          $current The current content; a paragraph by default.
	 * @param callable|null        $before  Runs before each save, with the post id and `old` or `current`.
	 * @return array{0: int, 1: int} The post and the older revision.
	 */
	private function revised_post( array $args = [], ?string $old = null, ?string $current = null, ?callable $before = null ): array {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Draft' ] + $args );

		if ( $before !== null ) {
			$before( $post_id, 'old' );
		}
		$this->save( $post_id, 'Plans', $old ?? self::paragraph( 'Old' ) );
		$revision = (int) array_key_first( wp_get_post_revisions( $post_id ) );

		if ( $before !== null ) {
			$before( $post_id, 'current' );
		}
		$this->save( $post_id, 'Pricing', $current ?? self::paragraph( 'New' ) );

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
	 * The comments a change still holds records of.
	 *
	 * @param int $change The change.
	 * @return array<int, string> Thing keys, sorted.
	 */
	private function comment_things( int $change ): array {
		$keys = array_values( array_filter( ( new Repository() )->change_things( $change ), static fn( string $key ) => str_starts_with( $key, 'comment:' ) ) );
		sort( $keys );

		return $keys;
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
