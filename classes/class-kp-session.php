<?php
/**
 * Class file for the KP Session class. Used to handle sessions for Klarna Payments.
 *
 * @package WC_Klarna_Payments/Classes
 */

defined( 'ABSPATH' ) || exit;

use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
/**
 * KP_Session class.
 *
 * Class that has methods for the Klarna payments session.
 * Used to ensure that the Klarna session is updated only when needed and to prevent multiple requests from being run.
 */
class KP_Session {
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
	/**
	 * Saved version of the Klarna order. To prevent multiple requests from being run when its not needed.
	 *
	 *  Array(
	 *      'client_token' => string                - The token to use in the frontend to interact with the Klarna JS Api.
	 *      'session_id'   => string                - The session id used for API calls with Klarna using this session.
	 *      'payment_method_categories' => Array(   - The payment method categories available for this session. Array of objects describing the payment method categories.
	 *          {
	 *              'name'        => string         - The name of the payment method category.
	 *              'identifier'  => string         - The identifier of the payment method category.
	 *              'asset_urls' => array(         - The assets urls for the payment method category. Array of objects describing the assets urls.
	 *                 'descriptive' => string,     - The descriptive assets url.
	 *                 'standard'    => string,     - The standard assets url.
	 *              ),
	 *          },
	 *      ),
	 *  );
	 *
	 * @var array
	 */
	public $klarna_session = null;

	/**
	 * The last cart hash used to update the Klarna session. If this has not changed, there is no need to update the Klarna session.
	 *
	 * @var string
	 */
	public $session_hash = null;

	/**
	 * Get the country used for the Klarna session.
	 *
	 * @var string
	 */
	public $session_country = null;

	/**
	 * Get the locale used for the Klarna session.
	 *
	 * @var string
	 */
	public $session_locale = null;

	/**
	 * The currency the Klarna session was created for.
	 *
	 * @var string|null
	 */
	public $session_currency = null;

	/**
	 * The settings country code of the credential set the Klarna session was created with.
	 *
	 * Can differ from the session country when cross border credentials are used.
	 *
	 * @var string|null
	 */
	public $session_credentials_country = null;

	/**
	 * The secret in the authorization callback URL Klarna holds for this session.
	 *
	 * @var string|null
	 */
	public $callback_secret = null;

	/**
	 * Class constructor.
	 */
	public function __construct() {
		add_action( 'woocommerce_after_calculate_totals', array( $this, 'get_session' ), 999999 ); // Maybe update session on after_calculate_totals.
	}

	/**
	 * Gets a Klarna sessions. Creates or updates the Klarna session if needed.
	 *
	 * @param int|WC_Order|null $order The WooCommerce order or order id. Null if we are working with a cart.
	 */
	public function get_session( $order = null ) {
		// Skip the recurring carts WooCommerce Subscriptions calculates. Building the order data recalculates the global shipping packages, which WCS then stores as the recurring packages.
		if ( KP_Subscription::is_recurring_cart( $order ) ) {
			return;
		}

		if ( ( ! kp_is_available() || ! kp_is_checkout_page() ) && ! KP_Subscription::is_change_payment_method() ) {
			return;
		}

		// Check if we get an order.
		$order    = $this->maybe_get_order( $order );
		$order_id = ! ( empty( $order ) || is_wp_error( $order ) ) ? $order->get_id() : null;

		// Return WP Error if we get one.
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// Set session data from WC Session or order meta if we have any.
		$this->set_session_data( $order );

		// If we already have a Klarna session, and any of the values it was created for has changed since our
		// last request, reset all our params and a new session will be created.
		if ( null !== $this->klarna_session && $this->session_context_has_changed( $order ) ) {
			$this->klarna_session              = null;
			$this->session_hash                = null;
			$this->session_country             = null;
			$this->session_locale              = null;
			$this->session_currency            = null;
			$this->session_credentials_country = null;
			$this->callback_secret             = null;
		}

		// If we already have a Klarna session and session does not need an update, return the Klarna session.
		if ( null !== $this->klarna_session && ! empty( $this->callback_secret ) && ! $this->session_needs_update( $order ) ) {
			return $this->klarna_session;
		}

		// If we have a Klarna session and we get here, we should update it.
		if ( null !== $this->klarna_session ) {
			// A session stored before the secret was added gets one with this update.
			if ( empty( $this->callback_secret ) ) {
				$this->callback_secret = self::generate_callback_secret();
			}

			$result = KP_WC()->api->update_session( kp_get_klarna_country( $order ), $this->klarna_session['session_id'], $order_id );
			return $this->process_result( $result, $order );
		}

		// If we get here, we should create a new Klarna session. Pass true to include_address if we have an order.
		$this->callback_secret = self::generate_callback_secret();

		$result = KP_WC()->api->create_session( kp_get_klarna_country( $order ), $order_id, null !== $order );

		// Process result and return the Klarna session.
		return $this->process_result( $result, $order );
	}

