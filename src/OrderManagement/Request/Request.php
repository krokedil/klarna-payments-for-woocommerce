<?php
namespace Krokedil\Klarna\OrderManagement\Request;

use Krokedil\Klarna\OrderManagement;
use Krokedil\Klarna\Logging\LogMasking;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;
use Krokedil\Klarna\Utilities\IntegrationMetadataUtility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base class for all request classes.
 */
abstract class Request {
	/**
	 * The request method.
	 *
	 * @var string
	 */
	protected $method;

	/**
	 * The request loggable title.
	 *
	 * @var string
	 */
	protected $log_title;

	/**
	 * The Klarna order id.
	 *
	 * @var string
	 */
	protected $klarna_order_id;

	/**
	 * The Klarna order object.
	 *
	 * @var object
	 */
	protected $klarna_order;

	/**
	 * The WC order id.
	 *
	 * @var int
	 */
	protected $order_id;

	/**
	 * The request arguments.
	 *
	 * @var array
	 */
	protected $arguments;

	/**
	 * The plugin settings for the order.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * The order management instance.
	 *
	 * @var OrderManagement
	 */
	protected $order_management;

	/**
	 * Class constructor.
	 *
	 * @param OrderManagement $order_management The order management instance.
	 * @param array           $arguments The request args.
	 */
	public function __construct( $order_management, $arguments = array() ) {
		$this->order_management = $order_management;
		$this->arguments        = $arguments;
		$this->order_id         = $arguments['order_id'];
		$this->settings         = $this->get_settings();
		$this->klarna_order_id  = $this->get_klarna_order_id();
		$this->klarna_order     = array_key_exists( 'klarna_order', $arguments ) ? $arguments['klarna_order'] : false;
	}

	/**
	 * Returns the settings for the plugin based on the orders payment method.
	 *
	 * @return array
	 */
	private function get_settings() {
		return $this->order_management->settings->get_settings( $this->order_id );
	}

	/**
	 * Gets Klarna order ID from WooCommerce order.
	 *
	 * @return mixed
	 */
	public function get_klarna_order_id() {
		$order = wc_get_order( $this->order_id );
		return ! empty( $order->get_transaction_id() ) ? $order->get_transaction_id() : $order->get_meta( '_wc_klarna_order_id', true );
	}

	/**
	 * Gets API region code for Klarna
	 *
	 * @return string
	 */
	protected function get_klarna_api_region() {
		// The region follows the credentials that authorized the purchase, not the customers market.
		return ApiCredentialsUtility::get_region( $this->get_credentials_country() );
	}

	/**
	 * Get the settings country code of the credential set the order was authorized with.
	 *
	 * The same as the market unless the purchase was made with cross border credentials.
	 *
	 * @return string
	 */
	protected function get_credentials_country() {
		return kp_get_order_credentials_country( $this->order_id );
	}

	/**
	 * Get the API base URL.
	 *
	 * @return string
	 */
	protected function get_api_url_base() {
		$region = $this->get_klarna_api_region();
		$region = strtolower(
			/**
			 * Filters the Klarna API region used to build the order management API base URL.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-base-region-for-api-requests
			 * @param string $region The Klarna API region, derived from the order's country.
			 */
			apply_filters( 'klarna_base_region', $region )
		);
		$playground = $this->use_playground() ? '.playground' : '';
		$domain     = 'klarna.com';
		return "https://api{$region}{$playground}.{$domain}/";
	}

	/**
	 * Get the full request URL.
	 *
	 * @return string
	 */
	abstract protected function get_request_url();

	/**
	 * Make the request.
	 *
	 * @return object|\WP_Error
	 */
	public function request() {
		$url  = $this->get_request_url();
		$args = $this->get_request_args();
		if ( is_wp_error( $args ) || ( isset( $args['body'] ) && is_null( json_decode( $args['body'] ) ) ) ) {
			/* translators: [merchant-facing]. */
			$error = is_wp_error( $args ) ? $args : new \WP_Error( 'invalid_json', __( 'Invalid JSON response from the server.', 'klarna-payments-for-woocommerce' ) );
			$this->log_response( $error, array(), $url, null );
			return $error;
		}
		$response = wp_remote_request( $url, $args );
		return $this->process_response( $response, $args, $url );
	}

	/**
	 * Get the request headers.
	 *
	 * @return array
	 */
	protected function get_request_headers() {
		$auth = $this->calculate_auth();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		return array(
			'Authorization'                         => $auth,
			'Content-Type'                          => 'application/json',
			IntegrationMetadataUtility::HEADER_NAME => IntegrationMetadataUtility::get_header_value(),
		);
	}

