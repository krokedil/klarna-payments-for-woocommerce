<?php

namespace Krokedil\Klarna\ExpressCheckout;

use Krokedil\Klarna\Features;
use Krokedil\Klarna\PluginFeatures;
use Krokedil\Klarna\ExpressCheckout\Webhooks\CredentialSets;
use Krokedil\Klarna\ExpressCheckout\Webhooks\AdminView;
use Krokedil\Klarna\ExpressCheckout\Webhooks\Manager;
use Krokedil\Klarna\ExpressCheckout\Webhooks\Registry;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the KEC webhooks to WordPress: the admin actions, the settings save and the scheduled sync.
 */
class WebhookSetup {
	const CREATE_WEBHOOK_ACTION         = 'create_webhook';
	const SIMULATE_WEBHOOK_ACTION       = 'simulate_webhook';
	const DELETE_WEBHOOK_ACTION         = 'delete_webhook';
	const RECREATE_WEBHOOK_ACTION       = 'recreate_webhook';
	const FORGET_WEBHOOK_ACTION         = 'forget_webhook';
	const SYNC_WEBHOOKS_ACTION          = 'sync_webhooks';
	const DELETE_UNKNOWN_WEBHOOK_ACTION = 'delete_unknown_webhook';

	/**
	 * The transient prefix holding the messages of a settings save, per user.
	 */
	const NOTICES_TRANSIENT = 'kec_webhook_notices_';

	/**
	 * Whether an instance has registered the hooks.
	 *
	 * @var bool
	 */
	private static $hooks_registered = false;

	/**
	 * Errors generated during webhook setup.
	 *
	 * @var array
	 */
	private $errors = array();

	/**
	 * Messages generated during webhook setup.
	 *
	 * @var array
	 */
	private $messages = array();

	/**
	 * Class constructor.
	 *
	 * @return void
	 */
	public function __construct() {
		// KEC is set up again whenever the plugin features are, and a second settings hook would reconcile twice.
		if ( self::$hooks_registered ) {
			return;
		}
		self::$hooks_registered = true;

		add_action( 'admin_init', array( $this, 'maybe_process_webhook_action' ) );
		add_action( 'update_option_woocommerce_klarna_payments_settings', array( $this, 'on_settings_updated' ), 20, 2 );
		// After the feature check at priority 5, so which credentials have One step is up to date.
		add_action( 'woocommerce_update_options_checkout_klarna_payments', array( $this, 'create_after_settings_save' ), 20 );
		add_action( Manager::SYNC_HOOK, array( $this, 'run_sync' ) );
	}

	/**
	 * Get every admin action.
	 *
	 * @return string[]
	 */
	public static function get_actions() {
		return array(
			self::CREATE_WEBHOOK_ACTION,
			self::SIMULATE_WEBHOOK_ACTION,
			self::DELETE_WEBHOOK_ACTION,
			self::RECREATE_WEBHOOK_ACTION,
			self::FORGET_WEBHOOK_ACTION,
			self::SYNC_WEBHOOKS_ACTION,
			self::DELETE_UNKNOWN_WEBHOOK_ACTION,
		);
	}

	/**
	 * Get the URL of an admin action.
	 *
	 * @param string $action The action.
	 * @param string $target What the action is for: an entry ID, a credentials country or a webhook ID.
	 *
	 * @return string
	 */
	public static function get_action_url( $action, $target = '' ) {
		return add_query_arg(
			array(
				'kec_action' => $action,
				'kec_target' => rawurlencode( $target ),
				'nonce'      => wp_create_nonce( self::nonce_action( $action, $target ) ),
			),
			KP_WC()->get_setting_link()
		) . '#klarna-payments-settings-kec_settings';
	}