	/**
	 * Sets session data from a WC session or order meta.
	 *
	 * @param WC_Order|int|null $order The WooCommerce order or order id. Null if we are working with a cart (default).
	 * @return void
	 * @throws Exception If we get an error when trying to get the session data.
	 */
	public function set_session_data( $order = null ) {
		// Maybe get the order from order id.
		$order = $this->maybe_get_order( $order );

		// Return WP Error if we get one.
		if ( is_wp_error( $order ) ) {
			throw new Exception( esc_html( $order->get_error_message() ) );
		}

		// The instance is a singleton, so anything left from an earlier call in this request belongs to another
		// context. Clear it first, or a cart session leaks into an order and picks the credentials for it.
		$this->klarna_session              = null;
		$this->session_hash                = null;
		$this->session_country             = null;
		$this->session_locale              = null;
		$this->session_currency            = null;
		$this->session_credentials_country = null;
		$this->callback_secret             = null;

		// If we have an order, get the Klarna session from order meta.
		$session_data = $order ? $order->get_meta( '_kp_session_data', true ) : WC()->session->get( 'kp_session_data' );

		// If the session data is empty, just return.
		if ( empty( $session_data ) ) {
			return;
		}

		// Decode the session data.
		$session_data = json_decode( $session_data, true );

		// If the session data is empty or not an array, return.
		if ( empty( $session_data ) || ! is_array( $session_data ) ) {
			return;
		}

		$this->klarna_session  = $session_data['klarna_session'];
		$this->session_hash    = $session_data['session_hash'];
		$this->session_country = $session_data['session_country'];
		$this->session_locale  = $session_data['session_locale'];

		// Sessions stored before these were added will not have them.
		$this->session_currency            = $session_data['session_currency'] ?? null;
		$this->session_credentials_country = $session_data['session_credentials_country'] ?? null;
		$this->callback_secret             = $session_data['callback_secret'] ?? null;
	}

	/**
	 * Has anything the current Klarna session was created for changed?
	 *
	 * A session cannot be updated into another currency, or with another credential set.
	 *
	 * @param WC_Order|null $order The WooCommerce order, or null if we are working with a cart.
	 * @return bool True if a new session has to be created.
	 */
	private function session_context_has_changed( $order ) {
		if ( kp_get_klarna_country( $order ) !== $this->session_country || get_locale() !== $this->session_locale ) {
			return true;
		}

		// A session stored before these were tracked has to be rebuilt once, so that it cannot be updated into
		// another currency or against another credential set than it was created with.
		if ( null === $this->session_currency || null === $this->session_credentials_country ) {
			return true;
		}

		if ( $this->get_current_currency( $order ) !== $this->session_currency ) {
			return true;
		}

		return $this->get_current_credentials_country( $order ) !== $this->session_credentials_country;
	}

	/**
	 * Get the currency the session should be created for.
	 *
	 * @param WC_Order|null $order The WooCommerce order, or null if we are working with a cart.
	 * @return string The currency code.
	 */
	private function get_current_currency( $order ) {
		return empty( $order ) ? get_woocommerce_currency() : $order->get_currency();
	}

