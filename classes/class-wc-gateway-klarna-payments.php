<?php
/**
 * Klarna Payment Gateway class file.
 *
 * @package WC_Klarna_Payments/Classes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Krokedil\Klarna\Features;
use Krokedil\Klarna\PluginFeatures;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;
use Krokedil\Klarna\ExpressCheckout\KECOneStepIntegration;
use KrokedilKlarnaPaymentsDeps\Krokedil\SettingsPage\SettingsPage;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
/**
 * WC_Payment_Gateway class.
 */
class WC_Gateway_Klarna_Payments extends WC_Payment_Gateway {
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound
	/**
	 * Allowed currencies
	 *
	 * @var array
	 */
	public $allowed_currencies = array( 'USD', 'GBP', 'SEK', 'NOK', 'EUR', 'DKK', 'CHF', 'CAD', 'AUD', 'NZD', 'MXN', 'PLN', 'CZK', 'RON', 'HUF' );

	/**
	 * Shop country. Country base location from WooCommerce.
	 *
	 * @var string
	 */
	public $shop_country;

	/**
	 * Customer type (b2b or b2c) based on settings.
	 *
	 * @var string
	 */
	public $customer_type;

	/**
	 * Bool if we should hide what is klarna or not.
	 *
	 * @var bool
	 */
	public $hide_what_is_klarna;

	/**
	 * Bool if we should float what is klarna or not.
	 *
	 * @var bool
	 */
	public $float_what_is_klarna;

	/**
	 * Bool if we should use test mode or not.
	 *
	 * @var bool
	 */
	public $testmode;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id = 'klarna_payments';
		/* translators: [merchant-facing]. */
		$this->method_title = __( 'Klarna for WooCommerce', 'klarna-payments-for-woocommerce' );
		/* translators: [merchant-facing]. */
		$this->method_description = __( 'Supercharge your business with one single plugin for increased sales and enhanced shopping experiences.', 'klarna-payments-for-woocommerce' );
		$this->has_fields         = 'redirect' !== $this->get_option( 'checkout_flow', 'popout' );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the features supported by the Klarna Payments gateway.
		 *
		 * Use this to remove subscriptions support, since it is not possible to disable subscriptions in the Klarna account for Klarna Payments.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#disable-klarna-payments-for-subscriptions
		 * @param array $supports The supported features.
		 */
		$this->supports = apply_filters(
			'wc_klarna_payments_supports',
			array(
				'products',
				'subscriptions',
				'subscription_cancellation',
				'subscription_suspension',
				'subscription_reactivation',
				'subscription_amount_changes',
				'subscription_date_changes',
				'subscription_payment_method_change',
				'subscription_payment_method_change_customer',
				'subscription_payment_method_change_admin',
				'multiple_subscriptions',
				'upsell',
			)
		); // Make this filterable.
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		$base_location      = wc_get_base_location();
		$this->shop_country = $base_location['country'];

		// Load the form fields.
		$this->init_form_fields();

		// Load the settings.
		$this->init_settings();

		// Get setting values.
		$this->title         = 'Klarna';
		$this->description   = $this->get_option( 'description', '' );
		$this->enabled       = $this->get_option( 'enabled' );
		$this->customer_type = klarna_get_customer_type( $this->get_option( 'customer_type', 'b2c' ) );
		$this->testmode      = 'yes' === $this->get_option( 'testmode' );

		// What is Klarna link.
		$this->hide_what_is_klarna  = 'yes' === $this->get_option( 'hide_what_is_klarna' );
		$this->float_what_is_klarna = 'yes' === $this->get_option( 'float_what_is_klarna' );

		$this->pay_button_id = Krokedil\Klarna\ExpressCheckout::get_payment_button_id();

