<?php
/**
 * Integration tests for reverting under Free's retention rule.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Revert\PlanOptions;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Revert\RevertResult;
use Albert\Undo\Storage\Repository;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;

/**
 * The last three sessions per item, end to end: recorded, superseded, reverted.
 *
 * @covers \Albert\Undo\Revert\Reverter
 * @covers \Albert\Undo\Storage\Repository::drop_superseded_by
 */
class RevertRetentionTest extends TestCase {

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
	 * Reverting one change does not count as a newer session: the rest of
	 * the session's changes to that post stay revertable.
	 *
	 * @return void
	 */
	public function test_reverting_one_change_keeps_the_rest_of_its_session(): void {
		$post_id  = self::factory()->post->create( [ 'post_title' => 'Plans' ] );
		$title    = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Pricing',
				]
			)
		);
		$subtitle = $this->record( static fn() => update_post_meta( $post_id, 'subtitle', 'New' ) );

		$this->revert( "post:{$post_id}", [ $title ] );

		$result = $this->revert( "post:{$post_id}", [ $subtitle ] );

		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'Plans', get_post( $post_id )->post_title );
		$this->assertSame( '', get_post_meta( $post_id, 'subtitle', true ) );
	}

	/**
	 * Three newer sessions on the same post take over: the oldest session's
	 * changes to it are gone, its changes elsewhere stay, and the newest one
	 * reverts with its own chain intact.
	 *
	 * @return void
	 */
	public function test_three_newer_sessions_take_over_an_item(): void {
		$post_id = self::factory()->post->create( [ 'post_title' => 'One' ] );
		$other   = self::factory()->post->create( [ 'post_title' => 'Elsewhere' ] );
		$older   = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Two',
				]
			),
			'client-a'
		);
		$kept    = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $other,
					'post_title' => 'Moved',
				]
			),
			'client-a'
		);
		foreach ( [
			'client-b' => 'Three',
			'client-c' => 'Four',
		] as $client => $title ) {
			$this->record(
				static fn() => wp_update_post(
					[
						'ID'         => $post_id,
						'post_title' => $title,
					]
				),
				$client
			);
		}

		$journal = new Repository();
		$this->assertNotNull( $journal->entry( $older ), 'Two newer sessions: Free still keeps it.' );

		$first  = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Five',
				]
			),
			'client-d'
		);
		$second = $this->record(
			static fn() => wp_update_post(
				[
					'ID'         => $post_id,
					'post_title' => 'Six',
				]
			),
			'client-d'
		);

		$this->assertNull( $journal->entry( $older ) );
		$this->assertNotNull( $journal->entry( $kept ) );

		$reverter = new Reverter();
		$plan     = $reverter->plan( "post:{$post_id}", [ $first ], new PlanOptions( true ) );
		$this->assertSame( [ $second, $first ], $plan->change_ids );

		$result = $reverter->execute( $plan, $this->admin );
		$this->assertSame( RevertPlan::BACK, $result->outcome() );
		$this->assertSame( 'Four', get_post( $post_id )->post_title, 'Back to how the newest session found it.' );

		$this->assertSame( RevertPlan::BACK, $this->revert( "post:{$other}", [ $kept ] )->outcome() );
	}

	/**
	 * Record one assistant call.
	 *
	 * @param callable $work      What it does.
	 * @param string   $client_id The connection; another one is another session.
	 *
	 * @return int The change id.
	 */
	private function record( callable $work, string $client_id = 'client-acme' ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, $client_id, 'Acme' ) );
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
}
