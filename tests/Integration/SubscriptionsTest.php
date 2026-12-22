<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * The token a subscription renews on, and the unattended renewal that charges it.
 * `KP_WC()->subscription` is null in this suite, the suite fakes the `wcs_*`
 * functions, not the plugin, so each test builds its own KP_Subscription.
 *
 * @covers \KP_Subscription
 */
class SubscriptionsTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	/**
	 * Whether a purchase mints a recurring token, and against which order.
	 *
	 * @dataProvider provide_tokenisation
	 */
	public function test_a_subscription_purchase_mints_a_recurring_token( string $scenario, string $expected_token, bool $calls_klarna ): void {
		// A differently named session customer, so the body proves the address came from the order.
		$this->haveCustomerAddress( $this->swedishAddress( [ 'first_name' => 'Session' ] ) );

		$parent = $this->haveOrder(
			[
				'items'   => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing' => $this->swedishAddress( [ 'first_name' => 'Ordered' ] ),
				'klarna'  => true,
			]
		);

		if ( 'no-subscription' !== $scenario ) {
			$this->haveSubscriptionFor( $parent );
		}

		if ( $calls_klarna ) {
			$this->willCreateCustomerToken( 'customer-token-1', 'auth-token-1' );
		}

		$response = 'failed-purchase' === $scenario
			? new \WP_Error( 'kp_error', 'Klarna refused the purchase' )
			: [ 'order_id' => 'klarna-order-123' ];

		( new \KP_Subscription() )->add_recurring_token_to_order( $response, $parent->get_id(), 'auth-token-1' );

		$this->assertSame( $expected_token, (string) $this->reload( $parent )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );

		if ( ! $calls_klarna ) {
			$this->assertNoKlarnaRequests();
			return;
		}

		$request = $this->klarnaRequestTo( '/customer-token' );
		$this->assertSame( 'POST', $request['method'] );
		$this->assertStringEndsWith( '/payments/v1/authorizations/auth-token-1/customer-token', $request['url'] );
		$this->assertSame(
			'Ordered',
			$request['json']['billing_address']['given_name'],
			'The token is created against the order that bought the subscription.'
		);
	}

	/** @return array<string, array{0: string, 1: string, 2: bool}> */
	public function provide_tokenisation(): array {
		return [
			'a subscription purchase' => [ 'subscription', 'customer-token-1', true ],
			'a purchase that failed'  => [ 'failed-purchase', '', false ],
			'no subscription bought'  => [ 'no-subscription', '', false ],
		];
	}

	/**
	 * A renewal charged unattended: it must record its Klarna order id or it
	 * cannot be reconciled, and only a renewal Klarna accepted is paid.
	 *
	 * @dataProvider provide_renewals
	 */
	public function test_a_renewal_charges_the_recurring_token( ?string $fraud_status, string $subscription_status, string $renewal_status, string $note, bool $stores_klarna_order ): void {
		[ $subscription, $renewal ] = $this->haveRenewalDue();

		if ( null === $fraud_status ) {
			$this->willRejectWith( '/tokens/customer-token-1/order', 'The token was revoked' );
		} else {
			$this->willRespondWith(
				[
					'order_id'                  => 'klarna-renewal-1',
					'fraud_status'              => $fraud_status,
					'authorized_payment_method' => [ 'type' => 'invoice' ],
				],
				200,
				'/tokens/customer-token-1/order'
			);
			$this->willRetrieveKlarnaOrder( [ 'order_id' => 'klarna-renewal-1' ] );
		}

		ob_start();
		( new \KP_Subscription() )->process_scheduled_payment( 125.00, $renewal );
		ob_end_clean();

		// '/order' alone would also match the order-management lookup made afterwards.
		$request = $this->klarnaRequestTo( '/tokens/customer-token-1/order' );

		$this->assertSame( 'POST', $request['method'] );
		$this->assertStringEndsWith( '/customer-token/v1/tokens/customer-token-1/order', $request['url'] );
		$this->assertOrderHasNote( $renewal, $note );

		// The charge resolves the subscription, not the renewal order it was billed on.
		$this->assertSame( $subscription_status, $this->statusOf( $subscription ) );
		$this->assertSame( $renewal_status, $this->statusOf( $renewal ), 'Only Klarna\'s review may resolve a renewal it has not accepted.' );

		// The stored Klarna order id is what a pending order notification finds the renewal by.
		$this->assertSame(
			$stores_klarna_order ? 'klarna-renewal-1' : '',
			(string) $this->reload( $renewal )->get_meta( '_wc_klarna_order_id', true )
		);

		if ( 'ACCEPTED' === $fraud_status ) {
			$this->assertSame( 'klarna-renewal-1', $this->reload( $subscription )->get_transaction_id() );
		}

		$this->assertSame(
			'customer-token-1',
			(string) $this->reload( $renewal )->get_meta( \KP_Subscription::RECURRING_TOKEN ),
			'The token survives either way, so the next renewal can still be attempted.'
		);
	}

	/** @return array<string, array{0: string|null, 1: string, 2: string, 3: string, 4: bool}> */
	public function provide_renewals(): array {
		return [
			// A paid renewal reactivates the subscription rather than completing it.
			'accepted by Klarna'         => [ 'ACCEPTED', 'active', 'pending', 'Subscription payment made with Klarna. Klarna order id: klarna-renewal-1', true ],
			'pending review by Klarna'   => [ 'PENDING', 'on-hold', 'on-hold', 'Subscription payment with Klarna is pending review by Klarna. Klarna order id: klarna-renewal-1', true ],
			'no fraud status from Klarna' => [ '', 'on-hold', 'on-hold', 'Klarna did not confirm the subscription payment.', true ],
			'rejected by Klarna'         => [ 'REJECTED', 'failed', 'pending', 'Subscription payment was rejected by Klarna. Klarna order id: klarna-renewal-1', false ],
			'stopped by Klarna'          => [ 'STOPPED', 'failed', 'pending', 'Subscription payment was rejected by Klarna. Klarna order id: klarna-renewal-1', false ],
			'a refused charge'           => [ null, 'failed', 'pending', 'Subscription payment failed with Klarna. Reason:', false ],
		];
	}

	/**
	 * A renewal Klarna held for review is resolved by Klarna's verdict through
	 * the pending order listener, like any other order. Reactivating the
	 * subscription is left to WooCommerce Subscriptions, which this suite
	 * fakes, so only the renewal order is asserted.
	 *
	 * @dataProvider provide_review_verdicts
	 */
	public function test_a_renewal_held_for_review_is_resolved_by_klarnas_verdict( string $verdict, string $renewal_status, bool $paid ): void {
		// The legacy post datastore warns about the listener's meta_query, which WPTestCase fails on. HPOS does not.
		if ( ! kp_is_hpos_enabled() ) {
			$this->setExpectedIncorrectUsage( 'WC_Order_Data_Store_CPT::query' );
		}

		// A rejection mails the store admin.
		add_filter( 'pre_wp_mail', '__return_true' );

		[ , $renewal ] = $this->haveRenewalDue();

		$this->willRespondWith(
			[
				'order_id'                  => 'klarna-renewal-1',
				'fraud_status'              => 'PENDING',
				'authorized_payment_method' => [ 'type' => 'invoice' ],
			],
			200,
			'/tokens/customer-token-1/order'
		);
		$this->willRetrieveKlarnaOrder( [ 'order_id' => 'klarna-renewal-1' ] );

		ob_start();
		( new \KP_Subscription() )->process_scheduled_payment( 125.00, $renewal );
		ob_end_clean();

		$this->assertSame( 'on-hold', $this->statusOf( $renewal ), 'The renewal was not held for review to begin with.' );

		$this->willRetrieveKlarnaOrder( [ 'order_id' => 'klarna-renewal-1', 'fraud_status' => $verdict ] );

		\Krokedil\Klarna\OrderManagement\PendingOrders::notification_listener( 'klarna-renewal-1' );

		$this->assertSame( $renewal_status, $this->statusOf( $renewal ) );
		$this->assertSame( $paid, null !== $this->reload( $renewal )->get_date_paid() );
		$this->assertKlarnaRequestCount( 0, '/cancel', 'A renewal Klarna rejected is not cancelled at Klarna as well.' );
	}

	/** @return array<string, array{0: string, 1: string, 2: bool}> */
	public function provide_review_verdicts(): array {
		return [
			'accepted after review' => [ 'ACCEPTED', 'processing', true ],
			'rejected after review' => [ 'REJECTED', 'cancelled', false ],
		];
	}

	/**
	 * A replaced token, such as one minted when the customer pays a failed
	 * renewal, is noted on the subscription. A first or unchanged token is not.
	 *
	 * @dataProvider provide_token_notes
	 */
	public function test_a_replaced_token_is_noted_on_the_subscription( string $scenario, bool $noted ): void {
		$parent = $this->haveOrder(
			[
				'items'   => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing' => $this->swedishAddress(),
				'klarna'  => true,
			]
		);

		$subscription = $this->haveSubscriptionFor( $parent );

		if ( 'first-token' !== $scenario ) {
			\KP_Subscription::save_recurring_token( $parent->get_id(), 'customer-token-1' );
		}

		$renewal = $this->haveRenewalOrderFor(
			$this->reload( $subscription ),
			[ 'items' => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ], 'billing' => $this->swedishAddress() ]
		);

		switch ( $scenario ) {
			case 'first-token':
				\KP_Subscription::save_recurring_token( $parent->get_id(), 'customer-token-2' );
				break;
			case 'same-token':
				\KP_Subscription::save_recurring_token( $renewal->get_id(), 'customer-token-1' );
				break;
			case 'replaced-token':
				\KP_Subscription::save_recurring_token( $renewal->get_id(), 'customer-token-2' );
				break;
			case 'change-payment-method':
				\KP_Subscription::save_recurring_token( $subscription->get_id(), 'customer-token-2' );
				break;
		}

		if ( $noted ) {
			$this->assertOrderHasNote(
				$this->reload( $subscription ),
				sprintf( 'Recurring token for subscription: customer-token-2 (created for order %s).', $renewal->get_order_number() )
			);
		} else {
			$this->assertOrderHasNoNote( $this->reload( $subscription ), 'Recurring token for subscription' );
		}

		$expected_token = 'same-token' === $scenario ? 'customer-token-1' : 'customer-token-2';
		$this->assertSame( $expected_token, (string) $this->reload( $subscription )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function provide_token_notes(): array {
		return [
			'a failed renewal paid with a new token' => [ 'replaced-token', true ],
			'a renewal saving the same token'        => [ 'same-token', false ],
			'the first token of a sign-up'           => [ 'first-token', false ],
			// That flow adds its own "Recurring token created" note.
			'a changed payment method'               => [ 'change-payment-method', false ],
		];
	}

	public function test_the_owner_can_change_the_payment_method(): void {
		$owner        = self::factory()->user->create( [ 'role' => 'customer' ] );
		$subscription = $this->ownedBy( $owner, $this->haveSubscription() );
		wp_set_current_user( $owner );
		$this->willCreateCustomerToken( 'customer-token-new' );

		( new \KP_Subscription() )->change_payment_method( $subscription->get_id(), 'auth-token-1', $this->changePaymentNonce( $subscription->get_id() ) );

		$this->assertSame( 'customer-token-new', (string) $this->reload( $subscription )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );
	}

	/**
	 * The redirect must carry the nonce made for this subscription, so a crafted
	 * link with someone else's authorization token is refused even for the owner.
	 *
	 * @dataProvider provide_bad_nonces
	 */
	public function test_a_payment_method_change_without_a_valid_nonce_is_ignored( string $nonce_for ): void {
		$owner        = self::factory()->user->create( [ 'role' => 'customer' ] );
		$subscription = $this->ownedBy( $owner, $this->haveSubscription() );
		$subscription->update_meta_data( \KP_Subscription::RECURRING_TOKEN, 'customer-token-original' );
		$subscription->save();
		wp_set_current_user( $owner );
		$this->willCreateCustomerToken( 'customer-token-new' );

		$nonce = 'none' === $nonce_for ? '' : $this->changePaymentNonce( $subscription->get_id() + 1 );
		( new \KP_Subscription() )->change_payment_method( $subscription->get_id(), 'auth-token-1', $nonce );

		$this->assertNoKlarnaRequests( 'No customer token is created without a nonce for this subscription.' );
		$this->assertSame( 'customer-token-original', (string) $this->reload( $subscription )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );
	}

	/** @return array<string, array{0: string}> */
	public function provide_bad_nonces(): array {
		return [
			'no nonce'                         => [ 'none' ],
			'a nonce for another subscription' => [ 'other-subscription' ],
		];
	}

	/**
	 * Only the customer who owns the subscription can move its renewals to a new token.
	 *
	 * @dataProvider provide_other_visitors
	 */
	public function test_a_payment_method_change_by_anyone_else_is_ignored( string $visitor, bool $is_subscription ): void {
		$owner = self::factory()->user->create( [ 'role' => 'customer' ] );
		$order = $this->ownedBy( $owner, $is_subscription ? $this->haveSubscription() : $this->haveOrder() );
		$order->update_meta_data( \KP_Subscription::RECURRING_TOKEN, 'customer-token-original' );
		$order->save();

		wp_set_current_user( 'guest' === $visitor ? 0 : ( 'owner' === $visitor ? $owner : self::factory()->user->create( [ 'role' => 'customer' ] ) ) );
		// Klarna would hand out a token, so only the ownership check stands in the way.
		$this->willCreateCustomerToken( 'customer-token-new' );

		( new \KP_Subscription() )->change_payment_method( $order->get_id(), 'auth-token-1', $this->changePaymentNonce( $order->get_id() ) );

		$this->assertNoKlarnaRequests( 'No customer token is created for a subscription the visitor does not own.' );
		$this->assertSame( 'customer-token-original', (string) $this->reload( $order )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public function provide_other_visitors(): array {
		return [
			'another customer'              => [ 'another-customer', true ],
			'a guest'                       => [ 'guest', true ],
			'the owner, not a subscription' => [ 'owner', false ],
		];
	}

	/** The nonce the success URL carries, made for the current user. */
	/**
	 * A subscription on a recurring token with a renewal order due. WooCommerce
	 * Subscriptions puts the subscription on hold before it charges the renewal.
	 *
	 * @return array{0: \WC_Order, 1: \WC_Order} The subscription and its renewal order.
	 */
	private function haveRenewalDue(): array {
		$parent = $this->haveOrder(
			[
				'items'   => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing' => $this->swedishAddress(),
				'klarna'  => true,
			]
		);

		$subscription = $this->haveSubscriptionFor( $parent, [ 'status' => 'on-hold' ] );
		\KP_Subscription::save_recurring_token( $parent->get_id(), 'customer-token-1' );

		$renewal = $this->haveRenewalOrderFor(
			$this->reload( $subscription ),
			[ 'items' => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ], 'billing' => $this->swedishAddress() ]
		);

		return [ $subscription, $renewal ];
	}

	private function changePaymentNonce( int $subscription_id ): string {
		return wp_create_nonce( \KP_Subscription::change_payment_nonce_action( $subscription_id ) );
	}

	private function ownedBy( int $user_id, \WC_Order $order ): \WC_Order {
		$order->set_customer_id( $user_id );
		$order->save();

		return $this->reload( $order );
	}

	public function test_cancelling_a_subscription_cancels_the_token_at_klarna(): void {
		$parent = $this->haveOrder(
			[
				'items'   => [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ) ],
				'billing' => $this->swedishAddress(),
				'klarna'  => true,
			]
		);

		$subscription = $this->haveSubscriptionFor( $parent );
		\KP_Subscription::save_recurring_token( $parent->get_id(), 'customer-token-1' );

		$this->willRespondWith( [], 204, '/tokens/customer-token-1/status' );

		( new \KP_Subscription() )->cancel_scheduled_payment( $this->reload( $subscription ) );

		$request = $this->klarnaRequestTo( '/tokens/customer-token-1/status' );

		$this->assertSame( 'PATCH', $request['method'] );
		$this->assertStringEndsWith( '/customer-token/v1/tokens/customer-token-1/status', $request['url'] );
	}
}
