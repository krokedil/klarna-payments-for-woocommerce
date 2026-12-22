<?php
/**
 * Base class for all POST requests.
 *
 * @package WC_Klarna_Payments/Classes/Request
 */

defined( 'ABSPATH' ) || exit;

use KrokedilKlarnaPaymentsDeps\Krokedil\WooCommerce\Cart\Cart;
use KrokedilKlarnaPaymentsDeps\Krokedil\WooCommerce\Order\Order;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
/**
 *  The main class for POST requests.
 */
abstract class KP_Requests_Post extends KP_Requests {
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

	/**
	 * KP_Requests_Post constructor.
	 *
	 * @param  array $arguments  The request arguments.
	 */
	public function __construct( $arguments = array() ) {
		parent::__construct( $arguments );
		$this->method = 'POST';
	}

	/**
	 * Build and return proper request arguments for this request type.
	 *
	 * @return array Request arguments
	 */
	protected function get_request_args() {
		$body = $this->get_body();

		return apply_filters(
			$this->request_filter, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Resolves to a prefixed wc_klarna_payments_* filter.
			array(
				'headers'    => $this->get_request_headers(),
				'user-agent' => $this->get_user_agent(),
				'method'     => $this->method,
				'timeout'    =>
					// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
					/**
					 * Filters the timeout, in seconds, for Klarna API requests.
					 *
					 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-request-timeout-time
					 * @param int $timeout The request timeout in seconds. Default 10.
					 */
					apply_filters( 'wc_kp_request_timeout', 10 ),
					// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				'body'       => wp_json_encode(
					// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
					/**
					 * Filters the request body sent to the Klarna API.
					 *
					 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#auto-capture-orders
					 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-order-cart-data-sent-to-klarna
					 * @param array $body The request body.
					 */
					apply_filters( 'kp_wc_api_request_args', $body )
					// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				),
			)
		);
	}

	/**
	 * Returns the request helper for the request based on if we have a order id passed or not.
	 *
	 * @return KrokedilKlarnaPaymentsDeps\Krokedil\WooCommerce\OrderData
	 */
	public function get_order_data() {
		$config = array(
			'slug'         => 'kp',
			'price_format' => 'minor',
		);

		if ( $this->arguments['order_id'] ?? false && ! empty( $this->arguments['order_id'] ) ) {
			$order = wc_get_order( $this->arguments['order_id'] );
			return new Order( $order, $config );
		} else {
			return new Cart( WC()->cart, $config );
		}
	}

	/**
	 * Returns a formated Klarna order object.
	 *
	 * @return array
	 */
	protected function get_body() {
		$order_id      = $this->arguments['order_id'] ?? null;
		$customer_type = klarna_get_customer_type( $this->arguments['customer_type'] ?? get_option( 'woocommerce_klarna_payments_settings', array( 'customer_type' => 'b2c' ) )['customer_type'] );
		$order_data    = new KP_Order_Data( $customer_type, $order_id );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the formatted Klarna order object used as the request body.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#auto-capture-orders
		 * @param array $order_lines The formatted Klarna order object.
		 * @param int   $order_id    The WooCommerce order ID.
		 */
		return apply_filters(
			'kp_wc_api_request_body_args',
			$order_data->get_klarna_order_object( $this->iframe_options ),
			$order_id
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Add the secret of the current Klarna session to the authorization callback URL.
	 *
	 * @param array $body The request body.
	 * @return array
	 */
	protected function add_callback_secret( $body ) {
		$secret = KP_WC()->session->get_callback_secret();

		if ( empty( $secret ) || empty( $body['merchant_urls']['authorization'] ) ) {
			return $body;
		}

		$body['merchant_urls']['authorization'] = add_query_arg( KP_Callbacks::SECRET_PARAM, $secret, $body['merchant_urls']['authorization'] );

		return $body;
	}
}
