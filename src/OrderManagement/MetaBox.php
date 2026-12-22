<?php
namespace Krokedil\Klarna\OrderManagement;

use KrokedilKlarnaPaymentsDeps\Krokedil\WooCommerce\OrderMetabox;
use Krokedil\Klarna\OrderManagement;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * MetaBox class.
 *
 * Handles the meta box for KOM
 */
class MetaBox extends OrderMetabox {
	/**
	 * Klarna Order Management instance.
	 *
	 * @var OrderManagement
	 */
	protected $order_management;

	/**
	 * Whether the export order button has been printed in the current render.
	 *
	 * @var bool
	 */
	private $export_button_printed = false;

	/**
	 * Class constructor.
	 *
	 * @param OrderManagement $order_management Klarna Order Management instance.
	 */
	public function __construct( $order_management ) {
		$this->order_management = $order_management;
		parent::__construct( 'klarna-om', 'Klarna Order Management', 'klarna_payments' );

		add_action( 'add_meta_boxes', array( $this, 'kom_meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'process_kom_actions' ), 45, 2 );

		add_filter( 'kom_meta_environment', array( $this, 'filter_environment' ), 10, 1 );

		add_action( 'kom_meta_action_options', array( $this, 'output_option_capture' ), 10, 3 );
		add_action( 'kom_meta_action_options', array( $this, 'output_option_cancel' ), 20, 3 );
		add_action( 'kom_meta_action_options', array( $this, 'output_option_sync' ), 30, 3 );

		add_action( 'kom_meta_action_tips', array( $this, 'output_tip_capture' ), 10, 3 );
		add_action( 'kom_meta_action_tips', array( $this, 'output_tip_cancel' ), 20, 3 );
		add_action( 'kom_meta_action_tips', array( $this, 'output_tip_sync' ), 30, 3 );

		$this->scripts[] = 'kom-admin-js';
	}

	/**
	 * Render the metabox.
	 *
	 * @param \WP_Post|\WC_Order $post The post object or a WC Order for later versions of WooCommerce.
	 *
	 * @return void
	 */
	public function render_metabox( $post ) {
		$this->export_button_printed = false;
		?>
		<div class="krokedil_wc__metabox">
			<?php
			$this->metabox_content( $post );

			// The standard content prints the button under Scheduled actions, every other state gets it here.
			if ( ! $this->export_button_printed ) {
				$this->output_export_order_button();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Output the button for exporting the order for support.
	 *
	 * @return void
	 */
	protected function output_export_order_button() {
		$order = wc_get_order( kp_get_the_ID() );

		if ( empty( $order ) ) {
			return;
		}

		$this->order_management->order_support->add_export_order_button( $order );
		$this->export_button_printed = true;
	}

	/**
	 * Adds meta box to the side of a Klarna order.
	 *
	 * @param string $post_type The WordPress post type.
	 * @return void
	 */
	public function kom_meta_box( $post_type ) {
		if ( in_array( $post_type, array( 'woocommerce_page_wc-orders', 'shop_order' ), true ) ) {
			$order_id = kp_get_the_ID();
			$order    = wc_get_order( $order_id );

			if ( empty( $order ) ) {
				return;
			}

			// If the order was not paid using Klarna Payments, bail.
			if ( 'klarna_payments' !== $order->get_payment_method() ) {
				return;
			}

			add_meta_box(
				$this->id,
				$this->title,
				array( $this, 'render_metabox' ),
				$post_type,
				'side',
				'core'
			);
		}
	}

	/**
	 * Render the metabox content.
	 *
	 * @param \WP_Post $post The WordPress post.
	 *
	 * @return void
	 */
	public function metabox_content( $post ) {
		$order_id = kp_get_the_ID();
		$order    = wc_get_order( $order_id );

		if ( empty( $order ) ) {
			return;
		}

		// If the order was not paid using Klarna Payments, bail.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return;
		}

		// Check if the order has been paid.
		if ( empty( $order->get_date_paid() ) && ! in_array( $order->get_status(), array( 'on-hold' ), true ) ) {
			/* translators: [merchant-facing]. */
			$this->print_error_content( __( 'The payment has not been finalized with Klarna.', 'klarna-payments-for-woocommerce' ) );
			return;
		}
		// False if automatic settings are enabled, true if not. If true then show the option.
		if ( ! empty( $order->get_transaction_id() ) || ! empty( $order->get_meta( '_wc_klarna_order_id', true ) ) ) {

			$klarna_order = $this->order_management->retrieve_klarna_order( $order_id );

			if ( is_wp_error( $klarna_order ) ) {
				/* translators: [merchant-facing]. */
				$this->print_error_content( __( 'Failed to retrieve the order from Klarna.', 'klarna-payments-for-woocommerce' ) );
				return;
			}

			$this->print_standard_content( $klarna_order );
		}
	}

	/**
	 * Prints the standard content for the OM Metabox
	 *
	 * @param object $klarna_order The Klarna order object.
	 * @return void
	 */
	public function print_standard_content( $klarna_order ) {
		$order_id = kp_get_the_ID();
		$order    = wc_get_order( $order_id );

		if ( empty( $order ) ) {
			return;
		}

		// If the order was not paid using Klarna Payments, bail.
		if ( 'klarna_payments' !== $order->get_payment_method() ) {
			return;
		}

		$session_id         = $order->get_meta( '_kp_session_id' );
		$environment        = ! empty( $order->get_meta( '_wc_klarna_environment' ) ) ? $order->get_meta( '_wc_klarna_environment' ) : '';
		$klarna_status      = $klarna_order->status ?? '';
		$method_description = $klarna_order->initial_payment_method->description ?? '';

		self::output_info(
			/* translators: [merchant-facing]. */
			__( 'Klarna Environment', 'klarna-payments-for-woocommerce' ),
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the Klarna environment shown in the order metabox.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-environment-label-in-the-kom-metabox
			 * @param string $environment The Klarna environment, either 'test' or 'live'.
			 */
			apply_filters( 'kom_meta_environment', $environment )
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);

		self::output_info(
			/* translators: [merchant-facing]. */
			__( 'Klarna order status', 'klarna-payments-for-woocommerce' ),
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the Klarna order status shown in the order metabox.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-order-status-label-in-the-kom-metabox
			 * @param string $klarna_status The status of the Klarna order.
			 */
			apply_filters( 'kom_meta_order_status', $klarna_status )
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);

		self::output_info(
			/* translators: [merchant-facing]. */
			__( 'Initial Payment method', 'klarna-payments-for-woocommerce' ),
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
			/**
			 * Filters the initial payment method description shown in the order metabox.
			 *
			 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#change-the-payment-method-label-in-the-kom-metabox
			 * @param string $method_description The Klarna initial payment method description.
			 */
			apply_filters( 'kom_meta_payment_method', $method_description )
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);

		if ( ! empty( $session_id ) ) {
			$scheduled_actions = ScheduledActions::get_scheduled_actions( $session_id, gmdate( 'Y-m-d H:i:s', $order->get_date_created()->getTimestamp() ) );
			$link_text         = count( $scheduled_actions['complete'] ) . ' completed, ' . count( $scheduled_actions['failed'] ) . ' failed, ' . count( $scheduled_actions['pending'] ) . ' pending';
			$link_url          = admin_url( 'admin.php?page=wc-status&tab=action-scheduler&s=' . rawurlencode( $session_id ) . '&action=-1&paged=1&action2=-1' );

			self::output_info(
				/* translators: [merchant-facing]. */
				__( 'Scheduled actions', 'klarna-payments-for-woocommerce' ),
				'<a target="_blank" href="' . $link_url . '">' . $link_text . '</a>'
			);

		}

		$this->output_export_order_button();

		$transaction_id = $order->get_transaction_id();

		$order_date_created        = $order->get_date_created();
		$order_date_created_str    = $order_date_created ? $order_date_created->date( 'c' ) : null;
		$matching_reference_orders = self::get_matching_reference_orders( $transaction_id, $order_id, $order_date_created_str ) ?? array();

		if ( ! empty( $matching_reference_orders ) ) {
			$matching_orders_string = '';

			foreach ( $matching_reference_orders as $matching_order ) {

				$matching_orders_string .= sprintf(
					'<li><a target="_blank" rel="noopener noreferrer" href="%s">#%s - %s - %s</a></li>',
					esc_url( admin_url( 'post.php?post=' . $matching_order->get_id() . '&action=edit' ) ),
					esc_html( $matching_order->get_id() ),
					esc_html( $matching_order->get_date_created()->date( 'Y-m-d H:i:s' ) ),
					esc_html( wc_get_order_status_name( $matching_order->get_status() ) )
				);

			}
			if ( ! empty( $matching_orders_string ) ) {
				self::output_info(
					/* translators: [merchant-facing]. */
					__( 'Orders with same reference', 'klarna-payments-for-woocommerce' ),
					'<ul>' . $matching_orders_string . '</ul>',
					/* translators: [merchant-facing]. */
					__( 'These orders share the same Klarna transaction ID.', 'klarna-payments-for-woocommerce' )
				);
			}
		}

		self::output_actions_dropdown( $order_id, $klarna_order );
		/* translators: [merchant-facing]. */
		self::output_collapsable_section( 'kom-advanced', __( 'Advanced', 'klarna-payments-for-woocommerce' ), self::get_advanced_section_content( $order ) );
	}

	/**
	 * Output the actions dropdown for the metabox.
	 *
	 * @param int    $order_id The ID of the order being considered.
	 * @param object $klarna_order The Klarna order object associated with this order.
	 */
	protected function output_actions_dropdown( $order_id, $klarna_order ) {
		$settings = $this->order_management->settings->get_settings( $order_id );

		$actions            = array();
		$actions['capture'] = ( ! isset( $settings['kom_auto_capture'] ) || 'yes' === $settings['kom_auto_capture'] ) ? false : true;
		$actions['cancel']  = ( ! isset( $settings['kom_auto_cancel'] ) || 'yes' === $settings['kom_auto_cancel'] ) ? false : true;
		$actions['sync']    = ( ! isset( $settings['kom_auto_order_sync'] ) || 'yes' === $settings['kom_auto_order_sync'] ) ? false : true;
		$actions['any']     = ( $actions['capture'] || $actions['cancel'] || $actions['sync'] );

		ob_start();
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Triggers inside the order actions dropdown, allowing additional action options to be rendered.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#add-custom-actions-to-the-kom-metabox
		 * @param int    $order_id The ID of the order being considered.
		 * @param object $klarna_order The Klarna order object associated with this order.
		 * @param array  $actions The available order management actions and their enabled state.
		 */
		do_action( 'kom_meta_action_options', $order_id, $klarna_order, $actions );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$options = ob_get_clean();

		ob_start();
		?>
		<ul class="kom_order_actions_wrapper submitbox">
			<?php if ( false !== strpos( $options, '<option' ) ) : // Only show the dropdown when the order has an action to offer. ?>
				<li class="wide" id="kom-capture">
					<select class="klarna_order_actions" name="kom_order_actions" id="kom_order_actions">
						<option value=""><?php esc_attr_e( 'Choose an action...', 'klarna-payments-for-woocommerce' ); ?></option>
						<?php echo $options; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by print_option(), and the whole block passes through wp_kses() below. ?>
					</select>
					<?php /* translators: [merchant-facing]. */ ?>
					<button class="button wc-reload"><span><?php esc_html_e( 'Apply', 'klarna-payments-for-woocommerce' ); ?></span></button>
					<span class="woocommerce-help-tip" data-tip="
					<?php
					ob_start();
					// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
					/**
					 * Triggers inside the order action help tip, allowing tooltip text for custom actions to be output.
					 *
					 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#add-tooltip-text-for-kom-metabox-actions
					 * @param int    $order_id The ID of the order being considered.
					 * @param object $klarna_order The Klarna order object associated with this order.
					 * @param array  $actions The available order management actions and their enabled state.
					 */
					do_action( 'kom_meta_action_tips', $order_id, $klarna_order, $actions );
					// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					echo esc_attr( ob_get_clean() );
					?>
					"></span>
				</li>
			<?php else : ?>
				<?php
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
				/**
				 * Triggers when no order management actions are available, allowing custom markup to be rendered.
				 *
				 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#add-content-when-no-kom-actions-are-available
				 * @param int    $order_id The ID of the order being considered.
				 * @param object $klarna_order The Klarna order object associated with this order.
				 * @param array  $actions The available order management actions and their enabled state.
				 */
				do_action( 'kom_meta_no_actions', $order_id, $klarna_order, $actions );
				// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				?>
			<?php endif; ?>
		</ul>
		<?php
		$output       = ob_get_clean();
		$allowed_tags = array(
			'ul'     => array(
				'class' => true,
			),
			'li'     => array(
				'class' => true,
				'id'    => true,
			),
			'select' => array(
				'class' => true,
				'name'  => true,
				'id'    => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
				'disabled' => true,
			),
			'button' => array(
				'class' => true,
				'type'  => true,
				'name'  => true,
				'value' => true,
			),
			'span'   => array(
				'class'    => true,
				'data-tip' => true,
			),
		);

		echo wp_kses( $output, $allowed_tags );
	}

	/**
	 * Output the order management (sync/disconnect) section for the metabox.
	 *
	 * @param \WC_Order $order The WooCommerce order object.
	 */
	protected function get_advanced_section_content( $order ) {
		$kom_disconnected_key = '_kom_disconnect';

		$om_status = $order->get_meta( $kom_disconnected_key ) ? 'disabled' : 'enabled';
		/* translators: [merchant-facing]. */
		$title = __( 'Order management', 'klarna-payments-for-woocommerce' );
		/* translators: [merchant-facing]. */
		$tip     = __( 'Disable this to turn off the automatic synchronization with the Klarna Merchant Portal. When disabled, any changes in either system have to be done manually.', 'klarna-payments-for-woocommerce' );
		$enabled = 'enabled' === $om_status ? true : false;

		ob_start();
		self::output_toggle_switch( $title, $enabled, $tip, 'kom_order_sync--action', array( 'kom-order-sync' => $om_status ) );
		return ob_get_clean();
	}

	/**
	 * Print an <option> HTML element.
	 *
	 * @param  string $value The Option's value.
	 * @param  string $text The descriptive text for this option.
	 * @return void
	 */
	protected function print_option( $value, $text ) {
		printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_attr( $text ) );
	}

	/**
	 * Print an action/description pair for the help/tip section of the action submission form.
	 *
	 * @param  string $action The action to be described.
	 * @param  string $description The discription of said action.
	 * @return void
	 */
	protected function print_tip_fragment( $action, $description ) {
		printf( '%s: %s<br/>', esc_html( $action ), esc_html( $description ) );
	}

	/**
	 * Filter to return the human readable string for the environment.
	 *
	 * @param  string $environment The raw environment string.
	 * @return string The human readable environment string.
	 */
	public function filter_environment( $environment ) {
		switch ( $environment ) {
			case 'live':
				$environment = 'Production';
				break;
			case 'test':
				$environment = 'Playground';
				break;
			default:
				$environment = 'Unknown';
		}
		return $environment;
	}

	/**
	 * Determine if output associated with the Capture option is wanted.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 *
	 * @return bool
	 */
	public function want_output_capture( $order_id, $klarna_order, $actions ) {
		$order = wc_get_order( $order_id );
		if ( ! $actions['capture'] ) {
			return false; // Capture is on auto, don't present action.
		}
		if ( ! $this->can_send_manual_action( $order ) ) {
			return false;
		}
		if ( ! empty( $order->get_meta( '_wc_klarna_capture_id' ) ) ) {
			return false; // Already captured, can't capture again.
		}
		if ( in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED', 'CANCELLED' ), true ) ) {
			return false; // Klarna says it's captured (in whole, or in part) at some point. Can't capture again.
		}
		if ( 'ACCEPTED' === $klarna_order->fraud_status ) {
			return true;
		}

		return false;
	}

	/**
	 * Determine if output associated with the Cancel option is wanted.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 *
	 * @return bool
	 */
	public function want_output_cancel( $order_id, $klarna_order, $actions ) {
		$order = wc_get_order( $order_id );
		if ( ! $actions['cancel'] ) {
			return false; // Cancel is on auto, don't present action.
		}
		if ( ! $this->can_send_manual_action( $order ) ) {
			return false;
		}
		if ( ! empty( $order->get_meta( '_wc_klarna_pending_to_cancelled', true ) ) ) {
			return false; // A cancellation is already pending, can't cancel again.
		}
		if ( in_array( $klarna_order->status, array( 'CAPTURED', 'PART_CAPTURED', 'CANCELLED' ), true ) ) {
			return false; // Captured (in whole or in part) orders must be refunded, and cancelled orders can't be cancelled again.
		}

		return true;
	}

	/**
	 * Whether a manual capture or cancel can be sent for the order at all.
	 * Mirrors the guards in OrderManagement::capture_klarna_order() and cancel_klarna_order().
	 *
	 * @param \WC_Order $order The WooCommerce order.
	 *
	 * @return bool
	 */
	protected function can_send_manual_action( $order ) {
		return ! $order->get_meta( '_kom_disconnect' ) && ! empty( $order->get_date_paid() );
	}

	/**
	 * Capture option for klarna_order_actions action list.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_option_capture( $order_id, $klarna_order, $actions ) {
		if ( $this->want_output_capture( $order_id, $klarna_order, $actions ) ) {
			/* translators: [merchant-facing]. */
			$this->print_option( 'kom_capture', __( 'Capture order', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Output the tip fragment for the Capture option, if relevant.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_tip_capture( $order_id, $klarna_order, $actions ) {
		if ( $this->want_output_capture( $order_id, $klarna_order, $actions ) ) {
			/* translators: [merchant-facing]. */
			$this->print_tip_fragment( __( 'Capture order', 'klarna-payments-for-woocommerce' ), __( 'Activates the order with Klarna.', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Cancel option for klarna_order_actions action list.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_option_cancel( $order_id, $klarna_order, $actions ) {
		if ( $this->want_output_cancel( $order_id, $klarna_order, $actions ) ) {
			/* translators: [merchant-facing]. */
			$this->print_option( 'kom_cancel', __( 'Cancel order', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Output the tip fragment for the Cancel option, if relevant.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_tip_cancel( $order_id, $klarna_order, $actions ) {
		if ( $this->want_output_cancel( $order_id, $klarna_order, $actions ) ) {
			/* translators: [merchant-facing]. */
			$this->print_tip_fragment( __( 'Cancel order', 'klarna-payments-for-woocommerce' ), __( 'Cancels the order with Klarna.', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Sync option for klarna_order_actions action list.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_option_sync( $order_id, $klarna_order, $actions ) {
		if ( $actions['sync'] ) {
			/* translators: [merchant-facing]. */
			$this->print_option( 'kom_sync', __( 'Get customer', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Output the tip fragment for the Sync option, if relevant.
	 *
	 * @param  int    $order_id The ID of the order being considered.
	 * @param  object $klarna_order The Klarna order object associated with this order.
	 * @param  array  $actions The enabled actions.
	 * @return void
	 */
	public function output_tip_sync( $order_id, $klarna_order, $actions ) {
		if ( $actions['sync'] ) {
			/* translators: [merchant-facing]. */
			$this->print_tip_fragment( __( 'Get customer', 'klarna-payments-for-woocommerce' ), __( 'Gets the customer data from Klarna and saves it to the WooCommerce order.', 'klarna-payments-for-woocommerce' ) );
		}
	}

	/**
	 * Prints an error message for the OM Metabox
	 *
	 * @param string $message The error message.
	 * @return void
	 */
	public function print_error_content( $message ) {
		?>
		<div class="kom-meta-box-content">
			<p>
				<?php echo esc_html( $message ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Handles KOM Actions
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post Post Object.
	 */
	public function process_kom_actions( $post_id, $post ) {
		$klarna_order_id = filter_input( INPUT_POST, 'klarna_order_id', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$kom_action      = filter_input( INPUT_POST, 'kom_order_actions', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		$order           = wc_get_order( $post_id );
		// Bail if not a valid order.
		if ( ! $order ) {
			return;
		}
		if ( ! empty( $klarna_order_id ) ) {
			$order->update_meta_data( '_wc_klarna_order_id', $klarna_order_id );
			$order->set_transaction_id( $klarna_order_id );
			$order->save();
		}

		// If the KOM order actions is not set, or is empty bail.
		if ( empty( $kom_action ) ) {
			return;
		}

		// If we get here, process the action.
		// Capture order.
		if ( 'kom_capture' === $kom_action ) {
			$this->order_management->capture_klarna_order( $post_id, true );
		}
		// Cancel order.
		if ( 'kom_cancel' === $kom_action ) {
			$this->order_management->cancel_klarna_order( $post_id, true );
		}
		// Sync order.
		if ( 'kom_sync' === $kom_action ) {
			$klarna_order = $this->order_management->retrieve_klarna_order( $post_id );
			SellersApp::get_instance( $this->order_management )->populate_klarna_order( $post_id, $klarna_order );
		}
	}

	/**
	 * Retrieves scheduled Action Scheduler actions for a given order.
	 *
	 * @param int $order_id The ID of the order.
	 * @return array List of scheduled actions for the order.
	 */
	public function get_scheduled_actions_for_order( $order_id ) {
		if ( ! class_exists( 'ActionScheduler' ) ) {
			return array();
		}

		$actions = as_get_scheduled_actions(
			array(
				'args'     => array( $order_id ),
				'per_page' => -1,
				'status'   => '',
			)
		);

		$action_list = array();

		foreach ( $actions as $action ) {
			$action_list[] = array(
				'name'      => $action->get_hook(),
				'status'    => $action->get_status(),
				'scheduled' => $action->get_scheduled_date()->format( 'Y-m-d H:i:s' ),
			);
		}

		return $action_list;
	}

	/**
	 * Get orders with matching transaction ID within a date range.
	 *
	 * @param string $transaction_id The transaction ID.
	 * @param int    $current_order_id The current order ID to exclude.
	 * @param string $order_date The order date.
	 *
	 * @return array An array of matching orders.
	 */
	public static function get_matching_reference_orders( $transaction_id, $current_order_id, $order_date ) {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether to skip looking up and displaying orders that share the same Klarna transaction ID.
		 *
		 * @link https://docs.krokedil.com/klarna-for-woocommerce/customization/hooks-action-filter/#disable-lookup-of-orders-sharing-a-klarna-transaction-id
		 * @param bool $skip Whether to skip the matching reference orders lookup. Default false.
		 */
		if ( apply_filters( 'kom_skip_matching_reference_orders', false ) ) {
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			return array();
		}

		if ( empty( $transaction_id ) || empty( $order_date ) ) {
			return array();
		}

		$order_date = new \DateTime( $order_date );
		$start_date = ( clone $order_date )->modify( '-7 days' )->format( 'Y-m-d' );
		$end_date   = ( clone $order_date )->modify( '+7 days' )->format( 'Y-m-d' );

		$args   = array(
			'limit'          => 10,
			'transaction_id' => $transaction_id,
			'exclude'        => array( $current_order_id ),
			'date_created'   => $start_date . '...' . $end_date,
		);
		$orders = wc_get_orders( $args );

		$orders = array_filter(
			$orders,
			function ( $order ) use ( $transaction_id ) {
				return $order->get_transaction_id() === $transaction_id;
			}
		);

		return $orders;
	}
}
