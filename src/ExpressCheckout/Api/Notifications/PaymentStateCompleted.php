<?php

namespace Krokedil\Klarna\ExpressCheckout\Api\Notifications;

use Krokedil\Klarna\ExpressCheckout\Logger;
use Krokedil\Klarna\ExpressCheckout\OneStepCheckout;
use Krokedil\Klarna\PluginFeatures;

defined( 'ABSPATH' ) || exit;

/**
 * Notification handler for the payment.request.state-change.completed event.
 */
class PaymentStateCompleted extends Handler {
	/**
	 * The event type for the notification.
	 *
	 * @var string
	 */
	protected $event_type = 'payment.request.state-change.completed';

	/**
	 * The version for the notification.
	 *
	 * @var string
	 */
	protected $event_version = 'v2';

	/**
	 * Handle the notification for the payment completed event.
	 *
	 * @param array $payload The payload from the notification.
	 *
	 * @return \WP_REST_Response|null
	 * @throws \WP_Exception If the notification cannot be handled.
	 */
	public function handle_notification( $payload ) {
		$payment_request_id = $payload['payment_request_id'] ?? null;

		if ( 'COMPLETED' !== ( $payload['state'] ?? '' ) ) {
			Logger::log(
				'Ignored a completed notification whose state is not COMPLETED',
				array(
					'payment_request_id' => $payment_request_id,
					'state'              => $payload['state'] ?? '',
				)
			);
			return;
		}

		$interoperability_token = $payload['klarna_network_session_token'] ?? '';

		if ( ! $payment_request_id ) {
			throw new \WP_Exception( 'Missing required fields in the payload.' );
		}

		$order = $this->get_wc_order_by_payment_request_id( $payment_request_id );

		// A redirect URL is only stored once a completed notification has been handled, which an acquiring partner that confirms later leaves pending.
		if ( ! $this->awaits_payment( $order ) || ! empty( $order->get_meta( '_kec_redirect_url' ) ) ) {
			return $this->ignore_handled_order( 'completed', $order );
		}

		// Stop the cart from rebuilding the order, then read it back so the amount check sees what is stored.
		OneStepCheckout::lock_order( $order );
		$order = wc_get_order( $order->get_id() );

		$order->add_order_note(
			sprintf(
				/* translators: [merchant-facing]. %s: Klarna payment request ID. */
				__( 'Klarna Express Checkout: payment completed notification received (payment request %s).', 'klarna-payments-for-woocommerce' ),
				$payment_request_id
			)
		);

		$this->set_address( $order, $payload );
		// The interoperability data is built from the stored order, so the address has to be saved first.
		$order->save();

		if ( ! $this->verify_amount( $order, $payload ) ) {
			return null;
		}

		try {
			$redirect_url = $this->place_order( $order, $interoperability_token, $payload );
		} catch ( \Throwable $e ) {
			// Klarna resending the notification would only fail the same way, so the failure is recorded on the order and answered as handled.
			$this->hold_failed_order( $order, $e );
			return null;
		}

		$order->update_meta_data( '_kec_redirect_url', $redirect_url );
		$order->save();

		Logger::log(
			'Completed payment processed',
			array(
				'order_status' => $order->get_status(),
				'has_redirect' => ! empty( $redirect_url ),
			),
			$order
		);

		return null;
	}

	/**
	 * Place the order with the acquiring partner, or hand it to kec_process_order when no integration handles it.
	 *
	 * @param \WC_Order $order                  The WooCommerce order.
	 * @param string    $interoperability_token The Klarna interoperability token.
	 * @param array     $payload                The payload from the notification.
	 *
	 * @return string The URL to send the waiting customer to.
	 */
	protected function place_order( $order, $interoperability_token, $payload ) {
		$redirect_url           = $order->get_checkout_order_received_url();
		$interoperability_data  = $this->get_interoperability_data( $order );
		$ap_partner_integration = $this->get_acquiring_partner_integration();
		if ( $ap_partner_integration ) {
			$redirect_url = $ap_partner_integration->process_order_state(
				$order,
				$interoperability_token,
				$interoperability_data,
				$payload['state'],
				$payload
			);
		} else {
			$ap_key = PluginFeatures::get_acquiring_partner_key();

			Logger::warning( 'No acquiring partner integration handled the completed payment, left to kec_process_order', array( 'acquiring_partner_key' => $ap_key ), $order );
			$order->add_order_note(
				/* translators: [merchant-facing]. */
				__( 'Klarna Express Checkout: the customer completed the payment, but no active payment provider integration could update this order automatically. If the order stays pending, verify the payment in your Klarna or payment provider portal before processing it.', 'klarna-payments-for-woocommerce' )
			);

			/**
			 * Triggers when a completed Klarna Express Checkout payment notification is processed and no acquiring partner integration handles it.
			 *
			 * @param \WC_Order $order                  The WooCommerce order object.
			 * @param string    $interoperability_token The Klarna interoperability token.
			 * @param array     $interoperability_data  The order lines and shipping for the acquiring partner. Empty when shopping data is not sent.
			 * @param string    $state                  The payment state reported by Klarna.
			 * @param array     $payload                The payload data from Klarna.
			 */
			do_action( 'kec_process_order', $order, $interoperability_token, $interoperability_data, $payload['state'], $payload );
		}

		return $redirect_url;
	}

