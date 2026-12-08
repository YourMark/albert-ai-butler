<?php
/**
 * Integration tests for the count of calls Albert could not record.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Tests\TestCase;
use Albert\Undo\FailureCounter;
use Albert\Undo\History;

/**
 * The count covers the window the Dashboard names, not every failure since install.
 *
 * @covers \Albert\Undo\FailureCounter
 */
class FailureCounterTest extends TestCase {

	/**
	 * A failure after a quiet window starts the count again.
	 *
	 * @return void
	 */
	public function test_a_count_older_than_the_window_starts_again(): void {
		$this->stored( 7, History::not_recorded_days() + 1 );

		FailureCounter::record();

		$this->assertSame( 1, FailureCounter::get()['count'] );
	}

	/**
	 * Failures inside the window add up.
	 *
	 * @return void
	 */
	public function test_failures_inside_the_window_add_up(): void {
		$this->stored( 2, 1 );

		FailureCounter::record();

		$this->assertSame( 3, FailureCounter::get()['count'] );
	}

	/**
	 * Store a count whose last failure was some days ago.
	 *
	 * @param int $count Failures.
	 * @param int $days  Days since the last one.
	 *
	 * @return void
	 */
	private function stored( int $count, int $days ): void {
		update_option(
			FailureCounter::OPTION,
			[
				'count'   => $count,
				'last_at' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
			],
			false
		);
	}
}
