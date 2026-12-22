<?php // phpcs:ignore
/**
 * Plugin Name: Klarna for WooCommerce
 * Plugin URI: https://krokedil.com/klarna-payments/
 * Description: Provides Klarna as a payment method to WooCommerce and Klarna conversion boosters.
 * Author: klarna
 * Author URI: https://www.klarna.com/
 * Version: 4.14.3
 * License: GPLv3 or later
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: klarna-payments-for-woocommerce
 * Domain Path: /languages
 *
 * WC requires at least: 5.6.0
 * WC tested up to: 11.3.2
 * Requires Plugins: woocommerce
 *
 * Copyright (c) 2017-2026 Krokedil
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 * @package WC_Klarna_Payments
 */

use Krokedil\Klarna\Api\Registry;
use Krokedil\Klarna\PluginFeatures;
use Krokedil\Klarna\Compatibility;
use Krokedil\Klarna\OrderManagement;
use Krokedil\Klarna\ExpressCheckout;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;
use Krokedil\Klarna\Logging\LogMasking;
use Krokedil\Klarna\Logging\LogWriter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use KlarnaPayments\Blocks\Payments\KlarnaPayments;
use Krokedil\Klarna\OnsiteMessaging\KlarnaOnsiteMessaging;
use Krokedil\Klarna\SignInWithKlarna;
use KrokedilKlarnaPaymentsDeps\Krokedil\WooCommerce\KrokedilWooCommerce;
use KrokedilKlarnaPaymentsDeps\Krokedil\Support\Logger;
use KrokedilKlarnaPaymentsDeps\Krokedil\Support\SystemReport;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Legacy public name, kept for backwards compatibility.
/**
 * Required minimums and constants
 */