	/**
	 * Record an order that could not be placed after Klarna completed the payment, and let the waiting customer move on.
	 *
	 * @param \WC_Order  $order The WooCommerce order.
	 * @param \Throwable $error Why the order could not be placed.
	 *
	 * @return void
	 */
	protected function hold_failed_order( $order, $error ) {
		Logger::warning( 'Order could not be placed after the payment was completed, the order is held', array( 'error' => $error->getMessage() ), $order );

		// Read back what the integration may have saved before it failed, so a payment it did record is not overwritten.
		$order = wc_get_order( $order->get_id() );

		/* translators: [merchant-facing]. */
		$note = __( 'Klarna Express Checkout: the customer completed the payment, but the order could not be placed with the payment provider. Verify the payment in your Klarna or payment provider portal before processing the order.', 'klarna-payments-for-woocommerce' );

		if ( $this->awaits_payment( $order ) ) {
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
		}

		if ( empty( $order->get_meta( '_kec_redirect_url' ) ) ) {
			$order->update_meta_data( '_kec_redirect_url', $order->get_checkout_order_received_url() );
		}

		$order->save();
	}

	/**
	 * Check that the order still totals what Klarna authorized, and hold the order if it does not.
	 *
	 * @param \WC_Order $order   The WooCommerce order.
	 * @param array     $payload The payload from the notification.
	 *
	 * @return bool Whether the payment may be completed.
	 */
	protected function verify_amount( $order, $payload ) {
		$authorized_amount   = isset( $payload['amount'] ) && is_numeric( $payload['amount'] ) ? intval( $payload['amount'] ) : null;
		$authorized_currency = isset( $payload['currency'] ) && is_string( $payload['currency'] ) ? $payload['currency'] : '';
		$order_amount        = OneStepCheckout::format_price( $order->get_total() );
		$order_currency      = $order->get_currency();

		// Without an amount from Klarna, nothing proves what the customer approved, so the order is held.
		$matches = null !== $authorized_amount && $authorized_amount === $order_amount && strtoupper( $authorized_currency ) === strtoupper( $order_currency );

		/**
		 * Filters whether the order total matches the amount Klarna authorized for a completed Klarna Express Checkout payment.
		 *
		 * @param bool      $matches Whether the order total and currency match the authorized amount and currency.
		 * @param \WC_Order $order   The WooCommerce order object.
		 * @param array     $payload The payload data from Klarna.
		 */
		if ( apply_filters( 'kec_order_amount_matches', $matches, $order, $payload ) ) {
			return true;
		}

		Logger::warning(
			'Order total does not match the amount Klarna authorized, the order is held',
			array(
				'order_amount'        => $order_amount,
				'order_currency'      => $order_currency,
				'authorized_amount'   => $authorized_amount,
				'authorized_currency' => $authorized_currency,
			),
			$order
		);

		$authorized_label = null === $authorized_amount ? __( 'unknown', 'klarna-payments-for-woocommerce' ) : wc_price( $authorized_amount / 100, array( 'currency' => $authorized_currency ) );

		$order->update_status(
			'on-hold',
			sprintf(
				/* translators: [merchant-facing]. %1$s: Order total. %2$s: Amount authorized by Klarna. */
				__( 'Klarna Express Checkout: the order total (%1$s) does not match the amount Klarna authorized (%2$s). The payment was not completed. Verify the order contents with the customer before processing it.', 'klarna-payments-for-woocommerce' ),
				wc_price( $order->get_total(), array( 'currency' => $order_currency ) ),
				$authorized_label
			)
		);

		// Let the waiting customer leave the wait for the order received page.
		$order->update_meta_data( '_kec_redirect_url', $order->get_checkout_order_received_url() );
		$order->save();

		return false;
	}

