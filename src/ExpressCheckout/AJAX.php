<?php

namespace Krokedil\Klarna\ExpressCheckout;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX class for Klarna Express Checkout.
 */
class AJAX {
	/**
	 * The callable to get the payload for the Klarna Express Checkout.
	 *
	 * @var callable
	 */
	public $get_payload;

	/**
	 * The callback for the finalization of the Klarna Express Checkout.
	 *
	 * @var callable
	 */
	public $finalize_callback;

	/**
	 * The client token parser.
	 *
	 * @var ClientTokenParser
	 */
	private $client_token_parser;

	/**
	 * AJAX constructor.
	 *
	 * @param ClientTokenParser $client_token_parser The client token parser.
	 */
	public function __construct( $client_token_parser ) {
		$this->client_token_parser = $client_token_parser;
		$this->add_ajax_events();
	}

	/**
	 * Register all AJAX event hooks.
	 *
	 * @return void
	 */
	public function add_ajax_events() {
		$ajax_events = array(
			'kec_get_payload',
			'kec_set_cart',
			'kec_auth_callback',
			'kec_finalize_callback',
			'kec_one_step_get_initiate_body',
			'kec_one_step_shipping_address_change',
			'kec_one_step_shipping_option_changed',
		);

		foreach ( $ajax_events as $ajax_event ) {
			add_action( 'wc_ajax_' . $ajax_event, array( $this, $ajax_event ) );
		}
	}

	/**
	 * Set the callable to get the payload for the Klarna Express Checkout.
	 *
	 * @param callable $get_payload_method The callable.
	 *
	 * @return void
	 */
	public function set_get_payload( $get_payload_method ) {
		$this->get_payload = $get_payload_method;
	}

	/**
	 * Set the callback for the finalization of the Klarna Express Checkout.
	 *
	 * @param callable $finalize_callback The callable.
	 *
	 * @return void
	 */
	public function set_finalize_callback( $finalize_callback ) {
		$this->finalize_callback = $finalize_callback;
	}

