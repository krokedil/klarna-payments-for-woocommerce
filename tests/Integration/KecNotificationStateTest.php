<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\Klarna\ExpressCheckout\Api\Controllers\Notifications;
use Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateCompleted;
use Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateExpired;
use Krokedil\Klarna\ExpressCheckout\OneStepCheckout;
use Tests\Support\IntegrationTestCase;

/**
 * Klarna can send a notification more than once, and a repeat must not change an order that is already
 * handled. An order that cannot be placed is recorded on the order instead of having Klarna resend it.
 *
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Notifications\Handler::awaits_payment
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateCompleted
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Notifications\PaymentStateExpired
 */
class KecNotificationStateTest extends IntegrationTestCase {

	private const PAYMENT_REQUEST_ID = 'krn:payment-request:state';

	private const FAILED_NOTE = 'the order could not be placed with the payment provider';

	protected ?string $storeProfile = 'se-no-tax';

	private int $placed = 0;

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'kec_acquiring_partner_integrations', '__return_empty_array', 100 );
		add_action( 'kec_process_order', [ $this, 'countPlacement' ] );
	}

	protected function tearDown(): void {
		OneStepCheckout::unset_sessions();

		parent::tearDown();
	}

	public function countPlacement(): void {
		++$this->placed;
	}

	/**
	 * @dataProvider provide_handled_orders
	 */
	public function test_a_completed_notification_leaves_a_handled_order_alone( string $status, bool $paid ): void {
		$order = $this->haveOneStepOrder( $status, $paid );

		$this->completePayment( $order );

		$this->assertSame( 0, $this->placed, 'The order is not placed a second time.' );
		$this->assertSame( $status, $this->reload( $order )->get_status() );
		$this->assertOrderHasNoNote( $order, 'payment completed notification received' );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function provide_handled_orders(): array {
		return [
			'processing, paid'      => [ 'processing', true ],
			'completed, paid'       => [ 'completed', true ],
			'on-hold, under review' => [ 'on-hold', false ],
			'cancelled'             => [ 'cancelled', false ],
		];
	}

	/**
	 * An acquiring partner may confirm the payment later and leave the order pending, so the first
	 * completed notification has to be recognised by what it left on the order.
	 */
	public function test_a_repeated_completed_notification_places_the_order_once(): void {
		$order = $this->haveOneStepOrder();

		$this->completePayment( $order );
		$this->completePayment( $order );

		$this->assertSame( 1, $this->placed );
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	/**
	 * @dataProvider provide_handled_orders
	 */
	public function test_an_expired_notification_does_not_cancel_a_handled_order( string $status, bool $paid ): void {
		$order = $this->haveOneStepOrder( $status, $paid );

		( new PaymentStateExpired() )->handle_notification( $this->payload( 'EXPIRED' ) );

		$this->assertSame( $status, $this->reload( $order )->get_status() );
	}

	/** An acquiring partner that confirms later leaves the order pending after the completed payment was handled. */
	public function test_an_expired_notification_does_not_cancel_a_completed_payment_awaiting_confirmation(): void {
		$order = $this->haveOneStepOrder();
		$this->completePayment( $order );

		( new PaymentStateExpired() )->handle_notification( $this->payload( 'EXPIRED' ) );

		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
	}

	public function test_an_expired_notification_cancels_an_order_awaiting_payment(): void {
		$order = $this->haveOneStepOrder();

		( new PaymentStateExpired() )->handle_notification( $this->payload( 'EXPIRED' ) );

		$this->assertSame( 'cancelled', $this->reload( $order )->get_status() );
	}

	public function test_an_order_that_cannot_be_placed_is_held_for_the_merchant(): void {
		$order = $this->haveOneStepOrder();
		$this->failPlacement();

		$this->completePayment( $order );

		$order = $this->reload( $order );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertOrderHasNote( $order, self::FAILED_NOTE );
		$this->assertSame( $order->get_checkout_order_received_url(), $order->get_meta( '_kec_redirect_url' ), 'The waiting customer is let through to the order received page.' );
	}

	/** Answering with an error would only have Klarna resend a notification that fails the same way. */
	public function test_an_order_that_cannot_be_placed_is_answered_as_handled(): void {
		$order = $this->haveOneStepOrder();
		$this->failPlacement();

		$body = wp_json_encode(
			[
				'metadata' => [
					'event_id'      => 'event-placement-failed',
					'event_type'    => 'payment.request.state-change.completed',
					'event_version' => 'v2',
				],
				'payload'  => $this->payload( 'COMPLETED', $order ),
			]
		);

		$request = new \WP_REST_Request( 'POST', '/klarna/v1/kec/notifications' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );

		$this->assertSame( 200, ( new Notifications() )->handle_notification( $request )->get_status() );
	}

	/** A payment the integration recorded before it failed is not put on hold again. */
	public function test_a_failure_after_the_payment_was_recorded_keeps_the_order_paid(): void {
		$order = $this->haveOneStepOrder();

		add_action(
			'kec_process_order',
			static function ( \WC_Order $order ): void {
				$order->payment_complete();
				throw new \RuntimeException( 'Failed after recording the payment' );
			},
			20
		);

		$this->completePayment( $order );

		$order = $this->reload( $order );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertOrderHasNote( $order, self::FAILED_NOTE );
	}

	private function failPlacement(): void {
		add_action(
			'kec_process_order',
			static function (): void {
				throw new \RuntimeException( 'Acquiring partner unavailable' );
			},
			20
		);
	}

	private function haveOneStepOrder( string $status = 'pending', bool $paid = false ): \WC_Order {
		$order = $this->haveOrder(
			[
				'items'       => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing'     => $this->swedishAddress(),
				'status'      => $status,
				'paid'        => $paid,
				'created_via' => 'klarna_express_checkout',
			]
		);
		$order->update_meta_data( '_kec_payment_request_id', self::PAYMENT_REQUEST_ID );
		$order->save();

		return $order;
	}

	private function completePayment( \WC_Order $order ): void {
		( new PaymentStateCompleted() )->handle_notification( $this->payload( 'COMPLETED', $order ) );
	}

	private function payload( string $state, ?\WC_Order $order = null ): array {
		$payload = [
			'payment_request_id' => self::PAYMENT_REQUEST_ID,
			'state'              => $state,
		];

		if ( null !== $order ) {
			$payload['amount']   = OneStepCheckout::format_price( $order->get_total() );
			$payload['currency'] = $order->get_currency();
		}

		return $payload;
	}
}
