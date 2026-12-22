<?php
/**
 * Admin View: Page - Status Report.
 *
 * @package WC_Klarna_Payments\Includes\Admin\Views
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$klarna_live_countries = array();
$klarna_test_countries = array();

foreach ( get_option( 'woocommerce_klarna_payments_settings', array() ) as $klarna_key => $klarna_value ) {
	if ( '' === $klarna_value ) {
		continue;
	}

	if ( preg_match( '/test_merchant_id/i', $klarna_key ) ) {
		$klarna_test_countries[] = strtoupper( substr( $klarna_key, -2 ) );
	} elseif ( preg_match( '/merchant_id/i', $klarna_key ) ) {
		$klarna_live_countries[] = strtoupper( substr( $klarna_key, -2 ) );
	}
}

/* translators: [merchant-facing]. */
$klarna_no_countries = __( 'No countries configured', 'klarna-payments-for-woocommerce' );
$klarna_rows         = array(
	/* translators: [merchant-facing]. */
	__( 'Production countries', 'klarna-payments-for-woocommerce' ) => empty( $klarna_live_countries ) ? $klarna_no_countries : implode( ' ', $klarna_live_countries ),
	/* translators: [merchant-facing]. */
	__( 'Test countries', 'klarna-payments-for-woocommerce' )       => empty( $klarna_test_countries ) ? $klarna_no_countries : implode( ' ', $klarna_test_countries ),
);
?>
<table class="wc_status_table widefat" cellspacing="0">
	<thead>
		<tr>
			<th colspan="3" data-export-label="Klarna for WooCommerce credentials">
				<?php /* translators: [merchant-facing]. */ ?>
				<h2><?php esc_html_e( 'Klarna for WooCommerce credentials', 'klarna-payments-for-woocommerce' ); ?><?php echo wp_kses_post( wc_help_tip( /* translators: [merchant-facing]. */ esc_html__( 'The countries that have a Klarna merchant ID configured.', 'klarna-payments-for-woocommerce' ) ) ); ?></h2>
			</th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $klarna_rows as $klarna_label => $klarna_countries ) : ?>
			<tr>
				<td data-export-label="<?php echo esc_attr( $klarna_label ); ?>"><?php echo esc_html( $klarna_label ); ?>:</td>
				<td class="help"></td>
				<td><?php echo esc_html( $klarna_countries ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
