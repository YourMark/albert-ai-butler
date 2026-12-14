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
 * Registry double: AbilityReview only reads the name.
 */
class ReviewAbilityDouble {

	/**
	 * Constructor.
	 *
	 * @param string $name Ability id.
	 */
	public function __construct( private string $name ) {}

	/**
	 * Ability id.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return $this->name;
	}
}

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
	 * Undo puts a reviewed ability back with its original time, and only one
	 * that is registered, not already listed, and not first seen in the future.
	 *
	 * @return void
	 */
	public function test_restore_puts_back_only_valid_entries(): void {
		$GLOBALS['albert_test_abilities']                            = [
			new ReviewAbilityDouble( 'albert/create-post' ),
			new ReviewAbilityDouble( 'albert/find-posts' ),
			new ReviewAbilityDouble( 'albert/delete-post' ),
		];
		$GLOBALS['albert_test_options']['albert_disabled_abilities'] = [ 'albert/create-post', 'albert/find-posts', 'albert/delete-post' ];
		AbilityReview::mark_reviewed( [ 'albert/create-post' ] );

		$restored = AbilityReview::restore(
			[
				'albert/create-post' => 1000,
				'albert/delete-post' => 5,
				'albert/find-posts'  => time() + DAY_IN_SECONDS,
				'albert/unknown'     => 1000,
			]
		);

		$this->assertSame( 1, $restored );
		$this->assertSame( 1000, AbilityReview::pending()['albert/create-post'] );
		$this->assertSame( 2000, AbilityReview::pending()['albert/delete-post'], 'An entry already listed keeps its time.' );
		$this->assertFalse( AbilityReview::is_pending( 'albert/find-posts' ) );
		$this->assertFalse( AbilityReview::is_pending( 'albert/unknown' ) );

		$GLOBALS['albert_test_abilities'] = [];
	}

	/**
	 * The review link opens the Abilities screen on the "New" filter.
	 *
	 * @return void
	 */
	public function test_url_filters_on_new(): void {
		$this->assertStringEndsWith( 'admin.php?page=albert-abilities&review=new', AbilityReview::url() );
	}

	/**
	 * Undo never lists an ability that was switched on since: listed means off.
	 *
	 * @return void
	 */
	public function test_restore_skips_an_enabled_ability(): void {
		$GLOBALS['albert_test_abilities'] = [ new ReviewAbilityDouble( 'albert/create-post' ) ];
		AbilityReview::mark_reviewed( [ 'albert/create-post' ] );

		$this->assertSame( 0, AbilityReview::restore( [ 'albert/create-post' => 1000 ] ) );
		$this->assertFalse( AbilityReview::is_pending( 'albert/create-post' ) );

		$GLOBALS['albert_test_abilities'] = [];
	}

	/**
	 * Reviewing the newest entry keeps the notice's fingerprint, so a dismissed
	 * notice stays dismissed; a new arrival changes it.
	 *
	 * @return void
	 */
	public function test_screen_notice_follows_arrivals_not_reviews(): void {
		$GLOBALS['albert_test_abilities']                               = [
			new ReviewAbilityDouble( 'albert/create-post' ),
			new ReviewAbilityDouble( 'albert/delete-post' ),
			new ReviewAbilityDouble( 'albert/find-posts' ),
		];
		$GLOBALS['albert_test_options'][ AbilityReview::LATEST_OPTION ] = 2000;
		$dismissed = AbilityReview::screen_notice();

		AbilityReview::mark_reviewed( [ 'albert/delete-post' ] );
		$this->assertSame( $dismissed, AbilityReview::screen_notice() );

		AbilityReview::add( [ 'albert/find-posts' ] );
		$this->assertNotSame( $dismissed, AbilityReview::screen_notice() );

		$GLOBALS['albert_test_abilities'] = [];
	}

	/**
	 * A list stored before the latest-arrival option existed still gets a fingerprint.
	 *
	 * @return void
	 */
	public function test_screen_notice_falls_back_to_the_list(): void {
		$GLOBALS['albert_test_abilities'] = [
			new ReviewAbilityDouble( 'albert/create-post' ),
			new ReviewAbilityDouble( 'albert/delete-post' ),
		];

		$this->assertSame(
			[
				'id'          => 'abilities-to-review-screen',
				'fingerprint' => '2000',
			],
			AbilityReview::screen_notice()
		);

		$GLOBALS['albert_test_abilities'] = [];
	}
}
