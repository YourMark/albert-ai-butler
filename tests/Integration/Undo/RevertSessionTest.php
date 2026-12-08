<?php
/**
 * Integration tests for reverting a session around a person's edit.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;

/**
 * An assistant changes a post, a person edits it, the assistant changes it
 * again in the same session; reverting the session takes out the assistant's
 * parts and keeps the person's. Rivals that replay steps in reverse
 * overwrite the person's edit here.
 *
 * @covers \Albert\Undo\Revert\Reverter
 * @covers \Albert\Undo\Revert\BlockPlanner
 */
class RevertSessionTest extends TestCase {

	/**
	 * The post's paragraphs before anyone changed it.
	 *
	 * @var array<int, string>
	 */
	private const BASE = [ 'One', 'Two', 'Three', 'Four', 'Five', 'Six' ];

	/**
	 * The administrator who edits and reverts.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * The post.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Fresh tables, an administrator and a post of six paragraphs.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::install();
		ConnectionContext::reset();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );

		$this->post_id = self::factory()->post->create(
			[
				'post_title'   => 'Plans',
				'post_excerpt' => 'Old excerpt',
				'post_content' => self::content( ...self::BASE ),
			]
		);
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
	 * Reverting the session brings back both assistant changes and keeps the
	 * block and the field the person edited in between.
	 *
	 * @return void
	 */
	public function test_reverting_the_session_keeps_a_persons_edit_in_between(): void {
		[ $first, $second ] = $this->assistant_person_assistant(
			[ 2 => 'Three by Anna' ],
			[
				0 => 'One by Claude, again',
				1 => 'Two by Claude',
			]
		);

		$result = $this->execute( ( new Reverter() )->plan_changes( [ $first, $second ] ) );

		$this->assert_person_kept( $result );
	}

	/**
	 * The same through "this and later changes" on the first change: the
	 * assistant's later edit of its own block brings that change along, even
	 * with a person's edit to another block in between.
	 *
	 * @return void
	 */
	public function test_reverting_this_and_later_keeps_a_persons_edit_in_between(): void {
		[ $first, $second ] = $this->assistant_person_assistant(
			[ 2 => 'Three by Anna' ],
			[
				0 => 'One by Claude, again',
				1 => 'Two by Claude',
			]
		);

		$alone = ( new Reverter() )->plan( "post:{$this->post_id}", [ $first ] );
		$this->assertContains( Reason::LATER_CHANGE, array_column( $alone->parts, 'reason' ), 'The assistant\'s own later edit of the block is not called someone else\'s.' );
		$this->assertNotContains( Reason::CHANGED_SINCE, array_column( $alone->parts, 'reason' ) );

		$plan = ( new Reverter() )->plan( "post:{$this->post_id}", [ $first ], new PlanOptions( true ) );
		$this->assertInstanceOf( RevertPlan::class, $plan );
		$this->assertSame( [ $second, $first ], $plan->change_ids, 'The later change comes along.' );

		$this->assert_person_kept( $this->execute( $plan ) );
	}

	/**
	 * When the person edited the block the assistant changed, that block
	 * stays with `changed_since` and the rest of the session reverts.
	 *
	 * @return void
	 */
	public function test_a_block_the_person_edited_too_stays_and_the_rest_reverts(): void {
		[ $first, $second ] = $this->assistant_person_assistant(
			[
				0 => 'One by Anna',
				2 => 'Three by Anna',
			],
			[ 1 => 'Two by Claude' ]
		);

		$result = $this->execute( ( new Reverter() )->plan_changes( [ $first, $second ] ) );
		$post   = get_post( $this->post_id );

		$this->assertSame( RevertPlan::PARTIAL, $result->outcome() );
		$this->assertContains( Reason::CHANGED_SINCE, array_column( $result->parts, 'reason' ) );
		$this->assertTrue( $result->verified );
		$this->assertSame( [ 'One by Anna', 'Two', 'Three by Anna', 'Four', 'Five', 'Six' ], self::texts( $post->post_content ) );
		$this->assertSame( 'Plans', $post->post_title, 'The assistant\'s title comes back.' );
		$this->assertSame( 'Anna\'s excerpt', $post->post_excerpt );
	}

	/**
	 * A later assistant change that left the block alone did not change it:
	 * when a person then edits the block, it reads as changed since, and
	 * "this and later changes" does not bring that later change along.
	 *
	 * @return void
	 */
	public function test_a_later_change_elsewhere_is_not_a_later_change_of_the_block(): void {
		$blocks    = self::BASE;
		$blocks[0] = 'One by Claude';
		$first     = $this->record( fn() => $this->set_blocks( $blocks ) );

		$blocks[2] = 'Three by Claude';
		$this->record( fn() => $this->set_blocks( $blocks ) );

		$blocks[0] = 'One by Anna';
		$this->set_blocks( $blocks );

		$plan    = ( new Reverter() )->plan( "post:{$this->post_id}", [ $first ], new PlanOptions( true ) );
		$reasons = array_column( $plan->parts, 'reason' );

		$this->assertContains( Reason::CHANGED_SINCE, $reasons );
		$this->assertNotContains( Reason::LATER_CHANGE, $reasons );
		$this->assertSame( [ $first ], $plan->change_ids, 'The later change elsewhere is not pulled in.' );
	}