	/**
	 * Get the user agent via filter 'http_headers_useragent'.
	 * The full request URL is passed as the 2nd parameter so callbacks can make URL-specific adjustments.
	 *
	 * @return string
	 */
	protected function get_user_agent() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		return apply_filters(
			'http_headers_useragent',
			'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' )
			. ' - WooCommerce: ' . WC()->version
			. ' - OM: ' . WC_KLARNA_PAYMENTS_VERSION
			. ' - PHP Version: ' . phpversion()
			. ' - Krokedil',
			$this->get_request_url()
		);
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Get if this order should use the Klarna Playground or not.
	 *
	 * @return bool
	 */
	protected function use_playground() {
		$playground = false;

		$payment_method_settings = get_option( 'woocommerce_klarna_payments_settings' );
		if ( ! $payment_method_settings || 'yes' === $payment_method_settings['testmode'] ) {
			$playground = true;
		}

		return $playground;
	}

	/**
	 * Calculate basic auth for the request.
	 *
	 * @return string|\WP_Error
	 */
	protected function calculate_auth() {
		$order = wc_get_order( $this->order_id );

		if ( ! $order ) {
			return new \WP_Error( 'invalid_order', 'Invalid order.' );
		}

		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return new \WP_Error( 'wrong_gateway', 'This order was not created via Klarna for WooCommerce.' );
		}

		$merchant_id   = $this->get_auth_component( 'merchant_id' );
		$shared_secret = $this->get_auth_component( 'shared_secret' );
		if ( '' === $merchant_id || '' === $shared_secret ) {
			return new \WP_Error( 'missing_credentials', 'Klarna Payments credentials are missing' );
		}
		return 'Basic ' . base64_encode( $merchant_id . ':' . htmlspecialchars_decode( $shared_secret, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 used to calculate auth headers.
	}

	/**
	 * Gets the Merchant ID for this request.
	 *
	 * @param string $component_name What auth component to get from settings.
	 * @return string
	 */
	protected function get_auth_component( $component_name ) {
		$order     = wc_get_order( $this->order_id );
		$component = $order->get_meta( "_wc_klarna_{$component_name}", true );
		if ( ! empty( $component ) ) {
			return iconv( mb_detect_encoding( $component, mb_detect_order(), true ), 'UTF-8', $component );
		}

		$setting_key = ApiCredentialsUtility::get_credentials_setting_key( $component_name, $this->get_credentials_country() );

		return ApiCredentialsUtility::get_plugin_settings()[ $setting_key ] ?? '';
	}

	/**
	 * Processes the response checking for errors.
	 *
	 * @param object|\WP_Error $response The response from the request.
	 * @param array            $request_args The request args.
	 * @param string           $request_url The request url.
	 * @return array|\WP_Error
	 */
	protected function process_response( $response, $request_args, $request_url ) {
		if ( is_wp_error( $response ) ) {
			// Klarna never answered (timeout, DNS, SSL), so the error is the only trace.
			$this->log_response( $response, $request_args, $request_url, null );
			return $response;
		}
		$response_code = wp_remote_retrieve_response_code( $response );
		$body          = json_decode( wp_remote_retrieve_body( $response ) );

		if ( $response_code < 200 || $response_code >= 300 ) { // Anything not in the 200 range is an error.
			// The WP_Error code stays the HTTP status; Klarna's own error code goes in the data.
			$data          = array(
				'code'       => $response_code,
				'error_code' => $body->error_code ?? '',
				'url'        => $request_url,
			);
			$error_message = "API Error {$response_code}";

			if ( null !== $body && property_exists( $body, 'error_messages' ) ) {
				$error_message = join( ' ', $body->error_messages );
			}
			$processed_response = new \WP_Error( $response_code, $error_message, $data );
		} else { // Response is *not* an error!
			$processed_response = $body;

			// On capture, the $body is null and capture id is sent in the HTTP headers.
			if ( isset( $this->arguments['request'] ) && 'capture' === $this->arguments['request'] ) {
				$processed_response = sanitize_key( $response['headers']->offsetGet( 'capture-id' ) );
			}
		}

		$this->log_response( $response, $request_args, $request_url, $response_code );
		return $processed_response;
	}

	/**
	 * Builds the request args for a request.
	 *
	 * @return array|\WP_Error
	 */
	public function get_request_args() {
		$headers = $this->get_request_headers();
		if ( is_wp_error( $headers ) ) {
			return $headers;
		}
		$args = array(
			'headers'    => $headers,
			'user-agent' => $this->get_user_agent(),
			'method'     => $this->method,
			'timeout'    =>
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
				/**
				 * Filters the timeout, in seconds, for Klarna order management API requests.
				 *
				 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-order-management-request-timeout
				 * @param int $timeout The request timeout in seconds. Default 10.
				 */
				apply_filters( 'kom_request_timeout', 10 ),
				// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);
		$body = $this->get_body();
		if ( ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}
		return $args;
	}

	/**
	 * Build the request body for this request.
	 *
	 * @return array
	 */
	protected function get_body() {
		return array();
	}

	/**
	 * Standardized logging format for requests/responses.
	 *
	 * @param array|\WP_Error $response The request response.
	 * @param array           $request_args The arguments of the request.
	 * @param string          $request_url The request URL.
	 * @param int|null        $code The HTTP Response Code this request returned, null if Klarna never answered.
	 * @return void
	 */
	protected function log_response( $response, $request_args, $request_url, $code ) {
		if ( is_wp_error( $response ) ) {
			// Never the error data: it can carry the request args, Authorization header included.
			$body = array(
				'error' => array(
					'code'    => $response->get_error_code(),
					'message' => $response->get_error_message(),
				),
			);
		} else {
			// Decode the body so the masking can reach into it, and drop the rest of the HTTP
			// response, which holds nothing a log needs and hides the payload inside a string.
			$body = LogMasking::mask_response( json_decode( wp_remote_retrieve_body( $response ), true ) );
		}

		$request_args = LogMasking::mask_request( $request_args );

		$log = \KP_Logger::format_log( $this->klarna_order_id, $this->method, $this->log_title, $request_args, $body, $code, $request_url );
		\KP_Logger::log( $log, is_wp_error( $response ) ? \WC_Log_Levels::ERROR : \WC_Log_Levels::INFO );
	}
}
