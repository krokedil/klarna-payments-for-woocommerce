<?php //phpcs:ignore
/**
 * Class for handling WC subscriptions.
 *
 * @package WC_Klarna_Payments/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

/**
 * Class for handling subscriptions.
 */
class KP_Subscription {

	public const GATEWAY_ID      = 'klarna_payments';
	public const RECURRING_TOKEN = '_' . self::GATEWAY_ID . '_recurring_token';

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_scheduled_subscription_payment_' . self::GATEWAY_ID, array( $this, 'process_scheduled_payment' ), 10, 2 );
		add_action( 'woocommerce_subscription_cancelled_' . self::GATEWAY_ID, array( $this, 'cancel_scheduled_payment' ) );

		// Set the purchase intent to 'tokenize' for trial subscriptions. The 'buy_and_tokenize' intent is not allowed for 0 order amounts.
		add_filter( 'wc_klarna_payments_create_session_args', array( $this, 'set_tokenize_intent' ) );
		add_filter( 'wc_klarna_payments_place_order_args', array( $this, 'set_tokenize_intent' ) );
		add_filter( 'wc_klarna_payments_create_customer_token_args', array( $this, 'set_tokenize_intent' ) );
		add_filter( 'wc_klarna_payments_update_session_args', array( $this, 'set_tokenize_intent' ) );

		// For free or trial subscription, we set the order as captured to prevent KOM from setting the order to on-hold when the merchant set the order to "Completed".
		// NOTE: we cannot use the 'woocommerce_payment_complete' hook as it is triggered after the order is marked as completed, which is too late.
		add_filter( 'woocommerce_pre_payment_complete', array( $this, 'set_subscription_as_captured' ) );

		// Override the redirect URLs to redirect back to the change payment method page on failure or to the subscription view on success.
		add_filter( 'wc_klarna_payments_create_hpp_args', array( $this, 'set_subscription_order_redirect_urls' ) );
		// Override the subscription cost when change payment method.
		add_filter( 'wc_klarna_payments_create_session_args', array( $this, 'set_subscription_to_free' ) );
		// On successful payment method change, the customer is redirected back to the subscription view page. We need to handle the redirect and create a recurring token.
		add_action( 'woocommerce_account_view-subscription_endpoint', array( $this, 'handle_redirect_from_change_payment_method' ) );

		// Show the recurring token on the subscription page in the billing fields.
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show_recurring_token' ) );
		// Klarna's hosted payment page is only a redirect target while changing the payment method.
		if ( self::is_change_payment_method() ) {
			add_filter( 'allowed_redirect_hosts', array( $this, 'extend_allowed_domains_list' ) );
		}

