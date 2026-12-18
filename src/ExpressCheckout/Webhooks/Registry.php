<?php

namespace Krokedil\Klarna\ExpressCheckout\Webhooks;

use Krokedil\Klarna\ExpressCheckout\Logger;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the KEC webhooks and signing keys this site created, one entry per signing key.
 *
 * An entry records the Klarna account and environment it was created with, so it can still be managed
 * after the store's credentials change.
 */
class Registry {
	/**
	 * The option holding the entries.
	 */
	const OPTION = 'kec_webhooks';

	/**
	 * The option holding the webhooks found in Klarna on this site's URL that this site did not create.
	 */
	const UNKNOWN_OPTION = 'kec_webhooks_unknown';

	/**
	 * The options the single webhook was stored in before 4.15. Read once by the migration.
	 */
	const LEGACY_WEBHOOK_OPTION     = 'kec_webhook';
	const LEGACY_SIGNING_KEY_OPTION = 'kec_signing_key';

	/**
	 * The webhook exists and notifications are expected.
	 */
	const STATUS_ACTIVE = 'active';

	/**
	 * The signing key was created, the webhook was not. The key is reused by the next attempt.
	 */
	const STATUS_PENDING = 'pending';

	/**
	 * The webhook is gone from Klarna, deleted outside this site.
	 */
	const STATUS_MISSING = 'missing';

	/**
	 * No configured credentials can reach the webhook, so this site cannot remove it.
	 */
	const STATUS_ORPHANED = 'orphaned';

	/**
	 * Get every entry.
	 *
	 * @return array[] The entries, keyed by ID.
	 */
	public static function all() {
		$entries = get_option( self::OPTION, null );
		$entries = is_array( $entries ) ? $entries : array();

		return self::maybe_migrate_legacy( $entries );
	}

	/**
	 * Get an entry.
	 *
	 * @param string $id The entry ID.
	 *
	 * @return array|null
	 */
	public static function get( $id ) {
		$entries = self::all();

		return $entries[ (string) $id ] ?? null;
	}