	/**
	 * Get the interoperability data for the order, the same order lines and shipping the
	 * checkout keeps in the customer's session, which a webhook does not have.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return array
	 */
	protected function get_interoperability_data( $order ) {
		if ( ! \KP_Interoperability_Token::should_send_data() ) {
			return array();
		}

		$settings      = get_option( 'woocommerce_klarna_payments_settings', array() );
		$customer_type = $settings['customer_type'] ?? 'b2c';

		return ( new \KP_Order_Data( $customer_type, $order->get_id() ) )->get_klarna_order_lines_interoperability();
	}

	/**
	 * Set the customer address to the order from the payload data.
	 *
	 * @param \WC_Order $order   The WooCommerce order to update. Passed by reference.
	 * @param array     $payload The payload from the notification.
	 *
	 * @return self The current instance for method chaining.
	 */
	protected function set_address( &$order, $payload ) {
		$billing_customer  = $payload['klarna_customer']['customer_profile'] ?? array();
		$billing_address   = $payload['klarna_customer']['customer_profile']['address'] ?? array();
		$shipping_customer = $payload['shipping']['recipient'] ?? array();
		$shipping_address  = $payload['shipping']['address'] ?? array();

		$this->set_address_field( $order, $billing_customer['given_name'] ?? '', 'first_name', 'billing' )
			->set_address_field( $order, $billing_customer['family_name'] ?? '', 'last_name', 'billing' )
			->set_address_field( $order, $billing_customer['email'] ?? '', 'email', 'billing' )
			->set_address_field( $order, $billing_customer['phone'] ?? '', 'phone', 'billing' )
			->set_address_field( $order, $billing_address['street_address'] ?? '', 'address_1', 'billing' )
			->set_address_field( $order, $billing_address['street_address2'] ?? '', 'address_2', 'billing' )
			->set_address_field( $order, $billing_address['postal_code'] ?? '', 'postcode', 'billing' )
			->set_address_field( $order, $billing_address['city'] ?? '', 'city', 'billing' )
			->set_address_field( $order, $billing_address['region'] ?? '', 'state', 'billing' )
			->set_address_field( $order, $billing_address['country'] ?? '', 'country', 'billing' )
			->set_address_field( $order, $shipping_customer['given_name'] ?? '', 'first_name', 'shipping' )
			->set_address_field( $order, $shipping_customer['family_name'] ?? '', 'last_name', 'shipping' )
			->set_address_field( $order, $shipping_customer['email'] ?? '', 'email', 'shipping' )
			->set_address_field( $order, $shipping_customer['phone'] ?? '', 'phone', 'shipping' )
			->set_address_field( $order, $shipping_address['street_address'] ?? '', 'address_1', 'shipping' )
			->set_address_field( $order, $shipping_address['street_address2'] ?? '', 'address_2', 'shipping' )
			->set_address_field( $order, $shipping_address['postal_code'] ?? '', 'postcode', 'shipping' )
			->set_address_field( $order, $shipping_address['city'] ?? '', 'city', 'shipping' )
			->set_address_field( $order, $shipping_address['region'] ?? '', 'state', 'shipping' )
			->set_address_field( $order, $shipping_address['country'] ?? '', 'country', 'shipping' );

		return $this;
	}

	/**
	 * Set a specific address field to the order.
	 *
	 * @param \WC_Order $order        The WooCommerce order to update. Passed by reference.
	 * @param mixed     $value        The value to set.
	 * @param string    $field        The order field to update.
	 * @param string    $address_type The type of address ('billing' or 'shipping').
	 *
	 * @return self
	 */
	protected function set_address_field( &$order, $value, $field, $address_type ) {
		if ( ! empty( $value ) ) {
			$method = "set_{$address_type}_{$field}";
			if ( method_exists( $order, $method ) ) {
				$order->$method( $value );
			} else {
				$order->update_meta_data( "{$address_type}_{$field}", $value );
			}
		}

		return $this;
	}
}