		// Creates and saves the customer token after the order is successfully placed.
		add_action( 'kp_after_place_order', array( $this, 'add_recurring_token_to_order' ), 10, 3 );
	}

	/**
	 * Add the recurring token to the order after successfully placing the order provided it has a subscription.
	 *
	 * @param array|WP_Error $response The response from the API.
	 * @param int            $order_id The order ID.
	 * @param string         $auth_token The authorization token.
	 * @return void
	 * */
	public function add_recurring_token_to_order( $response, $order_id, $auth_token ) {
		if ( is_wp_error( $response ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! self::order_has_subscription( $order ) ) {
			return;
		}

		$token_from_order = $order->get_meta( self::RECURRING_TOKEN, true );
		if ( ! empty( $token_from_order ) ) {
			return;
		}

		$customer_token = self::create_customer_token( $order, $auth_token );
		if ( ! is_wp_error( $customer_token ) ) {
			self::save_recurring_token( $order_id, $customer_token );
		}
	}

	/**
	 * Create a customer token for the order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param string   $auth_token The authorization token.
	 * @return string|WP_Error The recurring token or a WP_Error if the customer token could not be created or should not be processed any further.
	 * - `TOKEN_FAILED` code if the customer token could not be created.
	 * - `FREE_TRIAL` code if the order should not be processed any further.
	 */
	public function create_customer_token( $order, $auth_token ) {
		$order_id = $order->get_id();

		$response = KP_WC()->api->create_customer_token( kp_get_klarna_country( $order ), $auth_token, $order_id );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'TOKEN_FAILED', $response->get_error_message() );
		}

		$recurring_token = $response['token_id'];
		/* translators: [merchant-facing]. Recurring token. */
		$order->add_order_note( sprintf( __( 'Recurring token created: %s', 'klarna-payments-for-woocommerce' ), $recurring_token ) );
		self::save_recurring_token( $order_id, $recurring_token );

		if ( 0.0 === floatval( $order->get_total() ) ) {
			$order->payment_complete();
			self::save_recurring_token( $order_id, $recurring_token );
			/* translators: [merchant-facing]. */
			$order->add_order_note( __( 'The order contains a free or trial subscription, and no Klarna order is associated with this purchase. A Klarna order will only be registered once the subscriber is charged.', 'klarna-payments-for-woocommerce' ) );

			return new WP_Error( 'FREE_TRIAL', 'The order contains a free or trial subscription. No further processing is required.' );
		}

		return $recurring_token;
	}

	/**
	 * Flags a free or trial subscription parent order as captured.
	 *
	 * This is required to prevent Klarna Order Management from attempting to process the order for capture when the customer sets the order to completed as there is nothing to capture.
	 *
	 * @param  int $order_id WooCommerce order ID.
	 * @return int WooCommerce order ID.
	 */
	public function set_subscription_as_captured( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( self::GATEWAY_ID !== $order->get_payment_method() ) {
			return $order_id;
		}

		// Attempting to capture a free trial order will result in an API error from the order management.
		// This check is generic as the issue isn't related to the type of subscription, but rather the total amount.
		// Similarly, a synchronized subscription may also be zero if subscription settings is set to never charge the full amount at sign-up.
		if ( self::order_has_subscription( $order ) && 0.0 === floatval( $order->get_total() ) ) {
			$order->update_meta_data( '_wc_klarna_capture_id', 'trial' );
			$order->save_meta_data();
		}

		return $order_id;
	}

	/**
	 * Process subscription renewal.
	 *
	 * @param float    $amount_to_charge The amount to charge the customer.
	 * @param WC_Order $renewal_order The WooCommerce order that will be created as a result of the renewal.
	 * @return void
	 */
	public function process_scheduled_payment( $amount_to_charge, $renewal_order ) {
		$recurring_token     = $this->get_recurring_tokens( $renewal_order->get_id() );
		$credentials_country = self::get_recurring_credentials_country( $renewal_order );

		$response = KP_WC()->api->create_recurring_order( kp_get_klarna_country( $renewal_order ), $recurring_token, $renewal_order->get_id(), $credentials_country );
		if ( is_wp_error( $response ) ) {
			$outcome       = 'failed';
			$error_message = $response->get_error_message();
			/* translators: [merchant-facing]. Error message. */
			$renewal_order->add_order_note( sprintf( __( 'Subscription payment failed with Klarna. Reason: %1$s', 'klarna-payments-for-woocommerce' ), $error_message ) );
		} else {
			$klarna_order_id = $response['order_id'];
			$fraud_status    = $response['fraud_status'] ?? '';

			if ( 'REJECTED' === $fraud_status || 'STOPPED' === $fraud_status ) {
				// Like a rejected first payment, the Klarna order is not stored, so order management never acts on it.
				$outcome = 'failed';
				/* translators: [merchant-facing]. Klarna order id. */
				$renewal_order->add_order_note( sprintf( __( 'Subscription payment was rejected by Klarna. Klarna order id: %s', 'klarna-payments-for-woocommerce' ), $klarna_order_id ) );
			} else {
				// Record the set that actually took the renewal, before kp_save_order_meta_data resolves a fresh one.
				kp_save_order_credentials_meta( $renewal_order, null, $credentials_country );
				kp_save_order_meta_data( $renewal_order, $response );

				if ( 'ACCEPTED' === $fraud_status ) {
					$outcome = 'paid';
					/* translators: [merchant-facing]. Klarna order id. */
					$renewal_order->add_order_note( sprintf( __( 'Subscription payment made with Klarna. Klarna order id: %s', 'klarna-payments-for-woocommerce' ), $klarna_order_id ) );
				} else {
					// Neither paid nor failed: a failed renewal can be retried or paid again by the customer, which would charge them twice.
					// The Klarna order id is stored, so the pending order listener can complete or cancel the renewal later.
					$outcome = 'on-hold';
					$renewal_order->update_status(
						'on-hold',
						'PENDING' === $fraud_status
							/* translators: [merchant-facing]. Klarna order id. */
							? sprintf( __( 'Subscription payment with Klarna is pending review by Klarna. Klarna order id: %s.', 'klarna-payments-for-woocommerce' ), $klarna_order_id )
							/* translators: [merchant-facing]. 1: Klarna order id, 2: Fraud status returned by Klarna. */
							: sprintf( __( 'Klarna did not confirm the subscription payment. Check Klarna order %1$s in the Klarna merchant portal before shipping. Fraud status: %2$s.', 'klarna-payments-for-woocommerce' ), $klarna_order_id, '' === $fraud_status ? __( 'none', 'klarna-payments-for-woocommerce' ) : $fraud_status )
					);
				}
			}
		}

		$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order->get_id() );
		foreach ( $subscriptions as $subscription ) {
			if ( 'paid' === $outcome ) {
				$subscription->payment_complete( $klarna_order_id );
			} elseif ( 'failed' === $outcome ) {
				$subscription->payment_failed();
			}

			// Save to the subscription.
			self::save_recurring_token( $subscription->get_id(), $recurring_token );
		}

		// Save to the WC order.
		self::save_recurring_token( $renewal_order->get_id(), $recurring_token );
	}

	/**
	 * Get the credential set the recurring token belongs to.
	 *
	 * The token was issued by the account that took the original purchase, so resolving it again can pick a
	 * different one once Klarna changes what the credentials are granted.
	 *
	 * @param WC_Order $order The renewal order or the subscription.
	 * @return string The settings country code, or an empty string if it is not known.
	 */
	private static function get_recurring_credentials_country( $order ) {
		$subscriptions = function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ? array_values( wcs_get_subscriptions_for_renewal_order( $order->get_id() ) ) : array();
		$parents       = array();

		// A renewal order can be created without the meta, so fall back to the subscription and its parent.
		foreach ( array_merge( array( $order ), $subscriptions ) as $source ) {
			if ( is_callable( array( $source, 'get_parent' ) ) ) {
				$parents[] = $source->get_parent();
			}
		}

		foreach ( array_merge( array( $order ), $subscriptions, $parents ) as $source ) {
			$credentials_country = empty( $source ) ? '' : kp_get_order_credentials_country( $source );

			if ( ! empty( $credentials_country ) ) {
				return $credentials_country;
			}
		}

		return '';
	}

	/**
	 * Cancel the customer token to prevent further payments using the token.
	 *
	 * Note: When changing payment method, WC Subscriptions will cancel the subscription with existing payment gateway (which triggers this functions), and create a new one. Thus the new subscription must generate a new customer token.
	 *
	 * @see WC_Subscriptions_Change_Payment_Gateway::update_payment_method
	 *
	 * @param mixed $subscription WC_Subscription.
	 * @return void
	 */
	public function cancel_scheduled_payment( $subscription ) {
		// Prevent a recursion of this function when we save the subscription.
		if ( did_action( 'woocommerce_subscription_cancelled_' . self::GATEWAY_ID ) > 1 ) {
			return;
		}

		$recurring_token = $this->get_recurring_tokens( $subscription->get_id() );

		// Pass the currency explicitly, there is no order for the request to read it from.
		$response = KP_WC()->api->cancel_recurring_order( kp_get_klarna_country( $subscription ), $recurring_token, $subscription->get_currency(), self::get_recurring_credentials_country( $subscription ) );
		if ( ! is_wp_error( $response ) ) {
			/* translators: [merchant-facing]. */
			$subscription->add_order_note( __( 'Subscription cancelled with Klarna Payments.', 'klarna-payments-for-woocommerce' ) );
		} else {
			$error_message = $response->get_error_message();
			/* translators: [merchant-facing]. Error message. */
			$subscription->add_order_note( sprintf( __( 'Subscription cancellation failed with Klarna Payments. Reason: %1$s', 'klarna-payments-for-woocommerce' ), $error_message ) );
		}

		// The session data must be deleted since Klarna doesn't allow reusing a session when generating a new customer token to change payment method.
		$subscription->delete_meta_data( '_kp_session_data' );
		$subscription->save();
	}

	/**
	 * Set the redirect URLs for the hosted payment page.
	 *
	 * Used for changing payment method.
	 *
	 * @param array $request The Klarna request.
	 * @return array
	 */
	public function set_subscription_order_redirect_urls( $request ) {
		if ( ! self::is_change_payment_method() ) {
			return $request;
		}

		$key      = filter_input( INPUT_GET, 'key', FILTER_SANITIZE_SPECIAL_CHARS );
		$body     = json_decode( $request['body'], true );
		$order_id = wc_get_order_id_by_order_key( $key );

		/**
		 * The subscription object or false if not applicable.
		 *
		 * @var WC_Subscription $subscription WC subscription or false.
		 */
		$subscription = wc_get_order( $order_id );

		$success_url           = add_query_arg(
			array(
				'authorization_token' => '{{authorization_token}}',
				'_kpnonce'            => wp_create_nonce( self::change_payment_nonce_action( $subscription->get_id() ) ),
			),
			$subscription->get_view_order_url()
		);
		$body['merchant_urls'] = array(
			'success' => $success_url,
			'cancel'  => $subscription->get_change_payment_method_url(),
			'back'    => $subscription->get_change_payment_method_url(),
			'failure' => $subscription->get_change_payment_method_url(),
			'error'   => $subscription->get_change_payment_method_url(),
		);

		$request['body'] = wp_json_encode( $body );
		return $request;
	}

	/**
	 * Handle the redirect from the hosted payment page.
	 *
	 * Used for changing payment method.
	 *
	 * @param int $subscription_id The subscription ID.
	 * @return void
	 */
	public function handle_redirect_from_change_payment_method( $subscription_id ) {
		$auth_token = filter_input( INPUT_GET, 'authorization_token', FILTER_SANITIZE_SPECIAL_CHARS );
		if ( ! isset( $auth_token ) ) {
			return;
		}

		$nonce = filter_input( INPUT_GET, '_kpnonce', FILTER_SANITIZE_SPECIAL_CHARS );
		$this->change_payment_method( $subscription_id, $auth_token, (string) $nonce );
	}

	/**
	 * The nonce action that ties a change of payment method to one subscription.
	 *
	 * @param int $subscription_id The subscription ID.
	 * @return string
	 */
	public static function change_payment_nonce_action( $subscription_id ) {
		return 'kp_change_payment_' . absint( $subscription_id );
	}

	/**
	 * Create a recurring token from the authorization and save it on the subscription.
	 *
	 * @param int    $subscription_id The subscription ID.
	 * @param string $auth_token      The authorization token from Klarna.
	 * @param string $nonce           The nonce added to the success URL for this subscription.
	 * @return void
	 */
	public function change_payment_method( $subscription_id, $auth_token, $nonce ) {
		if ( ! wp_verify_nonce( $nonce, self::change_payment_nonce_action( $subscription_id ) ) ) {
			KP_Logger::log( sprintf( '[CHANGE PAYMENT METHOD]: Invalid nonce for subscription %s, no recurring token was created.', absint( $subscription_id ) ) );
			return;
		}

		$subscription = wcs_get_subscription( $subscription_id );
		$user_id      = get_current_user_id();

		if ( empty( $subscription ) || 0 === $user_id || $subscription->get_customer_id() !== $user_id ) {
			KP_Logger::log( sprintf( '[CHANGE PAYMENT METHOD]: Subscription %s does not belong to the current user, no recurring token was created.', absint( $subscription_id ) ) );
			return;
		}

		$response = KP_WC()->api->create_customer_token( kp_get_klarna_country( $subscription ), $auth_token, $subscription_id );
		if ( is_wp_error( $response ) && 'TOKEN_FAILED' === $response->get_error_code() ) {
			$message = sprintf(
				/* translators: [merchant-facing]. Error message. */
				__( 'Failed to create recurring token. Reason: %s', 'klarna-payments-for-woocommerce' ),
				$response->get_error_message()
			);
		} else {
			$recurring_token = $response['token_id'];
			self::save_recurring_token( $subscription_id, $recurring_token );

			/* translators: Recurring token. */
			$message = sprintf( __( 'Recurring token created: %s', 'klarna-payments-for-woocommerce' ), $recurring_token );
		}

		$subscription->add_order_note( $message );
		$subscription->save();
	}

	/**
	 * Set the subscription cost to 0.
	 * This is required when changing payment method.
	 *
	 * @param array $request The Klarna request.
	 * @return array
	 */
	public function set_subscription_to_free( $request ) {
		if ( ! self::is_change_payment_method() ) {
			return $request;
		}

		$body = json_decode( $request['body'], true );
		foreach ( $body['order_lines'] as $item => $order_line ) {
			$body['order_lines'][ $item ]['unit_price']   = 0;
			$body['order_lines'][ $item ]['total_amount'] = 0;
		}

		// 0 order amounts are allowed if the purchase intent is 'tokenize'. On the intent 'buy_and_tokenize' 0 order amounts are not allowed.
		$body['intent'] = 'tokenize';

		$request['body'] = wp_json_encode( $body );
		return $request;
	}

	/**
	 * Set the purchase intent to 'tokenize' for trial subscriptions.
	 *
	 * The 'buy_and_tokenize' intent is not allowed for 0 order amounts.
	 *
	 * @param array $request The Klarna request.
	 * @return array
	 */
	public function set_tokenize_intent( $request ) {
		$body = json_decode( $request['body'], true );

		$body['intent'] = 'buy';
		if ( self::cart_has_subscription() ) {
			$body['intent'] = 'buy_and_tokenize';

			// Only allow free orders if the cart contains a subscription (not limited to trial subscription as a subscription can become free if a 100% discount coupon is applied).
			if ( 0.0 === floatval( $body['order_amount'] ) ) {
				$body['intent'] = 'tokenize';
			}
		}

		$request['body'] = wp_json_encode( $body );
		return $request;
	}

	/**
	 * Save the payment and recurring token to the order and its subscription(s).
	 *
	 * A subscription left without a payment method is also set to renew automatically with Klarna.
	 *
	 * @param string $order_id The WooCommerce order id.
	 * @param string $recurring_token The recurring token ("customer token").
	 * @return void
	 */
	public static function save_recurring_token( $order_id, $recurring_token ) {
		$order = wc_get_order( $order_id );
		$order->update_meta_data( self::RECURRING_TOKEN, $recurring_token );

		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'any' ) ) as $subscription ) {
			$previous_token = $subscription->get_meta( self::RECURRING_TOKEN );

			// Before the token is stored, since it checks whether the subscription already had one.
			self::maybe_enable_automatic_renewals( $subscription, $recurring_token, $order );

			$subscription->update_meta_data( self::RECURRING_TOKEN, $recurring_token );

			// Only a replaced token, renewals save the same one again. The change payment method flow notes the token on the subscription itself.
			if ( ! empty( $recurring_token ) && ! empty( $previous_token ) && $previous_token !== $recurring_token && ! wcs_is_subscription( $order ) ) {
				$subscription->add_order_note(
					sprintf(
						/* translators: [merchant-facing]. 1: Recurring token. 2: The order number. */
						__( 'Recurring token for subscription: %1$s (created for order %2$s).', 'klarna-payments-for-woocommerce' ),
						$recurring_token,
						$order->get_order_number()
					)
				);
			}

			$subscription->save();
		}

		$order->save();
	}

	/**
	 * Set Klarna as the payment method for a subscription that has none, enabling automatic renewals.
	 *
	 * WC Subscriptions only copies the payment method over when the cart needed payment, so otherwise the
	 * subscription is left on manual renewal and the scheduled payment hook never fires for it. The caller
	 * is responsible for saving the subscription.
	 *
	 * @param WC_Subscription          $subscription The subscription to update.
	 * @param string                   $recurring_token The recurring token ("customer token").
	 * @param WC_Order|WC_Subscription $order The order the recurring token was created for.
	 * @return void
	 */
	private static function maybe_enable_automatic_renewals( $subscription, $recurring_token, $order ) {
		if ( empty( $recurring_token ) ) {
			return;
		}

		// A subscription that already has a gateway is not ours to reassign.
		if ( ! empty( $subscription->get_payment_method() ) ) {
			return;
		}

		// Only claim it on the first token, since "Manual Renewal" also clears the payment method.
		if ( ! empty( $subscription->get_meta( self::RECURRING_TOKEN ) ) ) {
			return;
		}

		if ( function_exists( 'wcs_is_manual_renewal_required' ) && wcs_is_manual_renewal_required() ) {
			return;
		}

		// All registered gateways, since a callback has no cart to determine availability from.
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = isset( $gateways[ self::GATEWAY_ID ] ) ? $gateways[ self::GATEWAY_ID ] : null;

		// Support can be removed through the 'wc_klarna_payments_supports' filter.
		if ( null === $gateway || ! $gateway->supports( 'subscriptions' ) ) {
			return;
		}

		// Also clears the manual renewal flag and sets the payment method title.
		$subscription->set_payment_method( $gateway );

		$subscription->add_order_note(
			sprintf(
				/* translators: 1: The payment gateway title. 2: The order number. */
				__( 'Payment method set to %1$s. Automatic renewals enabled since a recurring token was created for order %2$s.', 'klarna-payments-for-woocommerce' ),
				$gateway->get_title(),
				$order->get_order_number()
			)
		);
	}

	/**
	 * Retrieve the necessary tokens required for subscriptions (unattended) payments.
	 *
	 * @param  int $order_id The WooCommerce order id.
	 * @return string The recurring token. If none is found, an empty string is returned.
	 */
	public static function get_recurring_tokens( $order_id ) {
		$order           = wc_get_order( $order_id );
		$recurring_token = $order->get_meta( self::RECURRING_TOKEN );

		if ( empty( $recurring_token ) ) {
			$subscriptions = wcs_get_subscriptions_for_renewal_order( $order_id );
			foreach ( $subscriptions as $subscription ) {
				// A $0 sign-up leaves the token on the subscription only, not on the parent order.
				$recurring_token = $subscription->get_meta( self::RECURRING_TOKEN );

				if ( empty( $recurring_token ) ) {
					// Admin created subscriptions and resubscribes have no parent order.
					$parent_order    = $subscription->get_parent();
					$recurring_token = empty( $parent_order ) ? '' : $parent_order->get_meta( self::RECURRING_TOKEN );
				}

				if ( ! empty( $recurring_token ) ) {
					break;
				}
			}
		}

		return $recurring_token;
	}

	/**
	 * Get a subscription's parent order.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return WC_Order|false The parent order or false if none is found.
	 */
	public static function get_parent_order( $order_id ) {
		$subscriptions = wcs_get_subscriptions_for_renewal_order( $order_id );
		foreach ( $subscriptions as $subscription ) {
			$parent_order = $subscription->get_parent();
			return $parent_order;
		}

		return false;
	}

	/**
	 * Check if the current request is for changing the payment method.
	 *
	 * @return bool
	 */
	public static function is_change_payment_method() {
		return isset( $_GET['change_payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}



	/**
	 * Check if an order contains a subscription.
	 *
	 * @param WC_Order $order The WooCommerce order or leave empty to use the cart (default).
	 * @return bool
	 */
	public static function order_has_subscription( $order ) {
		if ( empty( $order ) ) {
			return false;
		}

		return function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order, array( 'parent', 'resubscribe', 'switch', 'renewal' ) );
	}

	/**
	 * Check if a cart contains a subscription-related item.
	 *
	 * @return bool
	 */
	public static function cart_has_subscription() {
		if ( ! is_checkout() ) {
			return false;
		}

		return (
		( class_exists( 'WC_Subscriptions_Cart' ) && WC_Subscriptions_Cart::cart_contains_subscription() ) ||
		( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() ) ||
		( function_exists( 'wcs_cart_contains_failed_renewal_order_payment' ) && wcs_cart_contains_failed_renewal_order_payment() ) ||
		( function_exists( 'wcs_cart_contains_resubscribe' ) && wcs_cart_contains_resubscribe() ) ||
		( function_exists( 'wcs_cart_contains_early_renewal' ) && wcs_cart_contains_early_renewal() ) ||
		( function_exists( 'wcs_cart_contains_switches' ) && wcs_cart_contains_switches() )
		);
	}

	/**
	 * Check if a cart is one of the recurring carts WooCommerce Subscriptions clones from the main cart to calculate recurring totals.
	 *
	 * @see WC_Subscriptions_Cart::calculate_subscription_totals()
	 *
	 * @param mixed $cart The cart to check, as passed by the woocommerce_after_calculate_totals action.
	 * @return bool
	 */
	public static function is_recurring_cart( $cart ) {
		return $cart instanceof WC_Cart && ! empty( $cart->recurring_cart_key );
	}

	/**
	 * Add Klarna hosted payment page as allowed external url for wp_safe_redirect.
	 * We do this because WooCommerce Subscriptions use wp_safe_redirect when processing a payment method change request (from v5.1.0).
	 *
	 * @param array $hosts Domains that are allowed when wp_safe_redirect is used.
	 * @return array
	 */
	public function extend_allowed_domains_list( $hosts ) {
		$hosts[] = ApiCredentialsUtility::is_test_mode() ? 'pay.playground.klarna.com' : 'pay.klarna.com';
		return $hosts;
	}

	/**
	 * Shows the recurring token for the order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return void
	 */
	public function show_recurring_token( $order ) {
		if ( 'shop_subscription' === $order->get_type() ) {
			$recurring_token = $order->get_meta( self::RECURRING_TOKEN );
			?>
			<div class="order_data_column" style="clear:both; float:none; width:100%;">
				<div class="address">
					<p>
						<strong><?php echo esc_html( 'Klarna recurring token' ); ?>:</strong><?php echo esc_html( $recurring_token ); ?>
					</p>
				</div>
				<div class="edit_address">
				<?php
					woocommerce_wp_text_input(
						array(
							'id'            => self::RECURRING_TOKEN,
							/* translators: [merchant-facing]. */
							'label'         => __( 'Klarna recurring token', 'klarna-payments-for-woocommerce' ),
							'wrapper_class' => '_billing_company_field',
							'value'         => $recurring_token,
						)
					);
				?>
				</div>
			</div>
				<?php
		}
	}
}