	/**
	 * Get the settings country code of the credential set that would serve the purchase right now.
	 *
	 * @param WC_Order|null $order The WooCommerce order, or null if we are working with a cart.
	 * @return string|null The settings country code, or null if no credentials can serve the purchase.
	 */
	private function get_current_credentials_country( $order ) {
		$credentials = ApiCredentialsUtility::resolve( kp_get_klarna_country( $order ), $this->get_current_currency( $order ) );

		return is_wp_error( $credentials ) ? null : $credentials['country_code'];
	}

	/**
	 * Process a API Response from Klarna and set the class parameters.
	 *
	 * @param array|WP_Error $result The Klarna API response.
	 * @param WC_Order       $order The WooCommerce order, or null if a cart was used.
	 * @return array|WP_Error
	 */
	private function process_result( $result, $order ) {
		if ( is_wp_error( $result ) ) {
			// If we get an error, clear the WC session or order meta.
			$this->clear_session_data_in_wc( $order );
			return $result;
		}

		$this->klarna_session  = ! empty( $result ) ? $result : $this->klarna_session; // If the result is empty, it was from a successfull update request. So no need to update the session data.
		$this->session_hash    = null === $order ? $this->get_session_cart_hash() : $this->get_session_order_hash( $order );
		$this->session_country = kp_get_klarna_country( $order );
		$this->session_locale  = get_locale();

		$this->session_currency            = $this->get_current_currency( $order );
		$this->session_credentials_country = $this->get_current_credentials_country( $order );

		// Update the WC Session or the order meta with instance of class.
		$this->update_session_data_in_wc( $order );

		return $result;
	}

	/**
	 * Updates the saved session data in WooCommerce. Either to WC_Session or order meta.
	 *
	 * @param WC_Order|null $order The WooCommerce order. Null if we are working with a cart.
	 * @return void
	 */
	private function update_session_data_in_wc( $order ) {
		// Update the WC Session or the order meta with instance of class.
		if ( empty( $order ) ) {
			WC()->session->set( 'kp_session_data', wp_json_encode( $this ) );
		} else {
			$order->update_meta_data( '_kp_session_data', wp_json_encode( $this ) );
			$order->save();
		}
	}

	/**
	 * Clears the saved session data in WooCommerce. Either from WC_Session or order meta.
	 *
	 * @param WC_Order|null $order The WooCommerce order. Null if we are working with a cart.
	 * @return void
	 */
	private function clear_session_data_in_wc( $order ) {
		// Clear the WC Session or the order meta with instance of class.
		if ( null === $order ) {
			WC()->session->__unset( 'kp_session_data' );
		} else {
			$order->delete_meta_data( '_kp_session_data' );
			$order->save();
		}
	}

	/**
	 * Maybe gets the order from the value passed.
	 *
	 * @param int|WC_Order|null $order The WooCommerce order or order id. Null if we are working with a cart.
	 * @return WC_Order|null|WP_Error
	 */
	private function maybe_get_order( $order ) {
		// If we get passed a cart by the WooCommerce actions, then we treat that the same as null.
		if ( is_a( $order, 'WC_Cart' ) ) {
			return null;
		}

		// If its already an order, just return.
		if ( is_a( $order, 'WC_Order' ) ) {
			return $order;
		}

		if ( empty( $order ) ) {
			// Since this set_session_data can be invoked with null whereas there is an order (see `html_client_token` func), we should check if we can retrieve the order ID from the query variable.
			$order = absint( get_query_var( 'order-pay', 0 ) );
		}

		// If it is still null (or zero), we'll retrieve the session data from the existing checkout session.
		if ( empty( $order ) ) {
			return null;
		}

		$order = wc_get_order( $order );
		if ( empty( $order ) ) {
			/* translators: [customer-facing]. */
			return new WP_Error( 'kp_order_not_found', __( 'Order was not found', 'klarna-payments-for-woocommerce' ), $order );
		}

		return $order;
	}