		// Hooks.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_wc_gateway_klarna_payments', array( $this, 'notification_listener' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'address_notice' ) );
		add_filter( 'wc_get_template', array( $this, 'override_kp_payment_option' ), 10, 3 );
		add_filter( 'kec_acquiring_partner_integrations', array( $this, 'register_direct_kec_one_step_integration' ) );
	}

	/**
	 * Initialize Gateway Settings Form Fields.
	 */
	public function init_form_fields() {
		// Migrate any legacy settings we have.
		$this->form_fields = KP_Form_Fields::get_form_fields();
	}

	/**
	 * Get gateway icon.
	 *
	 * @access public
	 * @return string
	 */
	public function get_icon() {
		if ( ! empty( $this->icon ) ) {
			$icon_width = '39';
			$icon_html  = '<img src="' . $this->icon . '" alt="Klarna" style="max-width:' . $icon_width . 'px"/>';
			if ( ! $this->hide_what_is_klarna ) {
				// If default WooCommerce CSS is used, float "What is Klarna link like PayPal does it".
				if ( $this->float_what_is_klarna ) {
					$link_css = 'style="float: right; margin-right:10px; font-size: .83em;"';
				} else {
					$link_css = '';
				}

				/* translators: [customer-facing]. */
				$what_is_klarna_text = __( 'What is Klarna?', 'klarna-payments-for-woocommerce' );
				$link_url            = 'https://www.klarna.com';

				$country = substr( get_locale(), 2 );
				// Change link for Switzerland.
				if ( strpos( $country, '_CH' ) !== false ) {
					$link_url = 'https://www.klarna.com/ch/';
				}

				$locale = substr( get_locale(), 0, 2 );
				// Change text for Germany.
				if ( 'de' === $locale ) {
					$what_is_klarna_text = 'Was ist Klarna?';
				}

				$icon_html .= '<a ' . $link_css . ' href="' . $link_url . '" onclick="window.open(\'' . $link_url . '\',\'WIKlarna\',\'toolbar=no, location=no, directories=no, status=no, menubar=no, scrollbars=yes, resizable=yes, width=1060, height=700\'); return false;">' . $what_is_klarna_text . '</a>';
			}
		} else {
			$icon_html = '<img src="' . WC_KLARNA_PAYMENTS_PLUGIN_URL . '/assets/img/klarna-logo.svg" alt="Klarna" style="max-width:39px;"/>';
		}
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		return apply_filters( 'woocommerce_gateway_icon', $icon_html, $this->id );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Get payment gateway title.
	 *
	 * @return string
	 */
	public function get_title() {
		$order_id = kp_get_the_ID();

		if ( ! empty( $order_id ) ) {
			$order = wc_get_order( $order_id );
			if ( ! empty( $order ) && $this->id === $order->get_payment_method() ) {
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
				return apply_filters( 'woocommerce_gateway_title', $order->get_payment_method_title(), $this->id );
				// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			}
		}

		return parent::get_title();
	}

	/**
	 * Add sidebar to the settings page.
	 */
	public function admin_options() {
		$args = $this->get_settings_page_args();

		if ( empty( $args ) ) {
			$this->settings_page_content();
			return;
		}

		$args['general_content']  = array( $this, 'settings_page_content' );
		$args['icon']             = WC_KLARNA_PAYMENTS_PLUGIN_URL . '/assets/img/klarna-icon.svg';
		$args['fallback_content'] = array( $this, 'output_legacy_admin_options' );
		$args['error_notice']     = __( 'Could not load the enhanced settings page. Showing the standard settings instead.', 'klarna-payments-for-woocommerce' );

		( SettingsPage::get_instance() )
			->set_plugin_name( 'Klarna' )
			->register_page( 'klarna_payments', $args, $this )
			->output( 'klarna_payments' );
	}

	/**
	 * Output the standard WooCommerce admin options.
	 *
	 * @return void
	 */
	public function output_legacy_admin_options() {
		$this->settings_page_content();
	}

	/**
	 * Read the settings page arguments from remote or local storage.
	 * If the args are stored locally, they are fetched from the transient cache.
	 * If they are not available locally, they are fetched from the remote source and stored in the transient cache.
	 * If the remote source is not available, the function returns null, and default settings page will be used instead.
	 *
	 * @return array|null
	 */
	private function get_settings_page_args() {
		$args = get_transient( 'klarna_payments_settings_page_config' );
		if ( ! $args ) {
			$args = wp_remote_get( 'https://krokedil-settings-page-configs.s3.eu-north-1.amazonaws.com/main/configs/klarna-payments-for-woocommerce.json' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Fetches JSON settings page config data, not an asset.

			if ( is_wp_error( $args ) ) {
				KP_Logger::log( 'Failed to fetch Klarna Payments settings page config from remote source.' );
				return null;
			}

			$args = wp_remote_retrieve_body( $args );
			set_transient( 'klarna_payments_settings_page_config', $args, 60 * 60 * 24 ); // 24 hours lifetime.
		}

		return json_decode( $args, true );
	}

	/**
	 * Callable function for the general content for the settings page.
	 *
	 * @return void
	 */
	public function settings_page_content() {
		KP_Settings_Saved::maybe_show_errors();
		KP_Settings_Page::header_html();
		echo $this->generate_settings_html( $this->get_form_fields(), false ); // phpcs:ignore
	}

	/**
	 * Check country and currency
	 *
	 * Fired before create session and update session, and inside is_available.
	 *
	 * @param WC_Order|bool $order The WooCommerce order.
	 */
	public function country_currency_check( $order = false ) {
		// The order currency can differ from the store currency.
		$currency = $order ? $order->get_currency() : get_woocommerce_currency();

		// Check if allowed currency.
		if ( ! in_array( $currency, $this->allowed_currencies, true ) ) {
			kp_unset_session_values();
			return new WP_Error( 'currency', 'Currency not allowed for Klarna Payments' );
		}

		// Can any of the configured credentials serve this market in this currency?
		$credentials = ApiCredentialsUtility::resolve( kp_get_klarna_country( $order ), $currency );

		if ( is_wp_error( $credentials ) ) {
			kp_unset_session_values();
			return $credentials;
		}

		return true;
	}

	/**
	 * Check if Klarna Payments should be available
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		// If payments is not available as a feature, don't show the gateway.
		if ( ! PluginFeatures::is_available( Features::PAYMENTS ) ) {
			return false;
		}

		if ( is_admin() && ! wp_doing_ajax() ) {
			return true;
		}

		$order = false;

		if ( kp_is_order_pay_page() ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = wc_get_order( $order_id );
		}

		// Check country and currency.
		if ( is_wp_error( $this->country_currency_check( $order ) ) ) {
			return false;
		}

		// Check the country against the available countries in the settings.
		if ( ! kp_is_country_available( kp_get_klarna_country( $order ) ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Override checkout form template if Klarna Payments is selected.
	 *
	 * @param string $located Target template file location.
	 * @param string $template_name The name of the template.
	 * @param array  $args Arguments for the template.
	 * @return string
	 */
	public function override_kp_payment_option( $located, $template_name, $args ) {
		if ( is_checkout() ) {
			if ( 'checkout/payment-method.php' === $template_name ) {
				if ( 'klarna_payments' === $args['gateway']->id ) {
					$checkout_flow = $this->get_option( 'checkout_flow', 'popout' );
					if ( 'redirect' !== $checkout_flow ) {
						$located = untrailingslashit( plugin_dir_path( __DIR__ ) ) . '/templates/klarna-payments-categories.php';
					}
				}
			}

			// When changing subscription payment method, hide the payment fields as we'll redirect to Klarna's HPP, not one of the payment categories.
			if ( KP_Subscription::is_change_payment_method() ) {
				$this->has_fields = false;
			}
		}

		return $located;
	}

	/**
	 * Adds Klarna Payments container to checkout page.
	 */
	public function payment_fields() {
		echo '<div id="' . esc_html( $this->id ) . '_container" class="klarna_payments_container" data-payment_method_category="' . esc_html( $this->id ) . '"></div>';
	}

	/**
	 * Place Klarna Payments order, after authorization.
	 *
	 * Uses authorization token to place the order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array   $result  Payment result.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order_id ) ) {
			return $this->process_subscription( $order );
		}
		// Check if the order was created using WooCommerce blocks.
		if ( kp_is_wc_blocks_order( $order ) ) {
			return $this->process_blocks_order( $order );
		}

		$checkout_flow = $this->get_option( 'checkout_flow', 'popout' );

		if ( 'redirect' === $checkout_flow ) {
			// If the user arrived via the KEC two-step flow, skip the HPP and process the order directly.
			$kec_client_token = Krokedil\Klarna\ExpressCheckout\Session::get_client_token();
			if ( empty( $kec_client_token ) ) {
				return $this->process_blocks_order( $order );
			}
		}

		return $this->process_checkout_order( $order );
	}

	/**
	 * Create a session for Klarna Hosted Payment Page, and redirect the customer there.
	 *
	 * @param mixed $order The WooCommerce order.
	 * @return array
	 */
	private function process_subscription( $order ) {
		return $this->process_blocks_order( $order );
	}

	/**
	 * Process WooCommerce checkout order.
	 *
	 * @throws Exception If session creation fails or required session data is missing.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return array
	 */
	private function process_checkout_order( $order ) {
		$kec_client_token = Krokedil\Klarna\ExpressCheckout\Session::get_client_token();
		$order_key        = $order->get_order_key();
		$order_id         = $order->get_id();
		$callback_secret  = null;

		if ( empty( $kec_client_token ) ) {
			// Load any session data that we might have. Pass null instead of order identifier to load session from WC()->session.
			KP_WC()->session->set_session_data( null );
			$klarna_country      = KP_WC()->session->get_klarna_session_country( $order );
			$credentials_country = KP_WC()->session->get_klarna_session_credentials_country( $order );
			$klarna_session_id   = KP_WC()->session->get_klarna_session_id();
			$callback_secret     = KP_WC()->session->get_callback_secret();

			if ( empty( $klarna_country ) || empty( $klarna_session_id ) ) {
				/* translators: [customer-facing]. */
				$message = __( 'Failed to get required data from the Klarna session. Please try again.', 'klarna-payments-for-woocommerce' );
				throw new Exception( esc_html( $message ) );
			}
		} else {
			// The KEC session belongs to the credential set the client id was emitted for, not to whichever set
			// the billing address Klarna returned would resolve to now.
			$klarna_country      = kp_get_klarna_country( $order );
			$credentials_country = Krokedil\Klarna\ExpressCheckout\Session::get_credentials_country();
			$klarna_session_id   = $kec_client_token;
		}

		// Set the order meta data.
		$environment = $this->testmode ? 'test' : 'live';
		$order->add_meta_data( '_wc_klarna_environment', $environment, true );
		$order->add_meta_data( '_kp_session_id', $klarna_session_id, true );
		$this->save_callback_secret( $order, $callback_secret );

		kp_save_order_credentials_meta( $order, $klarna_country, $credentials_country );

		// Save the order.
		$order->save();

		$order_data = new KP_Order_Data( $this->customer_type );
		$customer   = $order_data->get_klarna_customer_object();

		// Return success without redirect URL since our script handles the return instead of WooCommerce.
		$return = array(
			'result'    => 'success',
			'order_id'  => $order_id,
			'order_key' => $order_key,
			'addresses' => array(
				'billing'  => $customer['billing'],
				'shipping' => $customer['shipping'],
			),
		);

		// If KEC is enabled, we should pass the payload with the result.
		if ( ! empty( $kec_client_token ) ) {
			$return['payload'] = KP_WC()->klarna_express_checkout->get_payload();

			// The nonce from the page load is no longer valid if the customer was logged in when the order was created.
			$return['finalize_nonce'] = wp_create_nonce( 'kec_finalize_callback' );
		}

		return $return;
	}

	/**
	 * Store the secret of the Klarna session's authorization callback URL on the order.
	 *
	 * @param WC_Order    $order  The WooCommerce order.
	 * @param string|null $secret The secret of the Klarna session.
	 * @return void
	 */
	private function save_callback_secret( $order, $secret ) {
		if ( empty( $secret ) ) {
			$order->delete_meta_data( KP_Callbacks::SECRET_META );
			return;
		}

		$order->update_meta_data( KP_Callbacks::SECRET_META, $secret );
	}

	/**
	 * Process WooCommerce blocks order.
	 *
	 * @throws Exception If session creation or HPP creation fails.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return array
	 */
	private function process_blocks_order( $order ) {
		// Create a session for the order.
		$session = KP_WC()->session->get_session( $order );

		// Check for any errors.
		if ( is_wp_error( $session ) ) {
			/* translators: [customer-facing]. */
			$message = __( 'Failed to create a session with Klarna. Please try again.', 'klarna-payments-for-woocommerce' );
			throw new Exception( esc_html( $message ) );
		}

		$session_id          = KP_WC()->session->get_klarna_session_id();
		$klarna_country      = kp_get_klarna_country( $order );
		$credentials_country = KP_WC()->session->get_klarna_session_credentials_country( $order );

		// Create a HPP url. It has to be signed by the set the session it points at was created with.
		$hpp = KP_WC()->api->create_hpp( $klarna_country, $session_id, $order->get_id(), $credentials_country );

		// Set the order meta data.
		$environment = $this->testmode ? 'test' : 'live';
		$order->add_meta_data( '_wc_klarna_environment', $environment, true );
		$order->add_meta_data( '_kp_session_id', $session_id, true );
		$this->save_callback_secret( $order, KP_WC()->session->get_callback_secret() );

		kp_save_order_credentials_meta( $order, $klarna_country, $credentials_country );

		// Save the order.
		$order->save();

		if ( is_wp_error( $hpp ) ) {
			/* translators: [customer-facing]. */
			$message = __( 'Failed to create a hosted payment page with Klarna. Please try again.', 'klarna-payments-for-woocommerce' );
			throw new Exception( esc_html( $message ) );
		}

		return array(
			'result'   => 'success',
			'redirect' => $hpp['redirect_url'],
		);
	}

	/**
	 * Notification listener for Pending orders. This plugin doesn't handle pending orders, but it does allow Klarna
	 * Order Management plugin to hook in and process pending orders.
	 *
	 * @hook woocommerce_api_wc_gateway_klarna_payments
	 */
	public function notification_listener() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Triggers on the Klarna notification endpoint, allowing the Klarna Order Management plugin to process pending orders.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#when-klarna-sends-a-push-notification
		 */
		do_action( 'wc_klarna_notification_listener' );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * This plugin doesn't handle order management, but it allows Klarna Order Management plugin to process refunds
	 * and then return true or false.
	 *
	 * @param int      $order_id WooCommerce order ID.
	 * @param null|int $amount Refund amount.
	 * @param string   $reason Reason for refund.
	 *
	 * @return bool
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the result of a Klarna Payments refund, allowing the Klarna Order Management plugin to process it.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#handle-klarna-refunds-with-custom-code
		 * @param bool     $result Whether the refund was processed. Default false.
		 * @param int      $order_id The WooCommerce order ID.
		 * @param null|int $amount The refund amount, or null for the full amount.
		 * @param string   $reason The reason for the refund.
		 */
		return apply_filters( 'wc_klarna_payments_process_refund', false, $order_id, $amount, $reason );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}


	/**
	 * Adds can't edit address notice to KP EU orders.
	 *
	 * @param WC_Order $order WooCommerce order object.
	 */
	public function address_notice( $order ) {
		if ( $this->id === $order->get_payment_method() ) {
			echo '<div style="margin: 10px 0; padding: 10px; border: 1px solid #B33A3A; font-size: 12px">Order address should not be changed and any changes you make will not be reflected in Klarna system.</div>';
		}
	}

	/**
	 * Check if upsell should be available for the Klarna order or not.
	 *
	 * @param int $order_id The WooCommerce order id.
	 * @return bool
	 */
	public function upsell_available( $order_id ) {
		$order           = wc_get_order( $order_id );
		$country         = $order->get_meta( '_wc_klarna_country', true );
		$klarna_order_id = $order->get_meta( '_wc_klarna_order_id', true );

		if ( empty( $klarna_order_id ) ) {
			return false;
		}

		$klarna_order = KP_WC()->api->get_klarna_om_order( $country, $klarna_order_id, kp_get_order_credentials_country( $order ) );

		if ( is_wp_error( $klarna_order ) ) {
			return false;
		}

		// If the needed keys are not set, return false.
		if ( ! isset( $klarna_order['initial_payment_method'] ) || ! isset( $klarna_order['initial_payment_method']['type'] ) ) {
			return false;
		}

		// Set allowed payment methods for upsell based on country. https://developers.klarna.com/documentation/order-management/integration-guide/pre-delivery/#update-order-amount.
		$allowed_payment_methods = array( 'INVOICE', 'B2B_INVOICE', 'BASE_ACCOUNT', 'DIRECT_DEBIT' );
		switch ( $klarna_order['billing_address']['country'] ) {
			case 'AT':
			case 'DE':
			case 'DK':
			case 'FI':
			case 'FR':
			case 'NL':
			case 'NO':
			case 'SE':
				$allowed_payment_methods[] = 'FIXED_AMOUNT';
				break;
			case 'CH':
				$allowed_payment_methods = array();
				break;
		}

		return in_array( $klarna_order['initial_payment_method']['type'], $allowed_payment_methods, true );
	}

	/**
	 * Make an upsell request to Klarna.
	 *
	 * @param int    $order_id The WooCommerce order id.
	 * @param string $upsell_uuid The unique id for the upsell request.
	 *
	 * @return bool|WP_Error
	 */
	public function upsell( $order_id, $upsell_uuid ) {
		$order           = wc_get_order( $order_id );
		$country         = $order->get_meta( '_wc_klarna_country', true );
		$klarna_order_id = $order->get_meta( '_wc_klarna_order_id', true );

		$klarna_upsell_order = KP_WC()->api->upsell_klarna_order( $country, $klarna_order_id, $order_id, kp_get_order_credentials_country( $order ) );

		if ( is_wp_error( $klarna_upsell_order ) ) {
			/* translators: [customer-facing]. */
			$error = new WP_Error( '401', __( 'Klarna did not accept the new order amount, the order has not been updated', 'klarna-payments-for-woocommerce' ) );
			return $error;
		}

		return true;
	}

	/**
	 * Registers the Klarna Express Checkout one-step integration.
	 *
	 * @param array $integrations Existing integrations.
	 * @return array Updated integrations.
	 */
	public function register_direct_kec_one_step_integration( $integrations ) {
		$integrations[] = new KECOneStepIntegration();
		return $integrations;
	}
}

/**
 * Adds the Klarna Payments Gateway to WooCommerce
 *
 * @param  array $methods All registered payment methods.
 * @return array $methods All registered payment methods.
 */
function add_kp_gateway( $methods ) { // phpcs:ignore
	$methods[] = 'WC_Gateway_Klarna_Payments';
	return $methods;
}
add_filter( 'woocommerce_payment_gateways', 'add_kp_gateway' );