	/**
	 * A revert in between is never a later change: it takes changes back.
	 *
	 * @return void
	 */
	public function test_a_revert_in_between_is_not_a_later_change(): void {
		$blocks    = self::BASE;
		$blocks[0] = 'One by Claude';
		$blocks[3] = 'Four by Claude';
		$first     = $this->record( fn() => $this->set_blocks( $blocks ) );

		// A person edits the fourth paragraph, so reverting takes out only the first.
		$blocks[3] = 'Four by Anna';
		$this->set_blocks( $blocks );
		$partial = $this->execute( ( new Reverter() )->plan_changes( [ $first ] ) );
		$this->assertSame( RevertPlan::PARTIAL, $partial->outcome() );

		$plan = ( new Reverter() )->plan( "post:{$this->post_id}", [ $first ], new PlanOptions( true ) );

		$this->assertNotContains( Reason::LATER_CHANGE, array_column( $plan->parts, 'reason' ) );
		$this->assertSame( [], $plan->later );
		$this->assertSame( [ $first ], $plan->change_ids );
	}

	/**
	 * Set the post's paragraphs.
	 *
	 * @param array<int, string> $blocks The paragraphs.
	 *
	 * @return void
	 */
	private function set_blocks( array $blocks ): void {
		wp_update_post(
			wp_slash(
				[
					'ID'           => $this->post_id,
					'post_content' => self::content( ...$blocks ),
				]
			)
		);
	}

	/**
	 * Assistant, person, assistant, all in one session.
	 *
	 * The assistant retitles the post and rewrites the first paragraph; the
	 * person edits the excerpt and some paragraphs; the assistant then
	 * rewrites some paragraphs again.
	 *
	 * @param array<int, string> $person Paragraphs the person rewrites, by position.
	 * @param array<int, string> $again  Paragraphs the assistant then rewrites, by position.
	 *
	 * @return array{0: int, 1: int} The two change ids.
	 */
	private function assistant_person_assistant( array $person, array $again ): array {
		$blocks    = self::BASE;
		$blocks[0] = 'One by Claude';

		$first = $this->record(
			fn() => wp_update_post(
				wp_slash(
					[
						'ID'           => $this->post_id,
						'post_title'   => 'Pricing',
						'post_content' => self::content( ...$blocks ),
					]
				)
			)
		);

		$blocks = array_replace( $blocks, $person );
		wp_update_post(
			wp_slash(
				[
					'ID'           => $this->post_id,
					'post_excerpt' => 'Anna\'s excerpt',
					'post_content' => self::content( ...$blocks ),
				]
			)
		);

		$blocks = array_replace( $blocks, $again );
		$second = $this->record(
			fn() => wp_update_post(
				wp_slash(
					[
						'ID'           => $this->post_id,
						'post_content' => self::content( ...$blocks ),
					]
				)
			)
		);

		$journal = new Repository();
		$this->assertSame( $journal->entry( $first )['run_id'], $journal->entry( $second )['run_id'], 'One session.' );

		return [ $first, $second ];
	}

	/**
	 * Both assistant changes came out and the person's edits stayed.
	 *
	 * @param RevertResult $result The revert.
	 *
	 * @return void
	 */
	private function assert_person_kept( RevertResult $result ): void {
		$post = get_post( $this->post_id );

		$this->assertTrue( $result->verified );
		$this->assertNotContains( RevertPlan::CANNOT, array_column( $result->parts, 'outcome' ) );
		$this->assertContains( RevertPlan::BACK, array_column( $result->parts, 'outcome' ) );
		$this->assertSame( [ 'One', 'Two', 'Three by Anna', 'Four', 'Five', 'Six' ], self::texts( $post->post_content ) );
		$this->assertSame( 'Plans', $post->post_title );
		$this->assertSame( 'Anna\'s excerpt', $post->post_excerpt );
	}

	/**
	 * Record one assistant call on the same connection.
	 *
	 * @param callable $work What it does.
	 *
	 * @return int The change id.
	 */
	private function record( callable $work ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, 'client-acme', 'Acme', null, 'chat-a' ) );
		$work();
		$id = Window::close();
		$this->assertNotNull( $id, 'The call was recorded.' );

		return (int) $id;
	}

	/**
	 * Execute a plan as the administrator.
	 *
	 * @param mixed $plan The plan.
	 *
	 * @return RevertResult
	 */
	private function execute( $plan ): RevertResult {
		$this->assertInstanceOf( RevertPlan::class, $plan, is_wp_error( $plan ) ? $plan->get_error_message() : '' );

		$result = ( new Reverter() )->execute( $plan, $this->admin );
		$this->assertInstanceOf( RevertResult::class, $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * Paragraph blocks as content.
	 *
	 * @param string ...$texts The paragraphs.
	 *
	 * @return string
	 */
	private static function content( string ...$texts ): string {
		return implode( "\n\n", array_map( static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->', $texts ) );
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