	/**
	 * Check if the current session needs to be updated or not.
	 *
	 * @param WC_Order|null $order The WooCommerce order, or null if working with cart.
	 * @return bool
	 */
	private function session_needs_update( $order ) {
		$session_hash = null === $order ? $this->get_session_cart_hash() : $this->get_session_order_hash( $order );

		$needs_update = $this->session_hash !== $session_hash;

		$this->session_hash = $session_hash;

		// Update stored session data, so we save the new hash.
		$this->update_session_data_in_wc( $order );

		return $needs_update;
	}

	/**
	 * Gets a hash from a cart we can use to verify if the session needs to be updated.
	 *
	 * @return string
	 */
	private function get_session_cart_hash() {
		// The `get_totals` method can return non-numeric items which should be removed before using `array_sum`.
		$cart_totals = array_filter(
			WC()->cart->get_totals(),
			function ( $total ) {
				return is_numeric( $total );
			}
		);

		// Get values to use for the combined hash calculation.
		$total            = array_sum( $cart_totals );
		$billing_address  = WC()->customer->get_billing();
		$shipping_address = WC()->customer->get_shipping();
		$shipping_method  = WC()->session->get( 'chosen_shipping_methods' );
		$coupon_code      = WC()->cart->applied_coupons ? implode( ',', WC()->cart->applied_coupons ) : '';
		$cart_hash        = WC()->cart->get_cart_hash() ?? '';

		// Calculate a hash from the values.
		$hash = md5( wp_json_encode( array( $total, $billing_address, $shipping_address, $shipping_method, $coupon_code, $cart_hash ) ) );

		return $hash;
	}

	/**
	 * Gets a hash from a order we can use to verify if the session needs to be updated.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return string
	 */
	private function get_session_order_hash( $order ) {
		// Get values to use for the combined hash calculation.
		$total            = $order->get_total( 'kp_total' );
		$billing_address  = $order->get_address( 'billing' );
		$shipping_address = $order->get_address( 'shipping' );

		// Calculate a hash from the values.
		$hash = md5( wp_json_encode( array( $total, $billing_address, $shipping_address ) ) );

		return $hash;
	}

	/**
	 * Get the Klarna session data.
	 *
	 * @return array|null
	 */
	public function get_klarna_session_data() {
		return $this->klarna_session;
	}

	/**
	 * Get the Klarna session id.
	 *
	 * @return string|null
	 */
	public function get_klarna_session_id() {
		return $this->klarna_session ? $this->klarna_session['session_id'] : null;
	}

	/**
	 * Get the secret in the authorization callback URL of the current Klarna session.
	 *
	 * @return string|null
	 */
	public function get_callback_secret() {
		return $this->callback_secret;
	}

	/**
	 * Generate a secret for the authorization callback URL.
	 *
	 * @return string
	 */
	private static function generate_callback_secret() {
		return wp_generate_password( 32, false );
	}

	/**
	 * Get the Klarna session client token.
	 *
	 * @return string|null
	 */
	public function get_klarna_client_token() {
		return $this->klarna_session ? $this->klarna_session['client_token'] : null;
	}

	/**
	 * Get the Klarna session country.
	 *
	 * @param WC_Order|null $order The WooCommerce order, used for the fallback kp_get_klarna_country incase the session is missing the country.
	 * @return string
	 */
	public function get_klarna_session_country( $order = null ) {
		return $this->session_country ?? kp_get_klarna_country( $order );
	}

	/**
	 * Get the settings country code of the credential set the Klarna session was created with.
	 *
	 * @param WC_Order|null $order The WooCommerce order, used to resolve the credentials if the session is missing them.
	 * @return string|null The settings country code, or null if no credentials can serve the purchase.
	 */
	public function get_klarna_session_credentials_country( $order = null ) {
		return $this->session_credentials_country ?? $this->get_current_credentials_country( $order );
	}

	/**
	 * Get the Klarna session payment method categories.
	 *
	 * @return array|null
	 */
	public function get_klarna_payment_method_categories() {
		return $this->klarna_session ? $this->klarna_session['payment_method_categories'] : null;
	}
}
