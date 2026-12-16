<?php
/**
 * Unit tests for where an attention item is shown.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Admin\Dashboard;

use Albert\Admin\Dashboard\NotificationSet;
use Albert\Admin\Dashboard\Placement;
use PHPUnit\Framework\TestCase;

/**
 * Placement, the cross and the bell built on them.
 *
 * @covers \Albert\Admin\Dashboard\Placement
 * @covers \Albert\Admin\Dashboard\NotificationSet
 */
class PlacementTest extends TestCase {

	/**
	 * Only a problem that says it blocks connections reaches the status card.
	 *
	 * @return void
	 */
	public function test_status_needs_danger_and_the_flag(): void {
		$this->assertSame( Placement::STATUS, Placement::of( $this->item( 'x', 'danger', [ 'blocks_connections' => true ] ) ) );
		$this->assertSame( Placement::ATTENTION, Placement::of( $this->item( 'x', 'danger' ) ), 'A problem without the flag stays in the card.' );
		$this->assertSame( Placement::ATTENTION, Placement::of( $this->item( 'x', 'warning', [ 'blocks_connections' => true ] ) ), 'The flag alone does not make a problem.' );
	}

	/**
	 * Any tone but danger is a warning, so 1.6.0's info items and items with no tone still show.
	 *
	 * @return void
	 */
	public function test_other_tones_are_warnings(): void {
		foreach ( [ [ 'tone' => 'info' ], [ 'tone' => 'bananas' ], [] ] as $item ) {
			$this->assertSame( Placement::ATTENTION, Placement::of( $item + [ 'blocks_connections' => true ] ) );
			$this->assertSame( 'attention', Placement::level( $item ) );
			$this->assertTrue( Placement::is_dismissible( $item + [ 'dismissible' => true ] ) );
		}
	}

	/**
	 * The level modifier the markup carries.
	 *
	 * @return void
	 */
	public function test_level(): void {
		$this->assertSame( 'urgent', Placement::level( [ 'tone' => 'danger' ] ) );
		$this->assertSame( 'attention', Placement::level( [ 'tone' => 'warning' ] ) );
	}

	/**
	 * Only an item that declares `dismissible` has a cross.
	 *
	 * @return void
	 */
	public function test_only_an_item_that_asks_can_be_dismissed(): void {
		$this->assertTrue( Placement::is_dismissible( $this->item( 'x', 'warning', [ 'dismissible' => true ] ) ) );
		$this->assertFalse( Placement::is_dismissible( $this->item( 'x', 'warning' ) ), 'A warning opts in.' );
		$this->assertFalse( Placement::is_dismissible( $this->item( 'x', 'danger' ) ), 'A problem opts in too.' );
		$this->assertTrue( Placement::is_dismissible( $this->item( 'x', 'danger', [ 'dismissible' => true ] ) ), 'As in 1.6.0, for an add-on that asks.' );
	}

	/**
	 * Problems lead the attention group in arrival order; an info item joins the warnings.
	 *
	 * @return void
	 */
	public function test_grouping_and_order(): void {
		$set = NotificationSet::from_items(
			[
				$this->item( 'w1', 'warning' ),
				$this->item( 'd1', 'danger' ),
				$this->item( 'w2', 'warning' ),
				$this->item( 's1', 'danger', [ 'blocks_connections' => true ] ),
				$this->item( 'n1', 'info' ),
				$this->item( 'd2', 'danger' ),
			]
		);

		$this->assertSame( [ 's1' ], array_column( $set->status, 'id' ) );
		$this->assertSame( [ 'd1', 'd2', 'w1', 'w2', 'n1' ], array_column( $set->attention, 'id' ) );
		$this->assertSame( [ 's1', 'd1', 'd2', 'w1', 'w2', 'n1' ], array_column( $set->items(), 'id' ), 'The panel: connection problems first.' );
	}

	/**
	 * At least one problem: the problem badge, counting problems and warnings.
	 *
	 * @return void
	 */
	public function test_bell_with_a_problem(): void {
		$set = NotificationSet::from_items(
			[
				$this->item( 's1', 'danger', [ 'blocks_connections' => true ] ),
				$this->item( 'w1', 'warning' ),
				$this->item( 'w2', 'warning' ),
			]
		);

		$this->assertSame( NotificationSet::BELL_PROBLEM, $set->bell_state() );
		$this->assertSame( 3, $set->bell_count(), 'A connection problem counts.' );
		$this->assertSame( 1, $set->problem_count() );
		$this->assertSame( 2, $set->warning_count() );
	}

	/**
	 * Warnings only: the warning badge.
	 *
	 * @return void
	 */
	public function test_bell_with_warnings_only(): void {
		$set = NotificationSet::from_items( [ $this->item( 'w1', 'warning' ) ] );

		$this->assertSame( NotificationSet::BELL_WARNING, $set->bell_state() );
		$this->assertSame( 1, $set->bell_count() );
	}

	/**
	 * Nothing: no badge.
	 *
	 * @return void
	 */
	public function test_bell_with_nothing(): void {
		$set = NotificationSet::from_items( [] );

		$this->assertSame( NotificationSet::BELL_NONE, $set->bell_state() );
		$this->assertSame( 0, $set->bell_count() );
	}

	/**
	 * A minimal item.
	 *
	 * @param string               $id    Id.
	 * @param string               $tone  Tone.
	 * @param array<string, mixed> $extra More keys.
	 *
	 * @return array<string, mixed>
	 */
	private function item( string $id, string $tone, array $extra = [] ): array {
		return array_merge(
			[
				'id'    => $id,
				'tone'  => $tone,
				'title' => $id,
			],
			$extra
		);
	}
}
