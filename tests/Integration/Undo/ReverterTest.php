<?php
/**
 * Integration tests for the revert engine.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\Database\Tables;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;
use WP_Error;

/**
 * Reverter tests.
 *
 * @covers \Albert\Undo\Revert\Reverter
 * @covers \Albert\Undo\Revert\BlockPlanner
 * @covers \Albert\Undo\Revert\Writer
 */
class ReverterTest extends TestCase {

	/**
	 * The administrator who reverts.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Fresh journal tables and an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Close anything left open.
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
	 * A title an assistant changed comes back, verified, and the revert is
	 * itself a recorded change that says what it took back.
	 *
	 * @return void
	 */
	public function test_a_changed_title_comes_back(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );

		$change = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertTrue( $result->verified );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
		$this->assertNotNull( $result->revert_change_id );

		$entry = ( new \Albert\Undo\Storage\Repository() )->entry( (int) $result->revert_change_id );
		$this->assertSame( WindowContext::SOURCE_REVERT, $entry['source'] );
		$this->assertSame( $change, json_decode( (string) $entry['effects'], true )['reverts'][0]['change_id'] );

		$actor = Reverter::actor( $entry );
		$this->assertSame( 'person', $actor['type'], 'A revert outside a connection is the person\'s, not an assistant\'s.' );
		$this->assertSame( $this->admin, $actor['id'] );
	}

	/**
	 * A field a person changed since stays; the assistant's other field comes back.
	 *
	 * @return void
	 */
	public function test_a_persons_edit_stays(): void {
		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Plans',
				'post_excerpt' => 'Old',
			]
		);

		$change = $this->record(
			static fn() => wp_update_post(
				[
					'ID'           => $post_id,
					'post_title'   => 'Pricing',
					'post_excerpt' => 'New',
				]
			)
		);
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna\'s title',
			]
		);

		$result = $this->revert( "post:{$post_id}", [ $change ] );
		$parts  = array_column( $result->parts, null, 'key' );

		$this->assertSame( RevertPlan::PARTIAL, $result->outcome() );
		$this->assertSame( Reason::CHANGED_SINCE, $parts['post:post_title']['reason'] );
		$this->assertSame( RevertPlan::BACK, $parts['post:post_excerpt']['outcome'] );
		$this->assertSame( 'Anna\'s title', get_post( $post_id )->post_title );
		$this->assertSame( 'Old', get_post( $post_id )->post_excerpt );
	}

	/**
	 * Per block: the assistant's changed paragraph comes back, a block a
	 * person edited since stays, and the person's own added block stays.
	 *
	 * @return void
	 */
	public function test_a_partial_revert_keeps_a_persons_block(): void {
		$one     = self::paragraph( 'One' );
		$two     = self::paragraph( 'Two' );
		$three   = self::paragraph( 'Three' );
		$post_id = self::factory()->post->create( [ 'post_content' => self::content( $one, $two, $three ) ] );

		$change = $this->record( fn() => $this->set_content( $post_id, self::content( self::paragraph( 'One by Claude' ), $two, self::paragraph( 'Three by Claude' ) ) ) );

		// A person edits the assistant's third paragraph and adds a block of their own.
		$this->set_content( $post_id, self::content( self::paragraph( 'One by Claude' ), $two, self::paragraph( 'Three by Anna' ), self::paragraph( 'Anna added this' ) ) );

		$result = $this->revert( "post:{$post_id}", [ $change ] );
		$by     = array_count_values( array_column( $result->parts, 'outcome' ) );

		$this->assertSame( RevertPlan::PARTIAL, $result->outcome() );
		$this->assertSame( 1, $by[ RevertPlan::BACK ] );
		$this->assertSame( 1, $by[ RevertPlan::STAYS ] );
		$this->assertTrue( $result->verified );

		$content = get_post( $post_id )->post_content;
		$this->assertStringContainsString( '<p>One</p>', $content );
		$this->assertStringContainsString( 'Three by Anna', $content );
		$this->assertStringContainsString( 'Anna added this', $content );
		$this->assertStringNotContainsString( 'One by Claude', $content );
	}

	/**
	 * A block the assistant removed goes back after the block before it.
	 *
	 * @return void
	 */
	public function test_a_removed_block_goes_back_after_its_neighbour(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => self::content( self::paragraph( 'A' ), self::paragraph( 'B' ), self::paragraph( 'C' ) ) ] );

		$change = $this->record( fn() => $this->set_content( $post_id, self::content( self::paragraph( 'A' ), self::paragraph( 'C' ) ) ) );
		$this->set_content( $post_id, self::content( self::paragraph( 'Start' ), self::paragraph( 'A' ), self::paragraph( 'C' ) ) );

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( [ 'Start', 'A', 'B', 'C' ], self::texts( get_post( $post_id )->post_content ) );
	}

	/**
	 * Two blocks the assistant removed from one place both go back, in their order.
	 *
	 * @return void
	 */
	public function test_removed_blocks_go_back_in_order(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => self::content( self::paragraph( 'A' ), self::paragraph( 'B' ), self::paragraph( 'C' ), self::paragraph( 'D' ) ) ] );

		$change = $this->record( fn() => $this->set_content( $post_id, self::content( self::paragraph( 'A' ), self::paragraph( 'D' ) ) ) );
		$this->set_content( $post_id, self::content( self::paragraph( 'A' ), self::paragraph( 'D' ), self::paragraph( 'E by Anna' ) ) );

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( [ 'A', 'B', 'C', 'D', 'E by Anna' ], self::texts( get_post( $post_id )->post_content ) );
	}

	/**
	 * When the content was rearranged too much, nothing is written and the
	 * plan says why.
	 *
	 * @return void
	 */
	public function test_rearranged_content_falls_back_to_unmatched(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => self::content( self::paragraph( 'A' ), self::paragraph( 'B' ) ) ] );

		$change = $this->record( fn() => $this->set_content( $post_id, self::content( self::paragraph( 'A2' ), self::paragraph( 'B2' ), self::paragraph( 'C2' ) ) ) );
		$this->set_content( $post_id, self::content( self::paragraph( 'Rewritten by Anna' ) ) );

		$plan = ( new Reverter() )->plan( "post:{$post_id}", [ $change ] );

		$this->assertInstanceOf( RevertPlan::class, $plan );
		$this->assertSame( Reason::BLOCKS_UNMATCHED, $plan->parts[0]['reason'] );
		$this->assertSame( RevertPlan::CANNOT, $plan->outcome() );
	}

	/**
	 * Featured image meta and categories come back.
	 *
	 * @return void
	 */
	public function test_meta_and_terms_come_back(): void {
		$post_id = self::factory()->post->create();
		$old     = self::factory()->category->create();
		$new     = self::factory()->category->create();
		wp_set_post_categories( $post_id, [ $old ] );
		update_post_meta( $post_id, 'acme_color', 'blue' );

		$change = $this->record(
			static function () use ( $post_id, $new ): void {
				update_post_meta( $post_id, 'acme_color', 'red' );
				add_post_meta( $post_id, 'acme_added', 'x' );
				wp_set_post_categories( $post_id, [ $new ] );
			}
		);

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->to_array() ) );
		$this->assertSame( 'blue', get_post_meta( $post_id, 'acme_color', true ) );
		$this->assertSame( '', get_post_meta( $post_id, 'acme_added', true ) );
		$this->assertSame( [ $old ], wp_get_post_categories( $post_id ) );
	}

	/**
	 * A post the assistant created goes to the trash, so the revert can itself be reverted.
	 *
	 * @return void
	 */
	public function test_a_created_post_goes_to_the_trash(): void {
		$post_id = 0;
		$change  = $this->record(
			static function () use ( &$post_id ): void {
				$post_id = (int) wp_insert_post(
					[
						'post_title'  => 'Made by Claude',
						'post_status' => 'publish',
					]
				);
				add_post_meta( $post_id, 'acme_made', 'yes' );
			}
		);

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome(), wp_json_encode( $result->to_array() ) );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
		$this->assertSame( 'yes', get_post_meta( $post_id, 'acme_made', true ), 'Its meta goes to the trash with it.' );
	}

	/**
	 * A post the assistant deleted for good comes back under the same ID.
	 *
	 * @return void
	 */
	public function test_a_deleted_post_comes_back_under_the_same_id(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Keep me' ] );
		update_post_meta( $post_id, 'acme_color', 'blue' );

		$change = $this->record( static fn() => wp_delete_post( $post_id, true ) );
		$this->assertNull( get_post( $post_id ) );

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertTrue( $result->verified, wp_json_encode( $result->to_array() ) );
		$this->assertSame( 'Keep me', get_post( $post_id )->post_title );
		$this->assertSame( 'blue', get_post_meta( $post_id, 'acme_color', true ) );
	}

	/**
	 * A post created by one call and renamed by the next, reverted together:
	 * both writes land, and both are reported back.
	 *
	 * @return void
	 */
	public function test_a_created_then_edited_post_reverts_in_one_go(): void {
		$post_id = 0;
		$created = $this->record(
			static function () use ( &$post_id ): void {
				$post_id = (int) wp_insert_post(
					[
						'post_title'   => 'Made by Claude',
						'post_status'  => 'draft',
						'post_content' => 'Draft',
					]
				);
			}
		);
		$renamed = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Renamed by Claude',
				]
			)
		);

		$reverter = new Reverter();
		$result   = $reverter->execute( $reverter->plan_changes( [ $created, $renamed ] ), $this->admin );

		$this->assertInstanceOf( RevertResult::class, $result );
		$this->assertSame( RevertPlan::BACK, $result->outcome(), (string) wp_json_encode( $result->to_array() ) );
		$this->assertTrue( $result->verified );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
		$this->assertSame( 'Made by Claude', get_post( $post_id )->post_title );
	}

	/**
	 * When the revision holding a post's old content is deleted with SQL, the
	 * content cannot come back, but the title still does.
	 *
	 * @return void
	 */
	public function test_a_lost_revision_costs_only_the_content(): void {
		global $wpdb;

		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Plans',
				'post_content' => self::paragraph( 'One' ),
			]
		);
		$this->set_content( $post_id, self::paragraph( 'Two' ) );

		$change = $this->record(
			static fn() => wp_update_post(
				wp_slash(
					[
						'ID'           => $post_id,
						'post_title'   => 'Pricing',
						'post_content' => self::paragraph( 'Three' ),
					]
				)
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
		$revision = (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision_id FROM %i WHERE change_id = %d AND entity_type = 'post'", Tables::change_items(), $change ) );
		$this->assertGreaterThan( 0, $revision );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cleanup no hook hears.
		$wpdb->delete( $wpdb->posts, [ 'ID' => $revision ] );

		$result = $this->revert( "post:{$post_id}", [ $change ] );
		$parts  = array_column( $result->to_array()['parts'], null, 'key' );

		$this->assertSame( RevertPlan::BACK, $parts['post:post_title']['outcome'] );
		$this->assertSame( RevertPlan::CANNOT, $parts['post:post_content']['outcome'] );
		$this->assertSame( Reason::REVISION_GONE, $parts['post:post_content']['reason'] );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
	}

	/**
	 * A draft's date floats: WordPress fills it with the current second on
	 * every save, the revert's own trash step included. A second that ticked
	 * over since the change must not fail the revert's verification.
	 *
	 * @return void
	 */
	public function test_a_drafts_floating_date_does_not_fail_verification(): void {
		$post_id = 0;
		$created = $this->at_second(
			'2001-01-01 10:00:00',
			function () use ( &$post_id ): int {
				return $this->record(
					static function () use ( &$post_id ): void {
						$post_id = (int) wp_insert_post(
							[
								'post_title'  => 'Made by Claude',
								'post_status' => 'draft',
							]
						);
					}
				);
			}
		);
		$renamed = $this->at_second(
			'2001-01-01 10:00:01',
			fn() => $this->record(
				static fn() => wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Renamed by Claude',
					]
				)
			)
		);

		// Reverted now, years of seconds later.
		$reverter = new Reverter();
		$result   = $reverter->execute( $reverter->plan_changes( [ $created, $renamed ] ), $this->admin );

		$this->assertInstanceOf( RevertResult::class, $result );
		$this->assertTrue( $result->verified, (string) wp_json_encode( $result->to_array() ) );
		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'trash', get_post_status( $post_id ) );
		$this->assertSame( 'Made by Claude', get_post( $post_id )->post_title );
	}

	/**
	 * A deleted post that had a password comes back as a draft: the password
	 * is never kept, so it must not come back public.
	 *
	 * @return void
	 */
	public function test_a_deleted_protected_post_comes_back_as_a_draft(): void {
		$post_id = self::factory()->post->create(
			[
				'post_title'    => 'Members only',
				'post_status'   => 'publish',
				'post_password' => 'door',
			]
		);

		$change = $this->record( static fn() => wp_delete_post( $post_id, true ) );
		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$post = get_post( $post_id );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( '', $post->post_password );
		$this->assertTrue( $result->verified, (string) wp_json_encode( $result->to_array() ) );
		$this->assertNotEmpty( array_filter( array_column( $result->to_array()['parts'], 'detail' ) ) );
	}

	/**
	 * A deleted attachment is not recreated: its file went with it.
	 *
	 * @return void
	 */
	public function test_a_deleted_attachment_is_not_recreated(): void {
		$file          = wp_upload_bits( 'revert-test.txt', null, 'hello' );
		$attachment_id = wp_insert_attachment(
			[
				'post_title'     => 'Notes',
				'post_mime_type' => 'text/plain',
				'post_status'    => 'inherit',
			],
			$file['file']
		);

		$change = $this->record( static fn() => wp_delete_attachment( $attachment_id, true ) );
		$plan   = ( new Reverter() )->plan( "post:{$attachment_id}", [ $change ] );

		$post_part = array_values( array_filter( $plan->parts, static fn( $part ) => $part['key'] === "post:{$attachment_id}" ) );
		$this->assertSame( RevertPlan::CANNOT, $post_part[0]['outcome'] );
		$this->assertSame( \Albert\Undo\Recorder::REASON_FILES, $post_part[0]['reason'] );
		$this->assertNull( get_post( $attachment_id ) );
	}

	/**
	 * A plan that moved between preview and execute is refused, with the fresh plan.
	 *
	 * @return void
	 */
	public function test_a_plan_that_changed_is_refused(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$reverter = new Reverter();
		$plan     = $reverter->plan( "post:{$post_id}", [ $change ] );
		wp_update_post(
			[
				'ID'         => $post_id,
				'post_title' => 'Anna',
			]
		);

		$result = $reverter->execute( $plan, $this->admin );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_changes_plan_changed', $result->get_error_code() );
		$this->assertSame( Reason::CHANGED_SINCE, $result->get_error_data()['plan']['parts'][0]['reason'] );
		$this->assertSame( 'Anna', get_post( $post_id )->post_title );

		$by_token = $reverter->plan_from_token( $plan->token );
		$this->assertSame( 'albert_changes_plan_changed', $by_token->get_error_code(), 'A preview token is checked the same way.' );
	}

	/**
	 * A second revert of the same change while one holds its claim is refused.
	 *
	 * @return void
	 */
	public function test_a_concurrent_revert_is_refused(): void {
		global $wpdb;

		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		// Another request claimed the items a moment ago.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
		$wpdb->update(
			Tables::change_items(),
			[
				'revert_claim'      => 'other',
				'revert_claimed_at' => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'change_id' => $change ]
		);

		$reverter = new Reverter();
		$result   = $reverter->execute( $reverter->plan( "post:{$post_id}", [ $change ] ), $this->admin );

		$this->assertSame( 'albert_changes_busy', $result->get_error_code() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * Reverting twice: the second finds everything already back and writes nothing.
	 *
	 * @return void
	 */
	public function test_a_second_revert_finds_it_already_back(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$this->revert( "post:{$post_id}", [ $change ] );
		$plan = ( new Reverter() )->plan( "post:{$post_id}", [ $change ] );

		$this->assertSame( Reason::ALREADY_BACK, $plan->parts[0]['reason'] );
		$this->assertSame( RevertPlan::STAYS, $plan->outcome() );
	}

	/**
	 * When a step fails, the steps already done are put back.
	 *
	 * @return void
	 */
	public function test_a_failed_step_puts_back_the_steps_already_done(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		update_post_meta( $post_id, 'acme_color', 'blue' );

		$change = $this->record(
			static function () use ( $post_id ): void {
				wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => 'Pricing',
					]
				);
				update_post_meta( $post_id, 'acme_color', 'red' );
			}
		);

		$refuse = static fn( $check, $object_id, $meta_key ) => $meta_key === 'acme_color' ? false : $check;
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		try {
			$result = $this->revert( "post:{$post_id}", [ $change ] );
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
		}

		$this->assertFalse( $result->verified );
		$this->assertNotContains( RevertPlan::BACK, array_column( $result->parts, 'outcome' ) );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title, 'The title written first was put back.' );
		$this->assertSame( 'red', get_post_meta( $post_id, 'acme_color', true ) );
	}

	/**
	 * A part that does not read back as written is named, never called back.
	 *
	 * @return void
	 */
	public function test_verify_names_the_field_that_did_not_come_back(): void {
		$post_id = self::factory()->post->create( [ 'post_excerpt' => 'Old' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'           => $post_id,
					'post_excerpt' => 'New',
				]
			)
		);

		$mangle = static fn( $data ) => array_merge( $data, [ 'post_excerpt' => 'Mangled by a plugin' ] );
		add_filter( 'wp_insert_post_data', $mangle );
		try {
			$result = $this->revert( "post:{$post_id}", [ $change ] );
		} finally {
			remove_filter( 'wp_insert_post_data', $mangle );
		}

		$this->assertFalse( $result->verified );
		$this->assertSame( [ 'post:post_excerpt' ], $result->differences );
		$this->assertSame( Reason::VERIFY_FAILED, $result->parts[0]['reason'] );
	}

	/**
	 * Reverting an older change with a later assistant change on the same
	 * field is offered with it, and both come back newest first.
	 *
	 * @return void
	 */
	public function test_a_later_change_on_the_same_field_comes_with_it(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'One' ] );
		$first   = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Two',
				]
			)
		);
		$second  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Three',
				]
			)
		);

		$alone = ( new Reverter() )->plan( "post:{$post_id}", [ $first ] );
		$this->assertSame( Reason::LATER_CHANGE, $alone->parts[0]['reason'] );
		$this->assertSame( [ $second ], array_column( $alone->later, 'id' ) );

		$reverter = new Reverter();
		$together = $reverter->plan( "post:{$post_id}", [ $first ], new PlanOptions( true ) );
		$this->assertSame( [ $second, $first ], $together->change_ids );

		$result = $reverter->execute( $together, $this->admin );
		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'One', get_post( $post_id )->post_title );
	}

	/**
	 * A later change that left a field as it found it did not change it: a
	 * person's edit of that field is the person's, not the later change's.
	 *
	 * @return void
	 */
	public function test_a_later_change_to_another_field_is_not_blamed(): void {
		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'T0',
				'post_excerpt' => 'e0',
			]
		);
		$first   = $this->record(
			static fn() => wp_update_post(
				[
					'ID'           => $post_id,
					'post_excerpt' => 'e1',
				]
			)
		);
		$this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'T2',
				]
			)
		);
		wp_update_post(
			[
				'ID'           => $post_id,
				'post_excerpt' => 'person',
			]
		);

		$plan = ( new Reverter() )->plan( "post:{$post_id}", [ $first ] );

		$this->assertSame( Reason::CHANGED_SINCE, $plan->parts[0]['reason'] );
		$this->assertSame( [], $plan->later );
	}

	/**
	 * With revisions on, the post as it was just before the revert is saved
	 * as a revision, and the result has nothing to note.
	 *
	 * @return void
	 */
	public function test_a_revert_saves_a_recovery_revision(): void {
		$post_id = self::factory()->post->create( [ 'post_content' => self::content( self::paragraph( 'One' ) ) ] );
		$change  = $this->record( fn() => $this->set_content( $post_id, self::content( self::paragraph( 'One by Claude' ) ) ) );
		$before  = count( wp_get_post_revisions( $post_id ) );

		$result = $this->revert( "post:{$post_id}", [ $change ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( [], $result->notes );
		$this->assertSame( [], $result->to_array()['notes'] );
		$latest = wp_get_post_revisions( $post_id );
		$this->assertGreaterThan( $before, count( $latest ) );
		$this->assertContains( self::content( self::paragraph( 'One by Claude' ) ), array_column( $latest, 'post_content' ), 'The state before the revert is a revision.' );
	}

	/**
	 * With revisions off, recording keeps Albert's own copy of the content,
	 * the revert still works, and the result says there is no recovery revision.
	 *
	 * @return void
	 */
	public function test_with_revisions_off_the_result_says_there_is_no_recovery_revision(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		try {
			$post_id = self::factory()->post->create(
				[
					'post_title'   => 'Plans',
					'post_content' => self::content( self::paragraph( 'One' ) ),
				]
			);
			$change  = $this->record(
				fn() => wp_update_post(
					wp_slash(
						[
							'ID'           => $post_id,
							'post_title'   => 'Pricing',
							'post_content' => self::content( self::paragraph( 'One by Claude' ) ),
						]
					)
				)
			);

			$result = $this->revert( "post:{$post_id}", [ $change ] );
		} finally {
			remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		}

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertTrue( $result->verified );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
		$this->assertSame( [ 'One' ], self::texts( get_post( $post_id )->post_content ) );
		$this->assertSame( [], wp_get_post_revisions( $post_id ) );
		$this->assertSame( [ RevertResult::NO_RECOVERY_REVISION ], array_column( $result->notes, 'code' ) );
		$this->assertSame( 'Revisions are off for this post, so there is no recovery revision.', $result->to_array()['notes'][0]['message'] );
	}

	/**
	 * A revert that failed and was put back has no recovery note: nothing was written.
	 *
	 * @return void
	 */
	public function test_a_put_back_revert_has_no_recovery_note(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );
		$refuse = static fn( $check, $object_id, $meta_key ) => $meta_key === 'acme_color' ? false : $check;
		try {
			$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
			update_post_meta( $post_id, 'acme_color', 'blue' );
			$change = $this->record(
				static function () use ( $post_id ): void {
					wp_update_post(
						[
							'ID'         => $post_id,
							'post_title' => 'Pricing',
						]
					);
					update_post_meta( $post_id, 'acme_color', 'red' );
				}
			);

			add_filter( 'update_post_metadata', $refuse, 10, 3 );
			$result = $this->revert( "post:{$post_id}", [ $change ] );
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
			remove_filter( 'wp_revisions_to_keep', '__return_zero' );
		}

		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
		$this->assertSame( [], $result->notes );
	}

	/**
	 * Someone who could not edit the post cannot revert it.
	 *
	 * @return void
	 */
	public function test_reverting_needs_the_right_to_change_it(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );

		$reverter = new Reverter();
		$plan     = $reverter->plan( "post:{$post_id}", [ $change ] );

		$this->assertFalse( $plan->can['revert'] );
		$this->assertSame( 'albert_changes_forbidden', $reverter->execute( $plan, $subscriber )->get_error_code() );
	}

	/**
	 * A plan made for one user does not let another run it.
	 *
	 * @return void
	 */
	public function test_a_plan_is_checked_again_for_who_runs_it(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$change  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);

		$reverter = new Reverter();
		$plan     = $reverter->plan( "post:{$post_id}", [ $change ] );
		$this->assertTrue( $plan->can['revert'] );

		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$result     = $reverter->execute( $plan, $subscriber );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'albert_changes_forbidden', $result->get_error_code() );
		$this->assertSame( 'Pricing', get_post( $post_id )->post_title );
	}

	/**
	 * Record one assistant call.
	 *
	 * @param callable $work What it does.
	 *
	 * @return int The change id.
	 */
	private function record( callable $work ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, 'client-acme', 'Acme' ) );
		$work();
		$id = Window::close();
		$this->assertNotNull( $id, 'The call was recorded.' );

		return (int) $id;
	}

	/**
	 * Plan and execute.
	 *
	 * @param string          $thing The thing.
	 * @param array<int, int> $ids   The changes.
	 *
	 * @return RevertResult
	 */
	private function revert( string $thing, array $ids ): RevertResult {
		$reverter = new Reverter();
		$plan     = $reverter->plan( $thing, $ids );
		$this->assertInstanceOf( RevertPlan::class, $plan, is_wp_error( $plan ) ? $plan->get_error_message() : '' );

		$result = $reverter->execute( $plan, $this->admin );
		$this->assertInstanceOf( RevertResult::class, $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Run something while every save of a draft with a floating date gets
	 * this date, as WordPress fills it with the current second.
	 *
	 * @param string   $date The local date a save writes.
	 * @param callable $run  What to run.
	 *
	 * @return mixed What it returned.
	 */
	private function at_second( string $date, callable $run ) {
		$fill = static function ( array $data ) use ( $date ): array {
			if ( $data['post_status'] === 'draft' && $data['post_date_gmt'] === '0000-00-00 00:00:00' ) {
				$data['post_date'] = $date;
			}
			return $data;
		};

		add_filter( 'wp_insert_post_data', $fill );
		try {
			return $run();
		} finally {
			remove_filter( 'wp_insert_post_data', $fill );
		}
	}

	/**
	 * Set a post's content.
	 *
	 * @param int    $post_id The post.
	 * @param string $content The content.
	 *
	 * @return void
	 */
	private function set_content( int $post_id, string $content ): void {
		wp_update_post(
			wp_slash(
				[
					'ID'           => $post_id,
					'post_content' => $content,
				]
			)
		);
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $text Its text.
	 *
	 * @return string
	 */
	private static function paragraph( string $text ): string {
		return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
	}

	/**
	 * Blocks as content.
	 *
	 * @param string ...$blocks The blocks.
	 *
	 * @return string
	 */
	private static function content( string ...$blocks ): string {
		return implode( "\n\n", $blocks );
	}

	/**
	 * The paragraph texts of some content, in order.
	 *
	 * @param string $content The content.
	 *
	 * @return array<int, string>
	 */
	private static function texts( string $content ): array {
		preg_match_all( '#<p>(.*?)</p>#', $content, $found );

		return $found[1];
	}
}
