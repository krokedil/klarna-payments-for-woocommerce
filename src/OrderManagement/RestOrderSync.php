<?php
namespace Krokedil\Klarna\OrderManagement;

use Krokedil\Klarna\OrderManagement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends order line changes made through the WooCommerce REST API to Klarna.
 */
class RestOrderSync {
	/**
	 * Request fields that change the order lines, and so the Klarna order amount.
	 */
	const LINE_FIELDS = array( 'line_items', 'shipping_lines', 'fee_lines', 'coupon_lines' );

	/**
	 * The order management instance.
	 *
	 * @var OrderManagement
	 */
	private $order_management;

	/**
	 * Sync results for the current request, keyed by order ID, waiting to be added to the response.
	 *
	 * @var array<int, true|\WP_Error>
	 */
	private $results = array();

	/**
	 * Class constructor.
	 *
	 * @param OrderManagement $order_management The order management instance.
	 */
	public function __construct( $order_management ) {
		$this->order_management = $order_management;

		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'validate_line_changes' ), 10, 3 );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( $this, 'sync_line_changes' ), 10, 3 );
		add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'add_sync_header' ), 10, 2 );
	}

	/**
	 * Rejects line changes the Klarna order cannot take, before WooCommerce saves anything.
	 *
	 * @param \WC_Data|\WP_Error $order The order with the request applied, not yet saved.
	 * @param \WP_REST_Request   $request The REST request.
	 * @param bool               $creating Whether the order is being created.
	 *
	 * @return \WC_Data|\WP_Error The order, or an error that stops the request.
	 */
	public function validate_line_changes( $order, $request, $creating ) {
		if ( $creating || ! $order instanceof \WC_Order || ! $this->changes_lines( $request ) || ! $this->is_synced( $order ) ) {
			return $order;
		}

		if ( $order->get_meta( '_wc_klarna_capture_id' ) ) {
			return new \WP_Error(
				'klarna_order_already_captured',
				/* translators: [developer-facing]. */
				__( 'The order lines cannot be changed because the Klarna order has already been captured.', 'klarna-payments-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$status           = ! empty( $request['status'] ) ? preg_replace( '/^wc-/', '', $request['status'] ) : $order->get_status();
		$allowed_statuses = $this->order_management->get_allowed_update_statuses();
		if ( ! in_array( $status, $allowed_statuses, true ) ) {
			return new \WP_Error(
				'klarna_order_not_editable_status',
				sprintf(
					/* translators: [developer-facing]. 1: Order status, 2: Comma-separated list of allowed order statuses. */
					__( 'The order lines cannot be changed while the order status is "%1$s". Klarna order lines can only be changed in these statuses: %2$s.', 'klarna-payments-for-woocommerce' ),
					$status,
					implode( ', ', $allowed_statuses )
				),
				array( 'status' => 400 )
			);
		}

		return $this->validate_klarna_order_status( $order );
	}

	/**
	 * Checks the Klarna order itself, which may have been captured or cancelled outside WooCommerce.
	 *
	 * @param \WC_Order $order The order with the request applied, not yet saved.
	 *
	 * @return \WC_Order|\WP_Error The order, or an error that stops the request.
	 */
	private function validate_klarna_order_status( $order ) {
		$klarna_order = $this->order_management->retrieve_klarna_order( $order->get_id() );
		if ( is_wp_error( $klarna_order ) || ! isset( $klarna_order->status ) ) {
			return $order;
		}

		if ( in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
			return new \WP_Error(
				'klarna_order_already_captured',
				/* translators: [developer-facing]. */
				__( 'The order lines cannot be changed because the Klarna order has already been captured.', 'klarna-payments-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		if ( 'CANCELLED' === $klarna_order->status ) {
			return new \WP_Error(
				'klarna_order_cancelled',
				/* translators: [developer-facing]. */
				__( 'The order lines cannot be changed because the Klarna order has been cancelled.', 'klarna-payments-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		return $order;
	}

	/**
	 * Updates the Klarna order once WooCommerce has saved the line changes.
	 *
	 * @param \WC_Data         $order The saved order.
	 * @param \WP_REST_Request $request The REST request.
	 * @param bool             $creating Whether the order was created.
	 *
	 * @return void
	 */
	public function sync_line_changes( $order, $request, $creating ) {
		if ( $creating || ! $order instanceof \WC_Order || ! $this->changes_lines( $request ) || ! $this->is_synced( $order ) ) {
			return;
		}

		$result = $this->order_management->update_klarna_order_items( $order->get_id(), array() );

		$this->results[ $order->get_id() ] = is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Tells the REST client whether the Klarna order was updated. The WooCommerce change is saved either way.
	 *
	 * @param \WP_REST_Response $response The REST response.
	 * @param \WC_Data          $order The order.
	 *
	 * @return \WP_REST_Response
	 */
	public function add_sync_header( $response, $order ) {
		$order_id = $order instanceof \WC_Data ? $order->get_id() : 0;
		if ( ! isset( $this->results[ $order_id ] ) || ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$result = $this->results[ $order_id ];
		unset( $this->results[ $order_id ] );

		if ( true === $result ) {
			$response->header( 'X-Klarna-Order-Sync', 'updated' );
			return $response;
		}

		$response->header( 'X-Klarna-Order-Sync', 'failed' );
		$response->header( 'X-Klarna-Order-Sync-Error', $this->reason_for( $result ) );

		return $response;
	}

	/**
	 * Whether the request changes the order lines.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return bool
	 */
	private function changes_lines( $request ) {
		foreach ( self::LINE_FIELDS as $field ) {
			if ( isset( $request[ $field ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether line changes on the order are sent to Klarna at all.
	 *
	 * @param \WC_Order $order The order.
	 *
	 * @return bool
	 */
	private function is_synced( $order ) {
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return false;
		}

		$options = $this->order_management->settings->get_settings( $order->get_id() );
		if ( isset( $options['kom_auto_update'] ) && 'yes' !== $options['kom_auto_update'] ) {
			return false;
		}

		return ! $order->get_meta( '_kom_disconnect' ) && ! empty( $order->get_date_paid() );
	}

	/**
	 * The reason Klarna gave for a failed update, on one line so it fits in a header.
	 *
	 * @param \WP_Error $error The error from the update.
	 *
	 * @return string
	 */
	private function reason_for( $error ) {
		$inner  = $error->get_error_data();
		$reason = is_wp_error( $inner ) && '' !== $inner->get_error_message() ? $inner->get_error_message() : $error->get_error_message();

		return sanitize_text_field( $reason );
	}
}
