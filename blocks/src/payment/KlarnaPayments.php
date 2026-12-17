<?php //phpcs:ignore
/**
 * Klarna payments payment block for WooCommerce
 *
 * @package WooCommerce/Blocks
 */

namespace KlarnaPayments\Blocks\Payments;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use WC_Klarna_Payments;

/**
 * Class for KP Payment Blocks.
 */
class KlarnaPayments extends AbstractPaymentMethodType {
	/**
	 * Payment method name. Matches gateway ID.
	 *
	 * @var string
	 */
	protected $name = 'klarna_payments';

	/**
	 * Initializes the settings for the plugin.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_klarna_payments_settings', array() );
		$assets_path    = dirname( __DIR__, 2 ) . '/build/payment.asset.php';
		if ( file_exists( $assets_path ) ) {
			$assets       = require $assets_path;
			$dependencies = $assets['dependencies'];

			// The inline flow renders the widget with the Klarna Web SDK, so it has to be on the page.
			if ( $this->is_inline_flow() ) {
				$dependencies[] = \KP_Assets::KP_SCRIPT_HANDLE;
			}

			wp_register_script( 'klarna-payments-block', WC_KLARNA_PAYMENTS_PLUGIN_URL . '/blocks/build/payment.js', $dependencies, $assets['version'], true );
		}
	}

	/**
	 * Whether the block renders the Klarna widget inline and authorizes in the popup, instead of redirecting to the HPP.
	 *
	 * POC: follows the existing checkout flow setting, so "redirect" keeps the HPP.
	 *
	 * @return bool
	 */
	private function is_inline_flow() {
		return 'redirect' !== $this->get_setting( 'checkout_flow', 'popout' );
	}

	/**
	 * Method to register the payment blocks with WooCommerce.
	 *
	 * @return void
	 */
	public static function register() {
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new static() );
			}
		);
	}

	/**
	 * Checks if the payment method is active or not.
	 *
	 * @return boolean
	 */
	public function is_active() {
		return 'yes' === $this->get_setting( 'enabled', 'no' );
	}

	/**
	 * Loads the payment method scripts.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		return array( 'klarna-payments-block' );
	}

	/**
	 * Gets the payment method data to load into the frontend.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$features = array();
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways['klarna_payments'] ) ) {
			$gateway  = $gateways['klarna_payments'];
			$features = $gateway->supports;
		}

		return array(
			'title'            => 'Klarna',
			'description'      => $this->get_setting( 'description' ),
			'iconurl'          =>
				/**
				 * Filters the Klarna logo URL shown for the payment method in the block checkout.
				 *
				 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-klarna-logo-in-the-blocks-checkout
				 * @param string $logo_url The URL of the Klarna logo.
				 */
				apply_filters( 'kp_blocks_logo', WC_KLARNA_PAYMENTS_PLUGIN_URL . '/assets/img/klarna-logo.svg' ),
			'orderbuttonlabel' => WC_Klarna_Payments::get_pay_button_label(),
			'features'         => $features,
			'inline'           => $this->is_inline_flow(),
			'sessionurl'       => \WC_AJAX::get_endpoint( 'kp_wc_blocks_session' ),
			'sessionnonce'     => wp_create_nonce( 'kp_wc_blocks_session' ),
			'placeorderurl'    => \WC_AJAX::get_endpoint( 'kp_wc_place_order' ),
			'placeordernonce'  => wp_create_nonce( 'kp_wc_place_order' ),
			'authfailedurl'    => \WC_AJAX::get_endpoint( 'kp_wc_auth_failed' ),
			'authfailednonce'  => wp_create_nonce( 'kp_wc_auth_failed' ),
			'customertype'     => klarna_get_customer_type( $this->get_setting( 'customer_type', 'b2c' ) ),
		);
	}
}
