<?php
/**
 * Integration tests for the find-new-abilities ability.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WordPress\Abilities\FindNewAbilities;
use Albert\Core\AbilityReview;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Find New Abilities tests.
 */
class FindNewAbilitiesTest extends TestCase {

	/**
	 * Run as an administrator with two registered abilities and one gone one awaiting review.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'albert_abilities_saved', true );
		update_option( 'albert_disabled_abilities', [ 'albert/view-site-health', 'albert/get-skill' ] );
		update_option(
			AbilityReview::OPTION,
			[
				'albert/view-site-health' => 1000,
				'albert/no-longer-here'   => 2000,
				'albert/get-skill'        => 3000,
			]
		);
	}

	/**
	 * Lists only registered abilities awaiting review, newest first, with the review link.
	 *
	 * @return void
	 */
	public function test_lists_registered_abilities_awaiting_review(): void {
		$result = ( new FindNewAbilities() )->execute( [] );

		$this->assertSame( 2, $result['total'] );
		$this->assertSame( [ 'albert/get-skill', 'albert/view-site-health' ], array_column( $result['abilities'], 'id' ) );

		$first = $result['abilities'][0];
		$this->assertSame( 'read', $first['operation'] );
		$this->assertSame( gmdate( 'c', 3000 ), $first['first_seen'] );
		$this->assertFalse( $first['enabled'] );
		$this->assertStringContainsString( 'page=albert-abilities', $result['review_url'] );
		$this->assertStringContainsString( 'review=new', $result['review_url'] );
	}

	/**
	 * Reviewed abilities drop off the list.
	 *
	 * @return void
	 */
	public function test_reviewed_abilities_are_not_listed(): void {
		AbilityReview::mark_reviewed( [ 'albert/get-skill', 'albert/view-site-health' ] );

		$result = ( new FindNewAbilities() )->execute( [] );

		$this->assertSame( 0, $result['total'] );
		$this->assertSame( [], $result['abilities'] );
	}

	/**
	 * Someone who cannot manage options is refused.
	 *
	 * @return void
	 */
	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertInstanceOf( WP_Error::class, ( new FindNewAbilities() )->check_permission() );
	}
}
