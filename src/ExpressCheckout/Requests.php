<?php

namespace Krokedil\Klarna\ExpressCheckout;

defined( 'ABSPATH' ) || exit;

/**
 * Factory for KEC notification API requests.
 *
 * Every method takes an optional credential set from Webhooks\CredentialSets. Without one, the request
 * resolves its credentials from the store country and currency.
 */
class Requests {
	/**
	 * Create a new signing key for notifications.
	 *
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function create_signing_key( $credentials = null ) {
		$request = new Requests\Notification\CreateSigningKey( self::arguments( array(), $credentials ) );

		return $request->request();
	}

	/**
	 * Delete a signing key for notifications.
	 *
	 * @param string     $signing_key_id The signing key ID to delete.
	 * @param array|null $credentials    The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function delete_signing_key( $signing_key_id, $credentials = null ) {
		$request = new Requests\Notification\DeleteSigningKey( self::arguments( array( 'signing_key_id' => $signing_key_id ), $credentials ) );

		return $request->request();
	}

	/**
	 * Create a new webhook for notifications.
	 *
	 * @param string     $url            The URL to receive notifications.
	 * @param array      $event_types    The event types to subscribe to.
	 * @param string     $event_version  The event version to use.
	 * @param string     $signing_key_id The signing key ID to use.
	 * @param array|null $credentials    The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function create_webhook( $url, $event_types, $event_version, $signing_key_id, $credentials = null ) {
		$request = new Requests\Notification\CreateWebhook(
			self::arguments(
				array(
					'url'            => $url,
					'event_types'    => $event_types,
					'event_version'  => $event_version,
					'signing_key_id' => $signing_key_id,
				),
				$credentials
			)
		);

		return $request->request();
	}

	/**
	 * Delete a webhook for notifications.
	 *
	 * @param string     $webhook_id  The webhook ID to delete.
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function delete_webhook( $webhook_id, $credentials = null ) {
		$request = new Requests\Notification\DeleteWebhook( self::arguments( array( 'webhook_id' => $webhook_id ), $credentials ) );

		return $request->request();
	}

	/**
	 * Get a webhook.
	 *
	 * @param string     $webhook_id  The webhook ID.
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function get_webhook( $webhook_id, $credentials = null ) {
		$request = new Requests\Notification\GetWebhook( self::arguments( array( 'webhook_id' => $webhook_id ), $credentials ) );

		return $request->request();
	}

	/**
	 * List the webhooks of the Klarna account.
	 *
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array|\WP_Error The webhooks, or the error.
	 */
	public static function list_webhooks( $credentials = null ) {
		$request  = new Requests\Notification\ListWebhooks( self::arguments( array(), $credentials ) );
		$response = $request->request();

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$webhooks = is_array( $response ) ? ( $response['webhooks'] ?? array() ) : array();

		return is_array( $webhooks ) ? $webhooks : array();
	}

	/**
	 * Update fields of a webhook.
	 *
	 * @param string     $webhook_id  The webhook ID.
	 * @param array      $fields      The fields to change, for example event_types.
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function update_webhook( $webhook_id, $fields, $credentials = null ) {
		$request = new Requests\Notification\UpdateWebhook(
			self::arguments(
				array(
					'webhook_id' => $webhook_id,
					'fields'     => $fields,
				),
				$credentials
			)
		);

		return $request->request();
	}

	/**
	 * Simulate a webhook for testing purposes.
	 *
	 * @param string     $webhook_id    The webhook ID to simulate.
	 * @param string     $event_type    The event type to simulate.
	 * @param string     $event_version The event version to simulate.
	 * @param array|null $credentials   The credential set to send the request with.
	 *
	 * @return array|\WP_Error
	 */
	public static function simulate_webhook( $webhook_id, $event_type, $event_version, $credentials = null ) {
		$request = new Requests\Notification\SimulateWebhook(
			self::arguments(
				array(
					'webhook_id'    => $webhook_id,
					'event_type'    => $event_type,
					'event_version' => $event_version,
				),
				$credentials
			)
		);

		return $request->request();
	}

	/**
	 * Build the request arguments.
	 *
	 * @param array      $arguments   The request specific arguments.
	 * @param array|null $credentials The credential set to send the request with.
	 *
	 * @return array
	 */
	private static function arguments( $arguments, $credentials ) {
		$arguments['country'] = empty( $credentials ) ? kp_get_klarna_country() : ( $credentials['country_code'] ?? '' );

		if ( ! empty( $credentials ) ) {
			$arguments['credentials'] = $credentials;
		}

		return $arguments;
	}
}
