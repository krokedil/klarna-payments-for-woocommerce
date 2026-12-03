<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateCompleted;
use Krokedil\Klarna\ExpressCheckout\OneStepCheckout;
use Tests\Support\IntegrationTestCase;

/**
 * The contents of a one-step Klarna Express Checkout order cannot change while Klarna confirms the payment,
 * and a payment is only completed for the amount Klarna authorized.
 *
 * @covers \Krokedil\Klarna\ExpressCheckout\OneStepCheckout::lock_order
 * @covers \Krokedil\Klarna\ExpressCheckout\OneStepCheckout::get_changed_shipping_option_response
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateCompleted::verify_amount
 */
class KecOrderLockTest extends IntegrationTestCase {

	private const PAYMENT_REQUEST_ID = 'krn:payment-request:lock';

	protected ?string $storeProfile = 'se-no-tax';

	private bool $processed = false;

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'kec_acquiring_partner_integrations', '__return_empty_array', 100 );
		add_action( 'kec_process_order', [ $this, 'markProcessed' ] );
	}

	protected function tearDown(): void {
		OneStepCheckout::unset_sessions();

		parent::tearDown();
	}

	public function markProcessed(): void {
		$this->processed = true;
	}

	public function test_a_matching_amount_completes_the_payment_and_locks_the_order(): void {
		$order = $this->haveOneStepOrder();

		$this->completePayment( $order, OneStepCheckout::format_price( $order->get_total() ), $order->get_currency() );

		$this->assertTrue( $this->processed, 'A payment for the amount Klarna authorized is handed on to be completed.' );
		$this->assertTrue( OneStepCheckout::is_order_locked( $this->reload( $order ) ) );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/**
	 * @dataProvider provide_mismatches
	 */
	public function test_a_payment_that_does_not_match_the_order_holds_it( int $amount_offset, ?string $currency, bool $send_amount ): void {
		$order = $this->haveOneStepOrder();

		$this->completePayment(
			$order,
			$send_amount ? OneStepCheckout::format_price( $order->get_total() ) + $amount_offset : null,
			$currency ?? $order->get_currency()
		);

		$saved = $this->reload( $order );

		$this->assertFalse( $this->processed, 'The payment must not be completed for other contents than the customer approved.' );
		$this->assertNoKlarnaRequests( 'A held order must not be placed at Klarna.' );
		$this->assertSame( 'on-hold', $saved->get_status() );
		$this->assertEmpty( $saved->get_date_paid() );
		$this->assertOrderHasNote( $saved, 'does not match the amount Klarna authorized' );
		$this->assertSame( $saved->get_checkout_order_received_url(), $saved->get_meta( '_kec_redirect_url' ), 'The waiting customer is let through to the order received page.' );
	}

	/** @return array<string, array{0: int, 1: ?string, 2: bool}> */
	public function provide_mismatches(): array {
		return [
			'a lower amount'        => [ -100, null, true ],
			'a higher amount'       => [ 100, null, true ],
			'another currency'      => [ 0, 'NOK', true ],
			'no amount from Klarna' => [ 0, null, false ],
		];
	}

	public function test_a_merchant_can_accept_a_mismatch(): void {
		$order = $this->haveOneStepOrder();
		add_filter( 'kec_order_amount_matches', '__return_true' );

		$this->completePayment( $order, 1, $order->get_currency() );

		$this->assertTrue( $this->processed );
	}

	public function test_a_shipping_option_change_leaves_a_locked_order_untouched(): void {
		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
		WC()->session->set( 'kec_one_step_unique_id', 'kec-unique-id' );
		$this->haveCartWith( [ [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 1 ] ] );
		$rate_id = $this->haveChosenFlatRateShipping( 'SE' );
		OneStepCheckout::get_shipping_address_change_body( [ 'country' => 'SE' ], self::PAYMENT_REQUEST_ID );

		$order = wc_get_order( WC()->session->get( 'kec_one_step_order_id' ) );
		OneStepCheckout::lock_order( $order );
		$total_before = $order->get_total();
		$items_before = count( $order->get_items( 'shipping' ) );

		OneStepCheckout::get_changed_shipping_option_response( $this->haveSecondFlatRate( $rate_id ) );

		$saved = $this->reload( $order );
		$this->assertSame( $total_before, $saved->get_total(), 'A locked order keeps the total the customer approved.' );
		$this->assertCount( $items_before, $saved->get_items( 'shipping' ) );
	}

	/**
	 * @dataProvider provide_late_callback_sessions
	 */
	public function test_a_late_shipping_address_change_does_not_create_a_second_order( bool $session_cleared ): void {
		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
		WC()->session->set( 'kec_one_step_unique_id', 'kec-unique-id' );
		$this->haveCartWith( [ [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 1 ] ] );
		$this->haveChosenFlatRateShipping( 'SE' );
		OneStepCheckout::get_shipping_address_change_body( [ 'country' => 'SE' ], self::PAYMENT_REQUEST_ID );

		$order = wc_get_order( WC()->session->get( 'kec_one_step_order_id' ) );
		OneStepCheckout::lock_order( $order );
		if ( $session_cleared ) {
			WC()->session->__unset( 'kec_one_step_order_id' );
		}

		$body = OneStepCheckout::get_shipping_address_change_body( [ 'country' => 'SE' ], self::PAYMENT_REQUEST_ID );

		$orders = wc_get_orders(
			[
				'limit'      => -1,
				'meta_key'   => '_kec_payment_request_id',
				'meta_value' => self::PAYMENT_REQUEST_ID,
			]
		);
		$this->assertCount( 1, $orders, 'The payment request keeps the one order Klarna is confirming.' );
		$this->assertSame( $order->get_id(), $orders[0]->get_id() );
		$this->assertNotEmpty( $body['shippingOptions'], 'The callback is still answered.' );
	}

	/** @return array<string, array{0: bool}> */
	public function provide_late_callback_sessions(): array {
		return [
			'session still points at the locked order' => [ false ],
			'session cleared by the return'            => [ true ],
		];
	}

	/** Adds a pricier flat rate to the zone of the given rate, as in KecOneStepCheckoutTest. */
	private function haveSecondFlatRate( string $rate_id ): string {
		$zone        = \WC_Shipping_Zones::get_zone_by( 'instance_id', (int) substr( $rate_id, strlen( 'flat_rate:' ) ) );
		$instance_id = $zone->add_shipping_method( 'flat_rate' );

		update_option(
			"woocommerce_flat_rate_{$instance_id}_settings",
			[
				'title'      => 'Express',
				'tax_status' => 'taxable',
				'cost'       => '100.00',
			]
		);

		$this->resetShippingCaches();
		// resetShippingCaches() only sees persisted session keys, and the rates cached a moment ago are not persisted yet.
		WC()->session->__unset( 'shipping_for_package_0' );
		WC()->shipping()->load_shipping_methods();
		$this->recalculateCart();

		return "flat_rate:{$instance_id}";
	}

	private function haveOneStepOrder(): \WC_Order {
		$order = $this->haveOrder(
			[
				'items'       => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing'     => $this->swedishAddress(),
				'status'      => 'pending',
				'created_via' => 'klarna_express_checkout',
			]
		);
		$order->update_meta_data( '_kec_payment_request_id', self::PAYMENT_REQUEST_ID );
		$order->save();

		return $order;
	}

	private function completePayment( \WC_Order $order, ?int $amount, string $currency ): void {
		$payload = [
			'payment_request_id' => self::PAYMENT_REQUEST_ID,
			'state'              => 'COMPLETED',
			'currency'           => $currency,
		];

		if ( null !== $amount ) {
			$payload['amount'] = $amount;
		}

		( new PaymentStateCompleted() )->handle_notification( $payload );
	}
}
