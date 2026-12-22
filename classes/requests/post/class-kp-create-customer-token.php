<?php
/**
 * Class for the issuing a customer token required for subscriptions.
 *
 * @see https://docs.klarna.com/api/payments/#operation/purchaseToken
 *
 * @package WC_Klarna_Payments/Classes/Requests/POST
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
/**
 * KP_Create_Customer_Token class.
 */
class KP_Create_Customer_Token extends KP_Requests_Post {
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

	/**
	 * Class constructor.
	 *
	 * @param array $arguments The request arguments.
	 */
	public function __construct( $arguments ) {
		parent::__construct( $arguments );

		$this->log_title      = 'Create customer token';
		$this->request_filter = 'wc_klarna_payments_create_customer_token_args';
		$auth_token           = rawurlencode( $arguments['auth_token'] );
		$this->endpoint       = "/payments/v1/authorizations/{$auth_token}/customer-token";
	}

	/**
	 * Get the body for the request.
	 *
	 * @return array
	 */
	protected function get_body() {
		$customer_type    = klarna_get_customer_type( $this->settings['customer_type'] ?? 'b2c' );
		$order_data       = new KP_Order_Data( $customer_type, $this->arguments['order_id'] );
		$order            = wc_get_order( $this->arguments['order_id'] );
		$customer_address = $order_data->get_klarna_customer_object();

		return array_merge(
			array(
				'billing_address'   => $customer_address['billing'],
				'customer'          => array(
					'type' => 'b2c' === $customer_type ? 'person' : 'organization',
				),
				'description'       => 'Subscription',
				'intended_use'      => 'SUBSCRIPTION',
				'locale'            => kp_get_locale(),
				'purchase_country'  => kp_get_klarna_country( $order ),
				// Has to match the currency the credentials were resolved for, see KP_Requests::get_purchase_currency.
				'purchase_currency' => empty( $order ) ? get_woocommerce_currency() : $order->get_currency(),
			)
		);
	}
}
