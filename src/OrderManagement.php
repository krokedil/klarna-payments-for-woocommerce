<?php

namespace Krokedil\Klarna;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Krokedil\Klarna\OrderManagement\Settings;
use Krokedil\Klarna\OrderManagement\Request\Get\RequestGetOrder;
use Krokedil\Klarna\OrderManagement\Request\Post\RequestPostRefund;
use Krokedil\Klarna\OrderManagement\Request\Post\RequestPostCapture;
use Krokedil\Klarna\OrderManagement\Request\Patch\RequestPatchUpdate;
use Krokedil\Klarna\OrderManagement\Request\Post\RequestPostCancel;
use Krokedil\Klarna\OrderManagement\MetaBox;
use Krokedil\Klarna\OrderManagement\Ajax;
use Krokedil\Klarna\OrderManagement\OrderSupport;
use KrokedilKlarnaPaymentsDeps\Krokedil\Support\SystemReport;
use Krokedil\Klarna\OrderManagement\ReturnFee;
use Krokedil\Klarna\OrderManagement\RestOrderSync;

/**
 * Klarna Order Management class.
 *
 * The main class responsible for initializing the plugin.
 */
class OrderManagement {

	/**
	 * Klarna Order Management settings.
	 *
	 * @var Settings $settings
	 */
	public $settings;

	/**
	 * Klarna Order Management metabox.
	 *
	 * @var MetaBox $metabox
	 */
	public $metabox;

	/**
	 * Klarna Order Management AJAX handler.
	 *
	 * @var Ajax $ajax
	 */
	public $ajax;

	/**
	 * Klarna Order Management return fee handler.
	 *
	 * @var ReturnFee $return_fee
	 */
	public $return_fee;

	/**
	 * Support package order export, which renders the export button, handles its AJAX request and adds the Klarna order.
	 *
	 * @var OrderSupport $order_support
	 */
	public $order_support;

	/**
	 * Sends order line changes made through the WooCommerce REST API to Klarna.
	 *
	 * @var RestOrderSync $rest_order_sync
	 */
	public $rest_order_sync;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Init the plugin at plugins_loaded.
	 */
	public function init() {

		// If the standalone Klarna Order Management plugin is active, let it handle order management and ask the merchant to deactivate it.
		if ( class_exists( 'WC_Klarna_Order_Management' ) ) {
			add_action( 'admin_notices', array( $this, 'kom_plugin_active_notice' ) );
			return;
		}

		// If Klarna Order Management is an unavailable feature, do not include the rest of the plugin.
		$kp_unavailable_feature_ids = get_option( 'kp_unavailable_feature_ids', array() );
		if ( in_array( 'kom', $kp_unavailable_feature_ids, true ) ) {
			return;
		}

		$this->settings   = new Settings();
		$this->metabox    = new MetaBox( $this );
		$this->ajax       = new Ajax();
		$this->return_fee = new ReturnFee();

		$this->order_support   = new OrderSupport( $this );
		$this->rest_order_sync = new RestOrderSync( $this );

		// Add refunds support to Klarna for WooCommerce.
		add_action( 'wc_klarna_payments_supports', array( $this, 'add_gateway_support' ) );

		// Cancel order.
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_klarna_order' ) );

		// Capture an order when it reaches the configured capture trigger status.
		add_action( 'woocommerce_order_status_changed', array( $this, 'maybe_capture_klarna_order' ), 10, 4 );

		// Update an order.
		add_action( 'woocommerce_saved_order_items', array( $this, 'update_klarna_order_items' ), 10, 2 );

		// Refund an order.
		add_filter( 'wc_klarna_payments_process_refund', array( $this, 'refund_klarna_order' ), 10, 4 );

		// Pending orders.
		add_action(
			'wc_klarna_notification_listener',
			array(
				'\Krokedil\Klarna\OrderManagement\PendingOrders',
				'notification_listener',
			),
			10,
			2
		);

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
	}

