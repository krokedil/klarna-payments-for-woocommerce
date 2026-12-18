<?php

namespace Krokedil\Klarna\ExpressCheckout\Webhooks;

use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the configured Klarna credential sets out of a settings array.
 *
 * Takes the settings as an argument rather than reading the option, so the values from before a settings
 * save can be read too. A set is an array of country_code, merchant_id, shared_secret and testmode.
 */
class CredentialSets {
	/**
	 * Get the configured credential sets for one environment.
	 *
	 * @param array $settings The Klarna Payments settings.
	 * @param bool  $testmode True for the test credentials.
	 *
	 * @return array[] The sets, keyed by settings country code.
	 */
	public static function from_settings( $settings, $testmode ) {
		$settings = is_array( $settings ) ? $settings : array();
		$prefix   = $testmode ? 'test_' : '';
		$combined = wc_string_to_bool( $settings['combine_eu_credentials'] ?? 'no' );
		$eu       = array_keys( \KP_Form_Fields::available_countries( 'eu' ) );

		$countries   = array_keys( \KP_Form_Fields::$kp_form_auto_countries );
		$countries[] = ApiCredentialsUtility::EU_COUNTRY_CODE;

		$sets = array();
		foreach ( $countries as $country_code ) {
			$is_eu_set = ApiCredentialsUtility::EU_COUNTRY_CODE === $country_code;

			// The combined EU set replaces the EU countries' own sets, the same way the requests resolve them.
			if ( $combined ? in_array( $country_code, $eu, true ) : $is_eu_set ) {
				continue;
			}

			$merchant_id   = trim( (string) ( $settings[ "{$prefix}merchant_id_{$country_code}" ] ?? '' ) );
			$shared_secret = trim( (string) ( $settings[ "{$prefix}shared_secret_{$country_code}" ] ?? '' ) );

			if ( '' === $merchant_id || '' === $shared_secret ) {
				continue;
			}

			$sets[ $country_code ] = array(
				'country_code'  => $country_code,
				'merchant_id'   => $merchant_id,
				'shared_secret' => $shared_secret,
				'testmode'      => (bool) $testmode,
			);
		}

		return $sets;
	}

	/**
	 * Get the configured credential sets from the saved settings.
	 *
	 * @param bool|null $testmode True for the test credentials. Null for the mode the store is in.
	 *
	 * @return array[] The sets, keyed by settings country code.
	 */
	public static function current( $testmode = null ) {
		$testmode = null === $testmode ? ApiCredentialsUtility::is_test_mode() : $testmode;

		return self::from_settings( ApiCredentialsUtility::get_plugin_settings(), $testmode );
	}

	/**
	 * Reduce the sets to one per Klarna account. Webhooks belong to the account, not the set.
	 *
	 * @param array[] $sets The sets, from from_settings().
	 *
	 * @return array[] The first set of each account, with 'countries' listing every set code using it. Keyed by merchant ID.
	 */
	public static function accounts( $sets ) {
		$accounts = array();

		foreach ( $sets as $country_code => $set ) {
			$merchant_id = $set['merchant_id'];

			if ( ! isset( $accounts[ $merchant_id ] ) ) {
				$accounts[ $merchant_id ]              = $set;
				$accounts[ $merchant_id ]['countries'] = array();
			}

			$accounts[ $merchant_id ]['countries'][] = $country_code;
		}

		return $accounts;
	}

	/**
	 * Find the set of an account.
	 *
	 * @param array[] $sets              The sets, from from_settings().
	 * @param string  $merchant_id       The merchant ID of the account.
	 * @param string  $preferred_country The set to prefer when several use the account.
	 *
	 * @return array|null The set, or null if no set uses the account.
	 */
	public static function find_account( $sets, $merchant_id, $preferred_country = '' ) {
		if ( '' === (string) $merchant_id ) {
			return null;
		}

		if ( isset( $sets[ $preferred_country ] ) && $sets[ $preferred_country ]['merchant_id'] === $merchant_id ) {
			return $sets[ $preferred_country ];
		}

		foreach ( $sets as $set ) {
			if ( $set['merchant_id'] === $merchant_id ) {
				return $set;
			}
		}

		return null;
	}
}