	/**
	 * Process a webhook action from the admin settings URL.
	 *
	 * @return void
	 */
	public function maybe_process_webhook_action() {
		if ( ! isset( $_GET['kec_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$action = sanitize_text_field( wp_unslash( $_GET['kec_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target = isset( $_GET['kec_target'] ) ? sanitize_text_field( wp_unslash( $_GET['kec_target'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $action, self::get_actions(), true ) ) {
			return;
		}

		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), self::nonce_action( $action, $target ) ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		try {
			$this->process_action( $action, $target );
		} catch ( \Exception $e ) {
			$this->add_error( $e->getMessage() );
		}

		// Redirect after a failure too, so the error reaches the settings page instead of being dropped.
		$this->redirect_to_settings();
	}

	/**
	 * Reconcile the webhooks when the Klarna Payments settings are saved.
	 *
	 * Runs on every write of the option, since credentials can change outside the settings page too. New
	 * webhooks are only created from the settings page.
	 *
	 * @param mixed $old_value The settings before the save.
	 * @param mixed $new_value The settings after the save.
	 *
	 * @return void
	 */
	public function on_settings_updated( $old_value, $new_value ) {
		$old_value = is_array( $old_value ) ? $old_value : array();
		$new_value = is_array( $new_value ) ? $new_value : array();

		$errors = Manager::reconcile( $old_value, $new_value );
		foreach ( $errors as $error ) {
			$this->add_error(
				sprintf(
					/* translators: %s: the error from Klarna. */
					__( 'A webhook of credentials that were changed or removed could not be removed from Klarna, and is listed as orphaned below: %s', 'klarna-payments-for-woocommerce' ),
					$error->get_error_message()
				)
			);
		}

		$this->store_notices();
	}

	/**
	 * Create the missing webhooks after the settings were saved from the settings page.
	 *
	 * @return void
	 */
	public function create_after_settings_save() {
		$settings = get_option( 'woocommerce_klarna_payments_settings', array() );

		if ( ! $this->is_one_step_enabled( $settings ) ) {
			return;
		}

		$this->add_create_results( Manager::create_missing( $settings, wc_string_to_bool( $settings['testmode'] ?? 'no' ) ) );
		$this->store_notices();
	}

	/**
	 * Keep the collected notices for the current user's next page load, next to any already kept.
	 *
	 * @return void
	 */
	private function store_notices() {
		if ( ! empty( $this->errors ) || ! empty( $this->messages ) ) {
			$key      = self::NOTICES_TRANSIENT . get_current_user_id();
			$existing = get_transient( $key );
			$existing = is_array( $existing ) ? $existing : array();

			set_transient(
				$key,
				array(
					'errors'   => array_merge( $existing['errors'] ?? array(), $this->errors ),
					'messages' => array_merge( $existing['messages'] ?? array(), $this->messages ),
				),
				MINUTE_IN_SECONDS * 5
			);
		}

		$this->errors   = array();
		$this->messages = array();
	}

	/**
	 * Take the messages a settings save left for the current user.
	 *
	 * @return array{errors: string[], messages: string[]}
	 */
	public static function pull_notices() {
		$key     = self::NOTICES_TRANSIENT . get_current_user_id();
		$notices = get_transient( $key );

		if ( false === $notices ) {
			return array(
				'errors'   => array(),
				'messages' => array(),
			);
		}

		delete_transient( $key );

		return array(
			'errors'   => (array) ( $notices['errors'] ?? array() ),
			'messages' => (array) ( $notices['messages'] ?? array() ),
		);
	}

	/**
	 * Run the scheduled sync.
	 *
	 * @return void
	 */
	public function run_sync() {
		if ( empty( Registry::all() ) && ! $this->is_one_step_enabled( get_option( 'woocommerce_klarna_payments_settings', array() ) ) ) {
			return;
		}

		Manager::sync();
	}

	/**
	 * Run an admin action.
	 *
	 * @param string $action The action.
	 * @param string $target What the action is for.
	 *
	 * @throws \Exception If the action fails.
	 * @return void
	 */
	private function process_action( $action, $target ) {
		switch ( $action ) {
			case self::CREATE_WEBHOOK_ACTION:
				$this->create_webhook( $target );
				break;
			case self::SYNC_WEBHOOKS_ACTION:
				$this->sync_webhooks();
				break;
			case self::DELETE_UNKNOWN_WEBHOOK_ACTION:
				$this->throw_on_error( Manager::delete_unknown( $target ), __( 'Could not remove webhook', 'klarna-payments-for-woocommerce' ) );
				$this->add_message( __( 'Webhook removed successfully.', 'klarna-payments-for-woocommerce' ) );
				break;
			default:
				$this->process_entry_action( $action, $target );
		}
	}

	/**
	 * Run an admin action on one of this site's webhooks.
	 *
	 * @param string $action The action.
	 * @param string $id     The entry ID.
	 *
	 * @throws \Exception If the action fails.
	 * @return void
	 */
	private function process_entry_action( $action, $id ) {
		$entry = Registry::get( $id );

		if ( null === $entry ) {
			throw new \Exception( esc_html__( 'The webhook is no longer registered.', 'klarna-payments-for-woocommerce' ) );
		}

		$name = AdminView::account_name( $entry['credentials_country'] );

		if ( self::FORGET_WEBHOOK_ACTION === $action ) {
			Registry::remove( $entry['id'] );
			Logger::log( 'Webhook forgotten on request, Klarna was not contacted', array( 'webhook_id' => $entry['webhook_id'] ) );
			/* translators: %s: the credentials, for example "Sweden". */
			$this->add_message( sprintf( __( 'The webhook for %s was removed from this site. It is left as it is in Klarna.', 'klarna-payments-for-woocommerce' ), $name ) );
			return;
		}

		$set = Manager::credentials_for( $entry );
		if ( null === $set ) {
			throw new \Exception( esc_html__( 'The credentials this webhook was created with are no longer configured, so Klarna cannot be asked to change it.', 'klarna-payments-for-woocommerce' ) );
		}

		switch ( $action ) {
			case self::SIMULATE_WEBHOOK_ACTION:
				/* translators: %s: the credentials, for example "Sweden". */
				$this->throw_on_error( Manager::simulate( $entry, $set ), sprintf( __( 'Test webhook for %s failed', 'klarna-payments-for-woocommerce' ), $name ) );
				/* translators: %s: the credentials, for example "Sweden". */
				$this->add_message( sprintf( __( 'Test webhook for %s received. Klarna sent a test notification and this site received and verified it.', 'klarna-payments-for-woocommerce' ), $name ) );
				break;
			case self::DELETE_WEBHOOK_ACTION:
				/* translators: %s: the credentials, for example "Sweden". */
				$this->throw_on_error( Manager::delete( $entry, $set ), sprintf( __( 'Could not remove the webhook for %s', 'klarna-payments-for-woocommerce' ), $name ) );
				/* translators: %s: the credentials, for example "Sweden". */
				$this->add_message( sprintf( __( 'Webhook for %s removed.', 'klarna-payments-for-woocommerce' ), $name ) );
				break;
			case self::RECREATE_WEBHOOK_ACTION:
				/* translators: %s: the credentials, for example "Sweden". */
				$this->throw_on_error( Manager::delete( $entry, $set ), sprintf( __( 'Could not remove the webhook for %s', 'klarna-payments-for-woocommerce' ), $name ) );
				/* translators: %s: the credentials, for example "Sweden". */
				$this->throw_on_error( Manager::create( $set ), sprintf( __( 'Could not create the webhook for %s', 'klarna-payments-for-woocommerce' ), $name ) );
				/* translators: %s: the credentials, for example "Sweden". */
				$this->add_message( sprintf( __( 'Webhook for %s created.', 'klarna-payments-for-woocommerce' ), $name ) );
				break;
		}
	}

	/**
	 * Create the webhook of one account, or of every account of the store's mode that has none.
	 *
	 * @param string $country_code The settings country code of the account's set. Empty for every account.
	 *
	 * @throws \Exception If creating a webhook fails.
	 * @return void
	 */
	private function create_webhook( $country_code ) {
		$sets = CredentialSets::current();

		if ( '' === $country_code ) {
			$result = Manager::create_missing( ApiCredentialsUtility::get_plugin_settings(), ApiCredentialsUtility::is_test_mode() );
			$this->add_create_results( $result );

			if ( empty( $result['created'] ) && empty( $result['errors'] ) && empty( $result['unavailable'] ) ) {
				$this->add_message( __( 'Every set of credentials already has a webhook.', 'klarna-payments-for-woocommerce' ) );
			}
			return;
		}

		if ( ! isset( $sets[ $country_code ] ) ) {
			throw new \Exception( esc_html__( 'No credentials are configured for this webhook.', 'klarna-payments-for-woocommerce' ) );
		}

		$name = AdminView::account_name( $country_code );

		if ( ! Manager::is_one_step_available( AdminView::account_for( $country_code ) ?? $sets[ $country_code ] ) ) {
			/* translators: %s: the credentials, for example "Sweden". */
			throw new \Exception( esc_html( sprintf( __( 'One step Express Checkout is not available for %s, so no webhook was created.', 'klarna-payments-for-woocommerce' ), $name ) ) );
		}

		if ( null !== Manager::active_entry( $sets[ $country_code ] ) ) {
			/* translators: %s: the credentials, for example "Sweden". */
			$this->add_message( sprintf( __( '%s already has a webhook.', 'klarna-payments-for-woocommerce' ), $name ) );
			return;
		}

		/* translators: %s: the credentials, for example "Sweden". */
		$this->throw_on_error( Manager::create( $sets[ $country_code ] ), sprintf( __( 'Could not create the webhook for %s', 'klarna-payments-for-woocommerce' ), $name ) );
		/* translators: %s: the credentials, for example "Sweden". */
		$this->add_message( sprintf( __( 'Webhook for %s created.', 'klarna-payments-for-woocommerce' ), $name ) );
	}

	/**
	 * Add a message per created webhook and an error per failure, each naming its credentials.
	 *
	 * @param array $result The result of Manager::create_missing().
	 *
	 * @return void
	 */
	private function add_create_results( $result ) {
		foreach ( array_keys( $result['created'] ) as $country_code ) {
			/* translators: %s: the credentials, for example "Sweden". */
			$this->add_message( sprintf( __( 'Webhook for %s created.', 'klarna-payments-for-woocommerce' ), AdminView::account_name( (string) $country_code ) ) );
		}

		foreach ( $result['errors'] as $country_code => $error ) {
			/* translators: 1: the credentials, for example "Sweden", 2: the error from Klarna. */
			$this->add_error( sprintf( __( 'Could not create the webhook for %1$s: %2$s', 'klarna-payments-for-woocommerce' ), AdminView::account_name( (string) $country_code ), $error->get_error_message() ) );
		}

		foreach ( $result['unavailable'] ?? array() as $country_code ) {
			/* translators: %s: the credentials, for example "Sweden". */
			$this->add_message( sprintf( __( 'No webhook was created for %s, One step Express Checkout is not available for these credentials.', 'klarna-payments-for-woocommerce' ), AdminView::account_name( (string) $country_code ) ) );
		}
	}

	/**
	 * Compare the webhooks with Klarna now.
	 *
	 * @return void
	 */
	private function sync_webhooks() {
		$errors = Manager::sync();

		foreach ( $errors as $error ) {
			/* translators: %s: the error from Klarna. */
			$this->add_error( sprintf( __( 'Could not list the webhooks in Klarna: %s', 'klarna-payments-for-woocommerce' ), $error->get_error_message() ) );
		}

		if ( empty( $errors ) ) {
			$this->add_message( __( 'Webhooks checked with Klarna.', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Is the one step flow enabled in a settings array?
	 *
	 * @param mixed $settings The Klarna Payments settings.
	 *
	 * @return bool
	 */
	private function is_one_step_enabled( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();

		return 'yes' === ( $settings['kec_enabled'] ?? 'no' )
			&& 'one_step' === ( $settings['kec_flow'] ?? 'two_step' )
			&& PluginFeatures::is_available( Features::KEC_ONE_STEP );
	}

	/**
	 * Throw the message of a failed action.
	 *
	 * @param mixed  $result  The result of the action.
	 * @param string $message What failed.
	 *
	 * @throws \Exception If the result is an error.
	 * @return void
	 */
	private function throw_on_error( $result, $message ) {
		if ( is_wp_error( $result ) ) {
			throw new \Exception( esc_html( $message . ': ' . $result->get_error_message() ) );
		}
	}

	/**
	 * Get the nonce action of an admin action and its target.
	 *
	 * @param string $action The action.
	 * @param string $target The target.
	 *
	 * @return string
	 */
	private static function nonce_action( $action, $target ) {
		return '' === $target ? "kec_$action" : "kec_{$action}_{$target}";
	}

	/**
	 * Add a success message.
	 *
	 * @param string $message The message to add.
	 *
	 * @return void
	 */
	private function add_message( $message ) {
		$this->messages[] = $message;
	}

	/**
	 * Add an error message.
	 *
	 * @param string $message The error message to add.
	 *
	 * @return void
	 */
	private function add_error( $message ) {
		$this->errors[] = $message;
	}

	/**
	 * Redirect to the settings page, appending any messages or errors as URL parameters.
	 *
	 * @return void
	 */
	private function redirect_to_settings() {
		$settings_url = KP_WC()->get_setting_link();

		if ( ! empty( $this->errors ) ) {
			$settings_url = add_query_arg( 'kec_errors', base64_encode( wp_json_encode( $this->errors ) ), $settings_url ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		if ( ! empty( $this->messages ) ) {
			$settings_url = add_query_arg( 'kec_messages', base64_encode( wp_json_encode( $this->messages ) ), $settings_url ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		$settings_url = "$settings_url#klarna-payments-settings-kec_settings";
		wp_safe_redirect( $settings_url );
		exit;
	}
}