	/**
	 * Find the entry signed with a signing key.
	 *
	 * @param string $signing_key_id The signing key ID.
	 *
	 * @return array|null The entry, or null if this site did not create the key.
	 */
	public static function find_by_signing_key_id( $signing_key_id ) {
		if ( '' === (string) $signing_key_id ) {
			return null;
		}

		foreach ( self::all() as $entry ) {
			if ( $entry['signing_key_id'] === $signing_key_id && '' !== $entry['signing_key'] ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Find the entries of an account that deliver to this site.
	 *
	 * @param bool   $testmode    The environment.
	 * @param string $merchant_id The merchant ID of the account.
	 *
	 * @return array[]
	 */
	public static function for_account( $testmode, $merchant_id ) {
		return array_filter(
			self::all(),
			function ( $entry ) use ( $testmode, $merchant_id ) {
				return (bool) $testmode === $entry['testmode'] && $merchant_id === $entry['merchant_id'] && self::is_for_this_site( $entry );
			}
		);
	}

	/**
	 * Save an entry, replacing one with the same ID.
	 *
	 * @param array $entry The entry.
	 *
	 * @return array The saved entry.
	 */
	public static function save( $entry ) {
		$entry   = self::normalize( $entry );
		$entries = self::all();

		$entries[ $entry['id'] ] = $entry;
		update_option( self::OPTION, $entries, false );

		return $entry;
	}

	/**
	 * Remove an entry. Only local, Klarna is not contacted.
	 *
	 * @param string $id The entry ID.
	 *
	 * @return void
	 */
	public static function remove( $id ) {
		$entries = self::all();
		$entry   = $entries[ (string) $id ] ?? null;

		if ( null === $entry ) {
			return;
		}

		unset( $entries[ (string) $id ] );
		update_option( self::OPTION, $entries, false );

		// The pre 4.15 options are kept for a downgrade, until the webhook they describe is removed.
		$legacy_key     = get_option( self::LEGACY_SIGNING_KEY_OPTION, array() );
		$legacy_webhook = get_option( self::LEGACY_WEBHOOK_OPTION, array() );
		$is_legacy_key  = is_array( $legacy_key ) && '' !== $entry['signing_key_id'] && ( $legacy_key['signing_key_id'] ?? null ) === $entry['signing_key_id'];
		$is_legacy_hook = is_array( $legacy_webhook ) && '' !== $entry['webhook_id'] && ( $legacy_webhook['webhook_id'] ?? null ) === $entry['webhook_id'];
		if ( $is_legacy_key || $is_legacy_hook ) {
			delete_option( self::LEGACY_SIGNING_KEY_OPTION );
			delete_option( self::LEGACY_WEBHOOK_OPTION );
		}
	}

	/**
	 * Get the webhooks the last sync found in Klarna on this site's URL that this site did not create.
	 *
	 * @return array{synced_at: int, webhooks: array[]}
	 */
	public static function get_unknown() {
		$unknown = get_option( self::UNKNOWN_OPTION, array() );

		return array(
			'synced_at' => (int) ( $unknown['synced_at'] ?? 0 ),
			'webhooks'  => is_array( $unknown['webhooks'] ?? null ) ? $unknown['webhooks'] : array(),
		);
	}

	/**
	 * Store the webhooks the sync found in Klarna on this site's URL that this site did not create.
	 *
	 * @param array[] $webhooks The webhooks, keyed by webhook ID.
	 *
	 * @return void
	 */
	public static function set_unknown( $webhooks ) {
		update_option(
			self::UNKNOWN_OPTION,
			array(
				'synced_at' => time(),
				'webhooks'  => $webhooks,
			),
			false
		);
	}

	/**
	 * Remove one webhook from the unknown list.
	 *
	 * @param string $webhook_id The webhook ID.
	 *
	 * @return void
	 */
	public static function remove_unknown( $webhook_id ) {
		$unknown = self::get_unknown();
		unset( $unknown['webhooks'][ (string) $webhook_id ] );

		update_option( self::UNKNOWN_OPTION, $unknown, false );
	}

	/**
	 * The URL Klarna delivers this site's notifications to.
	 *
	 * @return string
	 */
	public static function notification_url() {
		return get_rest_url( null, '/klarna/v1/kec/notifications' );
	}

	/**
	 * Does the entry deliver to this site? A copied database, such as a staging clone, carries entries of another site.
	 *
	 * @param array $entry The entry.
	 *
	 * @return bool
	 */
	public static function is_for_this_site( $entry ) {
		return untrailingslashit( (string) $entry['url'] ) === untrailingslashit( self::notification_url() );
	}

	/**
	 * Build an entry with every field set.
	 *
	 * @param array $entry The known fields.
	 *
	 * @return array
	 */
	public static function normalize( $entry ) {
		$entry = wp_parse_args(
			$entry,
			array(
				'signing_key_id'      => '',
				'signing_key'         => '',
				'webhook_id'          => '',
				'url'                 => '',
				'event_types'         => array(),
				'event_version'       => '',
				'testmode'            => false,
				'merchant_id'         => '',
				'credentials_country' => '',
				'status'              => self::STATUS_PENDING,
				'owner_verified'      => false,
				'remote_status'       => '',
				'created_at'          => time(),
				'last_test_at'        => 0,
				'last_test_result'    => '',
			)
		);

		$entry['testmode']       = (bool) $entry['testmode'];
		$entry['owner_verified'] = (bool) $entry['owner_verified'];
		$entry['id']             = '' !== $entry['signing_key_id'] ? $entry['signing_key_id'] : 'webhook:' . $entry['webhook_id'];

		return $entry;
	}

	/**
	 * Move the single webhook stored before 4.15 into the registry.
	 *
	 * Also covers a webhook created after a downgrade to an earlier version. Local only, so notifications
	 * keep verifying from the first request after the update. Which account owns the webhook is a guess
	 * until the sync confirms it with Klarna.
	 *
	 * @param array[] $entries The stored entries.
	 *
	 * @return array[] The entries, with the earlier version's webhook added if it was missing.
	 */
	private static function maybe_migrate_legacy( $entries ) {
		$webhook     = get_option( self::LEGACY_WEBHOOK_OPTION, array() );
		$signing_key = get_option( self::LEGACY_SIGNING_KEY_OPTION, array() );
		$webhook     = is_array( $webhook ) ? $webhook : array();
		$signing_key = is_array( $signing_key ) ? $signing_key : array();

		if ( empty( $webhook['webhook_id'] ) && empty( $signing_key['signing_key_id'] ) ) {
			return $entries;
		}

		$signing_key_id = (string) ( $signing_key['signing_key_id'] ?? ( $webhook['signing_key_id'] ?? '' ) );
		$webhook_id     = (string) ( $webhook['webhook_id'] ?? '' );
		$id             = '' !== $signing_key_id ? $signing_key_id : 'webhook:' . $webhook_id;

		if ( isset( $entries[ $id ] ) ) {
			return $entries;
		}

		// The webhook was created with the credentials the requests resolved then, so resolve them the same way.
		$credentials = ApiCredentialsUtility::resolve_for_request( kp_get_klarna_country(), get_woocommerce_currency() );
		$credentials = is_wp_error( $credentials ) ? array() : $credentials;

		$entry = self::normalize(
			array(
				'signing_key_id'      => $signing_key_id,
				'signing_key'         => (string) ( $signing_key['signing_key'] ?? '' ),
				'webhook_id'          => $webhook_id,
				'url'                 => (string) ( $webhook['url'] ?? self::notification_url() ),
				'event_types'         => (array) ( $webhook['event_types'] ?? array() ),
				'event_version'       => (string) ( $webhook['event_version'] ?? '' ),
				'testmode'            => ApiCredentialsUtility::is_test_mode(),
				'merchant_id'         => (string) ( $credentials['merchant_id'] ?? '' ),
				'credentials_country' => (string) ( $credentials['country_code'] ?? '' ),
				'status'              => '' !== $webhook_id ? self::STATUS_ACTIVE : self::STATUS_PENDING,
				'owner_verified'      => false,
			)
		);

		$entries[ $entry['id'] ] = $entry;
		update_option( self::OPTION, $entries, false );

		Logger::log(
			'Webhook moved to the webhook registry',
			array(
				'webhook_id'          => $entry['webhook_id'],
				'signing_key_id'      => $entry['signing_key_id'],
				'credentials_country' => $entry['credentials_country'],
				'merchant_id'         => $entry['merchant_id'],
			)
		);

		// Confirm with Klarna which account owns it.
		Manager::schedule_sync( true );

		return $entries;
	}
}
