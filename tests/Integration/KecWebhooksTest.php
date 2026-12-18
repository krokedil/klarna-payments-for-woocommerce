<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\Klarna\ExpressCheckout\Api\Controllers\Notifications;
use Krokedil\Klarna\Features;
use Krokedil\Klarna\ExpressCheckout\Webhooks\Manager;
use Krokedil\Klarna\ExpressCheckout\Webhooks\Registry;
use Tests\Support\IntegrationTestCase;

/**
 * One KEC webhook per Klarna account, kept manageable when the credentials change.
 *
 * @covers \Krokedil\Klarna\ExpressCheckout\Webhooks\Manager
 * @covers \Krokedil\Klarna\ExpressCheckout\Webhooks\Registry
 * @covers \Krokedil\Klarna\ExpressCheckout\Webhooks\CredentialSets
 * @covers \Krokedil\Klarna\ExpressCheckout\WebhookSetup::on_settings_updated
 * @covers \Krokedil\Klarna\ExpressCheckout\WebhookSetup::create_after_settings_save
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Controllers\Notifications::validate_request
 * @covers \Krokedil\Klarna\ExpressCheckout\Api\Controllers\Notifications::handle_notification
 */
class KecWebhooksTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	protected function setUp(): void {
		parent::setUp();

		update_option( Registry::OPTION, [], false );
		delete_option( Registry::UNKNOWN_OPTION );
		delete_option( Registry::LEGACY_WEBHOOK_OPTION );
		delete_option( Registry::LEGACY_SIGNING_KEY_OPTION );
		delete_option( Manager::TEST_PENDING_PREFIX . md5( 'webhook-se' ) );
		delete_option( Manager::TEST_RECEIVED_PREFIX . md5( 'webhook-se' ) );
	}

	public function test_saving_the_settings_reconciles_the_webhooks(): void {
		$this->assertNotFalse(
			has_action( 'update_option_woocommerce_klarna_payments_settings' ),
			'Without the hook, changed credentials leave their webhook behind with no way to remove it.'
		);
	}

	public function test_each_klarna_account_gets_its_own_webhook(): void {
		$this->haveKlarnaCredentialsForSets( [ 'se', 'us' ] );
		$this->willCreateWebhook( 'se' );
		$this->willCreateWebhook( 'us' );

		$result = Manager::create_missing( get_option( 'woocommerce_klarna_payments_settings' ), true );

		$this->assertSame( [], $result['errors'] );
		$this->assertSame(
			[ 'basic secret-se', 'basic secret-us' ],
			array_column( array_column( $this->klarnaRequestsTo( 'api-global.test.klarna.com/v2/notification/webhooks' ), 'headers' ), 'Authorization' ),
			'Each webhook has to be created with the API key of its own account.'
		);
		$this->assertSame( [ 'mid-se', 'mid-us' ], array_values( wp_list_pluck( Registry::all(), 'merchant_id' ) ) );
	}

	public function test_only_accounts_klarna_offers_one_step_to_get_a_webhook(): void {
		$this->haveKlarnaCredentialsForSets( [ 'se', 'us' ] );
		$this->haveOneStepAvailableFor( [ 'SE' ] );
		$this->willCreateWebhook( 'se' );

		$result = Manager::create_missing( get_option( 'woocommerce_klarna_payments_settings' ), true );

		$this->assertSame( [ 'us' ], $result['unavailable'] );
		$this->assertSame( [ 'mid-se' ], array_values( wp_list_pluck( Registry::all(), 'merchant_id' ) ) );
	}

	public function test_webhooks_are_created_after_the_feature_check_of_a_settings_save(): void {
		$feature_check = $this->priorityOf( 'woocommerce_update_options_checkout_klarna_payments', 'update_credential_features' );
		$create        = $this->priorityOf( 'woocommerce_update_options_checkout_klarna_payments', 'create_after_settings_save' );

		$this->assertNotNull( $feature_check );
		$this->assertNotNull( $create );
		$this->assertGreaterThan( $feature_check, $create, 'Before the feature check, new credentials are not yet known to have One step.' );
	}

	public function test_an_account_with_a_webhook_is_not_given_a_second_one(): void {
		$this->haveRegisteredWebhook();

		Manager::create_missing( get_option( 'woocommerce_klarna_payments_settings' ), true );

		$this->assertNoKlarnaRequests( 'A second webhook would deliver every event twice.' );
	}

	public function test_a_key_left_by_a_failed_attempt_is_reused(): void {
		$this->haveRegisteredWebhook( [ 'webhook_id' => '', 'status' => Registry::STATUS_PENDING ] );
		$this->willRespondWith( [ 'webhook_id' => 'webhook-se', 'status' => 'ENABLED' ], 201, '/v2/notification/webhooks' );

		Manager::create_missing( get_option( 'woocommerce_klarna_payments_settings' ), true );

		$this->assertKlarnaRequestCount( 0, '/signing-keys', 'The signing key of the failed attempt is still valid in Klarna.' );
		$this->assertSame( 'key-se', $this->klarnaRequestTo( '/v2/notification/webhooks' )['json']['signing_key_id'] );
		$this->assertSame( Registry::STATUS_ACTIVE, Registry::get( 'key-se' )['status'] );
	}

	/**
	 * @dataProvider provide_signing_accounts
	 */
	public function test_a_notification_from_any_account_with_a_webhook_is_accepted( string $signing_key_id, string $signing_key ): void {
		$this->haveRegisteredWebhook();
		$this->haveRegisteredWebhook( [ 'signing_key_id' => 'key-us', 'signing_key' => 'signing-secret-us', 'webhook_id' => 'webhook-us', 'merchant_id' => 'mid-us', 'credentials_country' => 'us' ] );

		$body = '{"metadata":{}}';

		$this->assertTrue( ( new Notifications() )->validate_request( $this->notificationRequest( $body, $signing_key_id, hash_hmac( 'sha256', $body, $signing_key ) ) ) );
	}

	/** @return array<string, array{string, string}> */
	public function provide_signing_accounts(): array {
		return [
			'the first account'  => [ 'key-se', 'signing-secret-se' ],
			'the second account' => [ 'key-us', 'signing-secret-us' ],
		];
	}

	public function test_a_notification_signed_with_another_accounts_key_is_rejected(): void {
		$this->haveRegisteredWebhook();
		$this->haveRegisteredWebhook( [ 'signing_key_id' => 'key-us', 'signing_key' => 'signing-secret-us', 'webhook_id' => 'webhook-us', 'merchant_id' => 'mid-us', 'credentials_country' => 'us' ] );

		$body = '{"metadata":{}}';

		$this->assertFalse( ( new Notifications() )->validate_request( $this->notificationRequest( $body, 'key-se', hash_hmac( 'sha256', $body, 'signing-secret-us' ) ) ) );
	}

	/**
	 * @dataProvider provide_lost_accounts
	 */
	public function test_a_webhook_whose_account_is_gone_is_removed_with_the_old_credentials( array $new_credentials, int $lookups ): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'error_code' => 'NOT_FOUND' ], 404, '/webhooks/webhook-se' );
		$this->willRespondWith( [], 204, '/webhooks/webhook-se' );
		$this->willRespondWith( [], 204, '/signing-keys/key-se' );

		$this->haveKlarnaCredentials( 'se', $new_credentials );

		$this->assertCount( $lookups, $this->requestsWithMethod( 'GET' ), 'Whether the new credentials were asked for the webhook first.' );
		$this->assertSame(
			[ 'basic secret-se', 'basic secret-se' ],
			array_column( array_column( $this->requestsWithMethod( 'DELETE' ), 'headers' ), 'Authorization' ),
			'Only the old credentials can remove a webhook of the old account.'
		);
		$this->assertSame( [], Registry::all() );
	}

	/** @return array<string, array{array<string, string>, int}> */
	public function provide_lost_accounts(): array {
		return [
			'credentials of another account' => [ [ 'test_merchant_id_se' => 'mid-other', 'test_shared_secret_se' => 'secret-other' ], 1 ],
			'credentials removed'            => [ [ 'test_merchant_id_se' => '', 'test_shared_secret_se' => '' ], 0 ],
		];
	}

	public function test_a_new_api_key_for_the_same_account_keeps_the_webhook(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'webhook_id' => 'webhook-se' ], 200, '/webhooks/webhook-se' );

		$this->haveKlarnaCredentials( 'se', [ 'test_shared_secret_se' => 'secret-rotated' ] );

		$this->assertSame( 'basic secret-rotated', $this->klarnaRequestTo( '/webhooks/webhook-se' )['headers']['Authorization'] );
		$this->assertSame( [], $this->requestsWithMethod( 'DELETE' ), 'Webhooks belong to the account, not to the API key.' );
		$this->assertSame( Registry::STATUS_ACTIVE, Registry::get( 'key-se' )['status'] );
	}

	public function test_a_webhook_that_cannot_be_removed_is_kept_as_orphaned_and_still_verifies(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'error_code' => 'NOT_FOUND' ], 404, '/webhooks/webhook-se' );
		$this->willRespondWith( [ 'error_code' => 'UNAUTHORIZED' ], 401, '/webhooks/webhook-se' );

		$this->haveKlarnaCredentials( 'se', [ 'test_merchant_id_se' => 'mid-other', 'test_shared_secret_se' => 'secret-other' ] );

		$this->assertSame( Registry::STATUS_ORPHANED, Registry::get( 'key-se' )['status'] );

		$body = '{"metadata":{}}';
		$this->assertTrue(
			( new Notifications() )->validate_request( $this->notificationRequest( $body, 'key-se', hash_hmac( 'sha256', $body, 'signing-secret-se' ) ) ),
			'A purchase started just before the change still has to complete.'
		);
	}

	public function test_a_webhook_of_another_site_is_left_alone_when_the_credentials_change(): void {
		$this->haveRegisteredWebhook( [ 'url' => 'https://staging.example/wp-json/klarna/v1/kec/notifications' ] );

		$this->haveKlarnaCredentials( 'se', [ 'test_merchant_id_se' => 'mid-other', 'test_shared_secret_se' => 'secret-other' ] );

		$this->assertNoKlarnaRequests( 'A copied database must not remove the webhook of the site it was copied from.' );
		$this->assertSame( Registry::STATUS_ACTIVE, Registry::get( 'key-se' )['status'] );
	}

	public function test_the_sync_lists_webhooks_it_did_not_create_and_removes_nothing(): void {
		$this->haveRegisteredWebhook();
		$this->haveRegisteredWebhook( [ 'signing_key_id' => 'key-gone', 'webhook_id' => 'webhook-gone' ] );
		$this->willListWebhooks(
			[
				$this->listedWebhook( 'webhook-se', 'key-se' ),
				$this->listedWebhook( 'webhook-foreign', 'key-foreign' ),
				$this->listedWebhook( 'webhook-elsewhere', 'key-elsewhere', 'https://another-store.example/hook' ),
			]
		);

		Manager::sync();

		$this->assertKlarnaRequestCount( 1, '', 'The sync only reads.' );
		$this->assertSame( [ 'webhook-foreign' ], array_keys( Registry::get_unknown()['webhooks'] ), 'Only webhooks delivering to this site are listed.' );
		$this->assertSame( Registry::STATUS_MISSING, Registry::get( 'key-gone' )['status'] );
		$this->assertSame( 'ENABLED', Registry::get( 'key-se' )['remote_status'] );
	}

	public function test_the_sync_leaves_the_webhooks_of_another_site_alone(): void {
		$production = 'https://production.example/wp-json/klarna/v1/kec/notifications';
		$this->haveRegisteredWebhook( [ 'url' => $production ] );
		$this->willListWebhooks( [ $this->listedWebhook( 'webhook-se', 'key-se', $production, [ 'payment.request.state-change.completed' ] ) ] );

		Manager::sync();

		$this->assertSame( [], $this->requestsWithMethod( 'PATCH' ), 'A copied database must not change the webhook of the site it was copied from.' );
		$this->assertSame( '', Registry::get( 'key-se' )['remote_status'] );
	}

	public function test_the_sync_keeps_the_unknown_webhooks_of_an_account_it_could_not_list(): void {
		$this->haveKlarnaCredentialsForSets( [ 'se', 'us' ] );
		Registry::set_unknown(
			[
				'webhook-foreign-se' => $this->unknownWebhook( 'webhook-foreign-se', 'mid-se', 'se' ),
				'webhook-foreign-us' => $this->unknownWebhook( 'webhook-foreign-us', 'mid-us', 'us' ),
			]
		);
		$this->willRespondWith( [ 'error_code' => 'INTERNAL_ERROR' ], 500, '/v2/notification/webhooks' );
		$this->willListWebhooks( [] );

		$errors = Manager::sync();

		$this->assertCount( 1, $errors );
		$this->assertSame( [ 'webhook-foreign-se' ], array_keys( Registry::get_unknown()['webhooks'] ), 'Only an account that was listed again has its list replaced.' );
	}

	public function test_the_sync_updates_the_events_of_this_sites_webhook(): void {
		$this->haveRegisteredWebhook();
		$this->willListWebhooks( [ $this->listedWebhook( 'webhook-se', 'key-se', null, [ 'payment.request.state-change.completed' ] ) ] );
		$this->willRespondWith( [ 'webhook_id' => 'webhook-se' ], 200, '/webhooks/webhook-se' );

		Manager::sync();

		$update = $this->requestsWithMethod( 'PATCH' );
		$this->assertCount( 1, $update );
		$this->assertSame( Manager::EVENT_TYPES, $update[0]['json']['event_types'] );
	}

	public function test_the_single_webhook_of_earlier_versions_is_moved_into_the_registry(): void {
		delete_option( Registry::OPTION );
		update_option( Registry::LEGACY_SIGNING_KEY_OPTION, [ 'signing_key_id' => 'key-legacy', 'signing_key' => 'signing-secret-legacy' ] );
		update_option( Registry::LEGACY_WEBHOOK_OPTION, $this->listedWebhook( 'webhook-legacy', 'key-legacy' ) );

		$entry = Registry::get( 'key-legacy' );

		$this->assertNoKlarnaRequests( 'The migration runs on any request, so it must not wait on Klarna.' );
		$this->assertSame( 'signing-secret-legacy', $entry['signing_key'] );
		$this->assertSame( 'webhook-legacy', $entry['webhook_id'] );
		$this->assertSame( [ 'mid-se', 'se', true, false ], [ $entry['merchant_id'], $entry['credentials_country'], $entry['testmode'], $entry['owner_verified'] ] );
	}

	public function test_a_webhook_created_after_a_downgrade_is_moved_in_as_well(): void {
		$this->haveRegisteredWebhook();
		update_option( Registry::LEGACY_SIGNING_KEY_OPTION, [ 'signing_key_id' => 'key-legacy', 'signing_key' => 'signing-secret-legacy' ] );

		$this->assertSame( [ 'key-se', 'key-legacy' ], array_keys( Registry::all() ) );
	}

	public function test_the_sync_finds_which_account_owns_a_moved_webhook(): void {
		$this->haveKlarnaCredentialsForSets( [ 'se', 'us' ] );
		delete_option( Registry::OPTION );
		update_option( Registry::LEGACY_SIGNING_KEY_OPTION, [ 'signing_key_id' => 'key-legacy', 'signing_key' => 'signing-secret-legacy' ] );
		update_option( Registry::LEGACY_WEBHOOK_OPTION, $this->listedWebhook( 'webhook-legacy', 'key-legacy' ) );
		$this->willListWebhooks( [] );
		$this->willListWebhooks( [ $this->listedWebhook( 'webhook-legacy', 'key-legacy' ) ] );

		Manager::sync();

		$entry = Registry::get( 'key-legacy' );
		$this->assertSame( [ 'mid-us', 'us', true ], [ $entry['merchant_id'], $entry['credentials_country'], $entry['owner_verified'] ] );
	}

	public function test_removing_the_moved_webhook_clears_the_options_of_earlier_versions(): void {
		delete_option( Registry::OPTION );
		update_option( Registry::LEGACY_SIGNING_KEY_OPTION, [ 'signing_key_id' => 'key-legacy', 'signing_key' => 'signing-secret-legacy' ] );
		update_option( Registry::LEGACY_WEBHOOK_OPTION, $this->listedWebhook( 'webhook-legacy', 'key-legacy' ) );

		Registry::remove( 'key-legacy' );

		$this->assertFalse( get_option( Registry::LEGACY_SIGNING_KEY_OPTION ), 'A downgrade would otherwise trust a key Klarna no longer has.' );
		$this->assertFalse( get_option( Registry::LEGACY_WEBHOOK_OPTION ) );
	}

	public function test_the_test_webhook_asks_for_an_event_the_webhook_subscribes_to(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [], 202, '/simulate' );

		$this->sendTestWebhook();

		$this->assertContains( $this->klarnaRequestTo( '/simulate' )['json']['event_type'], Manager::EVENT_TYPES );
	}

	public function test_the_test_passes_once_this_site_has_received_the_notification(): void {
		$this->haveLoggingEnabled();
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'metadata' => [ 'event_id' => 'event-test' ] ], 202, '/simulate' );
		$delivered = $this->deliverNotificationAfterKlarnaAnswers( 'event-test' );

		$this->assertTrue( $this->sendTestWebhook() );
		$this->assertSame( 200, $delivered()->get_status() );
		$this->assertSame( Manager::TEST_RECEIVED, Registry::get( 'key-se' )['last_test_result'] );
		$this->assertSame( 'webhook-se', $this->loggedEntry( 'KEC: Test notification received' )['context']['webhook_id'] );
		$this->assertStringNotContainsString( 'could not be handled', $this->loggedText() );

		$late = ( new Notifications() )->handle_notification( $this->simulatedNotification( 'krn:payment-request:not-saved-yet' ) );

		$this->assertSame( 500, $late->get_status(), 'After the test, a notification for an order not saved yet must be retried by Klarna, not taken for the test.' );
	}

	/**
	 * @dataProvider provide_tests_that_never_arrive
	 */
	public function test_a_test_notification_that_does_not_arrive_fails_the_test( ?string $delivered_event_id ): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'metadata' => [ 'event_id' => 'event-test' ] ], 202, '/simulate' );

		if ( null !== $delivered_event_id ) {
			$this->deliverNotificationAfterKlarnaAnswers( $delivered_event_id );
		}

		$result = $this->sendTestWebhook();

		$this->assertWPError( $result );
		$this->assertSame( 'kec_test_not_received', $result->get_error_code() );
		$this->assertSame( Manager::TEST_NOT_RECEIVED, Registry::get( 'key-se' )['last_test_result'] );
		$this->assertFalse( Manager::is_test_notification( 'webhook-se', 'event-test', 0 ), 'Notifications must go to the real handler once the test has stopped waiting.' );
	}

	/** @return array<string, array{?string}> */
	public function provide_tests_that_never_arrive(): array {
		return [
			'nothing arrives'              => [ null ],
			'only an earlier test arrives' => [ 'event-earlier-test' ],
		];
	}

	public function test_a_test_that_klarna_refused_does_not_hide_real_failures(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'error_code' => 'RESOURCE_NOT_FOUND' ], 404, '/simulate' );
		$this->sendTestWebhook();
		$this->assertSame( Manager::TEST_REFUSED, Registry::get( 'key-se' )['last_test_result'] );

		$response = ( new Notifications() )->handle_notification( $this->simulatedNotification( 'krn:payment-request:unknown' ) );

		$this->assertSame( 500, $response->get_status() );
	}

	public function test_a_real_notification_during_a_test_goes_to_the_real_handler(): void {
		$this->haveLoggingEnabled();
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'metadata' => [ 'event_id' => 'event-test' ] ], 202, '/simulate' );
		$delivered = $this->deliverNotificationAfterKlarnaAnswers( 'event-real', 'krn:payment-request:not-saved-yet' );

		$this->sendTestWebhook();

		$this->assertSame( 500, $delivered()->get_status(), 'An order notification that arrives before its order is saved must be retried by Klarna.' );
		$this->assertStringNotContainsString( 'Test notification received', $this->loggedText() );
	}

	public function test_a_notification_before_klarna_has_answered_the_test_is_not_taken_for_it(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [ 'metadata' => [ 'event_id' => 'event-test' ] ], 202, '/simulate' );
		$is_test = null;
		add_action(
			'add_option_' . Manager::TEST_PENDING_PREFIX . md5( 'webhook-se' ),
			static function () use ( &$is_test ) {
				$is_test = Manager::is_test_notification( 'webhook-se', 'event-early', 0 );
			}
		);

		$this->sendTestWebhook();

		$this->assertFalse( $is_test, 'Without the test\'s event ID, a notification is never taken for the test.' );
	}

	public function test_a_test_klarna_gives_no_event_id_for_fails(): void {
		$this->haveRegisteredWebhook();
		$this->willRespondWith( [], 202, '/simulate' );

		$result = $this->sendTestWebhook();

		$this->assertWPError( $result );
		$this->assertSame( 'kec_test_no_event_id', $result->get_error_code() );
		$this->assertFalse( Manager::is_test_notification( 'webhook-se', 'event-any', 0 ) );
	}

	public function test_the_api_key_never_reaches_the_log(): void {
		$this->haveLoggingEnabled();
		$this->willCreateWebhook( 'se' );

		Manager::create_missing( get_option( 'woocommerce_klarna_payments_settings' ), true );

		$this->assertNotSame( '', $this->loggedText() );
		$this->assertStringNotContainsString( 'secret-se', $this->loggedText() );
		$this->assertStringNotContainsString( 'signing-secret-se', $this->loggedText() );
	}

	private function haveOneStepAvailableFor( array $country_codes ): void {
		$features = KP_WC()->plugin_features()->get_features();

		$features[ Features::KEC_ONE_STEP ]['availability']  = true;
		$features[ Features::KEC_ONE_STEP ]['available_for'] = $country_codes;

		update_option( 'kp_plugin_features', $features );
		KP_WC()->plugin_features()->init_features( true );
	}

	private function priorityOf( string $hook, string $method ): ?int {
		global $wp_filter;

		foreach ( $wp_filter[ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $method === $callback['function'][1] ) {
					return (int) $priority;
				}
			}
		}

		return null;
	}

	private function haveRegisteredWebhook( array $overrides = [] ): void {
		Registry::save(
			array_merge(
				[
					'signing_key_id'      => 'key-se',
					'signing_key'         => 'signing-secret-se',
					'webhook_id'          => 'webhook-se',
					'url'                 => Registry::notification_url(),
					'event_types'         => Manager::EVENT_TYPES,
					'event_version'       => Manager::EVENT_VERSION,
					'testmode'            => true,
					'merchant_id'         => 'mid-se',
					'credentials_country' => 'se',
					'status'              => Registry::STATUS_ACTIVE,
					'owner_verified'      => true,
				],
				$overrides
			)
		);
	}

	private function willCreateWebhook( string $country ): void {
		$this->willRespondWith( [ 'signing_key_id' => "key-{$country}", 'signing_key' => "signing-secret-{$country}" ], 201, '/signing-keys' );
		$this->willRespondWith( [ 'webhook_id' => "webhook-{$country}", 'status' => 'ENABLED' ], 201, '/v2/notification/webhooks' );
	}

	private function willListWebhooks( array $webhooks ): void {
		$this->willRespondWith( [ 'webhooks' => $webhooks ], 200, '/v2/notification/webhooks' );
	}

	private function listedWebhook( string $webhook_id, string $signing_key_id, ?string $url = null, array $event_types = Manager::EVENT_TYPES ): array {
		return [
			'webhook_id'     => $webhook_id,
			'url'            => $url ?? Registry::notification_url(),
			'event_types'    => $event_types,
			'event_version'  => Manager::EVENT_VERSION,
			'signing_key_id' => $signing_key_id,
			'status'         => 'ENABLED',
		];
	}

	private function unknownWebhook( string $webhook_id, string $merchant_id, string $country ): array {
		return [
			'webhook_id'          => $webhook_id,
			'signing_key_id'      => "key-{$webhook_id}",
			'url'                 => Registry::notification_url(),
			'event_types'         => Manager::EVENT_TYPES,
			'remote_status'       => 'ENABLED',
			'testmode'            => true,
			'merchant_id'         => $merchant_id,
			'credentials_country' => $country,
		];
	}

	private function requestsWithMethod( string $method ): array {
		return array_values(
			array_filter(
				$this->klarnaRequests(),
				static function ( $request ) use ( $method ) {
					return $method === $request['method'];
				}
			)
		);
	}

	/** @return true|\WP_Error */
	private function sendTestWebhook() {
		return Manager::simulate( Registry::get( 'key-se' ), Manager::credentials_for( Registry::get( 'key-se' ) ), 0 );
	}

	/**
	 * Deliver a notification once Klarna has answered the simulate request, as it does in practice.
	 *
	 * @return callable(): ?\WP_REST_Response The response this site gave the notification.
	 */
	private function deliverNotificationAfterKlarnaAnswers( string $event_id, string $payment_request_id = 'krn:payment-request:simulated' ): callable {
		$response = null;

		// The test's event ID is stored as soon as Klarna has answered.
		add_action(
			'update_option_' . Manager::TEST_PENDING_PREFIX . md5( 'webhook-se' ),
			function () use ( $event_id, $payment_request_id, &$response ) {
				if ( null === $response ) {
					$response = ( new Notifications() )->handle_notification( $this->simulatedNotification( $payment_request_id, $event_id ) );
				}
			}
		);

		return static function () use ( &$response ) {
			return $response;
		};
	}

	private function simulatedNotification( string $payment_request_id, ?string $event_id = null ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/klarna/v1/kec/notifications' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'metadata' => [
						'event_id'      => $event_id ?? 'event-' . $payment_request_id,
						'event_type'    => 'payment.request.state-change.completed',
						'event_version' => 'v2',
						'webhook_id'    => 'webhook-se',
					],
					'payload'  => [
						'payment_request_id' => $payment_request_id,
						'state'              => 'COMPLETED',
					],
				]
			)
		);

		return $request;
	}

	private function notificationRequest( string $body, string $key_id, string $signature ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/klarna/v1/kec/notifications' );
		$request->set_body( $body );
		$request->set_header( 'Klarna-Signing-Key-Id', $key_id );
		$request->set_header( 'Klarna-Signature', $signature );

		return $request;
	}
}
