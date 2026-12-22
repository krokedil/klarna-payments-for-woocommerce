<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * Capture, cancel, update and refund. The four operations differ in endpoint and
 * body but share their guards, so most of this file is one provider over all four.
 *
 * @covers \Krokedil\Klarna\OrderManagement
 * @covers \Krokedil\Klarna\OrderManagement\Request\Request
 * @covers \WC_Gateway_Klarna_Payments::process_refund
 */
class OrderManagementTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	private const ENDPOINTS = [
		'capture' => [ '/captures', 'POST' ],
		'cancel'  => [ '/cancel', 'POST' ],
		'update'  => [ '/authorization', 'PATCH' ],
		'refund'  => [ '/refunds', 'POST' ],
	];

	private const AUTO_SETTINGS = [
		'capture' => 'kom_auto_capture',
		'cancel'  => 'kom_auto_cancel',
		'update'  => 'kom_auto_update',
	];

	/** @dataProvider provide_operations */
	public function test_the_operation_reaches_klarna( string $op ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		$this->assertTrue( $this->perform( $op, $order ) );

		list( $path, $method ) = self::ENDPOINTS[ $op ];
		$request               = $this->klarnaRequestTo( $path );

		$this->assertSame( $method, $request['method'] );
		$this->assertStringEndsWith( '/ordermanagement/v1/orders/klarna-order-123' . $path, $request['url'] );
		$this->assertStringEndsWith(
			'/ordermanagement/v1/orders/klarna-order-123',
			$this->klarnaRequests()[0]['url'],
			'Every operation looks the Klarna order up first.'
		);
		// A capture looks the order up again afterwards, to note whether it is fully captured.
		$this->assertKlarnaRequestCount( 'capture' === $op ? 3 : 2 );
	}

	/**
	 * Klarna segments its API traffic by integration and platform version from this header.
	 *
	 * @dataProvider provide_operations
	 */
	public function test_the_operation_tags_itself_with_the_integration_metadata( string $op ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		$this->assertTrue( $this->perform( $op, $order ) );

		$this->assertIntegrationMetadata( $this->klarnaRequestTo( self::ENDPOINTS[ $op ][0] ) );
		$this->assertIntegrationMetadata( $this->klarnaRequests()[0], null );
	}

	/** @return array<string, array{0: string}> */
	public function provide_operations(): array {
		return [ 'capture' => [ 'capture' ], 'cancel' => [ 'cancel' ], 'update' => [ 'update' ], 'refund' => [ 'refund' ] ];
	}

	/**
	 * @dataProvider provide_request_bodies
	 */
	public function test_the_request_body_matches_the_snapshot( string $op, string $store ): void {
		if ( 'us' === $store ) {
			$this->configureUsStoreForOrderManagement();
		}

		$order = $this->haveOrderFor( $op, 'us' === $store );
		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertRequestMatchesSnapshot(
			$this->klarnaRequestTo( self::ENDPOINTS[ $op ][0] ),
			sprintf( 'om-%s-%s', $op, $store ),
			[ '<refund-id>' => $this->refundIdOf( $order ), '<order-number>' => $order->get_order_number() ]
		);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_request_bodies(): array {
		return [
			'capture, SE' => [ 'capture', 'se' ],
			'capture, US' => [ 'capture', 'us' ],
			'update, SE'  => [ 'update', 'se' ],
			'refund, SE'  => [ 'refund', 'se' ],
			'refund, US'  => [ 'refund', 'us' ],
		];
	}

	public function test_the_amounts_always_add_up_to_the_order_lines(): void {
		$order = $this->haveCapturableKlarnaOrder(
			[
				'items'    => [
					[ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 2 ],
					[ $this->haveSimpleProduct( [ 'price' => '49.50' ] ), 1 ],
				],
				'shipping' => [ 'total' => '50.00' ],
				'fees'     => [ [ 'total' => '10.00' ] ],
				'status'   => 'on-hold',
			]
		);

		$this->willSucceed( 'update' );
		$this->perform( 'update', $order );

		$body = $this->klarnaRequestTo( '/authorization' )['json'];

		$this->assertEquals(
			$body['order_amount'],
			array_sum( array_column( $body['order_lines'], 'total_amount' ) ),
			'Klarna rejects a request whose lines do not add up to the amount.'
		);
		$this->assertEquals(
			$body['order_tax_amount'],
			array_sum( array_column( $body['order_lines'], 'total_tax_amount' ) )
		);
	}

	/**
	 * The WooCommerce hook each operation is wired to in production.
	 *
	 * @dataProvider provide_wiring
	 */
	public function test_the_woocommerce_hook_drives_the_operation( string $op, string $trigger ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		if ( 'saved_items' === $trigger ) {
			do_action( 'woocommerce_saved_order_items', $order->get_id(), [] );
		} else {
			$order->update_status( $trigger );
		}

		$this->assertKlarnaRequestCount( 1, self::ENDPOINTS[ $op ][0] );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_wiring(): array {
		return [
			'completing the order captures' => [ 'capture', 'completed' ],
			'cancelling the order cancels'  => [ 'cancel', 'cancelled' ],
			'saving the items updates'      => [ 'update', 'saved_items' ],
		];
	}

	/**
	 * @dataProvider provide_switchable_operations
	 */
	public function test_an_operation_is_skipped_when_it_is_switched_off( string $op, $expected ): void {
		$this->haveKlarnaCredentials( 'se', [ self::AUTO_SETTINGS[ $op ] => 'no' ] );

		$order = $this->haveOrderFor( $op );

		$this->assertSame( $expected, $this->perform( $op, $order ) );
		$this->assertNoKlarnaRequests();
	}

	/**
	 * A merchant clicking the button in wp-admin overrides the automatic setting.
	 *
	 * @dataProvider provide_switchable_operations
	 */
	public function test_a_merchant_action_overrides_the_setting( string $op ): void {
		$this->haveKlarnaCredentials( 'se', [ self::AUTO_SETTINGS[ $op ] => 'no' ] );

		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );

		$this->assertTrue( $this->perform( $op, $order, true ) );
		$this->assertKlarnaRequestCount( 1, self::ENDPOINTS[ $op ][0] );
	}

	/** @return array<string, array{0: string, 1: bool|null}> */
	public function provide_switchable_operations(): array {
		return [
			// Capture notes the skip and returns null; the other two treat it as a no-op success.
			'capture' => [ 'capture', null ],
			'cancel'  => [ 'cancel', true ],
			'update'  => [ 'update', true ],
		];
	}

	/**
	 * The guards that stop an operation before Klarna is ever contacted.
	 *
	 * @dataProvider provide_ineligible_orders
	 */
	public function test_an_ineligible_order_is_left_alone( string $op, string $guard, ?string $error_code, ?string $note ): void {
		$order = $this->haveOrderFor( $op );
		$this->applyGuard( $order, $guard );

		$result = $this->perform( $op, $order );

		if ( null === $error_code ) {
			$this->assertEmpty( $result ); // Can be both null or false if error code is null. So check for empty instead of assertNull.
		} else {
			$this->assertWpErrorCode( $error_code, $result );
		}

		$this->assertNoKlarnaRequests();

		if ( null !== $note ) {
			$this->assertOrderHasNote( $order, $note );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: string|null, 3: string|null}> */
	public function provide_ineligible_orders(): array {
		$disconnected = 'Klarna %s request was not sent because order management is disabled for this order.';

		return [
			'capture, another gateway'   => [ 'capture', 'other-gateway', null, null ],
			'cancel, another gateway'    => [ 'cancel', 'other-gateway', 'not_klarna_order', null ],
			'update, another gateway'    => [ 'update', 'other-gateway', null, null ],
			'refund, another gateway'    => [ 'refund', 'other-gateway', null, null ],
			'capture, disconnected'      => [ 'capture', 'disconnected', 'order_sync_off', sprintf( $disconnected, 'capture' ) ],
			'cancel, disconnected'       => [ 'cancel', 'disconnected', 'order_sync_off', null ],
			'update, disconnected'       => [ 'update', 'disconnected', 'order_sync_off', null ],
			'refund, disconnected'       => [ 'refund', 'disconnected', 'order_sync_off', null ],
			'capture, unpaid'            => [ 'capture', 'unpaid', 'not_paid', null ],
			'cancel, unpaid'             => [ 'cancel', 'unpaid', 'not_paid', null ],
			'update, unpaid'             => [ 'update', 'unpaid', 'not_paid', null ],
			'capture, already captured'  => [ 'capture', 'captured', 'already_captured', 'Klarna order has already been captured.' ],
			'capture, no klarna order id' => [ 'capture', 'no-klarna-id', 'klarna_id_missing', 'Klarna order ID is missing, Klarna order could not be captured at this time.' ],
			'cancel, rejected in pending flow' => [ 'cancel', 'pending-to-cancelled', 'rejected_in_pending_flow', null ],
			'update, status not allowed' => [ 'update', 'processing', 'not_allowed_status', null ],
			'refund, never captured'     => [ 'refund', 'no-capture-id', 'not_captured', 'Klarna order has not been captured and cannot be refunded.' ],
		];
	}

	public function test_an_order_without_a_klarna_order_id_is_put_on_hold(): void {
		$order = $this->haveOrderFor( 'capture' );
		$this->applyGuard( $order, 'no-klarna-id' );

		$this->perform( 'capture', $order );

		$this->assertSame( 'on-hold', $this->statusOf( $order ) );
	}

	/**
	 * What Klarna's own status says the operation may do.
	 *
	 * @dataProvider provide_klarna_statuses
	 */
	public function test_the_klarna_order_status_decides_whether_the_operation_runs(
		string $op,
		array $klarna_order,
		$expected,
		?string $note
	): void {
		$order = $this->haveOrderFor( $op );

		$this->willRetrieveKlarnaOrder( $klarna_order );

		$result = $this->perform( $op, $order );

		if ( is_string( $expected ) ) {
			$this->assertWpErrorCode( $expected, $result );
		} else {
			$this->assertSame( $expected, $result );
		}

		$this->assertKlarnaRequestCount( 1, '', 'Only the lookup; the operation itself must not be sent.' );

		if ( null !== $note ) {
			$this->assertOrderHasNote( $order, $note );
		}
	}

	/** @return array<string, array{0: string, 1: array, 2: mixed, 3: string|null}> */
	public function provide_klarna_statuses(): array {
		return [
			'capture, cancelled at klarna'  => [ 'capture', [ 'status' => 'CANCELLED' ], 'klarna_order_cancelled', 'Klarna order failed to capture, the order has already been canceled' ],
			'capture, pending fraud review' => [ 'capture', [ 'fraud_status' => 'PENDING' ], 'pending_fraud_review', 'Klarna order is pending review and could not be captured at this time.' ],
			'cancel, fully captured'        => [ 'cancel', [ 'status' => 'CAPTURED' ], 'already_captured', 'The Klarna order cannot be cancelled due to it already being captured.' ],
			'cancel, partially captured'    => [ 'cancel', [ 'status' => 'PART_CAPTURED' ], 'already_captured', 'The Klarna order cannot be cancelled due to it already being captured.' ],
			'cancel, already cancelled'     => [ 'cancel', [ 'status' => 'CANCELLED' ], 'already_cancelled', 'Klarna order has already been cancelled.' ],
			'update, cancelled at klarna'   => [ 'update', [ 'status' => 'CANCELLED' ], 'klarna_order_not_editable', 'Klarna order lines were not updated because the Klarna order status is CANCELLED.' ],
			'update, fully captured'        => [ 'update', [ 'status' => 'CAPTURED' ], 'klarna_order_not_editable', 'Klarna order lines were not updated because the Klarna order status is CAPTURED.' ],
			'update, partially captured'    => [ 'update', [ 'status' => 'PART_CAPTURED' ], 'klarna_order_not_editable', 'Klarna order lines were not updated because the Klarna order status is PART_CAPTURED.' ],
			'refund, never captured'        => [ 'refund', [ 'status' => 'AUTHORIZED' ], 'not_captured', 'Klarna order has not been captured and cannot be refunded.' ],
			'refund, cancelled'             => [ 'refund', [ 'status' => 'CANCELLED' ], 'not_captured', 'Klarna order has not been captured and cannot be refunded.' ],
			'refund, expired'               => [ 'refund', [ 'status' => 'EXPIRED' ], 'not_captured', 'Klarna order has not been captured and cannot be refunded.' ],
		];
	}

	/**
	 * @dataProvider provide_lookup_failures
	 */
	public function test_a_failed_lookup_stops_the_operation( string $op, string $note ): void {
		$order = $this->haveOrderFor( $op );

		$this->willFailToRetrieveKlarnaOrder();

		$this->assertWpErrorCode( 'object_error', $this->perform( $op, $order ) );
		$this->assertKlarnaRequestCount( 1, '', 'Acting on an order whose state is unknown is not safe.' );
		$this->assertOrderHasNote( $order, $note . ' cURL error 28: Operation timed out' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_lookup_failures(): array {
		return [
			'capture' => [ 'capture', 'Klarna order could not be captured due to an error:' ],
			'cancel'  => [ 'cancel', 'Klarna order could not be cancelled due to an error:' ],
			'update'  => [ 'update', 'Klarna order could not be updated due to an error:' ],
		];
	}

	/** Klarna never answered, so the error is all support has to go on. */
	public function test_a_request_that_timed_out_is_logged(): void {
		$this->haveLoggingEnabled();
		$order = $this->haveOrderFor( 'capture' );

		$this->willFailToRetrieveKlarnaOrder();

		KP_WC()->order_management->retrieve_klarna_order( $order->get_id() );

		$this->assertSame(
			[ 'error' => [ 'code' => 'http_request_failed', 'message' => 'cURL error 28: Operation timed out' ] ],
			$this->loggedEntry( 'Retrieve Klarna order' )['response']['body']
		);
		$this->assertStringNotContainsString( 'Basic ', $this->loggedText(), 'The auth header rides in the error data and must stay out.' );
	}

	public function test_a_request_that_was_never_sent_is_logged(): void {
		$this->haveLoggingEnabled();
		$order = $this->haveOrderFor( 'capture' );

		$this->setKlarnaSettings( array_merge( get_option( self::KP_SETTINGS_OPTION ), [ 'test_shared_secret_se' => '' ] ) );

		$this->assertWpErrorCode( 'missing_credentials', KP_WC()->order_management->retrieve_klarna_order( $order->get_id() ) );
		$this->assertSame(
			[ 'error' => [ 'code' => 'missing_credentials', 'message' => 'Klarna Payments credentials are missing' ] ],
			$this->loggedEntry( 'Retrieve Klarna order' )['response']['body']
		);
		$this->assertNoKlarnaRequests( 'Without credentials there is nothing to send.' );
	}

	/**
	 * Orders filed under their market before the EU sets were combined must still be signed by the combined set.
	 *
	 * @dataProvider provide_order_credentials
	 */
	public function test_the_operation_is_signed_by_the_credential_set_the_order_belongs_to(
		array $sets,
		bool $combine,
		array $meta,
		string $expected
	): void {
		$order = $this->haveOrderFor( 'capture' );
		$order->delete_meta_data( '_wc_klarna_country' );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();

		$this->haveKlarnaCredentialsForSets( $sets, $combine ? [ 'combine_eu_credentials' => 'yes' ] : [] );
		$this->willRetrieveKlarnaOrder();

		$result = KP_WC()->order_management->retrieve_klarna_order( $order->get_id() );

		$this->assertFalse( is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame(
			'Basic ' . base64_encode( $expected ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			$this->klarnaRequests()[0]['headers']['Authorization']
		);
	}

	/** @return array<string, array{0: array<int, string>, 1: bool, 2: array<string, string>, 3: string}> */
	public function provide_order_credentials(): array {
		return [
			'combined, an order filed under its credentials country' => [ [ 'eu' ], true, [ '_wc_klarna_credentials_country' => 'se' ], 'mid-eu:secret-eu' ],
			'combined, an order filed under its market only'         => [ [ 'eu' ], true, [ '_wc_klarna_country' => 'SE' ], 'mid-eu:secret-eu' ],
			'combined, an order filed under the combined set'        => [ [ 'eu' ], true, [ '_wc_klarna_credentials_country' => 'eu' ], 'mid-eu:secret-eu' ],
			'combined, a set outside the EU is left alone'           => [ [ 'eu', 'us' ], true, [ '_wc_klarna_credentials_country' => 'us' ], 'mid-us:secret-us' ],
			'the sets apart'                                         => [ [ 'se' ], false, [ '_wc_klarna_credentials_country' => 'se' ], 'mid-se:secret-se' ],
			'credentials stored on the order win'                    => [
				[ 'eu' ],
				true,
				[
					'_wc_klarna_credentials_country' => 'se',
					'_wc_klarna_merchant_id'         => 'mid-order',
					'_wc_klarna_shared_secret'       => 'secret-order',
				],
				'mid-order:secret-order',
			],
		];
	}

	/**
	 * @dataProvider provide_rejections
	 */
	public function test_klarna_rejecting_the_operation_is_noted( string $op, string $reason, string $error_code, string $note, ?string $unset_meta ): void {
		$order = $this->haveOrderFor( $op );

		$this->willRetrieveKlarnaOrder( $this->lookupFor( $op ) );
		$this->willRejectWith( self::ENDPOINTS[ $op ][0], $reason );

		$this->assertWpErrorCode( $error_code, $this->perform( $op, $order ) );
		$this->assertOrderHasNote( $order, $note );

		if ( null !== $unset_meta ) {
			$this->assertSame( '', $this->reload( $order )->get_meta( $unset_meta ), 'A failed operation must not look like it succeeded.' );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string|null}> */
	public function provide_rejections(): array {
		return [
			'capture' => [ 'capture', 'Order is not in a capturable state.', 'capture_failed', 'Could not capture Klarna order. Order is not in a capturable state.', '_wc_klarna_capture_id' ],
			'cancel'  => [ 'cancel', 'Order has already been captured', 'unknown_error', 'Could not cancel Klarna order. Order has already been captured.', '_wc_klarna_cancelled' ],
			'update'  => [ 'update', 'Amount exceeds the authorized amount', 'unknown_error', 'Could not update Klarna order lines: Amount exceeds the authorized amount.', null ],
			'refund'  => [ 'refund', 'Refund amount is higher than remaining captured amount', 'refund_failed', 'Could not refund Klarna order. Refund amount is higher than remaining captured amount.', null ],
		];
	}

	/**
	 * Klarna's error code, not the wording of its message, decides what the merchant is told.
	 *
	 * @dataProvider provide_capture_rejections
	 */
	public function test_a_rejected_capture_is_explained_by_klarnas_error_code( int $status, string $error_code, string $message, string $note, int $store_decimals = 2 ): void {
		update_option( 'woocommerce_price_num_decimals', $store_decimals );
		$order = $this->haveOrderFor( 'capture' );

		$this->willRetrieveKlarnaOrder( [ 'remaining_authorized_amount' => 16317 ] );
		$this->willRejectWith( '/captures', $message, $status, [ 'error_code' => $error_code ] );

		$this->assertWpErrorCode( 'capture_failed', $this->perform( 'capture', $order ) );
		$this->assertSame( 'on-hold', $this->statusOf( $order ) );
		$remaining = wc_price( 163.17, [ 'currency' => 'SEK', 'decimals' => 2 ] );
		// WooCommerce appends the status change, so this pins the note's whole ending.
		$this->assertOrderHasNote( $order, str_replace( '<remaining>', $remaining, $note ) . ' Order status changed from Processing to On hold.' );
	}

	/** @return array<string, array{0: int, 1: string, 2: string, 3: string, 4?: int}> */
	public function provide_capture_rejections(): array {
		return [
			'the customer could not be charged'           => [ 403, 'PAYMENT_METHOD_FAILED', 'Payment method failed.', 'Klarna could not charge the customer. Please try again later. If that still fails, the customer may have to create a new subscription or add funds to their payment method if they wish to continue.' ],
			'more than the remaining amount'              => [ 403, 'CAPTURE_NOT_ALLOWED', 'Captured amount is higher than the remaining authorized amount. Capture not possible.', 'Could not capture Klarna order. Captured amount is higher than the remaining authorized amount. Capture not possible. Remaining authorized amount: <remaining>.' ],
			'more than the remaining amount, reworded'    => [ 403, 'CAPTURE_NOT_ALLOWED', 'Capture exceeds the authorization', 'Could not capture Klarna order. Capture exceeds the authorization. Remaining authorized amount: <remaining>.' ],
			'more than the remaining amount, no decimals' => [ 403, 'CAPTURE_NOT_ALLOWED', 'Capture not possible.', 'Could not capture Klarna order. Capture not possible. Remaining authorized amount: <remaining>.', 0 ],
			'any other error, without a full stop'        => [ 500, 'INTERNAL_ERROR', 'Something went wrong', 'Could not capture Klarna order. Something went wrong.' ],
			'any other error, ending in an ellipsis'      => [ 500, 'INTERNAL_ERROR', 'Something went wrong...', 'Could not capture Klarna order. Something went wrong...' ],
		];
	}

	/**
	 * @dataProvider provide_body_filters
	 */
	public function test_the_request_body_can_be_filtered( string $op, string $filter, string $key, $value ): void {
		$order = $this->haveOrderFor( $op );

		// The refund filter is handed the order lines themselves, not the whole body.
		$replaces_everything = 'refund' === $op;

		add_filter(
			$filter,
			static function ( $data ) use ( $key, $value, $replaces_everything ) {
				if ( $replaces_everything ) {
					return $value;
				}

				$data[ $key ] = $value;

				return $data;
			}
		);

		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertSame( $value, $this->klarnaRequestTo( self::ENDPOINTS[ $op ][0] )['json'][ $key ] );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3: mixed}> */
	public function provide_body_filters(): array {
		return [
			'capture' => [ 'capture', 'kom_order_capture_args', 'captured_amount', 1 ],
			'update'  => [ 'update', 'kom_order_update_args', 'order_amount', 1 ],
			'refund'  => [ 'refund', 'kom_refund_order_args', 'order_lines', [ [ 'type' => 'replaced' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_success_records
	 */
	public function test_a_successful_operation_records_itself_on_the_order( string $op, string $note, ?array $meta ): void {
		$order = $this->haveOrderFor( $op );
		$this->willSucceed( $op );
		$this->perform( $op, $order );

		$this->assertOrderHasNote( $order, $note );

		if ( null !== $meta ) {
			$this->assertSame( $meta[1], $this->reload( $order )->get_meta( $meta[0] ) );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: array|null}> */
	public function provide_success_records(): array {
		return [
			'capture records the capture id' => [ 'capture', 'Capture ID: capture-123', [ '_wc_klarna_capture_id', 'capture-123' ] ],
			'cancel flags the order'         => [ 'cancel', 'Klarna order cancelled.', [ '_wc_klarna_cancelled', 'yes' ] ],
			'update notes the edit'          => [ 'update', 'Klarna order updated.', null ],
		];
	}

	/**
	 * The store is Swedish and the order is in euros, so the symbol proves the note
	 * reads the order rather than the store.
	 */
	public function test_a_refund_note_quotes_the_orders_own_currency(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );
		$this->perform( 'refund', $order );

		$this->assertOrderHasNote(
			$order,
			'Processing a refund of ' . wc_price( 125.00, [ 'currency' => 'EUR' ] ) . ' with Klarna.'
		);
	}

	public function test_force_full_capture_lets_klarna_decide_the_amount(): void {
		$this->haveKlarnaCredentials( 'se', [ 'kom_force_full_capture' => 'yes' ] );

		$order = $this->haveOrderFor( 'capture' );

		// Part of the order was already captured in the Merchant Portal.
		$this->willRetrieveKlarnaOrder( [ 'status' => 'PART_CAPTURED', 'remaining_authorized_amount' => 16317 ] );
		$this->willCapture();
		$this->willRetrieveKlarnaOrder( [ 'status' => 'CAPTURED', 'remaining_authorized_amount' => 0 ] );

		$this->assertTrue( $this->perform( 'capture', $order ) );

		$body = $this->klarnaRequestTo( '/captures' )['json'];
		$this->assertSame( 16317, $body['captured_amount'] );
		$this->assertArrayNotHasKey( 'order_lines', $body, 'Lines that do not match the authorised amount would be rejected.' );
		$this->assertOrderHasNote(
			$order,
			sprintf(
				'Klarna order captured. Captured amount: %s (order total: %s). Capture ID: capture-123. The Klarna order is fully captured.',
				$this->sek( 163.17 ),
				$this->sek( (float) $order->get_total() )
			)
		);
	}

	public function test_a_capture_of_the_order_total_does_not_repeat_the_amount(): void {
		$order = $this->haveOrderFor( 'capture' );
		$this->willSucceed( 'capture' );

		$this->assertTrue( $this->perform( 'capture', $order ) );

		$this->assertOrderHasNote(
			$order,
			sprintf( 'Klarna order captured. Captured amount: %s. Capture ID: capture-123. The Klarna order is fully captured.', $this->sek( (float) $order->get_total() ) )
		);
		$this->assertOrderHasNoNote( $order, 'order total:' );
	}

	/** The note quotes what was sent, so a filtered amount shows up as a difference. */
	public function test_a_filtered_capture_amount_is_noted_with_what_remains(): void {
		$order = $this->haveOrderFor( 'capture' );

		add_filter(
			'kom_order_capture_args',
			static function ( $data ) {
				$data['captured_amount'] = 12250;
				return $data;
			}
		);

		$this->willRetrieveKlarnaOrder();
		$this->willCapture();
		$this->willRetrieveKlarnaOrder( [ 'status' => 'PART_CAPTURED', 'remaining_authorized_amount' => 12750 ] );

		$this->assertTrue( $this->perform( 'capture', $order ) );

		$this->assertOrderHasNote(
			$order,
			sprintf(
				'Captured amount: %s (order total: %s). Capture ID: capture-123. The Klarna order is not fully captured. Remaining authorized amount: %s.',
				$this->sek( 122.50 ),
				$this->sek( (float) $order->get_total() ),
				$this->sek( 127.50 )
			)
		);
	}

	/** The capture itself went through, so failing to check its status must not undo it. */
	public function test_a_failed_status_check_after_capture_still_counts_as_captured(): void {
		$order = $this->haveOrderFor( 'capture' );

		$this->willRetrieveKlarnaOrder();
		$this->willCapture();
		$this->willFailToRetrieveKlarnaOrder();

		$this->assertTrue( $this->perform( 'capture', $order ) );

		$this->assertSame( 'capture-123', $this->reload( $order )->get_meta( '_wc_klarna_capture_id' ) );
		$this->assertOrderHasNote( $order, 'Capture ID: capture-123. The capture status of the Klarna order could not be checked.' );
	}

	public function test_a_capture_made_outside_woocommerce_is_adopted(): void {
		$order = $this->haveOrderFor( 'capture' );

		$this->willRetrieveKlarnaOrder(
			[
				'status'   => 'CAPTURED',
				'captures' => [ [ 'capture_id' => 'capture-out-of-band', 'captured_at' => '2026-01-02T10:00:00Z' ] ],
			]
		);

		$this->assertWpErrorCode( 'already_captured', $this->perform( 'capture', $order ) );
		$this->assertSame(
			'capture-out-of-band',
			$this->reload( $order )->get_meta( '_wc_klarna_capture_id' ),
			'A capture made elsewhere is adopted, so the order can still be refunded.'
		);
	}

	public function test_the_allowed_update_statuses_can_be_widened_by_a_filter(): void {
		$order = $this->haveOrderFor( 'update' );
		$order->set_status( 'processing' );
		$order->save();

		add_filter(
			'kom_allowed_update_statuses',
			static function ( $statuses ) {
				$statuses[] = 'processing';
				return $statuses;
			}
		);

		$this->willSucceed( 'update' );

		$this->assertTrue( $this->perform( 'update', $order ) );
		$this->assertKlarnaRequestCount( 1, '/authorization' );
	}

	public function test_saving_a_new_recurring_token_never_reaches_klarna(): void {
		$order = $this->haveOrderFor( 'update' );
		$order->update_meta_data( \KP_Subscription::RECURRING_TOKEN, 'token-old' );
		$order->save();

		$this->typeOrderAsSubscription( $order );

		$result = KP_WC()->order_management->update_klarna_order_items(
			$order->get_id(),
			[ \KP_Subscription::RECURRING_TOKEN => 'token-new' ]
		);

		$this->assertTrue( $result );
		$this->assertSame( 'token-new', $this->reload( $order )->get_meta( \KP_Subscription::RECURRING_TOKEN ) );
		$this->assertOrderHasNote( $order, 'updated the subscription recurring token from "token-old" to "token-new"' );
		$this->assertNoKlarnaRequests( 'The merchant cannot have edited the lines in the same save.' );
	}

	public function test_refunding_through_the_gateway_refunds_the_klarna_order(): void {
		$order = $this->haveOrderFor( 'refund' );
		$this->willSucceed( 'refund' );

		$gateway = WC()->payment_gateways()->payment_gateways()['klarna_payments'];

		$this->assertTrue( $gateway->process_refund( $order->get_id(), '125.00', 'Damaged in transit' ) );

		$body = $this->klarnaRequestTo( '/refunds' )['json'];
		$this->assertSame( 'Damaged in transit', $body['description'] );
		$this->assertEquals( 12500, $body['refunded_amount'] );
	}

	public function test_a_return_fee_is_named_in_the_refund_note(): void {
		$order = $this->haveOrderFor( 'refund' );

		// Stands in for RequestPostRefund's own callback, which reads $_POST and so never runs under CLI.
		add_filter( 'klarna_applied_return_fees', static fn() => [ 'amount' => 50.0, 'tax_amount' => 12.5 ] );

		$this->willSucceed( 'refund' );
		$this->perform( 'refund', $order );

		$this->assertOrderHasNote(
			$order,
			sprintf(
				'Processing a refund of %1$s with Klarna (original amount of %2$s - return fee of %3$s).',
				wc_price( 125.00, [ 'currency' => 'EUR' ] ),
				wc_price( 187.50, [ 'currency' => 'EUR' ] ),
				wc_price( 62.50, [ 'currency' => 'EUR' ] )
			)
		);
	}

	public function test_a_line_change_through_the_rest_api_updates_the_klarna_order(): void {
		$order = $this->haveOrderFor( 'update' );
		$this->willRetrieveKlarnaOrder();
		$this->willSucceed( 'update' );

		$response = $this->putOrder( $order, [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'updated', $response->get_headers()['X-Klarna-Order-Sync'] ?? null );
		$this->assertKlarnaRequestCount( 1, '/authorization', 'One PATCH per request, the order note it saves must not trigger another.' );
		$this->assertEquals(
			(int) round( (float) $this->reload( $order )->get_total() * 100 ),
			$this->klarnaRequestTo( '/authorization' )['json']['order_amount'],
			'Klarna gets the total WooCommerce saved.'
		);
		$this->assertOrderHasNote( $order, 'Klarna order updated.' );
	}

	/**
	 * @dataProvider provide_rest_updates_without_line_changes
	 */
	public function test_a_rest_update_without_line_changes_leaves_klarna_alone( array $body ): void {
		$order = $this->haveOrderFor( 'update' );

		$response = $this->putOrder( $order, $body );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'X-Klarna-Order-Sync', $response->get_headers() );
		$this->assertNoKlarnaRequests();
	}

	/** @return array<string, array{0: array}> */
	public function provide_rest_updates_without_line_changes(): array {
		return [
			'meta data only'  => [ [ 'meta_data' => [ [ 'key' => 'erp_reference', 'value' => 'ERP-1' ] ] ] ],
			'status only'     => [ [ 'status' => 'processing' ] ],
			'customer note'   => [ [ 'customer_note' => 'Leave at the door' ] ],
		];
	}

	/**
	 * Woo has not saved anything yet, so a refusal keeps both orders in step.
	 *
	 * @dataProvider provide_rest_line_changes_klarna_cannot_take
	 */
	public function test_a_rest_line_change_klarna_cannot_take_is_refused_before_saving( string $guard, array $body, string $error_code ): void {
		$order = $this->haveOrderFor( 'update' );
		$this->applyGuard( $order, $guard );
		$total = $this->reload( $order )->get_total();

		$response = $this->putOrder( $order, array_merge( [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ], $body ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $error_code, $response->get_data()['code'] );
		$this->assertSame( $total, $this->reload( $order )->get_total(), 'The WooCommerce order must be left as it was.' );
		$this->assertNoKlarnaRequests();
	}

	/** @return array<string, array{0: string, 1: array, 2: string}> */
	public function provide_rest_line_changes_klarna_cannot_take(): array {
		return [
			'klarna order is already captured' => [ 'captured', [], 'klarna_order_already_captured' ],
		];
	}

	/**
	 * A capture or cancellation made in the Merchant Portal or by an ERP leaves no trace in WooCommerce.
	 *
	 * @dataProvider provide_klarna_orders_changed_outside_woocommerce
	 */
	public function test_a_rest_line_change_is_refused_when_klarna_has_moved_on( string $klarna_status, string $error_code ): void {
		$order = $this->haveOrderFor( 'update' );
		$total = $this->reload( $order )->get_total();
		$this->willRetrieveKlarnaOrder( [ 'status' => $klarna_status ] );

		$response = $this->putOrder( $order, [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ] );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( $error_code, $response->get_data()['code'] );
		$this->assertSame( $total, $this->reload( $order )->get_total(), 'The WooCommerce order must be left as it was.' );
		$this->assertKlarnaRequestCount( 1, '', 'Only the lookup; nothing may be sent to Klarna.' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function provide_klarna_orders_changed_outside_woocommerce(): array {
		return [
			'captured at klarna'           => [ 'CAPTURED', 'klarna_order_already_captured' ],
			'partially captured at klarna' => [ 'PART_CAPTURED', 'klarna_order_already_captured' ],
			'cancelled at klarna'          => [ 'CANCELLED', 'klarna_order_cancelled' ],
		];
	}

	public function test_a_rest_line_change_is_not_blocked_when_klarna_cannot_be_reached_before_saving(): void {
		$order = $this->haveOrderFor( 'update' );
		$this->willFailToRetrieveKlarnaOrder();
		$this->willSucceed( 'update' );

		$response = $this->putOrder( $order, [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'updated', $response->get_headers()['X-Klarna-Order-Sync'] ?? null, 'The update after saving looks the order up again.' );
		$this->assertKlarnaRequestCount( 1, '/authorization' );
	}

	/**
	 * The REST API needs no on-hold status to change an order, so neither does the Klarna sync.
	 *
	 * @dataProvider provide_order_statuses_for_rest_line_changes
	 */
	public function test_a_rest_line_change_updates_klarna_whatever_the_order_status( string $status, array $body ): void {
		$order = $this->haveOrderFor( 'update' );
		$order->set_status( $status );
		$order->save();
		$this->willRetrieveKlarnaOrder();
		$this->willRetrieveKlarnaOrder();
		$this->willSucceed( 'update' );

		$response = $this->putOrder( $order, array_merge( [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ], $body ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'updated', $response->get_headers()['X-Klarna-Order-Sync'] ?? null );
		$this->assertKlarnaRequestCount( 1, '/authorization' );
		$this->assertOrderHasNote( $order, 'Klarna order updated.' );
	}

	/** @return array<string, array{0: string, 1: array}> */
	public function provide_order_statuses_for_rest_line_changes(): array {
		return [
			'processing'                    => [ 'processing', [] ],
			'on-hold'                       => [ 'on-hold', [] ],
			'processing, put on hold'       => [ 'processing', [ 'status' => 'on-hold' ] ],
			'on-hold, moved to processing'  => [ 'on-hold', [ 'status' => 'processing' ] ],
		];
	}

	/**
	 * @dataProvider provide_orders_not_synced_to_klarna
	 */
	public function test_a_rest_line_change_on_an_order_klarna_does_not_manage_is_saved_as_usual( string $guard ): void {
		$order = $this->haveOrderFor( 'update' );
		$this->applyGuard( $order, 'processing' );
		$this->applyGuard( $order, $guard );

		if ( 'auto-update-off' === $guard ) {
			$this->setKlarnaSettings( array_merge( get_option( self::KP_SETTINGS_OPTION ), [ 'kom_auto_update' => 'no' ] ) );
		}

		$response = $this->putOrder( $order, [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'X-Klarna-Order-Sync', $response->get_headers() );
		$this->assertNoKlarnaRequests();
	}

	/** @return array<string, array{0: string}> */
	public function provide_orders_not_synced_to_klarna(): array {
		return [
			'another gateway'       => [ 'other-gateway' ],
			'disconnected'          => [ 'disconnected' ],
			'automatic update off'  => [ 'auto-update-off' ],
			'unpaid'                => [ 'unpaid' ],
		];
	}

	public function test_klarna_rejecting_a_rest_line_change_is_reported_to_the_client(): void {
		$order = $this->haveOrderFor( 'update' );
		$this->willRetrieveKlarnaOrder();
		$this->willRetrieveKlarnaOrder();
		$this->willRejectWith( '/authorization', 'Amount exceeds the authorized amount' );

		$response = $this->putOrder( $order, [ 'line_items' => [ $this->lineChange( $order, 3 ) ] ] );
		$headers  = $response->get_headers();

		$this->assertSame( 200, $response->get_status(), 'WooCommerce has already saved the change.' );
		$this->assertSame( 'failed', $headers['X-Klarna-Order-Sync'] ?? null );
		$this->assertSame( 'Amount exceeds the authorized amount', $headers['X-Klarna-Order-Sync-Error'] ?? null );
		$this->assertOrderHasNote( $order, 'Could not update Klarna order lines: Amount exceeds the authorized amount.' );
	}

	/** Sends the body to the orders endpoint as a shop manager's ERP would. */
	private function putOrder( \WC_Order $order, array $body ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new \WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	/** A new quantity for the order's first line, with the totals WooCommerce does not recompute itself. */
	private function lineChange( \WC_Order $order, int $quantity ): array {
		$item = current( $this->reload( $order )->get_items() );
		$unit = (float) $item->get_subtotal() / $item->get_quantity();

		return [
			'id'       => $item->get_id(),
			'quantity' => $quantity,
			'subtotal' => wc_format_decimal( $unit * $quantity, 2 ),
			'total'    => wc_format_decimal( $unit * $quantity, 2 ),
		];
	}

	/**
	 * @return bool|null|\WP_Error
	 */
	private function perform( string $op, \WC_Order $order, bool $action = false ) {
		$om = KP_WC()->order_management;

		switch ( $op ) {
			case 'capture':
				return $om->capture_klarna_order( $order->get_id(), $action );
			case 'cancel':
				return $om->cancel_klarna_order( $order->get_id(), $action );
			case 'update':
				return $om->update_klarna_order_items( $order->get_id(), [], $action );
			default:
				// The leading false seeds the filter refund_klarna_order() is hooked to.
				return $om->refund_klarna_order( false, $order->get_id(), '125.00', '' );
		}
	}

	/**
	 * The order state each operation expects: paid and processing for a capture,
	 * on-hold for an update, captured with a refund object for a refund.
	 */
	private function haveOrderFor( string $op, bool $us = false ): \WC_Order {
		$address = $us ? $this->usAddress() : $this->swedishAddress();
		$klarna  = $us ? [ 'country' => 'US' ] : true;

		if ( 'cancel' === $op ) {
			return $this->haveKlarnaOrder( [ 'paid' => true, 'billing' => $address, 'klarna' => $klarna ] );
		}

		if ( 'refund' === $op ) {
			// 2 x 100.00 + 25% VAT, so one unit is exactly 125.00. Billed in euros, unlike the store.
			$order = $this->haveKlarnaOrder(
				[
					'items'    => [ [ $this->haveSimpleProduct( [ 'name' => 'KP Test Product', 'sku' => 'kp-test-1', 'price' => '100.00' ] ), 2 ] ],
					'currency' => $us ? 'USD' : 'EUR',
					'billing'  => $address,
					'klarna'   => $klarna,
				]
			);
			$order->update_meta_data( '_wc_klarna_capture_id', 'capture-123' );
			$order->save();

			$item_id = array_key_first( $order->get_items() );
			$this->haveRefundForItems( $order, [ $item_id ], '', [ $item_id => 1 ] );

			return $order;
		}

		return $this->haveCapturableKlarnaOrder(
			[
				'items'   => [ [ $this->haveSimpleProduct( [ 'name' => 'KP Test Product', 'sku' => 'kp-test-1', 'price' => '100.00' ] ), 2 ] ],
				'status'  => 'update' === $op ? 'on-hold' : 'processing',
				'billing' => $address,
				'klarna'  => $klarna,
			]
		);
	}

	/** Queues the lookup plus the successful response for the operation. */
	private function willSucceed( string $op ): void {
		$this->willRetrieveKlarnaOrder( $this->lookupFor( $op ) );

		switch ( $op ) {
			case 'capture':
				$this->willCapture();
				$this->willRetrieveKlarnaOrder( [ 'status' => 'CAPTURED', 'remaining_authorized_amount' => 0 ] );
				return;
			case 'cancel':
				$this->willCancel();
				return;
			case 'update':
				$this->willAcceptTheUpdate();
				return;
			default:
				$this->willRespondWith( [ 'refund_id' => 'refund-1' ], 201, '/refunds' );
		}
	}

	/** A refund needs the Klarna order to be holding captured money. */
	private function lookupFor( string $op ): array {
		return 'refund' === $op ? [ 'status' => 'CAPTURED' ] : [];
	}

	private function applyGuard( \WC_Order $order, string $guard ): void {
		switch ( $guard ) {
			case 'other-gateway':
				$order->set_payment_method( 'cod' );
				break;
			case 'disconnected':
				$order->update_meta_data( '_kom_disconnect', 'yes' );
				break;
			case 'unpaid':
				$order->set_date_paid( null );
				break;
			case 'captured':
				$order->update_meta_data( '_wc_klarna_capture_id', 'capture-already-done' );
				break;
			case 'no-capture-id':
				$order->delete_meta_data( '_wc_klarna_capture_id' );
				break;
			case 'no-klarna-id':
				$order->update_meta_data( '_wc_klarna_order_id', '' );
				$order->set_transaction_id( '' );
				break;
			case 'pending-to-cancelled':
				$order->update_meta_data( '_wc_klarna_pending_to_cancelled', 'yes' );
				break;
			case 'processing':
				$order->set_status( 'processing' );
				break;
		}

		$order->save();
	}

	private function configureUsStoreForOrderManagement(): void {
		$this->deleteAllTaxRates();
		$this->configureUsStore();
		$this->haveKlarnaCredentials( 'us' );
	}

	/** Formats an amount the way capture notes do: in the order's currency, always with two decimals. */
	private function sek( float $amount ): string {
		return wc_price( $amount, [ 'currency' => 'SEK', 'decimals' => 2 ] );
	}

	private function refundIdOf( \WC_Order $order ): int {
		$refunds = $order->get_refunds();

		return empty( $refunds ) ? 0 : $refunds[0]->get_id();
	}

	/** Makes wc_get_order() hand back a subscription for this order id. */
	private function typeOrderAsSubscription( \WC_Order $order ): void {
		$subscription_id = $order->get_id();

		add_filter(
			'woocommerce_order_class',
			static function ( $classname, $order_type, $order_id ) use ( $subscription_id ) {
				return (int) $order_id === $subscription_id ? SubscriptionTypedOrder::class : $classname;
			},
			10,
			3
		);
	}
}

/**
 * A WooCommerce order that reports itself as a subscription. Only the type is faked.
 */
class SubscriptionTypedOrder extends \WC_Order {

	public function get_type() {
		return 'shop_subscription';
	}
}
