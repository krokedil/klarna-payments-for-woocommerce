<?php

namespace Krokedil\Klarna\ExpressCheckout\Requests;

use Krokedil\Klarna\Utilities\IntegrationMetadataUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Base request class for KEC API requests.
 */
abstract class Base extends \KP_Requests {
	/**
	 * A credential set to send the request with instead of resolving one, see CredentialSets.
	 *
	 * @var array|null
	 */
	private $credential_set = null;

	/**
	 * Class constructor.
	 *
	 * The credential set is taken out of the arguments, so its secret never reaches the request log.
	 *
	 * @param array $arguments Arguments to pass to the request. 'credentials' takes a credential set.
	 *
	 * @return void
	 */
	public function __construct( $arguments = array() ) {
		if ( ! empty( $arguments['credentials'] ) && is_array( $arguments['credentials'] ) ) {
			$this->credential_set = $arguments['credentials'];
		}
		unset( $arguments['credentials'] );

		parent::__construct( $arguments );
	}

	/**
	 * Use the credential set passed to the request, if there is one.
	 *
	 * @param array $arguments The request arguments.
	 *
	 * @return array|\WP_Error|null
	 */
	protected function resolve_credentials( $arguments ) {
		if ( null === $this->credential_set ) {
			return parent::resolve_credentials( $arguments );
		}

		return array(
			'country_code'  => $this->credential_set['country_code'] ?? '',
			'merchant_id'   => $this->credential_set['merchant_id'] ?? '',
			'shared_secret' => $this->credential_set['shared_secret'] ?? '',
		);
	}

	/**
	 * Get the base URL for the request.
	 *
	 * @param string $country  The country code.
	 * @param array  $settings The settings array.
	 *
	 * @return string
	 */
	protected function get_base_url( $country, $settings ) {
		// A credential set belongs to one environment, whichever mode the store is in now.
		$testmode = isset( $this->credential_set['testmode'] ) ? (bool) $this->credential_set['testmode'] : wc_string_to_bool( $settings['testmode'] ?? 'no' );

		return $testmode ? 'https://api-global.test.klarna.com/' : 'https://api-global.klarna.com/';
	}

	/**
	 * Calculate the auth header for the request.
	 *
	 * @return string
	 */
	public function calculate_auth() {
		return 'basic ' . $this->shared_secret;
	}

	/**
	 * Get the headers for the request.
	 *
	 * The integration metadata is sent without a session reference, since the KP session is unrelated to KEC.
	 *
	 * @return array
	 */
	protected function get_request_headers() {
		$headers = parent::get_request_headers();

		$headers[ IntegrationMetadataUtility::HEADER_NAME ] = IntegrationMetadataUtility::get_header_value();

		return $headers;
	}

	/**
	 * Get the request body.
	 *
	 * @return array
	 */
	protected function get_request_body() {
		return array();
	}

	/**
	 * Get the request args.
	 *
	 * @return array
	 */
	protected function get_request_args() {
		$body = $this->get_request_body();

		$args = array(
			'method'     => $this->method,
			'headers'    => $this->get_request_headers(),
			'user-agent' => $this->get_user_agent(),
		);

		if ( ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		return $args;
	}
}
