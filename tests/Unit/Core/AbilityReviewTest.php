<?php
/**
 * Unit tests for AbilityReview and how a toggle reviews an ability.
 *
 * @package Albert
 */

namespace Albert\Tests\Unit\Core;

require_once dirname( __DIR__ ) . '/stubs/wordpress.php';

use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use PHPUnit\Framework\TestCase;

/**
 * AbilityReview tests.
 *
 * @covers \Albert\Core\AbilityReview
 * @covers \Albert\Core\AbilitiesState::set_enabled
 * @covers \Albert\Core\AbilitiesState::set_enabled_bulk
 */
class AbilityReviewTest extends TestCase {

	/**
	 * Start every test with two abilities awaiting review.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['albert_test_options']       = [
			'albert_abilities_saved' => true,
			AbilityReview::OPTION    => [
				'albert/create-post' => 1000,
				'albert/delete-post' => 2000,
			],
		];
		$GLOBALS['albert_test_option_writes'] = [];
	}

	/**
	 * Marking reviewed removes only the named abilities and reports how many were pending.
	 *
	 * @return void
	 */
	public function test_mark_reviewed_removes_only_pending_ids(): void {
		$this->assertSame( 1, AbilityReview::mark_reviewed( [ 'albert/create-post', 'albert/unknown' ] ) );
		$this->assertSame( [ 'albert/delete-post' => 2000 ], AbilityReview::pending() );
	}

	/**
	 * Nothing pending among the ids means no write.
	 *
	 * @return void
	 */
	public function test_mark_reviewed_without_match_does_not_write(): void {
		$this->assertSame( 0, AbilityReview::mark_reviewed( [ 'albert/unknown' ] ) );
		$this->assertArrayNotHasKey( AbilityReview::OPTION, $GLOBALS['albert_test_option_writes'] );
	}

	/**
	 * Switching an ability on or off is reviewing it.
	 *
	 * @return void
	 */
	public function test_toggle_marks_reviewed(): void {
		AbilitiesState::set_enabled( 'albert/create-post', true );

		$this->assertFalse( AbilityReview::is_pending( 'albert/create-post' ) );
		$this->assertTrue( AbilityReview::is_pending( 'albert/delete-post' ) );
	}

	/**
	 * A bulk toggle reviews every ability it changes.
	 *
	 * @return void
	 */
	public function test_bulk_toggle_marks_reviewed(): void {
		AbilitiesState::set_enabled_bulk( [ 'albert/create-post', 'albert/delete-post' ], false );

		$this->assertSame( [], AbilityReview::pending() );
	}

	/**
	 * The review link opens the Abilities screen on the "New" filter.
	 *
	 * @return void
	 */
	public function test_url_filters_on_new(): void {
		$this->assertStringEndsWith( 'admin.php?page=albert-abilities&review=new', AbilityReview::url() );
	}
}
