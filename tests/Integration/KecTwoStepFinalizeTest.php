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

	/**
	 * The page load nonce belongs to the guest, so the checkout response hands over one for the new account.
	 *
	 * @covers \Krokedil\Klarna\ExpressCheckout::maybe_watch_logged_in_cookie
	 * @covers \WC_Gateway_Klarna_Payments::process_payment
	 */
	public function test_a_customer_who_creates_an_account_at_checkout_can_finalize(): void {
		$this->haveCartWith( [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ] );
		WC()->session->set( 'kec_client_token', 'kec-token-1' );
		$order = $this->haveOrderAwaitingPayment();

		$sent_cookie = '';
		add_action(
			'set_logged_in_cookie',
			function ( $cookie ) use ( &$sent_cookie ) {
				$sent_cookie = $cookie;
			}
		);
		add_filter( 'send_auth_cookies', '__return_false' );

		try {
			// What WC_Checkout::process_checkout() does when "Create an account" is ticked.
			do_action( 'woocommerce_checkout_process' );
			wc_set_customer_auth_cookie( self::factory()->user->create( [ 'role' => 'customer' ] ) );
			// A real request carries the guest session over to the new customer, the CLI session does not.
			WC()->session->set( 'kec_client_token', 'kec-token-1' );

			$result = WC()->payment_gateways()->payment_gateways()['klarna_payments']->process_payment( $order->get_id() );

			// The finalize request authenticates with the cookie the browser received.
			$_COOKIE[ LOGGED_IN_COOKIE ] = $sent_cookie;
			$this->assertNotFalse( wp_verify_nonce( $result['finalize_nonce'], 'kec_finalize_callback' ), 'The finalize request must accept the nonce from the checkout response.' );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
			wp_set_current_user( 0 );
		}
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
