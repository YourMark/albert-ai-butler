<?php
/**
 * Integration tests for holding WooCommerce's order note when it emails the customer.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\SafeMode;

use Albert\Admin\Approvals;
use Albert\Core\AbilitiesState;
use Albert\Database\Installer;
use Albert\Logging\Outcome;
use Albert\OAuth\Server\ConnectionContext;
use Albert\SafeMode\Approver;
use Albert\SafeMode\Repository;
use Albert\Tests\TestCase;
use WP_Error;

/**
 * Runs WooCommerce's own `woocommerce/order-add-note` over a connection.
 *
 * @since 1.7.0
 */
class CustomerNoteHoldTest extends TestCase {

	private const ABILITY = 'woocommerce/order-add-note';

	/**
	 * An order with a customer who can be emailed.
	 *
	 * @var \WC_Order
	 */
	private \WC_Order $order;

	/**
	 * Notes WooCommerce announced to the customer.
	 *
	 * @var list<string>
	 */
	private array $emailed = [];

	/**
	 * A connected administrator and an order.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WooCommerce' ) || ! wp_has_ability( self::ABILITY ) ) {
			$this->markTestSkipped( 'WooCommerce does not register its order note ability here.' );
		}

		Installer::install();

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		// On the user: what WooCommerce adds to the role does not reliably survive the test framework.
		foreach ( [ 'edit_shop_orders', 'edit_others_shop_orders', 'edit_published_shop_orders', 'edit_private_shop_orders' ] as $capability ) {
			get_userdata( $admin_id )->add_cap( $capability );
		}
		wp_set_current_user( $admin_id );

		$this->order = wc_create_order();
		$this->order->set_billing_email( 'customer@example.test' );
		$this->order->save();

		// What WooCommerce's customer note email listens to.
		add_action(
			'woocommerce_new_customer_note',
			function ( array $args ): void {
				$this->emailed[] = $args['customer_note'];
			}
		);

		AbilitiesState::set_enabled( self::ABILITY, true );
		ConnectionContext::set( 'client-1' );
	}

	/**
	 * Drop the connection.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		ConnectionContext::reset();

		parent::tear_down();
	}

	/**
	 * A note for the customer waits, and the approval shows the order, the note and that it is emailed.
	 *
	 * @return void
	 */
	public function test_a_customer_note_waits_and_the_approval_shows_it(): void {
		$result = $this->add_note( [ 'customer_note' => true ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( Outcome::HELD_CODE, $result->get_error_code() );
		$this->assertSame( [], $this->emailed );
		$this->assertStringContainsString( 'This note was not sent yet.', $result->get_error_message() );
		$this->assertStringContainsString( $result->get_error_data()['approval_url'], $result->get_error_message() );
		$this->assertStringNotContainsString( 'destructive', $result->get_error_message() );

		$repository = new Repository();
		ob_start();
		( new Approvals( $repository, new Approver( $repository ) ) )->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Order #' . $this->order->get_order_number(), $html );
		$this->assertStringContainsString( 'Approving emails this note to the customer straight away.', $html );
		$this->assertStringContainsString( '<blockquote class="albert-approvals__note">Your parcel is &lt;a href=&quot;https://example.test&quot;&gt;here&lt;/a&gt;.</blockquote>', $html );
	}

	/**
	 * Approving the note sends it, once.
	 *
	 * @return void
	 */
	public function test_approving_sends_the_note(): void {
		$result = $this->add_note( [ 'customer_note' => true ] );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( Outcome::HELD_CODE, $result->get_error_code() );

		$repository = new Repository();
		$action     = $repository->find_open( $result->get_error_data()['action_id'] );

		ConnectionContext::reset();
		( new Approver( $repository ) )->approve( $action, get_current_user_id() );

		$this->assertCount( 1, $this->emailed );
	}

	/**
	 * A private note runs at once, with the flag off or left out.
	 *
	 * @return void
	 */
	public function test_a_private_note_runs(): void {
		foreach ( [ [], [ 'customer_note' => false ] ] as $input ) {
			$result = $this->add_note( $input );

			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertGreaterThan( 0, $result['note_id'] );
		}

		$this->assertSame( [], $this->emailed );
	}

	/**
	 * With safe mode off, the note goes out.
	 *
	 * @return void
	 */
	public function test_safe_mode_off_holds_nothing(): void {
		// A connection may not switch safe mode off.
		ConnectionContext::reset();
		update_option( 'albert_safe_mode', 'off' );
		ConnectionContext::set( 'client-1' );

		$this->assertIsArray( $this->add_note( [ 'customer_note' => true ] ) );
		$this->assertCount( 1, $this->emailed );
	}

	/**
	 * Run WooCommerce's ability on the order.
	 *
	 * @param array<string, mixed> $input Input beside the order and the note.
	 *
	 * @return mixed
	 */
	private function add_note( array $input ) {
		return wp_get_ability( self::ABILITY )->execute(
			[
				'id'   => $this->order->get_id(),
				'note' => 'Your parcel is <a href="https://example.test">here</a>.',
			] + $input
		);
	}
}
