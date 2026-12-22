<?php
/**
 * Template file for payment methods.
 *
 * @package WC_Klarna_Payments/Templates
 */

defined( 'ABSPATH' ) || exit;

if ( kp_is_order_pay_page() ) {
	$klarna_wc_order_id = absint( get_query_var( 'order-pay' ) );
	$klarna_wc_order    = wc_get_order( $klarna_wc_order_id );

	// Create a new session as 'woocommerce_after_calculate_totals' is only triggered on the cart (and checkout) page.
	KP_WC()->session->get_session( $klarna_wc_order );
}

$klarna_payment_categories = KP_WC()->session->get_klarna_payment_method_categories();

if ( is_array( $klarna_payment_categories ) ) {
	$klarna_available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
	$klarna_gateway            = $klarna_available_gateways['klarna_payments'];
	$klarna_chosen_gateway     = $klarna_available_gateways[ array_key_first( $klarna_available_gateways ) ];

	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
	/**
	 * Filters the Klarna payment categories available to display in the checkout.
	 *
	 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-available-klarna-payment-categories
	 * @param array $klarna_payment_categories The available Klarna payment method categories.
	 */
	$klarna_payment_categories = apply_filters( 'wc_klarna_payments_available_payment_categories', $klarna_payment_categories );
	// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

	foreach ( $klarna_payment_categories as $klarna_payment_category ) {
		if ( ! is_array( $klarna_payment_category ) ) {
			$klarna_payment_category = json_decode( wp_json_encode( $klarna_payment_category ), true );
		}
		$klarna_payment_category_id   = 'klarna_payments_' . $klarna_payment_category['identifier'];
		$klarna_payment_category_name = $klarna_payment_category['name'];
		$klarna_payment_category_icon = $klarna_payment_category['asset_urls']['standard'] ?? null;
		$klarna_gateway               = $klarna_available_gateways['klarna_payments'];
		$klarna_gateway->id           = $klarna_payment_category_id;
		$klarna_gateway->title        = $klarna_payment_category_name;
		$klarna_gateway->icon         = $klarna_payment_category_icon;

		// Make sure the first KP payment categories is selected, if KP is the chosen gateway.
		if ( false !== strpos( $klarna_chosen_gateway->id, 'klarna_payments' ) || $klarna_gateway->chosen ) {
			$klarna_gateway->chosen = false;
			if ( $klarna_payment_category_name === $klarna_payment_categories[ array_key_first( $klarna_payment_categories ) ]['name'] ) {
				$klarna_gateway->chosen = true;
			}
		}

		// For "Linear Checkout for WooCommerce by Cartimize" to work, we cannot output any HTML.
		if ( did_action( 'cartimize_get_payment_methods_html' ) === 0 ) {
			wc_get_template( 'checkout/payment-method.php', array( 'gateway' => $klarna_gateway ) );
		}
	}
}
