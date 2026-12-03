<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * What the two-step Klarna Express Checkout finalize step does to the order.
 *
 * @covers \Krokedil\Klarna\ExpressCheckout::finalize_callback
 */
class KecTwoStepFinalizeTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se-no-tax';

	public function test_an_unpaid_order_is_placed_with_klarna(): void {
		$order = $this->haveOrderAwaitingPayment();
		$this->willPlaceOrder( 'ACCEPTED', [ 'redirect_url' => 'https://example.com/thank-you' ] );

		$result = $this->finalize( $order );

		$this->assertKlarnaRequestCount( 1, '/authorizations/auth-token-1/order', 'An unpaid order is placed with Klarna once.' );
		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'klarna-order-123', $this->reload( $order )->get_transaction_id() );
	}

	public function test_an_already_paid_order_is_not_placed_again(): void {
		$order = $this->haveOrderAwaitingPayment(
			[
				'status' => 'processing',
				'paid'   => true,
				'klarna' => [ 'order_id' => 'klarna-order-original' ],
			]
		);

		$result = $this->finalize( $order );

		$this->assertNoKlarnaRequests( 'A paid order must not be placed with Klarna a second time.' );
		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $order->get_checkout_order_received_url(), $result['redirect'] );
		$this->assertSame( 'klarna-order-original', $this->reload( $order )->get_transaction_id(), 'The link to the original Klarna order is kept.' );
	}

	private function haveOrderAwaitingPayment( array $args = [] ): \WC_Order {
		return $this->haveOrder(
			array_merge(
				[
					'items'   => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
					'billing' => $this->swedishAddress(),
				],
				$args
			)
		);
	}

	private function finalize( \WC_Order $order ): array {
		return KP_WC()->klarna_express_checkout->finalize_callback( 'auth-token-1', (string) $order->get_id(), $order->get_order_key() );
	}
}
