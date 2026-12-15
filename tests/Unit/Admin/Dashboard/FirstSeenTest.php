<?php
/**
 * Unit tests for when notifications first appeared.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Admin\Dashboard;

use Albert\Admin\Dashboard\FirstSeen;
use PHPUnit\Framework\TestCase;

/**
 * First-seen times, recorded for the site.
 *
 * @covers \Albert\Admin\Dashboard\FirstSeen
 */
class FirstSeenTest extends TestCase {

	/**
	 * Start from no stored options.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['albert_test_options'] = [];
	}

	/**
	 * Recorded the first time, then kept while the item stays.
	 *
	 * @return void
	 */
	public function test_recorded_once_and_kept(): void {
		$first = FirstSeen::stamp( [ $this->item( 'a' ) ], 1000 );
		$this->assertSame( 1000, $first[0]['date'] );
		$this->assertSame( [ 'a' => 1000 ], $GLOBALS['albert_test_options'][ FirstSeen::OPTION ] );

		$later = FirstSeen::stamp( [ $this->item( 'b' ), $this->item( 'a' ) ], 5000 );
		$this->assertSame( 1000, $later[1]['date'], 'Kept across loads.' );
		$this->assertSame( 5000, $later[0]['date'] );
	}

	/**
	 * Once gone, it is forgotten: a returning item starts fresh.
	 *
	 * @return void
	 */
	public function test_reset_after_disappearing(): void {
		FirstSeen::stamp( [ $this->item( 'a' ) ], 1000 );
		FirstSeen::stamp( [], 2000 );
		$this->assertSame( [], FirstSeen::all() );

		$this->assertSame( 3000, FirstSeen::stamp( [ $this->item( 'a' ) ], 3000 )[0]['date'] );
	}

	/**
	 * A source that knows when its condition began keeps its own time.
	 *
	 * @return void
	 */
	public function test_the_source_timestamp_wins(): void {
		$item         = $this->item( 'a' );
		$item['date'] = 500;

		$this->assertSame( 500, FirstSeen::stamp( [ $item ], 1000 )[0]['date'] );
		$this->assertSame( [ 'a' => 1000 ], FirstSeen::all(), 'Still recorded, for when the source stops passing one.' );
	}

	/**
	 * Nothing is written while nothing changes.
	 *
	 * @return void
	 */
	public function test_unchanged_writes_nothing(): void {
		FirstSeen::stamp( [ $this->item( 'b' ), $this->item( 'a' ) ], 1000 );
		$GLOBALS['albert_test_options'][ FirstSeen::OPTION ] = [
			'a' => 1000,
			'b' => 1000,
		];
		$before = $GLOBALS['albert_test_options'];

		FirstSeen::stamp( [ $this->item( 'a' ), $this->item( 'b' ) ], 9000 );
		$this->assertSame( $before, $GLOBALS['albert_test_options'] );
	}

	/**
	 * A numeric id keeps its time, though PHP stores it as an int key.
	 *
	 * @return void
	 */
	public function test_numeric_id_is_kept(): void {
		FirstSeen::stamp( [ $this->item( '123' ) ], 1000 );
		$before = $GLOBALS['albert_test_options'];

		$this->assertSame( 1000, FirstSeen::stamp( [ $this->item( '123' ) ], 9000 )[0]['date'] );
		$this->assertSame( $before, $GLOBALS['albert_test_options'], 'Not rewritten.' );
	}

	/**
	 * An item.
	 *
	 * @param string $id Item id.
	 *
	 * @return array<string, mixed>
	 */
	private function item( string $id ): array {
		return [
			'id'    => $id,
			'tone'  => 'warning',
			'title' => 'Something',
		];
	}
}
