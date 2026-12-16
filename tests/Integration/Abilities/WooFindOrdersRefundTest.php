<?php
/**
 * Integration test for albert/woo-find-orders on a store with a refund.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Abilities;

use Albert\Abilities\WooCommerce\FindOrders;
use Albert\Tests\TestCase;

/**
 * Refunds are stored as orders of their own type, without a customer.
 *
 * @since 1.7.0
 */
class WooFindOrdersRefundTest extends TestCase {

	/**
	 * A refund is not listed or counted as an order, and does not break the search.
	 *
	 * @return void
	 */
	public function test_a_refund_is_left_out(): void {
		if ( ! function_exists( 'wc_create_order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$order = wc_create_order();
		$order->set_total( '20' );
		$order->save();

		$refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => '5',
			]
		);
		$this->assertNotWPError( $refund );

		$result = ( new FindOrders() )->execute( [] );

		$this->assertIsArray( $result );
		$this->assertSame( [ $order->get_id() ], array_column( $result['orders'], 'id' ) );
		$this->assertSame( 1, $result['total'] );
	}
}
