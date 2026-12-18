<?php

namespace Krokedil\Klarna\ExpressCheckout\Webhooks;

use Krokedil\Klarna\ExpressCheckout\Logger;
use Krokedil\Klarna\Features;
use Krokedil\Klarna\PluginFeatures;
use Krokedil\Klarna\ExpressCheckout\Requests;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, checks and removes the KEC webhooks in Klarna, one per Klarna account and environment.
 *
 * Only webhooks in the Registry are ever changed or removed automatically. Anything else on the account
 * may belong to another integration.
 */
class Manager {
	/**
	 * The events KEC needs.
	 */
	const EVENT_TYPES = array(
		'payment.request.state-change.completed',
		'payment.request.state-change.expired',
	);

	/**
	 * The event version KEC handles.
	 */
	const EVENT_VERSION = 'v2';

	/**
	 * The Action Scheduler hook of the sync.
	 */
	const SYNC_HOOK = 'kec_webhooks_sync';

	/**
	 * The option used as a lock while webhooks are created.
	 */
	const LOCK_OPTION = 'kec_webhooks_lock';

	/**
	 * The option prefix that marks a test as running on a webhook, with the event ID of its notification.
	 */
	const TEST_PENDING_PREFIX = 'kec_webhook_test_';

	/**
	 * How long a test marker counts, in seconds, in case the request that set it never cleared it.
	 */
	const TEST_TTL = 600;

	/**
	 * How long a notification waits for Klarna's answer to the test, in seconds, to learn the test's event ID.
	 */
	const TEST_ID_WAIT = 2;

	/**
	 * The option prefix where the notification controller records a received test.
	 */
	const TEST_RECEIVED_PREFIX = 'kec_webhook_test_received_';

	/**
	 * How long to wait for a test notification to arrive, in seconds.
	 */
	const TEST_WAIT = 15;

	/**
	 * Outcomes of the last test of a webhook.
	 */
	const TEST_RECEIVED     = 'received';
	const TEST_NOT_RECEIVED = 'not_received';
	const TEST_REFUSED      = 'refused';