	/**
	 * Tell the merchant to deactivate the standalone Klarna Order Management plugin.
	 *
	 * Order management is built into Klarna for WooCommerce since 4.3.0 and into Kustom Checkout since 2.19.0.
	 * If an older Kustom Checkout version is active, it still relies on the standalone plugin, so the merchant
	 * is asked to update Kustom Checkout before deactivating it.
	 *
	 * @return void
	 */
	public function kom_plugin_active_notice() {
		$kco_needs_update = defined( 'KCO_WC_VERSION' ) && version_compare( KCO_WC_VERSION, '2.19.0', '<' );
		?>
		<div class="notice notice-error">
			<?php /* translators: [merchant-facing]. */ ?>
			<p><strong><?php esc_html_e( 'The Klarna Order Management plugin is no longer needed and will be retired.', 'klarna-payments-for-woocommerce' ); ?></strong></p>
			<?php if ( $kco_needs_update ) : ?>
				<?php /* translators: [merchant-facing]. */ ?>
				<p><?php esc_html_e( 'Order management is built into Klarna for WooCommerce (version 4.3.0 and later) and Kustom Checkout (version 2.19.0 and later). Your version of Kustom Checkout still relies on the separate plugin. Update Kustom Checkout, then deactivate the Klarna Order Management plugin.', 'klarna-payments-for-woocommerce' ); ?></p>
			<?php else : ?>
				<?php /* translators: [merchant-facing]. */ ?>
				<p><?php esc_html_e( 'Order management is built into Klarna for WooCommerce (version 4.3.0 and later) and Kustom Checkout (version 2.19.0 and later). Please deactivate the Klarna Order Management plugin. It will no longer be maintained.', 'klarna-payments-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<p>
				<a href="https://docs.krokedil.com/klarna-for-woocommerce/setup-and-configuration/order-management/#important--please-read" target="_blank">
					<?php /* translators: [merchant-facing]. */ ?>
					<?php esc_html_e( 'Read more about this change here.', 'klarna-payments-for-woocommerce' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Register and enqueue scripts for the admin.
	 *
	 * @return void
	 */
	public function enqueue_admin() {
		$order_id = kp_get_the_ID();
		if ( empty( $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( empty( $order ) ) {
			return;
		}

		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return;
		}

		$params = array(
			'ajax_url'                                => admin_url( 'admin-ajax.php' ),
			/* translators: [merchant-facing]. */
			'with_return_fee_text'                    => __( 'minus a return fee of', 'klarna-payments-for-woocommerce' ),
			/* translators: [merchant-facing]. */
			'refund_amount_less_than_return_fee_text' => __( 'Refund amount is less than the return fee.', 'klarna-payments-for-woocommerce' ),
		);

		if ( isset( $this->metabox ) ) {
			$params = array_merge(
				$params,
				array(
					'ajax'    => array(
						'setOrderSync' => array(
							'url'    => admin_url( 'admin-ajax.php' ),
							'action' => 'woocommerce_kom_wc_set_order_sync',
							'nonce'  => wp_create_nonce( 'kom_wc_set_order_sync' ),
						),
					),
					'orderId' => $order_id,
				)
			);
		}
		wp_enqueue_style( 'kom-admin-style', plugin_dir_url( __FILE__ ) . 'OrderManagement/assets/css/klarna-order-management.css', array(), WC_KLARNA_PAYMENTS_VERSION );
		wp_register_script(
			'kom-admin-js',
			plugin_dir_url( __FILE__ ) . 'OrderManagement/assets/js/klarna-order-management.js',
			array( 'jquery' ),
			WC_KLARNA_PAYMENTS_VERSION,
			true
		);

		wp_localize_script(
			'kom-admin-js',
			'komAdminParams',
			$params
		);

		wp_enqueue_script( 'kom-admin-js' );
	}

	/**
	 * Add refunds support to Klarna Payments gateway.
	 *
	 * @param array $features Supported features.
	 *
	 * @return array $features Supported features.
	 */
	public function add_gateway_support( $features ) {
		$features[] = 'refunds';

		return $features;
	}

	/**
	 * Cancels a Klarna order.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $action If this was triggered through an action or not.
	 *
	 * @return bool|\WP_Error Returns bool true if cancellation was successful or a \WP_Error object if not.
	 */
	public function cancel_klarna_order( $order_id, $action = false ) {

		$options = $this->settings->get_settings( $order_id );
		if ( ! isset( $options['kom_auto_cancel'] ) || 'yes' === $options['kom_auto_cancel'] || $action ) {
			$order = wc_get_order( $order_id );

			// If the order was not paid using Klarna Payments, bail.
			if ( 'klarna_payments' !== $order->get_payment_method() ) {
				return new \WP_Error( 'not_klarna_order', 'Order does not have klarna_payments payment method.' );
			}

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

			// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			// Don't do this if the order is being rejected in pending flow.
			if ( $order->get_meta( '_wc_klarna_pending_to_cancelled', true ) ) {
				return new \WP_Error( 'rejected_in_pending_flow', 'Order is being rejected in pending flow.' );
			}

			// Retrieve Klarna order first.
			$klarna_order = $this->retrieve_klarna_order( $order_id );

			if ( is_wp_error( $klarna_order ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: [merchant-facing]. %s: Error message. */
						__( 'Klarna order could not be cancelled due to an error: %s', 'klarna-payments-for-woocommerce' ),
						$klarna_order->get_error_message()
					)
				);
				$order->save();

				return new \WP_Error( 'object_error', 'Klarna order object is of type \WP_Error.', $klarna_order );
			}

			// Captured, part-captured and cancelled orders cannot be cancelled.
			if ( in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
				$order->add_order_note( 'The Klarna order cannot be cancelled due to it already being captured.' );
				$order->save();
				return new \WP_Error( 'already_captured', 'Klarna order is captured and must be refunded.' );
			} elseif ( 'CANCELLED' === $klarna_order->status ) {
				$order->add_order_note( 'Klarna order has already been cancelled.' );
				$order->save();
				return new \WP_Error( 'already_cancelled', 'Klarna order is already cancelled.' );
			} else {
				$request  = new RequestPostCancel( $this, array( 'order_id' => $order_id ) );
				$response = $this->report()->request( $request->request() );

				if ( ! is_wp_error( $response ) ) {
					$order->add_order_note( 'Klarna order cancelled.' );
					$order->update_meta_data( '_wc_klarna_cancelled', 'yes' );
					if ( $order->save() ) {
						return true;
					} else {
						return new \WP_Error( 'save_error', 'Could not save WooCommerce order object.' );
					}
				} else {
					$order->add_order_note( 'Could not cancel Klarna order. ' . $response->get_error_message() . '.' );
					$order->save();
					return new \WP_Error( 'unknown_error', 'Response object is of type \WP_Error.', $response );
				}
			}
		}

		return true;
	}

	/**
	 * Updates Klarna order items.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $items Order items.
	 * @param bool  $action If this was triggered by an action.
	 * @param bool  $any_status Whether to skip the allowed order status check, as for REST API changes.
	 *
	 * @return \WP_Error|null Returns true if updating was successful or a \WP_Error object if not.
	 */
	public function update_klarna_order_items( $order_id, $items, $action = false, $any_status = false ) {
		$options = $this->settings->get_settings( $order_id );
		$order   = wc_get_order( $order_id );

		// If the order was not paid using Klarna Payments, bail.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return;
		}

		// Are we on the subscription page?
		if ( 'shop_subscription' === $order->get_type() ) {
			$token_key = \KP_Subscription::RECURRING_TOKEN;

			// Did the customer update the subscription's recurring token?
			$recurring_token = wc_get_var( $items[ $token_key ] );
			$existing_token  = $order->get_meta( $token_key );
			if ( ! empty( $recurring_token ) && $existing_token !== $recurring_token ) {
				$order->update_meta_data( $token_key, $recurring_token );
				$order->add_order_note(
					sprintf(
					/* translators: [merchant-facing]. 1: User name, 2: Existing token, 3: New token. */
						__( '%1$s updated the subscription recurring token from "%2$s" to "%3$s".', 'klarna-payments-for-woocommerce' ),
						ucfirst( wp_get_current_user()->display_name ),
						$existing_token,
						$recurring_token
					)
				);
				$order->save();

				// If the recurring token was changed, we can assume the merchant didn't update the subscription as that would require a recurring token which as has now been modified, but not yet saved.
				return true;
			}
		}

		if ( ! isset( $options['kom_auto_update'] ) || 'yes' === $options['kom_auto_update'] || $action ) {

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

			// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			// Changes are only possible if order is an allowed order status, except through the REST API.
			if ( ! $any_status && ! in_array( $order->get_status(), $this->get_allowed_update_statuses(), true ) ) {
				return new \WP_Error( 'not_allowed_status', 'Order is not in allowed status.' );
			}

			// Retrieve Klarna order first.
			$klarna_order = $this->retrieve_klarna_order( $order_id );
			if ( is_wp_error( $klarna_order ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: [merchant-facing]. %s: Error message. */
						__( 'Klarna order could not be updated due to an error: %s', 'klarna-payments-for-woocommerce' ),
						$klarna_order->get_error_message()
					)
				);
				$order->save();

				return new \WP_Error( 'object_error', 'Klarna order object is of type \WP_Error.', $klarna_order );
			}

			if ( in_array( $klarna_order->status, array( 'CANCELLED', 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: [merchant-facing]. %s: Klarna order status, such as CAPTURED. */
						__( 'Klarna order lines were not updated because the Klarna order status is %s.', 'klarna-payments-for-woocommerce' ),
						$klarna_order->status
					)
				);
				$order->save();

				return new \WP_Error( 'klarna_order_not_editable', sprintf( 'Klarna order status is %s.', $klarna_order->status ) );
			}

			$request  = new RequestPatchUpdate(
				$this,
				array(
					'request'      => 'update_order_lines',
					'order_id'     => $order_id,
					'klarna_order' => $klarna_order,
				)
			);
			$response = $this->report()->request( $request->request() );
			if ( ! is_wp_error( $response ) ) {
				$order->add_order_note( 'Klarna order updated.' );
				$order->save();
			} else {
				$reason = $response->get_error_message();
				if ( ! empty( $reason ) ) {
					/* translators: [merchant-facing]. %s: error message from Klarna. */
					$order_note = sprintf( __( 'Could not update Klarna order lines: %s.', 'klarna-payments-for-woocommerce' ), $reason );
				} else {
					/* translators: [merchant-facing]. */
					$order_note = __( 'Could not update Klarna order lines. An unknown error occurred.', 'klarna-payments-for-woocommerce' );
				}

				$order->add_order_note( $order_note );
				$order->save();
				return new \WP_Error( 'unknown_error', 'Response object is of type \WP_Error.', $response );
			}
		}

		return true;
	}

	/**
	 * The WooCommerce order statuses in which the Klarna order lines may be changed.
	 *
	 * @return string[]
	 */
	public function get_allowed_update_statuses() {
		/**
		 * Filters the WooCommerce order statuses for which Klarna order updates are allowed.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#modify-the-order-statuses-that-allow-klarna-order-updates
		 * @param string[] $statuses The allowed order statuses. Default array( 'on-hold' ).
		 */
		return apply_filters( 'kom_allowed_update_statuses', array( 'on-hold' ) );
	}

	/**
	 * Captures a Klarna order if the order just transitioned to the configured capture trigger status.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $status_from Previous order status.
	 * @param string    $status_to New order status.
	 * @param \WC_Order $order The WooCommerce order object.
	 *
	 * @return void
	 */
	public function maybe_capture_klarna_order( $order_id, $status_from, $status_to, $order ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Kept to match the woocommerce_order_status_changed hook.
		$options        = $this->settings->get_settings( $order_id );
		$capture_status = ! empty( $options['kom_capture_status'] ) ? $options['kom_capture_status'] : 'completed';

		if ( $status_to === $capture_status ) {
			$this->capture_klarna_order( $order_id );
		}
	}

	/**
	 * Captures a Klarna order.
	 *
	 * @param int  $order_id Order ID.
	 * @param bool $action If this was triggered by an action.
	 *
	 * @return bool|null|\WP_Error Returns bool true if capture was successful or a \WP_Error object if not.
	 */
	public function capture_klarna_order( $order_id, $action = false ) {
		$options = $this->settings->get_settings( $order_id );
		$order   = wc_get_order( $order_id );

		// If the order was not paid using Klarna Payments, bail.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return;
		}

		if ( ! isset( $options['kom_auto_capture'] ) || 'yes' === $options['kom_auto_capture'] || $action ) {

			// The merchant has disconnected the order from the order manager.
			if ( $order->get_meta( '_kom_disconnect' ) ) {
				$order->add_order_note( __( 'Klarna capture request was not sent because order management is disabled for this order.', 'klarna-payments-for-woocommerce' ) );
				$order->save();
				return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
			}

				// Check if the order has been paid.
			if ( empty( $order->get_date_paid() ) ) {
				return new \WP_Error( 'not_paid', 'Order has not been paid.' );
			}

			// Do nothing if Klarna order was already captured.
			if ( $order->get_meta( '_wc_klarna_capture_id', true ) ) {
				$order->add_order_note( 'Klarna order has already been captured.' );
				$order->save();

				return new \WP_Error( 'already_captured', 'Order has already been captured.' );
			}
			// Do nothing if we don't have Klarna order ID.
			if ( ! $order->get_meta( '_wc_klarna_order_id', true ) && ! $order->get_transaction_id() ) {
				$order->update_status( 'on-hold', 'Klarna order ID is missing, Klarna order could not be captured at this time.' );
				return new \WP_Error( 'klarna_id_missing', 'Klarna order id is missing for order.' );
			}
			// Retrieve Klarna order.
			$klarna_order = $this->retrieve_klarna_order( $order_id );

			if ( is_wp_error( $klarna_order ) ) {
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: [merchant-facing]. %s: Error message. */
						__( 'Klarna order could not be captured due to an error: %s', 'klarna-payments-for-woocommerce' ),
						$klarna_order->get_error_message()
					)
				);
				return new \WP_Error( 'object_error', 'Klarna order object is of type \WP_Error.', $klarna_order );
			}
			// Check if order is pending review.
			if ( 'PENDING' === $klarna_order->fraud_status ) {
				$order->update_status( 'on-hold', 'Klarna order is pending review and could not be captured at this time.' );
				return new \WP_Error( 'pending_fraud_review', 'Order is pending fraud review and cannot be captured.' );
			}
			// Check if Klarna order has already been captured.
			if ( in_array( $klarna_order->status, array( 'CAPTURED' ), true ) ) {
				$order->add_order_note( 'Klarna order has already been captured on ' . $klarna_order->captures[0]->captured_at );
				$order->update_meta_data( '_wc_klarna_capture_id', $klarna_order->captures[0]->capture_id );
				$order->save();
				return new \WP_Error( 'already_captured', 'Order has already been captured.' );
			}
			// Check if Klarna order has already been canceled.
			if ( 'CANCELLED' === $klarna_order->status ) {
				$order->add_order_note( 'Klarna order failed to capture, the order has already been canceled' );
				$order->save();

				return new \WP_Error( 'klarna_order_cancelled', 'Order is cancelled. Capture failed.' );
			}
			// Only send capture request if Klarna order fraud status is accepted.
			if ( 'ACCEPTED' !== $klarna_order->fraud_status ) {
				$order->add_order_note( 'Klarna order could not be captured at this time.' );
				$order->save();

				return new \WP_Error( 'pending_fraud_review', 'Order is pending fraud review and cannot be captured.' );
			} else {
				$request  = new RequestPostCapture(
					$this,
					array(
						'request'      => 'capture',
						'order_id'     => $order_id,
						'klarna_order' => $klarna_order,
					)
				);
				$response = $this->report()->request( $request->request() );

				if ( ! is_wp_error( $response ) ) {
					/**
					 * A capture answers with the ID from its capture-id header.
					 *
					 * @var string $capture_id
					 */
					$capture_id = $response;

					// Record the capture before the note's status lookup, which can be slow.
					$order->update_meta_data( '_wc_klarna_capture_id', $capture_id );
					$order->save();
					$order->add_order_note( $this->get_capture_note( $order, $request->get_captured_amount(), $capture_id ) );
					return true;
				}

				/* The suggested approach by Klarna is to try again after some time. If that still fails, the merchant should inform the customer, and ask them to either "create a new subscription or add funds to their payment method if they wish to continue." */
				$klarna_error_code = $response->get_error_data()['error_code'] ?? '';

				if ( 'PAYMENT_METHOD_FAILED' === $klarna_error_code ) {
					/* translators: [merchant-facing]. */
					$order->update_status( 'on-hold', __( 'Klarna could not charge the customer. Please try again later. If that still fails, the customer may have to create a new subscription or add funds to their payment method if they wish to continue.', 'klarna-payments-for-woocommerce' ) );
					return new \WP_Error( 'capture_failed', 'Capture failed. Please try again later.' );
				} else {
					$error_message = trim( $response->get_error_message() );
					$error_message = '.' === substr( $error_message, -1 ) ? $error_message : "{$error_message}.";

					if ( 'CAPTURE_NOT_ALLOWED' === $klarna_error_code ) {
						// Klarna amounts are in minor units, so keep both decimals whatever the store displays.
						$remaining = wc_price(
							$klarna_order->remaining_authorized_amount / 100,
							array(
								'currency' => $klarna_order->purchase_currency,
								'decimals' => 2,
							)
						);
						/* translators: [merchant-facing]. %s: Remaining authorized amount, formatted as a price. */
						$error_message .= ' ' . sprintf( __( 'Remaining authorized amount: %s.', 'klarna-payments-for-woocommerce' ), $remaining );
					}

					/* translators: [merchant-facing]. %s: Error message from Klarna. */
					$order->update_status( 'on-hold', sprintf( __( 'Could not capture Klarna order. %s', 'klarna-payments-for-woocommerce' ), $error_message ) );
					return new \WP_Error( 'capture_failed', 'Capture failed.', $error_message );
				}

				if ( $order->save() ) {
					return true;
				} else {
					return new \WP_Error( 'save_error', 'Could not save WooCommerce order object.' );
				}
			}
		} else {
			$order->add_order_note( __( 'Klarna capture request was not sent because order management is disabled for capture.', 'klarna-payments-for-woocommerce' ) );
			$order->save();
		}
	}

	/**
	 * Build the order note for a successful capture.
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 * @param int|null  $captured_amount The captured amount sent to Klarna, in minor units.
	 * @param string    $capture_id The Klarna capture ID.
	 *
	 * @return string
	 */
	private function get_capture_note( $order, $captured_amount, $capture_id ) {
		// Klarna amounts are in minor units, so keep both decimals whatever the store displays.
		$price_args  = array(
			'currency' => $order->get_currency(),
			'decimals' => 2,
		);
		$order_total = (int) round( (float) $order->get_total() * 100 );

		if ( null === $captured_amount || $order_total === $captured_amount ) {
			$note = sprintf(
				/* translators: [merchant-facing]. 1: Captured amount, formatted as a price. 2: Klarna capture ID. */
				__( 'Klarna order captured. Captured amount: %1$s. Capture ID: %2$s.', 'klarna-payments-for-woocommerce' ),
				wc_price( $order_total / 100, $price_args ),
				$capture_id
			);
		} else {
			$note = sprintf(
				/* translators: [merchant-facing]. 1: Captured amount, formatted as a price. 2: Order total, formatted as a price. 3: Klarna capture ID. */
				__( 'Klarna order captured. Captured amount: %1$s (order total: %2$s). Capture ID: %3$s.', 'klarna-payments-for-woocommerce' ),
				wc_price( $captured_amount / 100, $price_args ),
				wc_price( $order_total / 100, $price_args ),
				$capture_id
			);
		}

		// Ask Klarna rather than infer it, so captures made elsewhere are counted too.
		$klarna_order = $this->retrieve_klarna_order( $order->get_id() );

		if ( is_wp_error( $klarna_order ) || ! isset( $klarna_order->remaining_authorized_amount ) ) {
			/* translators: [merchant-facing]. */
			return $note . ' ' . __( 'The capture status of the Klarna order could not be checked.', 'klarna-payments-for-woocommerce' );
		}

		$remaining = (int) $klarna_order->remaining_authorized_amount;

		if ( 0 >= $remaining ) {
			/* translators: [merchant-facing]. */
			return $note . ' ' . __( 'The Klarna order is fully captured.', 'klarna-payments-for-woocommerce' );
		}

		return $note . ' ' . sprintf(
			/* translators: [merchant-facing]. %s: Remaining authorized amount, formatted as a price. */
			__( 'The Klarna order is not fully captured. Remaining authorized amount: %s.', 'klarna-payments-for-woocommerce' ),
			wc_price( $remaining / 100, $price_args )
		);
	}

	/**
	 * Refund a Klarna order.
	 *
	 * @param bool        $result Refund attempt result.
	 * @param int         $order_id WooCommerce order ID.
	 * @param null|string $amount Refund amount, full order amount if null.
	 * @param string      $reason Refund reason.
	 *
	 * @return bool|null|\WP_Error Returns bool true if refund was successful or a \WP_Error object if not.
	 */
	public function refund_klarna_order( $result, $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		// If the order was not paid using Klarna Payments, return the original result.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return $result;
		}

		// The merchant has disconnected the order from the order manager.
		if ( $order->get_meta( '_kom_disconnect' ) ) {
			return new \WP_Error( 'order_sync_off', 'Order management is disabled' );
		}

		// Not going to do this for non-Klarna orders.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return new \WP_Error( 'not_klarna_order', 'Order does not have klarna_payments payment method.' );
		}

		// Do nothing if Klarna order is not captured.
		if ( ! $order->get_meta( '_wc_klarna_capture_id', true ) ) {
			/* translators: [merchant-facing]. */
			$order->add_order_note( __( 'Klarna order has not been captured and cannot be refunded.', 'klarna-payments-for-woocommerce' ) );
			$order->save();

			return new \WP_Error( 'not_captured', 'Order has not been captured and cannot be refunded.' );
		}

		// Retrieve Klarna order first.
		$klarna_order = $this->retrieve_klarna_order( $order_id );

		if ( is_wp_error( $klarna_order ) ) {
			/* translators: [merchant-facing]. %s Klarna error message. */
			$order->add_order_note( \sprintf( __( 'Could not refund Klarna order. %s.', 'klarna-payments-for-woocommerce' ), $klarna_order->get_error_message() ) );
			$order->save();

			return new \WP_Error( 'object_error', 'Klarna order object is of type \WP_Error.', $klarna_order );
		}

		// We've checked for the metadata `_wc_klarna_capture_id`, now we check for the Klarna status.
		if ( ! in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED' ), true ) ) {
			/* translators: [merchant-facing]. */
			$order->add_order_note( __( 'Klarna order has not been captured and cannot be refunded.', 'klarna-payments-for-woocommerce' ) );
			$order->save();

			return new \WP_Error( 'not_captured', 'Order has not been captured and cannot be refunded.' );
		}

		// Get the refund order ID.
		$refund_order_id = $order->get_refunds()[0]->get_id();
		$refund_order    = wc_get_order( $refund_order_id );

		// Check that the refund order is valid.
		if ( ! $refund_order ) {
			/* translators: [merchant-facing]. */
			$order->add_order_note( __( 'Could not retrieve the refund order.', 'klarna-payments-for-woocommerce' ) );
			$order->save();
			return new \WP_Error( 'invalid_refund_order', 'Refund order is not valid.' );
		}

		$request_args = array(
			'order_id'      => $order_id,
			'refund_amount' => $amount,
			'refund_reason' => $reason,
			'refund_id'     => $refund_order_id,
		);

		$return_fee = $this->get_return_fee_from_post();
		if ( ! empty( $return_fee['amount'] ) && 0 < floatval( $return_fee['amount'] ) ) {
			$request_args['return_fee'] = $return_fee;
		}

		$request = new RequestPostRefund(
			$this,
			$request_args
		);

		$response = $request->request();
		if ( is_wp_error( $response ) ) {
			/* translators: [merchant-facing]. %s Klarna error message. */
			$order->add_order_note( \sprintf( __( 'Could not refund Klarna order. %s.', 'klarna-payments-for-woocommerce' ), $response->get_error_message() ) );
			$order->save();

			return new \WP_Error( 'refund_failed', 'Refund failed.', $response->get_error_message() );
		}

		/**
		 * Filters the return fees applied to a Klarna refund, used to build the refund order note.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#inspect-the-return-fees-applied-to-a-klarna-refund
		 * @param array $applied_return_fees The applied return fees, with 'amount' and 'tax_amount' keys.
		 */
		$applied_return_fees = apply_filters( 'klarna_applied_return_fees', array() );

		/* translators: [merchant-facing]. refund amount, refund id. */
		$text = __( 'Processing a refund of %1$s with Klarna', 'klarna-payments-for-woocommerce' );
		if ( ! empty( \floatval( $applied_return_fees['amount'] ?? 0 ) ) ) {
			$total_return_fee_amount     = $applied_return_fees['amount'] ?? 0;
			$total_return_fee_tax_amount = $applied_return_fees['tax_amount'] ?? 0;
			$total_return_fees           = $total_return_fee_amount + $total_return_fee_tax_amount;
			$original_amount             = wc_price( $amount + $total_return_fees, array( 'currency' => $order->get_currency() ) );

			$formatted_total_return_fees = wc_price( $total_return_fees, array( 'currency' => $order->get_currency() ) );

			/* translators: [merchant-facing]. 1: original amount, 2: return fee amount. */
			$extra_text = \sprintf( __( ' (original amount of %1$s - return fee of %2$s)', 'klarna-payments-for-woocommerce' ), $original_amount, $formatted_total_return_fees );
			$text      .= $extra_text;
		}

		$formatted_text = \sprintf( $text, wc_price( $amount, array( 'currency' => $order->get_currency() ) ) );
		$order->add_order_note( "$formatted_text." );

		return true;
	}

	/**
	 * Retrieve a Klarna order.
	 *
	 * @param int $order_id WooCommerce order ID.
	 *
	 * @return object $klarna_order Klarna Order.
	 */
	public function retrieve_klarna_order( $order_id ) {
		$request      = new RequestGetOrder(
			$this,
			array(
				'order_id' => $order_id,
			)
		);
		$klarna_order = $request->request();

		return $klarna_order;
	}

	/**
	 * Get the return fee from the posted data.
	 *
	 * @return array
	 */
	public static function get_return_fee_from_post() {
		$return_fee = array(
			'amount'      => 0,
			'tax_amount'  => 0,
			'tax_rate_id' => 0,
		);

		$line_item_totals_json     = filter_input( INPUT_POST, 'line_item_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$line_item_tax_totals_json = filter_input( INPUT_POST, 'line_item_tax_totals', FILTER_SANITIZE_FULL_SPECIAL_CHARS );

		$line_item_totals     = json_decode( htmlspecialchars_decode( $line_item_totals_json, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ), true ) ?? array();
		$line_item_tax_totals = json_decode( htmlspecialchars_decode( $line_item_tax_totals_json, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 ), true ) ?? array();

		foreach ( $line_item_totals as $key => $total ) {
			if ( 'klarna_return_fee' === $key ) {
				$return_fee['amount'] = str_replace( ',', '.', $total );
			}
		}

		foreach ( $line_item_tax_totals as $key => $tax_line ) {
			if ( 'klarna_return_fee' === $key ) {
				// Get the rate id from the tax by the first key in the line.
				$tax_rate_id               = array_keys( $tax_line )[0];
				$return_fee['tax_rate_id'] = $tax_rate_id;
				$return_fee['tax_amount']  = str_replace( ',', '.', $tax_line[ $tax_rate_id ] );
			}
		}

		return $return_fee;
	}

	/**
	 * System report. The plugin's single instance, which already covers the KOM settings.
	 *
	 * @return SystemReport
	 */
	public function report() {
		return KP_WC()->report();
	}
}