	/**
	 * Get the payload for the Klarna Express Checkout.
	 *
	 * @return void
	 * @throws \Exception If the payload could not be retrieved.
	 */
	public function kec_get_payload() {
		check_ajax_referer( 'kec_get_payload', 'nonce' );

		try {
			$payload = call_user_func( $this->get_payload );

			if ( ! is_array( $payload ) ) {
				throw new \Exception( 'Could not get a Payload for the cart' );
			}

			wp_send_json_success( $payload );
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Set the cart in WooCommerce to the product KEC was initiated from.
	 *
	 * @return void
	 * @codeCoverageIgnore
	 */
	public function kec_set_cart() {
		check_ajax_referer( 'kec_set_cart', 'nonce' );

		$posted_data = filter_input_array( INPUT_POST, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$product_id   = $posted_data['product_id'] ?? '';
		$variation_id = $posted_data['variation_id'] ?? null;

		if ( empty( $product_id ) ) {
			wp_send_json_error( 'No product ID was posted' );
		}

		// Check before emptying the cart, so a product that cannot be bought leaves the shopper's cart as it was.
		$product = wc_get_product( ! empty( $variation_id ) ? $variation_id : $product_id );
		if ( ! $product ) {
			$this->send_set_cart_error( '' );
		}

		// Run WooCommerce's message filters, so a merchant's custom message is shown like on add to cart.
		if ( ! $product->is_purchasable() ) {
			$message = __( 'Sorry, this product cannot be purchased.', 'klarna-payments-for-woocommerce' );
			$this->send_set_cart_error( apply_filters( 'woocommerce_cart_product_cannot_be_purchased_message', $message, $product ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		}

		if ( ! $product->is_in_stock() ) {
			/* translators: %s: The product name. */
			$message = sprintf( __( 'You cannot add "%s" to the cart because the product is out of stock.', 'klarna-payments-for-woocommerce' ), $product->get_name() );
			$this->send_set_cart_error( apply_filters( 'woocommerce_cart_product_out_of_stock_message', $message, $product ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
		}

		$attributes = $this->get_posted_variation_attributes();

		$missing_attributes = $this->get_missing_variation_attributes( $product, $attributes );
		if ( ! empty( $missing_attributes ) ) {
			/* translators: %s: The attribute names. */
			$this->send_set_cart_error( sprintf( _n( '%s is a required field', '%s are required fields', count( $missing_attributes ), 'klarna-payments-for-woocommerce' ), wc_format_list_of_items( $missing_attributes ) ) );
		}

		WC()->cart->empty_cart();

		$queued_errors = count( wc_get_notices( 'error' ) );
		$result        = WC()->cart->add_to_cart( $product_id, 1, $variation_id, $attributes );

		if ( ! $result ) {
			// Show WooCommerce's own reason now, and clear it so it is not shown again on the next page.
			$new_errors = $this->take_error_notices_since( $queued_errors );
			$this->send_set_cart_error( $new_errors[0]['notice'] ?? '' );
		}

		wp_send_json_success();
	}

	/**
	 * Send a failed set cart response, with a notice to show the customer.
	 *
	 * @param string $notice The reason to show the customer. Empty to show the generic KEC error.
	 * @return void
	 */
	private function send_set_cart_error( $notice ) {
		wp_send_json_error(
			array(
				'message' => 'Could not add the product to the cart',
				'notice'  => html_entity_decode( wp_strip_all_tags( $notice ), ENT_QUOTES, 'UTF-8' ),
			)
		);
	}

	/**
	 * Get the variation attributes the customer chose on the product page.
	 *
	 * @return array The attribute values keyed by attribute_* name.
	 */
	private function get_posted_variation_attributes() {
		$posted     = filter_input( INPUT_POST, 'variation', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$attributes = array();

		foreach ( is_array( $posted ) ? $posted : array() as $key => $value ) {
			if ( ! is_string( $value ) || 0 !== strpos( $key, 'attribute_' ) ) {
				continue;
			}

			// Left unsanitized like WooCommerce's own add to cart handler: add_to_cart() sanitizes each value per attribute type, and wc_clean() would break encoded slugs.
			$attributes[ sanitize_title( $key ) ] = wp_unslash( $value );
		}

		return $attributes;
	}

	/**
	 * Get the labels of the "Any" attributes of a variation that have no value posted.
	 *
	 * @param \WC_Product $product The product or variation to add.
	 * @param array       $attributes The posted attribute values keyed by attribute_* name.
	 * @return string[] The missing attribute labels.
	 */
	private function get_missing_variation_attributes( $product, $attributes ) {
		if ( ! $product instanceof \WC_Product_Variation ) {
			return array();
		}

		$parent = wc_get_product( $product->get_parent_id() );
		if ( ! $parent ) {
			return array();
		}

		$variation_values = $product->get_variation_attributes();
		$missing          = array();
		foreach ( $parent->get_attributes() as $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue;
			}

			$key = 'attribute_' . sanitize_title( $attribute->get_name() );
			if ( '' === ( $variation_values[ $key ] ?? '' ) && '' === ( $attributes[ $key ] ?? '' ) ) {
				$missing[] = wc_attribute_label( $attribute->get_name(), $parent );
			}
		}

		return $missing;
	}

	/**
	 * Remove and return the error notices queued after the first $offset ones, keeping all others.
	 *
	 * @param int $offset The number of error notices that were queued before.
	 * @return array The removed error notices.
	 */
	private function take_error_notices_since( $offset ) {
		$notices          = wc_get_notices();
		$errors           = $notices['error'] ?? array();
		$notices['error'] = array_slice( $errors, 0, $offset );
		wc_set_notices( $notices );

		return array_slice( $errors, $offset );
	}

	/**
	 * Handle the auth callback for the two-step KEC flow.
	 *
	 * @return void
	 * @codeCoverageIgnore
	 */
	public function kec_auth_callback() {
		check_ajax_referer( 'kec_auth_callback', 'nonce' );

		$posted_data = filter_input_array( INPUT_POST, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$result = $posted_data['result'] ?? array();

		if ( empty( $result ) ) {
			wp_send_json_error( 'No result was posted' );
		}

		$approved       = $result['approved'] ?? false;
		$client_token   = $result['client_token'] ?? '';
		$klarna_address = $result['collected_shipping_address'] ?? array();

		try {
			$token = $this->client_token_parser->parse( $client_token );
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}

		if ( ! $approved ) {
			wp_send_json_error( 'The payment was not approved by Klarna' );
		}

		$this->set_customer_address( $klarna_address );
		Session::set_client_token( $client_token );
		Session::set_klarna_address( $klarna_address );

		/**
		 * Triggers after the two-step Klarna Express Checkout auth callback has been processed and the customer address and client token stored in the session.
		 *
		 * @param array $result The auth callback result from Klarna, including the approval status, client token and collected shipping address.
		 */
		do_action( 'kec_auth_callback_processed', $result );

		wp_send_json_success( wc_get_checkout_url() );
	}

	/**
	 * Handle the finalize callback for the two-step KEC flow.
	 *
	 * @return void
	 * @throws \Exception If the order could not be finalized.
	 * @codeCoverageIgnore
	 */
	public function kec_finalize_callback() {
		check_ajax_referer( 'kec_finalize_callback', 'nonce' );

		$posted_data = filter_input_array( INPUT_POST, FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$result    = $posted_data['result'] ?? array();
		$order_id  = $posted_data['order_id'] ?? '';
		$order_key = $posted_data['order_key'] ?? '';

		if ( empty( $result ) ) {
			wp_send_json_error( 'No result was posted' );
		}

		$approved   = $result['approved'] ?? false;
		$auth_token = $result['authorization_token'] ?? '';

		if ( ! $approved ) {
			wp_send_json_error( 'The payment was not approved by Klarna' );
		}

		try {
			if ( ! is_callable( $this->finalize_callback ) ) {
				throw new \Exception( 'Could not finalize the order' );
			}

			$callback_response = call_user_func( $this->finalize_callback, $auth_token, $order_id, $order_key );

			if ( ! is_array( $callback_response ) ) {
				throw new \Exception( 'Could not finalize the order' );
			}

			wp_send_json_success( $callback_response );
		} catch ( \Exception $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Get the initiate body for the one-step checkout request.
	 *
	 * @return void
	 */
	public function kec_one_step_get_initiate_body() {
		check_ajax_referer( 'kec_one_step_get_initiate_body', 'nonce' );

		$source = filter_input( INPUT_POST, 'source', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		Logger::log( 'One-step initiate requested', array( 'source' => (string) $source ) );

		if ( empty( $source ) || 'unknown' === $source ) {
			self::send_one_step_error( 'initiate', "Missing or invalid source: {$source}" );
		}

		if ( 'cart' !== $source ) {
			$variation_id = filter_input( INPUT_POST, 'variation_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
			$source       = absint( $source );
			$product      = wc_get_product( $source );

			if ( ! $product ) {
				self::send_one_step_error( 'initiate', 'Invalid product ID', array( 'product_id' => $source ) );
			}

			WC()->cart->empty_cart();

			$result = WC()->cart->add_to_cart( $source, 1, $variation_id ?? 0 );

			if ( ! $result ) {
				self::send_one_step_error( 'initiate', 'Could not add the product to the cart', array( 'product_id' => $source ) );
			}
		}

		wp_send_json_success( OneStepCheckout::get_initiate_body() );
	}

	/**
	 * Handle the shipping address change event for the one-step flow.
	 *
	 * @return void
	 */
	public static function kec_one_step_shipping_address_change() {
		check_ajax_referer( 'kec_one_step_shipping_address_change', 'nonce' );

		$post_data = filter_input_array(
			INPUT_POST,
			array(
				'shippingAddress'  => array(
					'flags'    => FILTER_REQUIRE_ARRAY,
					'city'     => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
					'postcode' => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
					'region'   => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
					'country'  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
				),
				'paymentRequestId' => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
				'paymentToken'     => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
			)
		);

		$shipping_address   = $post_data['shippingAddress'] ?? array();
		$payment_request_id = $post_data['paymentRequestId'] ?? '';

		// Only the country is logged, the rest of the address is the customer's.
		Logger::log(
			'One-step shipping address changed',
			array(
				'payment_request_id' => (string) $payment_request_id,
				'shipping_country'   => is_array( $shipping_address ) ? ( $shipping_address['country'] ?? '' ) : '',
			)
		);

		if ( empty( $shipping_address ) ) {
			self::send_one_step_error( 'shipping address change', 'No shipping address was posted', array( 'payment_request_id' => (string) $payment_request_id ) );
		}

		// The order is built from the cart, so there is nothing to build without a session and a cart.
		if ( ! OneStepCheckout::has_shopping_session() ) {
			self::send_one_step_error( 'shipping address change', 'No active session or the cart is empty', array( 'payment_request_id' => (string) $payment_request_id ) );
		}

		wp_send_json_success( OneStepCheckout::get_shipping_address_change_body( $shipping_address, $payment_request_id ) );
	}

	/**
	 * Set the selected shipping method and return the updated response body.
	 *
	 * @return void
	 */
	public static function kec_one_step_shipping_option_changed() {
		check_ajax_referer( 'kec_one_step_shipping_option_changed', 'nonce' );

		$selected_option = filter_input( INPUT_POST, 'selectedOption', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		Logger::log( 'One-step shipping option changed', array( 'selected_option' => (string) $selected_option ) );

		if ( empty( $selected_option ) ) {
			self::send_one_step_error( 'shipping option change', 'No shipping option was selected' );
		}

		wp_send_json_success( OneStepCheckout::get_changed_shipping_option_response( $selected_option ) );
	}

	/**
	 * Log a failed one-step AJAX request and answer it with the error.
	 *
	 * @param string $endpoint The one-step step that failed.
	 * @param string $message  The error sent to the browser.
	 * @param array  $context  Details to log with the error.
	 *
	 * @return never
	 */
	private static function send_one_step_error( $endpoint, $message, $context = array() ) {
		Logger::warning( "One-step {$endpoint} failed", array( 'error' => $message ) + $context );
		wp_send_json_error( $message );
	}

	/**
	 * Set the customer address on the WooCommerce customer object.
	 *
	 * @param array $klarna_address The Klarna address.
	 *
	 * @return void
	 * @codeCoverageIgnore
	 */
	private function set_customer_address( $klarna_address ) {
		WC()->customer->set_billing_address( $klarna_address['street_address'] ?? '' );
		WC()->customer->set_billing_address_2( $klarna_address['street_address2'] ?? '' );
		WC()->customer->set_billing_city( $klarna_address['city'] ?? '' );
		WC()->customer->set_billing_postcode( $klarna_address['postal_code'] ?? '' );
		WC()->customer->set_billing_country( $klarna_address['country'] ?? '' );
		WC()->customer->set_billing_first_name( $klarna_address['given_name'] ?? '' );
		WC()->customer->set_billing_last_name( $klarna_address['family_name'] ?? '' );
		WC()->customer->set_billing_company( $klarna_address['organization_name'] ?? '' );
		WC()->customer->set_billing_email( $klarna_address['email'] ?? '' );
		WC()->customer->set_billing_phone( $klarna_address['phone'] ?? '' );

		WC()->customer->set_shipping_address( $klarna_address['street_address'] ?? '' );
		WC()->customer->set_shipping_address_2( $klarna_address['street_address2'] ?? '' );
		WC()->customer->set_shipping_city( $klarna_address['city'] ?? '' );
		WC()->customer->set_shipping_postcode( $klarna_address['postal_code'] ?? '' );
		WC()->customer->set_shipping_country( $klarna_address['country'] ?? '' );
		WC()->customer->set_shipping_first_name( $klarna_address['given_name'] ?? '' );
		WC()->customer->set_shipping_last_name( $klarna_address['family_name'] ?? '' );
		WC()->customer->set_shipping_company( $klarna_address['organization_name'] ?? '' );
		WC()->customer->set_shipping_phone( $klarna_address['phone'] ?? '' );
	}
}