	/**
	 * Create the webhook of an account, unless this site already has one there.
	 *
	 * @param array $set The credential set of the account.
	 *
	 * @return array|\WP_Error The entry, or the error.
	 */
	public static function create( $set ) {
		if ( ! self::acquire_lock() ) {
			return new \WP_Error( 'kec_webhook_locked', __( 'A webhook is already being created. Reload the page in a moment.', 'klarna-payments-for-woocommerce' ) );
		}

		try {
			return self::create_unlocked( $set );
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	/**
	 * Create a webhook for every account of an environment that has none.
	 *
	 * @param array $settings The Klarna Payments settings.
	 * @param bool  $testmode The environment.
	 *
	 * @return array{created: array[], errors: \WP_Error[], unavailable: string[]} Created and errors keyed by the settings
	 *         country code of the account's set. Unavailable lists the sets skipped because One step is not available for them.
	 */
	public static function create_missing( $settings, $testmode ) {
		$result = array(
			'created'     => array(),
			'errors'      => array(),
			'unavailable' => array(),
		);

		foreach ( CredentialSets::accounts( CredentialSets::from_settings( $settings, $testmode ) ) as $set ) {
			if ( null !== self::active_entry( $set ) ) {
				continue;
			}

			if ( ! self::is_one_step_available( $set ) ) {
				$result['unavailable'][] = $set['country_code'];
				continue;
			}

			$entry = self::create( $set );
			if ( is_wp_error( $entry ) ) {
				$result['errors'][ $set['country_code'] ] = $entry;
				continue;
			}

			$result['created'][ $set['country_code'] ] = $entry;
		}

		return $result;
	}

	/**
	 * Whether Klarna offers One step Express Checkout to an account, as the last feature check found.
	 *
	 * Falls back to the store wide availability when no check has recorded which credentials have it.
	 *
	 * @param array $set A credential set, or an account with 'countries' listing every set code using it.
	 *
	 * @return bool
	 */
	public static function is_one_step_available( $set ) {
		$features      = KP_WC()->plugin_features()->get_features();
		$available_for = $features[ Features::KEC_ONE_STEP ]['available_for'] ?? array();

		if ( empty( $available_for ) ) {
			return PluginFeatures::is_available( Features::KEC_ONE_STEP );
		}

		foreach ( $set['countries'] ?? array( $set['country_code'] ) as $country_code ) {
			if ( in_array( strtoupper( (string) $country_code ), $available_for, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove a webhook and its signing key from Klarna, then from the registry.
	 *
	 * @param array $entry The entry.
	 * @param array $set   The credential set of the entry's account.
	 *
	 * @return true|\WP_Error
	 */
	public static function delete( $entry, $set ) {
		if ( '' !== $entry['webhook_id'] ) {
			$response = Requests::delete_webhook( $entry['webhook_id'], $set );

			// Already gone is what was asked for.
			if ( is_wp_error( $response ) && ! self::is_not_found( $response ) ) {
				self::log_failure( 'Webhook could not be removed', $response, $entry );
				return $response;
			}

			$entry['webhook_id'] = '';
			$entry['status']     = Registry::STATUS_PENDING;
			Registry::save( $entry );
		}

		if ( '' !== $entry['signing_key_id'] ) {
			$response = Requests::delete_signing_key( $entry['signing_key_id'], $set );

			if ( is_wp_error( $response ) && ! self::is_not_found( $response ) ) {
				self::log_failure( 'Signing key could not be removed', $response, $entry );
				return $response;
			}
		}

		Registry::remove( $entry['id'] );
		Logger::log( 'Webhook removed', self::context( $entry ) );

		return true;
	}

	/**
	 * Remove a webhook from Klarna that this site did not create. Only ever done on the merchant's request.
	 *
	 * The signing key is left, since another integration may sign with it.
	 *
	 * @param string $webhook_id The webhook ID, as the sync listed it.
	 *
	 * @return true|\WP_Error
	 */
	public static function delete_unknown( $webhook_id ) {
		$webhook = Registry::get_unknown()['webhooks'][ (string) $webhook_id ] ?? null;

		if ( null === $webhook ) {
			return new \WP_Error( 'kec_webhook_unknown', __( 'The webhook is no longer listed. Check the webhooks again.', 'klarna-payments-for-woocommerce' ) );
		}

		$set = CredentialSets::find_account( CredentialSets::current( $webhook['testmode'] ), $webhook['merchant_id'], $webhook['credentials_country'] );
		if ( null === $set ) {
			return new \WP_Error( 'kec_webhook_no_credentials', __( 'The credentials the webhook was found with are no longer configured.', 'klarna-payments-for-woocommerce' ) );
		}

		$response = Requests::delete_webhook( $webhook['webhook_id'], $set );
		if ( is_wp_error( $response ) && ! self::is_not_found( $response ) ) {
			self::log_failure( 'Webhook not created by this site could not be removed', $response, $webhook );
			return $response;
		}

		Registry::remove_unknown( $webhook['webhook_id'] );
		Logger::log( 'Webhook not created by this site removed on request', self::context( $webhook ) );

		return true;
	}

	/**
	 * Send a test notification to a webhook and wait until this site has received it.
	 *
	 * @param array $entry The entry.
	 * @param array $set   The credential set of the entry's account.
	 * @param int   $wait  The seconds to wait for the notification to arrive.
	 *
	 * @return true|\WP_Error True once the test notification was received and verified by this site.
	 */
	public static function simulate( $entry, $set, $wait = self::TEST_WAIT ) {
		$webhook_id = $entry['webhook_id'];

		// Klarna only simulates events the webhook subscribes to. Set the marker first, so an early test waits for its event ID.
		delete_option( self::test_received_option( $webhook_id ) );
		self::set_test_marker( $webhook_id, '' );

		$response = Requests::simulate_webhook( $webhook_id, self::EVENT_TYPES[0], self::EVENT_VERSION, $set );

		if ( is_wp_error( $response ) ) {
			delete_option( self::test_marker_option( $webhook_id ) );
			self::record_test_result( $entry, self::TEST_REFUSED );
			self::log_failure( 'Test webhook could not be sent', $response, $entry );
			return $response;
		}

		$event_id = is_array( $response ) ? (string) ( $response['metadata']['event_id'] ?? '' ) : '';

		// Without the event ID the test cannot be told apart from a real notification.
		if ( '' === $event_id ) {
			delete_option( self::test_marker_option( $webhook_id ) );
			self::record_test_result( $entry, self::TEST_REFUSED );
			Logger::warning( 'Test webhook sent, but Klarna did not return its event ID', self::context( $entry ) );
			return new \WP_Error( 'kec_test_no_event_id', __( 'Klarna accepted the test, but did not say which notification it sent, so this site cannot check that it arrived.', 'klarna-payments-for-woocommerce' ) );
		}

		self::set_test_marker( $webhook_id, $event_id );
		Logger::log( 'Test webhook sent', self::context( $entry ) );

		$deadline = microtime( true ) + $wait;

		do {
			if ( self::test_received( $webhook_id, $event_id ) ) {
				// Done waiting, so later notifications go to the real handler again.
				delete_option( self::test_marker_option( $webhook_id ) );
				delete_option( self::test_received_option( $webhook_id ) );
				self::record_test_result( $entry, self::TEST_RECEIVED );
				return true;
			}

			if ( microtime( true ) >= $deadline ) {
				break;
			}

			usleep( 500000 );
		} while ( true );

		delete_option( self::test_marker_option( $webhook_id ) );
		self::record_test_result( $entry, self::TEST_NOT_RECEIVED );
		Logger::warning( 'Test webhook sent by Klarna, but not received by this site in time', self::context( $entry ) );

		return new \WP_Error(
			'kec_test_not_received',
			sprintf(
				/* translators: %d: number of seconds waited. */
				__( 'Klarna sent the test notification, but this site did not receive it within %d seconds. Check that the site can be reached from the internet and that nothing, such as a firewall or a maintenance mode, blocks requests to the notification URL.', 'klarna-payments-for-woocommerce' ),
				$wait
			)
		);
	}

	/**
	 * Store the outcome of a test on the entry, so the settings page can show it later.
	 *
	 * @param array  $entry  The entry.
	 * @param string $result One of the TEST_* outcomes.
	 *
	 * @return void
	 */
	private static function record_test_result( $entry, $result ) {
		$current = Registry::get( $entry['id'] );
		if ( null === $current ) {
			return;
		}

		$current['last_test_at']     = time();
		$current['last_test_result'] = $result;
		Registry::save( $current );
	}

	/**
	 * Record that a test notification for a webhook arrived and passed the signature check.
	 *
	 * @param string $webhook_id The webhook ID.
	 * @param string $event_id   The event ID of the notification.
	 *
	 * @return void
	 */
	public static function record_test_received( $webhook_id, $event_id ) {
		update_option( self::test_received_option( $webhook_id ), $event_id, false );
	}

	/**
	 * Whether the test notification has arrived. Reads past the request's option cache, another request writes it.
	 *
	 * @param string $webhook_id The webhook ID.
	 * @param string $event_id   The event ID Klarna returned for the test.
	 *
	 * @return bool
	 */
	private static function test_received( $webhook_id, $event_id ) {
		return self::read_fresh_option( self::test_received_option( $webhook_id ) ) === $event_id;
	}

	/**
	 * Read an option another request may have just written, past this request's option cache.
	 *
	 * @param string $option The option name.
	 *
	 * @return mixed The value, or an empty string if the option does not exist.
	 */
	private static function read_fresh_option( $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return get_option( $option, '' );
	}

	/**
	 * Get the name of the option that records a received test notification for a webhook.
	 *
	 * @param string $webhook_id The webhook ID.
	 *
	 * @return string
	 */
	private static function test_received_option( $webhook_id ) {
		return self::TEST_RECEIVED_PREFIX . md5( $webhook_id );
	}

	/**
	 * Whether a notification is the test sent from the settings page, matched on its event ID.
	 *
	 * A notification that arrives before Klarna has answered the test waits briefly for the test's event ID.
	 *
	 * @param string $webhook_id The webhook ID in the notification.
	 * @param string $event_id   The event ID in the notification.
	 * @param int    $wait       The seconds to wait for the test's event ID.
	 *
	 * @return bool
	 */
	public static function is_test_notification( $webhook_id, $event_id, $wait = self::TEST_ID_WAIT ) {
		if ( '' === (string) $webhook_id || '' === (string) $event_id ) {
			return false;
		}

		$deadline = microtime( true ) + $wait;

		do {
			$marker = self::read_fresh_option( self::test_marker_option( $webhook_id ) );

			if ( ! is_array( $marker ) || ( $marker['expires'] ?? 0 ) < time() ) {
				return false;
			}

			if ( '' !== ( $marker['event_id'] ?? '' ) ) {
				return $marker['event_id'] === (string) $event_id;
			}

			if ( microtime( true ) >= $deadline ) {
				return false;
			}

			usleep( 100000 );
		} while ( true );
	}

	/**
	 * Mark a test as running on a webhook.
	 *
	 * @param string $webhook_id The webhook ID.
	 * @param string $event_id   The event ID of the test notification, or empty until Klarna has answered.
	 *
	 * @return void
	 */
	private static function set_test_marker( $webhook_id, $event_id ) {
		update_option(
			self::test_marker_option( $webhook_id ),
			array(
				'event_id' => $event_id,
				'expires'  => time() + self::TEST_TTL,
			),
			false
		);
	}

	/**
	 * Get the name of the option that marks a test as running on a webhook.
	 *
	 * @param string $webhook_id The webhook ID.
	 *
	 * @return string
	 */
	private static function test_marker_option( $webhook_id ) {
		return self::TEST_PENDING_PREFIX . md5( $webhook_id );
	}

	/**
	 * Get the configured credential set that can manage an entry.
	 *
	 * @param array      $entry    The entry.
	 * @param array|null $settings The settings to read. Null for the saved settings.
	 *
	 * @return array|null The set, or null if the entry's account is no longer configured.
	 */
	public static function credentials_for( $entry, $settings = null ) {
		$sets = null === $settings ? CredentialSets::current( $entry['testmode'] ) : CredentialSets::from_settings( $settings, $entry['testmode'] );

		return CredentialSets::find_account( $sets, $entry['merchant_id'], $entry['credentials_country'] );
	}

	/**
	 * Get this site's active or half created entry of an account.
	 *
	 * @param array $set The credential set of the account.
	 *
	 * @return array|null
	 */
	public static function active_entry( $set ) {
		foreach ( Registry::for_account( $set['testmode'], $set['merchant_id'] ) as $entry ) {
			if ( Registry::STATUS_ACTIVE === $entry['status'] ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Compare the registry with what Klarna has. Only reads, apart from updating the event types of this site's own webhooks.
	 *
	 * Confirms the owner of migrated entries, flags webhooks deleted in Klarna, and lists the webhooks on
	 * this site's URL that this site did not create.
	 *
	 * @return \WP_Error[] The accounts that could not be checked.
	 */
	public static function sync() {
		$errors     = array();
		$unknown    = array();
		$seen       = array();
		$all_listed = true;
		$url        = untrailingslashit( Registry::notification_url() );
		$previous   = Registry::get_unknown()['webhooks'];

		foreach ( self::accounts_to_sync() as $set ) {
			$webhooks = Requests::list_webhooks( $set );

			if ( is_wp_error( $webhooks ) ) {
				$all_listed = false;
				$errors[]   = $webhooks;
				self::log_failure( 'Webhooks could not be listed', $webhooks, $set );

				// Keep what the last sync found on this account, until it can be listed again.
				foreach ( $previous as $webhook_id => $webhook ) {
					if ( $webhook['testmode'] === $set['testmode'] && $webhook['merchant_id'] === $set['merchant_id'] ) {
						$unknown[ $webhook_id ] = $webhook;
					}
				}
				continue;
			}

			$listed = array();
			foreach ( $webhooks as $webhook ) {
				if ( is_array( $webhook ) && ! empty( $webhook['webhook_id'] ) ) {
					$listed[ (string) $webhook['webhook_id'] ] = $webhook;
				}
			}

			foreach ( Registry::all() as $entry ) {
				// A copied database holds the other site's webhooks, which only that site may change.
				if ( '' === $entry['webhook_id'] || $entry['testmode'] !== $set['testmode'] || ! Registry::is_for_this_site( $entry ) ) {
					continue;
				}

				$is_listed = isset( $listed[ $entry['webhook_id'] ] );

				if ( ! $entry['owner_verified'] && $is_listed ) {
					$entry['merchant_id']         = $set['merchant_id'];
					$entry['credentials_country'] = $set['country_code'];
					$entry['owner_verified']      = true;
					Logger::log( 'Webhook owner confirmed', self::context( $entry ) );
				}

				if ( ! $entry['owner_verified'] || $entry['merchant_id'] !== $set['merchant_id'] ) {
					continue;
				}

				$seen[ $entry['id'] ] = true;

				if ( ! $is_listed ) {
					if ( Registry::STATUS_MISSING !== $entry['status'] ) {
						Logger::warning( 'Webhook no longer exists in Klarna', self::context( $entry ) );
					}
					$entry['status']        = Registry::STATUS_MISSING;
					$entry['remote_status'] = '';
					Registry::save( $entry );
					continue;
				}

				$entry['status']        = Registry::STATUS_ACTIVE;
				$entry['remote_status'] = (string) ( $listed[ $entry['webhook_id'] ]['status'] ?? '' );
				$entry                  = self::maybe_update_events( $entry, $listed[ $entry['webhook_id'] ], $set );
				Registry::save( $entry );
			}

			$known = wp_list_pluck( Registry::all(), 'webhook_id' );
			foreach ( $listed as $webhook_id => $webhook ) {
				if ( in_array( $webhook_id, $known, true ) || untrailingslashit( (string) ( $webhook['url'] ?? '' ) ) !== $url ) {
					continue;
				}

				$unknown[ $webhook_id ] = array(
					'webhook_id'          => $webhook_id,
					'signing_key_id'      => (string) ( $webhook['signing_key_id'] ?? '' ),
					'url'                 => (string) $webhook['url'],
					'event_types'         => (array) ( $webhook['event_types'] ?? array() ),
					'remote_status'       => (string) ( $webhook['status'] ?? '' ),
					'testmode'            => $set['testmode'],
					'merchant_id'         => $set['merchant_id'],
					'credentials_country' => $set['country_code'],
				);
			}
		}

		// A migrated webhook no configured account can see cannot be managed from here.
		if ( $all_listed ) {
			foreach ( Registry::all() as $entry ) {
				if ( ! $entry['owner_verified'] && '' !== $entry['webhook_id'] && ! isset( $seen[ $entry['id'] ] ) && Registry::is_for_this_site( $entry ) ) {
					$entry['status'] = Registry::STATUS_ORPHANED;
					Registry::save( $entry );
					Logger::warning( 'Webhook not found with any configured credentials', self::context( $entry ) );
				}
			}
		}

		Registry::set_unknown( $unknown );

		return $errors;
	}

	/**
	 * Bring the registry in line with changed credentials, before the old ones are lost.
	 *
	 * A webhook the new credentials can still reach is kept. Otherwise it is removed with the old
	 * credentials, and kept as orphaned if that fails.
	 *
	 * @param array $old_settings The settings before the save.
	 * @param array $new_settings The settings after the save.
	 *
	 * @return \WP_Error[] The webhooks that could not be removed.
	 */
	public static function reconcile( $old_settings, $new_settings ) {
		$errors = array();

		foreach ( Registry::all() as $entry ) {
			if ( Registry::STATUS_ORPHANED === $entry['status'] || ! Registry::is_for_this_site( $entry ) ) {
				continue;
			}

			$old_set = self::credentials_for( $entry, $old_settings );
			$new_set = self::credentials_for( $entry, $new_settings );

			// Nothing changed for this account, or it was not configured before either.
			if ( null === $old_set || ( null !== $new_set && $new_set['shared_secret'] === $old_set['shared_secret'] ) ) {
				if ( null !== $new_set && $new_set['country_code'] !== $entry['credentials_country'] ) {
					$entry['credentials_country'] = $new_set['country_code'];
					Registry::save( $entry );
				}
				continue;
			}

			$kept = self::find_with_new_credentials( $entry, $new_set, $new_settings );
			if ( null !== $kept ) {
				$entry['merchant_id']         = $kept['merchant_id'];
				$entry['credentials_country'] = $kept['country_code'];
				Registry::save( $entry );
				Logger::log( 'Webhook kept, the new credentials belong to the same Klarna account', self::context( $entry ) );
				continue;
			}

			$deleted = self::delete( $entry, $old_set );
			if ( is_wp_error( $deleted ) ) {
				$entry['status'] = Registry::STATUS_ORPHANED;
				Registry::save( $entry );
				$errors[] = $deleted;
			}
		}

		return $errors;
	}

	/**
	 * Schedule the daily sync, and optionally one to run now.
	 *
	 * @param bool $now Also run a sync as soon as possible.
	 *
	 * @return void
	 */
	public static function schedule_sync( $now = false ) {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		// The migration can run before Action Scheduler has loaded its data store.
		if ( ! did_action( 'action_scheduler_init' ) ) {
			add_action(
				'action_scheduler_init',
				function () use ( $now ) {
					self::schedule_sync( $now );
				}
			);
			return;
		}

		if ( $now ) {
			as_enqueue_async_action( self::SYNC_HOOK, array( 'now' => true ), 'klarna-payments-for-woocommerce' );
		}

		if ( ! as_has_scheduled_action( self::SYNC_HOOK, array(), 'klarna-payments-for-woocommerce' ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::SYNC_HOOK, array(), 'klarna-payments-for-woocommerce' );
		}
	}

	/**
	 * Create the webhook while holding the lock.
	 *
	 * @param array $set The credential set of the account.
	 *
	 * @return array|\WP_Error
	 */
	private static function create_unlocked( $set ) {
		$entry = null;
		foreach ( Registry::for_account( $set['testmode'], $set['merchant_id'] ) as $candidate ) {
			if ( Registry::STATUS_ACTIVE === $candidate['status'] ) {
				return $candidate;
			}

			// A key from an attempt that failed half way is reused rather than left behind in Klarna.
			if ( Registry::STATUS_PENDING === $candidate['status'] && '' === $candidate['webhook_id'] && '' !== $candidate['signing_key'] ) {
				$entry = $candidate;
			}
		}

		$url = Registry::notification_url();

		if ( null === $entry ) {
			$signing_key = Requests::create_signing_key( $set );

			if ( is_wp_error( $signing_key ) || empty( $signing_key['signing_key_id'] ) || empty( $signing_key['signing_key'] ) ) {
				$error = is_wp_error( $signing_key ) ? $signing_key : new \WP_Error( 'kec_signing_key_invalid', 'Klarna returned no signing key.' );
				self::log_failure( 'Signing key could not be created', $error, $set );
				return $error;
			}

			$entry = Registry::save(
				array(
					'signing_key_id'      => (string) $signing_key['signing_key_id'],
					'signing_key'         => (string) $signing_key['signing_key'],
					'url'                 => $url,
					'testmode'            => $set['testmode'],
					'merchant_id'         => $set['merchant_id'],
					'credentials_country' => $set['country_code'],
					'status'              => Registry::STATUS_PENDING,
					'owner_verified'      => true,
				)
			);

			// Only the ID is logged, the key itself is the secret that signs every notification.
			Logger::log( 'Signing key created', self::context( $entry ) );
		}

		$webhook = Requests::create_webhook( $url, self::EVENT_TYPES, self::EVENT_VERSION, $entry['signing_key_id'], $set );

		if ( is_wp_error( $webhook ) || empty( $webhook['webhook_id'] ) ) {
			$error = is_wp_error( $webhook ) ? $webhook : new \WP_Error( 'kec_webhook_invalid', 'Klarna returned no webhook.' );
			self::log_failure( 'Webhook could not be created', $error, $entry );
			return $error;
		}

		$entry['webhook_id']    = (string) $webhook['webhook_id'];
		$entry['url']           = $url;
		$entry['event_types']   = self::EVENT_TYPES;
		$entry['event_version'] = self::EVENT_VERSION;
		$entry['status']        = Registry::STATUS_ACTIVE;
		$entry['remote_status'] = (string) ( $webhook['status'] ?? '' );
		$entry                  = Registry::save( $entry );

		Logger::log( 'Webhook created', self::context( $entry ) + array( 'event_types' => self::EVENT_TYPES ) );
		self::schedule_sync();

		return $entry;
	}

	/**
	 * Find the entry's webhook with the new credentials, which is the case when only the API key changed.
	 *
	 * @param array      $entry        The entry.
	 * @param array|null $new_set      The new set of the entry's account, if any.
	 * @param array      $new_settings The settings after the save.
	 *
	 * @return array|null The set that reaches the webhook, or null.
	 */
	private static function find_with_new_credentials( $entry, $new_set, $new_settings ) {
		if ( '' === $entry['webhook_id'] ) {
			return null;
		}

		$candidates = array();
		if ( null !== $new_set ) {
			$candidates[] = $new_set;
		}

		// The merchant ID may have been corrected, so also try the set now stored where the old one was.
		$sets = CredentialSets::from_settings( $new_settings, $entry['testmode'] );
		if ( isset( $sets[ $entry['credentials_country'] ] ) && $sets[ $entry['credentials_country'] ] !== $new_set ) {
			$candidates[] = $sets[ $entry['credentials_country'] ];
		}

		foreach ( $candidates as $set ) {
			$webhook = Requests::get_webhook( $entry['webhook_id'], $set );

			if ( ! is_wp_error( $webhook ) && ( $webhook['webhook_id'] ?? '' ) === $entry['webhook_id'] ) {
				return $set;
			}
		}

		return null;
	}

	/**
	 * Update the events of this site's webhook if a plugin update needs other ones.
	 *
	 * @param array $entry   The entry.
	 * @param array $webhook The webhook as Klarna listed it.
	 * @param array $set     The credential set of the entry's account.
	 *
	 * @return array The entry.
	 */
	private static function maybe_update_events( $entry, $webhook, $set ) {
		$listed_types = (array) ( $webhook['event_types'] ?? array() );
		$wanted_types = self::EVENT_TYPES;
		sort( $listed_types );
		sort( $wanted_types );

		if ( $listed_types === $wanted_types && self::EVENT_VERSION === ( $webhook['event_version'] ?? '' ) ) {
			$entry['event_types']   = self::EVENT_TYPES;
			$entry['event_version'] = self::EVENT_VERSION;
			return $entry;
		}

		$response = Requests::update_webhook(
			$entry['webhook_id'],
			array(
				'event_types'   => self::EVENT_TYPES,
				'event_version' => self::EVENT_VERSION,
			),
			$set
		);

		if ( is_wp_error( $response ) ) {
			self::log_failure( 'Webhook events could not be updated', $response, $entry );
			return $entry;
		}

		$entry['event_types']   = self::EVENT_TYPES;
		$entry['event_version'] = self::EVENT_VERSION;
		Logger::log( 'Webhook events updated', self::context( $entry ) + array( 'event_types' => self::EVENT_TYPES ) );

		return $entry;
	}

	/**
	 * The accounts the sync lists: every account of the store's mode, and any other with an entry.
	 *
	 * @return array[] The credential sets.
	 */
	private static function accounts_to_sync() {
		$current  = ApiCredentialsUtility::is_test_mode();
		$accounts = array_values( CredentialSets::accounts( CredentialSets::current( $current ) ) );

		$other = CredentialSets::accounts( CredentialSets::current( ! $current ) );
		foreach ( Registry::all() as $entry ) {
			if ( $entry['testmode'] === $current || ! Registry::is_for_this_site( $entry ) ) {
				continue;
			}

			$set = CredentialSets::find_account( $other, $entry['merchant_id'] );

			// An unconfirmed entry may belong to any account of its environment.
			$candidates = null !== $set ? array( $set ) : ( $entry['owner_verified'] ? array() : array_values( $other ) );
			foreach ( $candidates as $candidate ) {
				$accounts[ 'other:' . $candidate['merchant_id'] ] = $candidate;
			}
		}

		return $accounts;
	}

	/**
	 * Take the creation lock. A lock older than a minute is from a request that died.
	 *
	 * @return bool Whether the lock was taken.
	 */
	private static function acquire_lock() {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}

		$locked_at = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $locked_at > time() - MINUTE_IN_SECONDS ) {
			return false;
		}

		delete_option( self::LOCK_OPTION );

		return add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Did Klarna answer that the resource does not exist?
	 *
	 * @param \WP_Error $error The error.
	 *
	 * @return bool
	 */
	private static function is_not_found( $error ) {
		return 404 === (int) $error->get_error_code();
	}

	/**
	 * The log context of an entry. Never the signing key.
	 *
	 * @param array $entry The entry, or an unknown webhook.
	 *
	 * @return array
	 */
	private static function context( $entry ) {
		return array(
			'webhook_id'          => $entry['webhook_id'] ?? '',
			'signing_key_id'      => $entry['signing_key_id'] ?? '',
			'test_mode'           => $entry['testmode'] ?? null,
			'merchant_id'         => $entry['merchant_id'] ?? '',
			'credentials_country' => $entry['credentials_country'] ?? '',
		);
	}

	/**
	 * The log context of a credential set. Never the shared secret.
	 *
	 * @param array $set The credential set.
	 *
	 * @return array
	 */
	private static function set_context( $set ) {
		return array(
			'test_mode'           => $set['testmode'],
			'merchant_id'         => $set['merchant_id'],
			'credentials_country' => $set['country_code'],
		);
	}

	/**
	 * Log a failed request with the error Klarna or WordPress returned.
	 *
	 * @param string    $title   What failed.
	 * @param \WP_Error $error   The error.
	 * @param array     $context The entry, an unknown webhook or a credential set.
	 *
	 * @return void
	 */
	private static function log_failure( $title, $error, $context ) {
		$context = isset( $context['shared_secret'] ) ? self::set_context( $context ) : self::context( $context );

		Logger::warning(
			$title,
			array(
				'error_code'    => $error->get_error_code(),
				'error_message' => $error->get_error_message(),
			) + $context
		);
	}
}
