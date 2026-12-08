<?php
/**
 * Integration tests for the REST routes that review an ability and undo it.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Admin;

use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use Albert\Tests\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The abilities/reviewed and abilities/unreviewed routes.
 *
 * @covers \Albert\Admin\Rest\AbilitiesController::mark_reviewed
 * @covers \Albert\Admin\Rest\AbilitiesController::restore_unreviewed
 */
class AbilitiesReviewRoutesTest extends TestCase {

	/**
	 * A registered ability, switched off and awaiting review.
	 *
	 * @var string
	 */
	private const ABILITY = 'albert/find-posts';

	/**
	 * Put the ability on the review list and act as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		update_option( AbilitiesState::SAVED_OPTION, true );
		update_option( AbilitiesState::OPTION, [ self::ABILITY ] );
		update_option( AbilityReview::OPTION, [ self::ABILITY => 1000 ] );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * A POST to one of the routes.
	 *
	 * @param string               $route  Route after /albert/v1/abilities/.
	 * @param array<string, mixed> $params Body parameters.
	 *
	 * @return WP_REST_Response
	 */
	private function post( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/albert/v1/abilities/' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_do_request( $request );
	}

	/**
	 * Reviewing takes the ability off the list and leaves it off; undo puts it back with its time.
	 *
	 * @return void
	 */
	public function test_review_and_undo(): void {
		$this->assertTrue( isset( AbilityReview::registered()[ self::ABILITY ] ), 'The fixture ability is registered.' );

		$reviewed = $this->post( 'reviewed', [ 'ids' => [ self::ABILITY ] ] );

		$this->assertSame( 200, $reviewed->get_status() );
		$this->assertSame( [ 'reviewed' => 1 ], $reviewed->get_data() );
		$this->assertFalse( AbilityReview::is_pending( self::ABILITY ) );
		$this->assertFalse( AbilitiesState::is_enabled( self::ABILITY ) );

		$restored = $this->post( 'unreviewed', [ 'abilities' => [ self::ABILITY => 1000 ] ] );

		$this->assertSame( 200, $restored->get_status() );
		$this->assertSame( [ 'restored' => 1 ], $restored->get_data() );
		$this->assertSame( 1000, AbilityReview::pending()[ self::ABILITY ] ?? null );
	}

	/**
	 * Someone who may not manage options can use neither route.
	 *
	 * @return void
	 */
	public function test_routes_need_permission(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		$this->assertSame( 403, $this->post( 'reviewed', [ 'ids' => [ self::ABILITY ] ] )->get_status() );
		$this->assertSame( 403, $this->post( 'unreviewed', [ 'abilities' => [ self::ABILITY => 1000 ] ] )->get_status() );
		$this->assertTrue( AbilityReview::is_pending( self::ABILITY ) );
	}
}