define( 'WC_KLARNA_PAYMENTS_VERSION', '4.14.3' );
define( 'WC_KLARNA_PAYMENTS_MIN_PHP_VER', '8.0.0' );
define( 'WC_KLARNA_PAYMENTS_MIN_WC_VER', '5.6.0' );
define( 'WC_KLARNA_PAYMENTS_MAIN_FILE', __FILE__ );
define( 'WC_KLARNA_PAYMENTS_PLUGIN_PATH', untrailingslashit( plugin_dir_path( __FILE__ ) ) );
define( 'WC_KLARNA_PAYMENTS_PLUGIN_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

if ( ! class_exists( 'WC_Klarna_Payments' ) ) {

	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Legacy public name, kept for backwards compatibility.
	/**
	 * Class WC_Klarna_Payments
	 */
	class WC_Klarna_Payments {
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound

		/**
		 * The reference the *Singleton* instance of this class.
		 *
		 * @var WC_Klarna_Payments $instance
		 */
		private static $instance;

		/**
		 * Returns the *Singleton* instance of this class.
		 *
		 * @return self The *Singleton* instance.
		 */
		public static function get_instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * *Singleton* clone.
		 *
		 * @return void
		 */
		public function __clone() {
		}

		/**
		 * *Singleton* wakeup.
		 *
		 * @return void
		 */
		public function __wakeup() {
		}

		/**
		 * Notices (array)
		 *
		 * @var array
		 */
		public $notices = array();

		/**
		 * KP Api class. Handles communication with Klarna.
		 *
		 * @var KP_Api|null
		 */
		public $api = null;

		/**
		 * KP Session class. Stores and handles the session data.
		 *
		 * @var KP_Session|null
		 */
		public $session = null;

		/**
		 * KP Checkout class. Handles the checkout process.
		 *
		 * @var KP_Checkout|null
		 */
		public $checkout = null;


		/**
		 * KP Subscription class. Handles the integration with WooCommerce Subscription
		 *
		 * @var KP_Subscription|null
		 */
		public $subscription = null;

		/**
		 * KP Klarna Express Checkout class. Handles the integration with Klarna Express Checkout
		 *
		 * @var ExpressCheckout|null
		 */
		public $klarna_express_checkout = null;

		/**
		 * Klarna settings page class instance.
		 *
		 * @var KP_Settings_Page
		 */
		public $settings_page = null;

		/**
		 * The WooCommerce package from Krokedil.
		 *
		 * @var KrokedilWooCommerce
		 */
		public $krokedil = null;

		/**
		 * The Sign-In With Klarna package from Krokedil.
		 *
		 * @var SignInWithKlarna
		 */
		public $siwk = null;

		/**
		 * The Klarna Interoperability token class instance.
		 *
		 * @var KP_Interoperability_Token
		 */
		public $interoperability_token = null;

		/**
		 * The Klarna Order Management instance.
		 *
		 * @var OrderManagement
		 */
		public $order_management = null;

		/**
		 * Logger instance.
		 *
		 * @var Logger
		 */
		private $logger;

		/**
		 * SystemReport instance.
		 *
		 * @var SystemReport
		 */
		private $system_report;

		/**
		 * PluginFeatures instance.
		 *
		 * @var PluginFeatures
		 */
		private $plugin_features;

		/**
		 * API Registry instance.
		 *
		 * @var Registry
		 */
		private $api_registry;

		/**
		 * Logger instance.
		 *
		 * @return Logger
		 */
		public function logger() {
			return $this->logger;
		}

		/**
		 * System report.
		 *
		 * @return SystemReport
		 */
		public function report() {
			return $this->system_report;
		}

		/**
		 * Plugin features.
		 *
		 * @return PluginFeatures
		 */
		public function plugin_features() {
			return $this->plugin_features;
		}

		/**
		 * API Registry instance.
		 *
		 * @return Registry
		 */
		public function api_registry() {
			return $this->api_registry;
		}

		/**
		 * Protected constructor to prevent creating a new instance of the
		 * *Singleton* via the `new` operator from outside of this class.
		 */
		protected function __construct() {
			add_action( 'admin_notices', array( $this, 'admin_notices' ), 15 );
			add_action( 'admin_notices', array( $this, 'check_permalinks' ) );
			add_action( 'plugins_loaded', array( $this, 'init' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
			add_filter( 'woocommerce_checkout_posted_data', array( $this, 'filter_payment_method_id' ) );

			// A closure, so the filtered value is not passed as the $country argument.
			add_filter(
				'kosm_data_client_id',
				function () {
					return kp_get_client_id();
				}
			);

			add_action( 'init', array( $this, 'load_textdomain' ) );

			add_action( 'kp_refresh_credential_capabilities', array( $this, 'refresh_credential_capabilities' ) );
			add_action( 'kp_backfill_credential_capabilities', array( $this, 'refresh_credential_capabilities' ) );
			register_deactivation_hook( __FILE__, array( $this, 'clear_scheduled_events' ) );
		}

		/**
		 * Clear the events this plugin has scheduled.
		 *
		 * @return void
		 */
		public function clear_scheduled_events() {
			wp_clear_scheduled_hook( 'kp_refresh_credential_capabilities' );
			wp_clear_scheduled_hook( 'kp_backfill_credential_capabilities' );
		}

		/**
		 * Load the plugin text domain for translation.
		 *
		 * @return void
		 */
		public function load_textdomain() {
			load_plugin_textdomain( 'klarna-payments-for-woocommerce', false, plugin_basename( __DIR__ ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Loads the translations bundled in /languages.
		}


		/**
		 * Init the plugin after plugins_loaded so environment variables are set.
		 */
		public function init() {
			// Include the autoloader from composer. If it fails, we'll just return and not load the plugin. But an admin notice will show to the merchant.
			if ( ! $this->init_composer() ) {
				return;
			}

			if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
				add_action( 'admin_notices', array( $this, 'wc_unavailable_warning' ) );
				return;
			}

			// Init the gateway itself.
			$this->include_files();

			$this->api     = new KP_Api();
			$this->session = new KP_Session();
			if ( class_exists( 'WC_Subscriptions' ) ) {
				$this->subscription = new KP_Subscription();
			}
			$settings = get_option( 'woocommerce_klarna_payments_settings', array() );
			$kosm     = new KlarnaOnsiteMessaging( $settings );
			add_filter( 'wc_gateway_klarna_payments_settings', array( $kosm->settings(), 'extend_v2_settings' ) );

			$this->settings_page           = new KP_Settings_Page();
			$this->checkout                = new KP_Checkout();
			$this->plugin_features         = new PluginFeatures();
			$this->klarna_express_checkout = new ExpressCheckout();
			$this->krokedil                = new KrokedilWooCommerce(
				array(
					'slug'         => 'klarna_payments',
					'price_format' => 'minor',
				)
			);
			$this->siwk                    = new SignInWithKlarna( $settings );
			$this->interoperability_token  = new KP_Interoperability_Token();
			$this->order_management        = new OrderManagement();
			$this->logger                  = new Logger( 'klarna_payments', 'no' !== ( $settings['logging'] ?? 'no' ) );

			// Masking has to be in place before anything can log.
			LogMasking::register();
			LogWriter::register();
			Compatibility::register();

			// Includes the selectable, and checkbox settings, but excludes those whose title is empty. The 'kp_section_start' will appear as a section header in the system report.
			$included_settings_fields = array(
				array(
					'type'       => 'kp_section_start',
					'is_section' => true,
				),
				array( 'type' => 'select' ),
				array(
					'type'    => 'checkbox',
					'exclude' => array(
						'empty' => 'title',
					),
				),

			);
			$this->system_report = new SystemReport( 'klarna_payments', 'Klarna for WooCommerce', $included_settings_fields );
			$this->register_payment_block();

			// Initialize the API registry.
			$this->api_registry = new Registry();

			add_action( 'before_woocommerce_init', array( $this, 'declare_wc_compatibility' ) );

			ApiCredentialsUtility::register_cache_invalidation();

			$this->plugin_features->init_features();

			$this->schedule_credential_capabilities_refresh();
		}

		/**
		 * Make sure the credential capabilities are refreshed regularly.
		 *
		 * They are otherwise only fetched when the merchant saves the settings page.
		 *
		 * @return void
		 */
		public function schedule_credential_capabilities_refresh() {
			// Reading the cron option on every front end request buys nothing, only an admin or cron can act on it.
			if ( ! is_admin() && ! wp_doing_cron() && ! defined( 'WP_CLI' ) ) {
				return;
			}

			if ( ! wp_next_scheduled( 'kp_refresh_credential_capabilities' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'kp_refresh_credential_capabilities' );
			}

			// Backfill as a single event, so no page load waits for one API request per credential set. Gated on
			// having been attempted rather than having succeeded, otherwise a failing credential set would
			// reschedule this every minute forever.
			if ( 'yes' !== get_option( 'kp_capabilities_backfilled' ) ) {
				update_option( 'kp_capabilities_backfilled', 'yes' );
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'kp_backfill_credential_capabilities' );
			}
		}

		/**
		 * Refresh the features and cross border capabilities of every configured credential set.
		 *
		 * @return void
		 */
		public function refresh_credential_capabilities() {
			// Unset if the plugin bailed out of init because its requirements were not met.
			if ( empty( $this->plugin_features ) ) {
				return;
			}

			$this->plugin_features->process_all_api_credentials();
		}

		/**
		 * Declare compatibility with WooCommerce features.
		 *
		 * @return void
		 */
		public function declare_wc_compatibility() {
			// Declare HPOS compatibility.
			if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}

		/**
		 * Changes payment_method in posted data to klarna_payments when one of KP methods is selected.
		 *
		 * @param array $data Posted data.
		 *
		 * @return mixed
		 */
		public function filter_payment_method_id( $data ) {
			if ( strpos( $data['payment_method'], 'klarna_payments_' ) !== false ) {
				$data['payment_method'] = 'klarna_payments';
			}

			return $data;
		}

		/**
		 * Adds plugin action links
		 *
		 * @param array $links Plugin action link before filtering.
		 *
		 * @return array Filtered links.
		 */
		public function plugin_action_links( $links ) {
			$setting_link = $this->get_setting_link();
			$support_link = add_query_arg( 'subsection', 'support', $setting_link );

			$plugin_links = array(
				/* translators: [merchant-facing]. */
				'<a href="' . $setting_link . '">' . __( 'Settings', 'klarna-payments-for-woocommerce' ) . '</a>',
				/* translators: [merchant-facing]. */
				'<a href="https://docs.woocommerce.com/document/klarna-payments/">' . __( 'Docs', 'klarna-payments-for-woocommerce' ) . '</a>',
				/* translators: [merchant-facing]. */
				'<a href="' . $support_link . '">' . __( 'Support', 'klarna-payments-for-woocommerce' ) . '</a>',
			);

			return array_merge( $plugin_links, $links );
		}

		/**
		 * Get setting link.
		 *
		 * @since 1.0.0
		 *
		 * @return string Setting link
		 */
		public function get_setting_link() {
			$use_id_as_section = function_exists( 'WC' ) ? version_compare( WC()->version, '2.6', '>=' ) : false;

			$section_slug = $use_id_as_section ? 'klarna_payments' : strtolower( 'WC_Gateway_Klarna_Payments' );

			return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $section_slug );
		}

		/**
		 * Display any notices we've collected thus far (e.g. for connection, disconnection)
		 */
		public function admin_notices() {
			foreach ( (array) $this->notices as $notice_key => $notice ) {
				echo "<div class='" . esc_attr( $notice['class'] ) . "'><p>";
				echo wp_kses( $notice['message'], array( 'a' => array( 'href' => array() ) ) );
				echo '</p></div>';
			}
		}

		/**
		 * Show WC notice about KP not available if WC is disabled.
		 *
		 * @return void
		 */
		public function wc_unavailable_warning() {
			?>
			<div class="notice notice-error">
				<p>
					<?php /* translators: [merchant-facing]. */ ?>
					<?php esc_html_e( 'The WooCommerce plugin must be active for Klarna Payments to work.', 'klarna-payments-for-woocommerce' ); ?>
				</p>
			</div>
			<?php
		}

		/**
		 * Check if pretty permalinks are used.
		 */
		public function check_permalinks() {

			if ( ! get_user_meta( get_current_user_id(), 'dismissed_kp_check_permalinks_notice', true ) ) {
				$permalinks = get_option( 'permalink_structure' );
				if ( empty( $permalinks ) ) {
					?>
					<div class="kp-message notice woocommerce-message notice-error">
						<a class="woocommerce-message-close notice-dismiss"
							href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'wc-hide-notice', 'kp_check_permalinks' ), 'woocommerce_hide_notices_nonce', '_wc_notice_nonce' ) ); ?>">
							<?php /* translators: [merchant-facing]. */ ?>
							<?php esc_html_e( 'Dismiss', 'klarna-payments-for-woocommerce' ); ?>
						</a>
						<?php
						echo wp_kses_post(
							wpautop(
								'<p>' . sprintf(
									/* translators: [merchant-facing]. URL to docs. */
									__( 'It looks as if you don\'t have pretty permalinks enabled in WordPress. In order for Klarna Payments for WooCommerce to function properly, this setting needs to be enabled. <a href="%1$s">Learn more</a>', 'klarna-payments-for-woocommerce' ),
									esc_url( 'https://wordpress.org/support/article/using-permalinks/' )
								)
							)
						);
						?>
					</div>
					<?php
				}
			}
		}

		/**
		 * Includes the files needed for the plugin
		 *
		 * @since 2.0.0
		 */
		public function include_files() {
			// Classes.
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/admin/class-kp-form-fields.php'; // This is loaded very early because we'll need these settings right away.
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-wc-gateway-klarna-payments.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-gdpr.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-ajax.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-logger.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-email.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-settings-saved.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-callbacks.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-checkout.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-assets.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-api.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-session.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-subscriptions.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/class-kp-interoperability-token.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/admin/class-kp-status.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/admin/class-kp-settings-page.php';

			// Requests.
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/class-kp-requests.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/class-kp-requests-get.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/class-kp-requests-post.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/class-kp-requests-patch.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/class-kp-requests-get.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/get/class-kp-get-order.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/patch/class-kp-cancel-recurring.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/patch/class-kp-upsell-order.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-create-session.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-update-session.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-place-order.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-test-credentials.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-create-hpp.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-create-customer-token.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-create-recurring.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/post/class-kp-unavailable-features.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/get/class-kp-get-session.php';

			// Request helpers.
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/helpers/class-kp-iframe.php';
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/classes/requests/helpers/class-kp-order-data.php';

			// Includes.
			include_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/includes/kp-functions.php';
		}

		/**
		 * Initialize composers autoloader.
		 *
		 * @return bool|mixed
		 */
		public function init_composer() {
			$autoloader              = WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/vendor/autoload.php';
			$autoloader_dependencies = WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/vendor/dependencies/scoper-autoload.php';

			if ( ! is_readable( $autoloader ) || ! is_readable( $autoloader_dependencies ) ) {
				self::missing_autoloader();
				return false;
			}

			$autoloader_result              = require $autoloader;
			$autoloader_dependencies_result = require $autoloader_dependencies;
			if ( ! $autoloader_result || ! $autoloader_dependencies_result ) {
				return false;
			}

			return $autoloader_result;
		}

		/**
		 * Checks if the autoloader is missing and displays an admin notice.
		 *
		 * @return void
		 */
		protected static function missing_autoloader() {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( // phpcs:ignore
					esc_html__( 'Your installation of Klarna Payments is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'klarna-payments-for-woocommerce' )
				);
			}
			add_action(
				'admin_notices',
				function () {
					?>
					<div class="notice notice-error">
						<p>
							<?php echo esc_html__( 'Your installation of Klarna Payments is not complete. If you installed this plugin directly from Github please refer to the README.DEV.md file in the plugin.', 'klarna-payments-for-woocommerce' ); ?>
						</p>
					</div>
					<?php
				}
			);
		}

		/**
		 * Registers the Klarna payments block with WooCommerce.
		 *
		 * @return void
		 */
		public function register_payment_block() {
			if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
				require_once WC_KLARNA_PAYMENTS_PLUGIN_PATH . '/blocks/src/payment/KlarnaPayments.php';
				KlarnaPayments::register();
			}
		}

		/**
		 * Get the pay button label depending on cart total.
		 *
		 * @return string
		 */
		public static function get_pay_button_label() {

			if ( isset( WC()->cart ) && 0 == WC()->cart->total ) { // phpcs:ignore
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
				/* translators: [customer-facing]. */
				/**
				 * Filters the checkout pay button label shown for Klarna when the cart total is zero.
				 *
				 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-label-on-the-woocommerce-pay-button
				 * @param string $label The pay button label.
				 */
				return apply_filters( 'kp_blocks_order_button_label_free', __( 'Pay with Klarna (free)', 'klarna-payments-for-woocommerce' ) );
				// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			}

			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/* translators: [customer-facing]. */
			/**
			 * Filters the checkout pay button label shown for Klarna.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-label-on-the-woocommerce-pay-button
			 * @param string $label The pay button label.
			 */
			return apply_filters( 'kp_blocks_order_button_label', __( 'Pay with Klarna', 'klarna-payments-for-woocommerce' ) );
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}
	}
	WC_Klarna_Payments::get_instance();

	/**
	 * Main instance WC_Klarna_Payments.
	 *
	 * Returns the main instance of WC_Klarna_Payments.
	 *
	 * @return WC_Klarna_Payments
	 */
	function KP_WC() { // phpcs:ignore
		return WC_Klarna_Payments::get_instance();
	}
}
