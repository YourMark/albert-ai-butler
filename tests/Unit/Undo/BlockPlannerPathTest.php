<?php
/**
 * Unit tests for pointing the editor at a changed block.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Undo;

use Albert\Undo\Revert\BlockPlanner;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/wp-function-stubs.php';

/**
 * BlockPlanner::path() tests.
 *
 * @covers \Albert\Undo\Revert\BlockPlanner::path
 */
class BlockPlannerPathTest extends TestCase {

	/**
	 * A block found once is pointed at.
	 *
	 * @return void
	 */
	public function test_a_unique_block_is_pointed_at(): void {
		$this->assertSame( [ 1 ], BlockPlanner::path( 'block#bbb', [ 'aaa', 'bbb', 'ccc' ] ) );
	}

	/**
	 * Identical blocks share a hash, so none of them is pointed at.
	 *
	 * @return void
	 */
	public function test_identical_blocks_are_not_guessed(): void {
		$this->assertNull( BlockPlanner::path( 'block#bbb', [ 'aaa', 'bbb', 'bbb' ] ) );
	}

	/**
	 * A block that is gone is not pointed at.
	 *
	 * @return void
	 */
	public function test_a_missing_block_is_not_pointed_at(): void {
		$this->assertNull( BlockPlanner::path( 'block#zzz', [ 'aaa' ] ) );
	}
}
