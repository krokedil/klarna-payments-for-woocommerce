<?php
/**
 * Used for inserting JavaScript and CSS files, conditionally.
 *
 * @package WC_Klarna_Payments/Classes
 */

use Automattic\WooCommerce\Internal\Utilities\Users;
use Krokedil\Klarna\Features;
use Krokedil\Klarna\PluginFeatures;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
/**
 * KP_Assets class.
 */
class KP_Assets {
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

	const KP_SCRIPT_HANDLE    = 'klarnapayments';
	const KP_WEBSDK_HANDLE_V1 = 'klarna_websdk_v1';
	const KP_WEBSDK_HANDLE_V2 = '@klarna/websdk_v2';

	/**
	 * Class constructor.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_klarna_websdk' ) );

		/* Klarna Payments scripts */
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_script' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_script' ) );

		/* Klarna Express Checkout (aka Express Button). */
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_express_button' ) );
		add_action( 'woocommerce_proceed_to_checkout', array( $this, 'express_button_placement' ) );
		add_action( 'woocommerce_widget_shopping_cart_buttons', array( $this, 'express_button_placement' ), 15 );

		/* Klarna Interoperability scripts */
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_interoperability_token' ) );
	}

	/**
	 * Register the Klarna Web SDK.
	 *
	 * @hook init
	 * @return void
	 */
	public function register_klarna_websdk() {
		wp_register_script(
			self::KP_SCRIPT_HANDLE,
			'https://x.klarnacdn.net/kp/lib/v1/api.js',
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
			true
		);

		wp_register_script_module(
			self::KP_WEBSDK_HANDLE_V2,
			'https://js.klarna.com/web-sdk/v2/klarna.mjs',
			array(),
			null
		);

		add_filter( 'script_loader_tag', array( $this, 'add_data_attributes' ), 10, 2 );
	}

	/**
	 * Add data attributes to the Klarna Web SDK script tag.
	 *
	 * @param string $tag The <script> tag for the enqueued script.
	 * @param string $handle The script's registered handle.
	 * @return string
	 */
	public function add_data_attributes( $tag, $handle ) {
		if ( self::KP_SCRIPT_HANDLE === $handle ) {
			$settings    = get_option( 'woocommerce_klarna_payments_settings', array() );
			$environment = isset( $settings['testmode'] ) && 'yes' === $settings['testmode'] ? 'playground' : 'production';
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the data-client-id attribute value injected into the Klarna Web SDK v1 (api.js) script tag.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-klarna-web-sdk-client-id
			 * @param string $client_id The Klarna client ID, for example 'klarna_live_client_xxx'.
			 */
			$data_client_id = esc_attr( apply_filters( 'kp_websdk_data_client_id', kp_get_client_id() ) );
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$tag = str_replace( ' src', ' async src', $tag );
			$tag = str_replace( '></script>', " data-environment={$environment} data-client-id='{$data_client_id}'></script>", $tag );
			return $tag;
		} elseif ( self::KP_WEBSDK_HANDLE_V2 === $handle ) {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the HTML attributes added to the Klarna Web SDK v2 (klarna.mjs) script module tag.
			 *
			 * Each key-value pair in the returned array becomes an HTML attribute. A null value adds the key as a boolean attribute, for example 'defer'.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-klarna-web-sdk-v2-script-attributes
			 * @param array $attributes Associative array of attribute name => value pairs. Default array( 'defer' => null ).
			 */
			$attributes = apply_filters(
				'kp_websdk_v2_data_attributes',
				array(
					'defer' => null,
				)
			);
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Add any additional attributes.
			if ( ! empty( $attributes ) ) {
				foreach ( $attributes as $key => $value ) {
					// If the value is null, just add the key as a boolean attribute.
					if ( is_null( $value ) ) {
						$tag = str_replace( 'src', " {$key} src", $tag );
						continue;
					}
					// Otherwise, add the key and value.
					$tag = str_replace( 'src', " {$key}='{$value}' src", $tag );
				}
			}

			return $tag;
		} elseif ( self::KP_WEBSDK_HANDLE_V1 === $handle ) {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the HTML attributes added to the Klarna Web SDK v1 (klarna_websdk_v1) script tag.
			 *
			 * Each key-value pair in the returned array becomes an HTML attribute. A null value adds the key as a boolean attribute, for example 'defer'.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-klarna-web-sdk-v1-script-attributes
			 * @param array $attributes Associative array of attribute name => value pairs. Default array( 'defer' => null ).
			 */
			$attributes = apply_filters(
				'kp_websdk_v1_data_attributes',
				array(
					'defer' => null,
				)
			);
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			// Add any additional attributes.
			if ( ! empty( $attributes ) ) {
				foreach ( $attributes as $key => $value ) {
					// If the value is null, just add the key as a boolean attribute.
					if ( is_null( $value ) ) {
						$tag = str_replace( 'src', " {$key} src", $tag );
						continue;
					}
					// Otherwise, add the key and value.
					$tag = str_replace( 'src', " {$key}='{$value}' src", $tag );
				}
			}

			return $tag;
		}

		return $tag;
	}


	/**
	 * Enqueue payment scripts.
	 *
	 * @hook wp_enqueue_scripts
	 */
	public function enqueue_checkout_script() {
		// We do not need to enqueue scripts on the change subscription payment method page since we'll redirect the customer to Klarna's HPP.
		if ( ! kp_is_checkout_page() || KP_Subscription::is_change_payment_method() ) {
			return;
		}

		$settings = get_option( 'woocommerce_klarna_payments_settings', array() );
		if ( 'yes' !== ( $settings['enabled'] ?? 'no' ) ) {
			return;
		}

		$checkout_flow = $settings['checkout_flow'] ?? 'popout';
		if ( 'redirect' === $checkout_flow ) {
			return;
		}

		$klarna_payments_params = $this->get_checkout_params( $settings );

		wp_register_script(
			'klarna_payments',
			plugins_url( 'assets/js/klarna-payments.js', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array( 'jquery', 'wc-checkout', 'jquery-blockui', self::KP_SCRIPT_HANDLE ),
			WC_KLARNA_PAYMENTS_VERSION,
			true
		);

		wp_localize_script( 'klarna_payments', 'klarna_payments_params', $klarna_payments_params );
		wp_enqueue_script( 'klarna_payments' );
	}

	/**
	 * Whether WooCommerce asks the guest to confirm the billing email before showing the order-pay form.
	 *
	 * @param WC_Order $order The order being paid for.
	 * @return bool
	 */
	private function guest_should_verify_email( $order ) {
		// WooCommerce versions without the check never ask for verification.
		if ( ! is_callable( array( Users::class, 'should_user_verify_order_email' ) ) ) {
			return false;
		}

		// Mirrors WC_Shortcode_Checkout::guest_should_verify_email(), which accepts the email posted by its verify form.
		$supplied_email = null;
		if ( wp_verify_nonce( (string) filter_input( INPUT_POST, 'check_submission', FILTER_SANITIZE_FULL_SPECIAL_CHARS ), 'wc_verify_email' ) ) {
			$supplied_email = sanitize_email( wp_unslash( (string) filter_input( INPUT_POST, 'email', FILTER_SANITIZE_EMAIL ) ) );
		}

		return Users::should_user_verify_order_email( $order->get_id(), $supplied_email, 'order-pay' );
	}

	/**
	 * Get the params for the Klarna Payments checkout script.
	 *
	 * @param array $settings The Klarna Payments settings.
	 * @return array
	 */
	private function get_checkout_params( $settings ) {
		// Set needed variables for the order pay page handling.
		$pay_for_order = kp_is_order_pay_page();
		$order_id      = $pay_for_order ? absint( get_query_var( 'order-pay', 0 ) ) : null;
		$order_key     = null;

		if ( ! empty( $order_id ) ) {
			$order       = wc_get_order( $order_id );
			$request_key = (string) filter_input( INPUT_GET, 'key', FILTER_SANITIZE_SPECIAL_CHARS );

			// Only expose the order when WooCommerce would render the pay form, so the same checks in the same order.
			if (
				! empty( $order )
				&& hash_equals( $order->get_order_key(), $request_key )
				&& current_user_can( 'pay_for_order', $order_id )
				&& $order->needs_payment()
				&& ! $this->guest_should_verify_email( $order )
			) {
				$order_key = $order->get_order_key();
			} else {
				$order_id = null;
			}
		}

		$customer_type = klarna_get_customer_type( $settings['customer_type'] ?? 'b2c' );
		$order_data    = new KP_Order_Data( $customer_type, $order_id );
		$customer      = $order_data->get_klarna_customer_object();
		$cart_total    = intval( floatval( WC()->cart->get_total( 'edit' ) ) * 100 );

		// Create the params array.
		$klarna_payments_params = array(
			// Ajax URLS.
			'ajaxurl'                 => WC_AJAX::get_endpoint( '%%endpoint%%' ),
			'place_order_url'         => WC_AJAX::get_endpoint( 'kp_wc_place_order' ),
			'place_order_nonce'       => wp_create_nonce( 'kp_wc_place_order' ),
			'auth_failed_url'         => WC_AJAX::get_endpoint( 'kp_wc_auth_failed' ),
			'auth_failed_nonce'       => wp_create_nonce( 'kp_wc_auth_failed' ),
			'log_to_file_url'         => WC_AJAX::get_endpoint( 'kp_wc_log_js' ),
			'log_to_file_nonce'       => wp_create_nonce( 'kp_wc_log_js' ),
			'submit_order'            => WC_AJAX::get_endpoint( 'checkout' ),
			// Params.
			'cart_total'              => $cart_total,
			'testmode'                => $settings['testmode'] ?? 'no',
			'debug'                   => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
			'customer_type'           => $customer_type,
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters whether to strip spaces from the postcode sent to Klarna.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#remove-postcode-spaces
			 * @param bool $strip Whether to remove postcode spaces. Default false.
			 */
			'remove_postcode_spaces'  => ( apply_filters( 'wc_kp_remove_postcode_spaces', false ) ) ? 'yes' : 'no',
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			'client_token'            => KP_WC()->session->get_klarna_client_token(),
			'order_pay_page'          => $pay_for_order,
			'pay_for_order'           => $pay_for_order,
			'order_id'                => $order_id,
			'order_key'               => $order_key,
			'submit_button_selectors' => array( 'input#place_order', 'button#place_order' ),
			'addresses'               => null !== $order_key ? array(
				'billing'  => $customer['billing'],
				'shipping' => $customer['shipping'],
			) : null,
			// i18n.
			'i18n'                    => array(
				'order_button_label' => WC_Klarna_Payments::get_pay_button_label(),
				/* translators: [customer-facing]. */
				'terms_not_checked'  => __( 'Please read and accept the terms and conditions to proceed with your order.', 'klarna-payments-for-woocommerce' ),
			),
		);

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the JavaScript parameters object localized to the Klarna Payments checkout script.
		 *
		 * This is the primary filter for modifying any data passed from PHP to the frontend Klarna Payments JavaScript.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-parameters-passed-to-the-klarna-payments-frontend
		 * @param array $params Associative array of parameters, including AJAX URLs, nonces, cart total, testmode flag, customer type, client token, and i18n strings.
		 */
		return apply_filters( 'wc_kp_checkout_params', $klarna_payments_params );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Enqueue admin scripts.
	 *
	 * @param string $hook Admin page hook.
	 *
	 * @hook admin_enqueue_scripts
	 */
	public function enqueue_admin_script( $hook ) {
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		$section = filter_input( INPUT_GET, 'section', FILTER_SANITIZE_SPECIAL_CHARS );
		if ( empty( $section ) || 'klarna_payments' !== $section ) {
			return;
		}

		wp_enqueue_script(
			'klarna_payments_admin',
			plugins_url( 'assets/js/klarna-payments-admin.js', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array(),
			WC_KLARNA_PAYMENTS_VERSION,
			false
		);

		wp_enqueue_style(
			'klarna_payments_admin_style',
			plugins_url( 'assets/css/klarna-payments-admin.css', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array(),
			WC_KLARNA_PAYMENTS_VERSION
		);

		$klarna_payments_admin_params = array(
			'get_unavailable_features'       => add_query_arg( 'action', 'woocommerce_kp_wc_get_unavailable_features', admin_url( 'admin-ajax.php' ) ),
			'get_unavailable_features_nonce' => wp_create_nonce( 'kp_wc_get_unavailable_features' ),
			/* translators: [merchant-facing]. */
			'select_all_countries_title'     => __( 'Select all', 'klarna-payments-for-woocommerce' ),
		);

		wp_localize_script( 'klarna_payments_admin', 'klarna_payments_admin_params', $klarna_payments_admin_params );
	}

	/**
	 * Conditionally enqueue the scripts and styles required for Express Button.
	 *
	 * @return void
	 */
	public function enqueue_express_button() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether the Klarna Express Checkout (Express Button) feature is enabled.
		 *
		 * The express button is not enqueued, rendered, or loaded unless a callback returns true.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#enable-the-klarna-express-checkout-button
		 * @param bool $enabled Whether the express button is enabled. Default false.
		 */
		$express_button_enabled = apply_filters( 'kp_enable_express_button', false );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( ! $express_button_enabled ) {
			return;
		}

		$kp_settings = get_option( 'woocommerce_klarna_payments_settings', array() );
		if ( 'yes' !== ( $kp_settings['express_enabled'] ?? '' ) || 'yes' !== ( $kp_settings['enabled'] ?? '' ) ) {
			return;
		}

		/* If there is not corresponding MID for the customer's country, we'll abort. */
		$purchase_country = strtolower( kp_get_klarna_country() );
		if ( empty( ApiCredentialsUtility::get_merchant_id( $purchase_country ) ) || empty( ApiCredentialsUtility::get_shared_secret( $purchase_country ) ) ) {
			return;
		}

		$this->enqueue_express_button_scripts();
		$this->enqueue_express_button_styles();
	}

	/**
	 * Prepend the Express Button before the 'Proceed to checkout' button.
	 *
	 * @return void
	 */
	public function express_button_placement() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether the Klarna Express Checkout (Express Button) feature is enabled.
		 *
		 * The express button is not enqueued, rendered, or loaded unless a callback returns true.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#enable-the-klarna-express-checkout-button
		 * @param bool $enabled Whether the express button is enabled. Default false.
		 */
		$express_button_enabled = apply_filters( 'kp_enable_express_button', false );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( ! $express_button_enabled ) {
			return;
		}

		$kp_settings = get_option( 'woocommerce_klarna_payments_settings', array() );

		/* We're guaranteed to be on the cart page, so we don't have to check for is_cart. */
		if ( 'yes' !== ( $kp_settings['express_enabled'] ?? '' ) || 'yes' !== ( $kp_settings['enabled'] ?? '' ) ) {
			return;
		}

		/* If there is no corresponding MID for the customer's country set, we'll abort. */
		$purchase_country = strtolower( kp_get_klarna_country() );
		if ( empty( ApiCredentialsUtility::get_merchant_id( $purchase_country ) ) || empty( ApiCredentialsUtility::get_shared_secret( $purchase_country ) ) ) {
			return;
		}

		$country_code = strtoupper( $purchase_country );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the locale passed to the data-locale attribute of the Klarna Express Button web component.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#force-express-button-to-a-specific-country-and-language
		 * @param string $locale The locale string, for example 'en-US'.
		 */
		$locale = apply_filters( 'kp_express_button_locale', kp_get_locale() );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$locale = esc_attr( $locale );

		$supported_countries = array(
			'US',
			'CA',
			'GB',
			'FR',
			'PL',
			'NL',
			'BE',
			'IE',
			'ES',
			'IT',
			'PT',
			'AT',
			'DE',
			'DK',
			'AU',
			'NZ',
		);

		if ( ! in_array( $country_code, $supported_countries, true ) ) {
			return;
		}

		$theme = esc_attr( $kp_settings['express_data_theme'] );
		$shape = esc_attr( $kp_settings['express_data_shape'] );
		$label = esc_attr( $kp_settings['express_data_label'] );

		/* This is the supported button size (refer to Klarna documentation for Express Button). */
		$style = '';
		if ( is_cart() ) {
			$width  = intval( $kp_settings['express_data_width'] );
			$width  = ( 145 <= $width && 500 >= $width ) ? $width : '';
			$height = intval( $kp_settings['express_data_height'] );
			$height = ( 35 <= $width && 60 >= $height ) ? $height : '';

			if ( ! empty( $width ) ) {
				$style .= esc_attr( "width:{$width}px;" );
			}
			if ( ! empty( $height ) ) {
				$style .= esc_attr( "height:{$height}px;" );
			}
		} else {
			/* The custom button sizes should not apply to the mini-cart, instead we use the following: */
			$style .= 'width:100%;';
		}

		// phpcs:ignore -- The variables are already escaped.
		echo "<klarna-express-button data-locale='$locale' data-theme='$theme' data-shape='$shape' data-label='$label'" . ( ! empty( $style ) ? "style='$style'" : '' ) . '></klarna-express-button>';
	}

	/**
	 * Enqueue the interoperability token script.
	 *
	 * @return void
	 */
	public function enqueue_interoperability_token() {
		$client_id = kp_get_client_id();

		wp_register_script_module(
			'@klarna/network_session_token',
			plugins_url( 'assets/js/klarna-interoperability-token.js', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array( self::KP_WEBSDK_HANDLE_V2 ),
			WC_KLARNA_PAYMENTS_VERSION
		);

		if ( empty( $client_id ) ) {
			return;
		}

		$params = array(
			'client_id' => $client_id,
			'token'     => KP_Interoperability_Token::get_token(),
			'data'      => KP_Interoperability_Token::get_data(),
			'send_data' => KP_Interoperability_Token::should_send_data(),
			'ajax'      => array(
				'token_url'   => WC_AJAX::get_endpoint( 'kp_wc_set_interoperability_token' ),
				'token_nonce' => wp_create_nonce( 'kp_wc_set_interoperability_token' ),
				'data_url'    => WC_AJAX::get_endpoint( 'kp_wc_get_interoperability_data' ),
				'data_nonce'  => wp_create_nonce( 'kp_wc_get_interoperability_data' ),
			),
		);

		self::register_module_data( $params, '@klarna/network_session_token' );

		// Only enqueue the script if the customer is a AP merchant, meaning Klarna Payments is not used as a payment method.
		if ( ! PluginFeatures::is_available( Features::PAYMENTS ) ) {
			wp_enqueue_script_module( '@klarna/network_session_token' );
		}
	}

	/**
	 * Localize script data for modules.
	 *
	 * @param array  $data The data attributes to enqueue with the script.
	 * @param string $handle The script handle.
	 *
	 * @return void
	 */
	public static function register_module_data( $data, $handle ) {
		add_filter(
			"script_module_data_{$handle}",
			function ( $existing_data ) use ( $data ) {
				return array_merge( $existing_data, $data );
			}
		);
	}

	/**
	 * The scripts required for Express Button (also see _styles).
	 *
	 * @return void
	 */
	private function enqueue_express_button_scripts() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether the Klarna Express Checkout (Express Button) feature is enabled.
		 *
		 * The express button is not enqueued, rendered, or loaded unless a callback returns true.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#enable-the-klarna-express-checkout-button
		 * @param bool $enabled Whether the express button is enabled. Default false.
		 */
		$express_button_enabled = apply_filters( 'kp_enable_express_button', false );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( ! $express_button_enabled ) {
			return;
		}

		// phpcs:ignore -- The version should NOT be added.
		wp_register_script( 'klarna_express_button_library', 'https://x.klarnacdn.net/express-button/v1/lib.js', array(), null, false );
		wp_enqueue_script( 'klarna_express_button_library' );

		wp_register_script(
			'klarna_express_button',
			plugins_url( 'assets/js/klarna-express-button.js', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array( 'klarna_express_button_library' ),
			WC_KLARNA_PAYMENTS_VERSION,
			true
		);

		$klarna_payments_express_button_params = array(
			'express_button_url'   => WC_AJAX::get_endpoint( 'kp_wc_express_button' ),
			'express_button_nonce' => wp_create_nonce( 'kp_wc_express_button' ),
		);
		wp_localize_script( 'klarna_express_button', 'klarna_payments_express_button_params', $klarna_payments_express_button_params );
		wp_enqueue_script( 'klarna_express_button' );
	}

	/**
	 * The styles required for Express Button (also see _scripts).
	 *
	 * @return void
	 */
	private function enqueue_express_button_styles() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether the Klarna Express Checkout (Express Button) feature is enabled.
		 *
		 * The express button is not enqueued, rendered, or loaded unless a callback returns true.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#enable-the-klarna-express-checkout-button
		 * @param bool $enabled Whether the express button is enabled. Default false.
		 */
		$express_button_enabled = apply_filters( 'kp_enable_express_button', false );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		if ( ! $express_button_enabled ) {
			return;
		}

		wp_register_style(
			'klarna_express_button_styles',
			plugins_url( 'assets/css/klarna-express-button.css', WC_KLARNA_PAYMENTS_MAIN_FILE ),
			array(),
			WC_KLARNA_PAYMENTS_VERSION
		);

		wp_enqueue_style( 'klarna_express_button_styles' );
	}
}

new KP_Assets();
