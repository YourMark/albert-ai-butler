<?php
/**
 * Integration tests for reverting WooCommerce data without a handler.
 *
 * @package Albert
 */

namespace Albert\Tests\Integration\Undo;

use Albert\Database\Installer;
use Albert\OAuth\Server\ConnectionContext;
use Albert\Tests\TestCase;
use Albert\Undo\Entity;
use Albert\Undo\Handlers\Handler;
use Albert\Undo\Recorder;
use Albert\Undo\Revert\Reason;
use Albert\Undo\Revert\Reverter;
use Albert\Undo\Revert\RevertPlan;
use Albert\Undo\Window;
use Albert\Undo\WindowContext;

/**
 * Store data is reverted only by a handler that claims it: writing the rows
 * back alone leaves lookup tables, stock and order status half reverted.
 *
 * @covers \Albert\Undo\Revert\Reverter
 */
class RevertWooCommerceTest extends TestCase {

	/**
	 * The administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Fresh tables, with WooCommerce.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}

		Installer::install();
		ConnectionContext::reset();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Close anything left open.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		Window::close();
		Window::announce();
		parent::tear_down();
	}

	/**
	 * A product's price and stock are not written back, and nothing changes.
	 *
	 * @return void
	 */
	public function test_a_product_is_not_reverted_without_a_handler(): void {
		$id = $this->product();

		$change = $this->record(
			static function () use ( $id ): void {
				$product = wc_get_product( $id );
				$product->set_regular_price( '20' );
				$product->set_stock_quantity( 1 );
				$product->save();
			}
		);

		$reverter = new Reverter();
		$plan     = $reverter->plan_changes( [ $change ] );
		$recorded = array_filter( $plan->parts, static fn( $part ) => ! str_starts_with( (string) $part['key'], 'unrecorded:' ) );

		$this->assertNotEmpty( $recorded );
		foreach ( $recorded as $part ) {
			$this->assertSame( RevertPlan::CANNOT, $part['outcome'], (string) $part['key'] );
			$this->assertSame( Reason::NO_HANDLER, $part['reason'], (string) $part['key'] );
		}

		$reverter->execute( $plan, $this->admin );
		$this->assertSame( '20', wc_get_product( $id )->get_regular_price() );
	}

	/**
	 * An order's notes do not go to the trash while the order stays completed.
	 *
	 * @return void
	 */
	public function test_an_order_is_not_reverted_without_a_handler(): void {
		$order = wc_create_order();
		$order->save();
		$id = $order->get_id();

		$change = $this->record( static fn() => wc_get_order( $id )->update_status( 'completed', 'Marked complete by the assistant.' ) );

		$reverter = new Reverter();
		$reverter->execute( $reverter->plan_changes( [ $change ] ), $this->admin );

		$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
		foreach ( wc_get_order_notes( [ 'order_id' => $id ] ) as $note ) {
			$this->assertNotSame( 'trash', wp_get_comment_status( $note->id ) );
		}
	}

	/**
	 * The store reasons a handler reports have their own words, and the
	 * no-handler line never sends the owner looking for a plugin.
	 *
	 * @covers \Albert\Undo\Revert\Reason::message
	 *
	 * @return void
	 */
	public function test_store_reasons_have_their_own_words(): void {
		$fallback = Reason::message( 'something_else' );

		foreach ( [ Recorder::REASON_MONEY_MOVED, Recorder::REASON_EMAIL_SENT, Recorder::REASON_STOCK_SOLD, Recorder::REASON_WEBHOOK_SENT ] as $reason ) {
			$this->assertNotSame( $fallback, Reason::message( $reason ), $reason );
		}
		$this->assertStringNotContainsString( 'plugin', (string) Reason::message( Reason::NO_HANDLER ) );
	}

	/**
	 * A handler that claims the product's rows lifts the refusal.
	 *
	 * @return void
	 */
	public function test_a_claiming_handler_lets_core_plan_it(): void {
		$id      = $this->product();
		$handler = $this->claiming_handler( $id );
		$filter  = static fn( $handlers ) => array_merge( (array) $handlers, [ $handler ] );
		add_filter( 'albert/undo/handlers', $filter );

		try {
			$change = $this->record(
				static function () use ( $id ): void {
					$product = wc_get_product( $id );
					$product->set_regular_price( '20' );
					$product->save();
				}
			);
			$plan   = ( new Reverter() )->plan_changes( [ $change ] );
		} finally {
			remove_filter( 'albert/undo/handlers', $filter );
		}

		$this->assertNotContains( Reason::NO_HANDLER, array_column( $plan->parts, 'reason' ) );
	}

	/**
	 * A simple product at 10, five in stock.
	 *
	 * @return int
	 */
	private function product(): int {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Mug' );
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );

		return (int) $product->save();
	}

	/**
	 * Record one assistant call.
	 *
	 * @param callable $work What it does.
	 *
	 * @return int The change.
	 */
	private function record( callable $work ): int {
		Window::open( new WindowContext( WindowContext::SOURCE_MCP, 'acme/work', $this->admin, 'client-acme', 'Acme' ) );
		$work();

		return (int) Window::close();
	}

	/**
	 * A handler claiming one product's post and meta, with no tables of its own.
	 *
	 * @param int $product_id The product.
	 *
	 * @return Handler
	 */
	private function claiming_handler( int $product_id ): Handler {
		return new class( $product_id ) implements Handler {

			/**
			 * Build it.
			 *
			 * @param int $product_id The product.
			 */
			public function __construct( private int $product_id ) {}

			/**
			 * Id.
			 *
			 * @return string
			 */
			public function id(): string {
				return 'acme-store';
			}

			/**
			 * Tables.
			 *
			 * @return array<int, string>
			 */
			public function tables(): array {
				return [ 'wc_product_meta_lookup' ];
			}

			/**
			 * Derived tables.
			 *
			 * @return array<int, string>
			 */
			public function derived_tables(): array {
				return [];
			}

			/**
			 * Claims the product's post and meta.
			 *
			 * @param Entity $entity The entity.
			 *
			 * @return bool
			 */
			public function claims( Entity $entity ): bool {
				return in_array( $entity->type, [ Entity::POST, Entity::META, Entity::RELATIONSHIPS ], true )
					&& (int) ( $entity->type === Entity::META ? $entity->parts[1] : $entity->parts[0] ) === $this->product_id;
			}

			/**
			 * Open.
			 *
			 * @param Recorder $recorder The recorder.
			 *
			 * @return void
			 */
			public function open( Recorder $recorder ): void {}

			/**
			 * Close.
			 *
			 * @return void
			 */
			public function close(): void {}

			/**
			 * Read.
			 *
			 * @param string $key Key.
			 *
			 * @return array<string, mixed>|null
			 */
			public function read( string $key ): ?array {
				return null;
			}
		};
	}
}
