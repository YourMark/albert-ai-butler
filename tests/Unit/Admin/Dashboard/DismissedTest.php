<?php
/**
 * Unit tests for dismissing warnings.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Admin\Dashboard;

use Albert\Admin\Dashboard\Dismissed;
use PHPUnit\Framework\TestCase;

/**
 * Site-wide dismissals, keyed on the item's state fingerprint.
 *
 * @covers \Albert\Admin\Dashboard\Dismissed
 */
class DismissedTest extends TestCase {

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
	 * Stored in one site option, not per user.
	 *
	 * @return void
	 */
	public function test_dismissal_is_stored_for_the_site(): void {
		$item = $this->item( '5 new abilities', 'Detail.' );

		Dismissed::dismiss( $item );

		$this->assertSame( [ 'abilities' => Dismissed::fingerprint( $item ) ], $GLOBALS['albert_test_options'][ Dismissed::OPTION ] );
		$this->assertTrue( Dismissed::is_dismissed( $item ) );
	}

	/**
	 * The default fingerprint is title and detail: a change to either brings the item back.
	 *
	 * @return void
	 */
	public function test_item_returns_when_its_default_fingerprint_changes(): void {
		Dismissed::dismiss( $this->item( '5 new abilities', 'Detail.' ) );

		$this->assertTrue( Dismissed::is_dismissed( $this->item( '5 new abilities', 'Detail.' ) ) );
		$this->assertFalse( Dismissed::is_dismissed( $this->item( '6 new abilities', 'Detail.' ) ) );
		$this->assertFalse( Dismissed::is_dismissed( $this->item( '5 new abilities', 'Other detail.' ) ) );
	}

	/**
	 * An item's own fingerprint wins, so a reworded title does not bring it back.
	 *
	 * @return void
	 */
	public function test_own_fingerprint_decides(): void {
		Dismissed::dismiss( $this->item( 'English title', 'Detail.', 'state-1' ) );

		$this->assertTrue( Dismissed::is_dismissed( $this->item( 'Nederlandse titel', 'Uitleg.', 'state-1' ) ) );
		$this->assertFalse( Dismissed::is_dismissed( $this->item( 'English title', 'Detail.', 'state-2' ) ) );
	}

	/**
	 * A numeric id stays dismissed, though PHP stores it as an int key.
	 *
	 * @return void
	 */
	public function test_numeric_id_stays_dismissed(): void {
		$item       = $this->item( 'Title', 'Detail.' );
		$item['id'] = '123';

		Dismissed::dismiss( $item );

		$this->assertTrue( Dismissed::is_dismissed( $item ) );
		$this->assertTrue( Dismissed::restore( '123' ) );
	}

	/**
	 * Undo takes the dismissal back; there is no time-based return.
	 *
	 * @return void
	 */
	public function test_restore(): void {
		$item = $this->item( 'Title', 'Detail.' );

		Dismissed::dismiss( $item );

		$this->assertTrue( Dismissed::restore( 'abilities' ) );
		$this->assertFalse( Dismissed::is_dismissed( $item ) );
		$this->assertFalse( Dismissed::restore( 'abilities' ), 'Nothing left to take back.' );
	}

	/**
	 * A stored value of the wrong shape is ignored, not trusted.
	 *
	 * @return void
	 */
	public function test_malformed_option(): void {
		$GLOBALS['albert_test_options'][ Dismissed::OPTION ] = 'nonsense';
		$this->assertSame( [], Dismissed::all() );

		$GLOBALS['albert_test_options'][ Dismissed::OPTION ] = [
			'ok'  => 'abc',
			3     => 'abc',
			'bad' => [ 'x' ],
		];
		// An int key is a numeric id such as '3', as PHP stores it.
		$this->assertSame(
			[
				'ok' => 'abc',
				3    => 'abc',
			],
			Dismissed::all()
		);
	}

	/**
	 * A warning that may be dismissed.
	 *
	 * @param string      $title       Title.
	 * @param string      $detail      Detail.
	 * @param string|null $fingerprint Own fingerprint.
	 *
	 * @return array<string, mixed>
	 */
	private function item( string $title, string $detail, ?string $fingerprint = null ): array {
		$item = [
			'id'          => 'abilities',
			'tone'        => 'warning',
			'title'       => $title,
			'detail'      => $detail,
			'dismissible' => true,
		];

		if ( $fingerprint !== null ) {
			$item['fingerprint'] = $fingerprint;
		}

		return $item;
	}
}
