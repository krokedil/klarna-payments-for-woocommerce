<?php
namespace Krokedil\Klarna\SignInWithKlarna;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manage user state and associated tokens.
 */
class User {

	/**
	 * The meta key for access token.
	 *
	 * @var string
	 */
	public const TOKENS_KEY = '_siwk_tokens';

	/**
	 * JWT interface.
	 *
	 * @var JWT
	 */
	private $jwt;

	/**
	 * Class constructor.
	 *
	 * @param JWT $jwt JWT.
	 */
	public function __construct( $jwt ) {
		$this->jwt = $jwt;
	}

	/**
	 * Get the access token or generate a new one if it has already expired.
	 *
	 * @param int $user_id The user ID (guest = 0).
	 * @return string|false The access token or FALSE.
	 */
	public function get_access_token( $user_id ) {
		// Guest user has no access token.
		if ( 0 === $user_id ) {
			return false;
		}

		$tokens = get_user_meta( $user_id, self::TOKENS_KEY, true );
		if ( empty( $tokens ) ) {
			return false;
		}

		// We do not have to "validate the access token before using it", but we must check if it has expired. We subtract 30 seconds as a buffer.
		$has_expired = time() > ( $tokens['expires_in'] - 30_000 );
		if ( $has_expired ) {
			return false;
		}

		return $tokens['access_token'];
	}

	/**
	 * Store the Klarna tokens in the user's metadata.
	 *
	 * @param int   $user_id The Woo user ID.
	 * @param array $tokens Klarna tokens.
	 * @return bool Whether the tokens were saved.
	 */
	public function set_tokens( $user_id, $tokens ) {
		return update_user_meta( $user_id, self::TOKENS_KEY, $tokens );
	}

	/**
	 * Simulate logging in as user ID.
	 *
	 * Also sets the selected payment method to Klarna if possible.
	 *
	 * @param int  $user_id The user to login as.
	 * @param bool $set_gateway Whether to set Klarna Checkout or Klarna Payments (whichever has highest order) as the chosen payment method (default: false).
	 * @return void
	 */
	public static function set_current_user( $user_id, $set_gateway = false ) {
		wc_set_customer_auth_cookie( $user_id );
		wp_set_current_user( $user_id ); // phpcs:ignore Generic.PHP.ForbiddenFunctions.Discouraged -- Logs in the user Klarna verified through the signed id_token.

		// Set Klarna as the selected payment method (if available).
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters whether to set Klarna as the chosen payment method after signing in with Klarna.
		 *
		 * @param bool $set_gateway Whether to set the highest-ordered Klarna gateway (Klarna Checkout or Klarna Payments) as the chosen payment method. Default false.
		 */
		if ( apply_filters( 'siwk_set_gateway_to_klarna', $set_gateway ) ) {
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$gateways = WC()->payment_gateways->get_available_payment_gateways();
			foreach ( $gateways as $gateway ) {
				if ( in_array( $gateway->id, array( 'kco', 'klarna_payments' ), true ) ) {

					// Set the highest ordered Klarna payment gateway.
					WC()->session->set( 'chosen_payment_method', $gateway->id );
					WC()->payment_gateways->set_current_gateway( $gateway->id );

					return;
				}
			}
		}
	}

	/**
	 * Save tokens to the user's metadata to an already logged in user.
	 *
	 * @param int   $user_id The user ID.
	 * @param array $tokens The Klarna tokens.
	 * @return void
	 */
	public function sign_in_user( $user_id, $tokens ) {
		// Never authenticate a privileged account through SIWK, regardless of how the user ID was resolved.
		if ( ! $this->is_signin_allowed( $user_id ) ) {
			return;
		}

		$this->set_tokens( $user_id, $tokens );
		$this->set_current_user( $user_id );
	}

	/**
	 * Whether an account may be authenticated through Sign in with Klarna.
	 *
	 * @param \WP_User|int $user The user (or user ID) to check.
	 * @return bool True if the account is safe to sign in via SIWK.
	 */
	private function is_signin_allowed( $user ) {
		$privileged_caps = array(
			'manage_options',
			'manage_woocommerce',
			'edit_users',
			'promote_users',
			'edit_shop_orders',
			'edit_others_shop_orders',
			'edit_posts',       // editors / authors / contributors.
			'install_plugins',
			'activate_plugins',
		);

		foreach ( $privileged_caps as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Merge user data with an existing user (identified by email). Assumes the user is not already signed in.
	 *
	 * @param array $userdata The user data from Klarna.
	 * @return int|WP_Error The user's ID if was successfully merged, WP_Error otherwise.
	 */
	public function merge_with_existing_user( $userdata ) {
		// Match existing users by email, not username.
		$user = get_user_by( 'email', $userdata['user_email'] );
		if ( empty( $user ) ) {
			return new WP_Error( 'user_exists', 'failed to retrieve user data' );
		}

		// Never authenticate a privileged account.
		if ( ! $this->is_signin_allowed( $user ) ) {
			/* translators: [customer-facing]. */
			return new WP_Error( 'siwk_privileged_account', __( 'This account must be signed in with your username and password.', 'klarna-payments-for-woocommerce' ) );
		}

		// Since we only receive the billing address from Klarna, we use it as the shipping address too. However, if these fields are already set in the existing user's metadata, and are non-empty, we don't want to overwrite them.
		$address_meta = array_filter(
			$userdata['meta_input'] ?? array(),
			function ( $key ) use ( $user ) {
				$is_shipping = strpos( $key, 'shipping_' ) === 0;
				if ( $is_shipping && ! empty( get_user_meta( $user->ID, $key, true ) ) ) {
					return false;
				}

				return true;
			},
			ARRAY_FILTER_USE_KEY
		);

		// Only the address details are updated. The account's password, role, name and other settings stay as they are.
		$user_id = wp_update_user(
			array(
				'ID'         => $user->ID,
				'meta_input' => $address_meta,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Keep the shape the merge action has always received.
		$userdata['ID']         = $user->ID;
		$userdata['meta_input'] = $address_meta;

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Triggers after Klarna user data has been merged into an existing WooCommerce user.
		 *
		 * @param int   $user_id  The ID of the merged user.
		 * @param array $userdata The user data from Klarna used to update the user.
		 */
		do_action( 'siwk_merge_with_existing_user', $user_id, $userdata );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return $user_id;
	}

	/**
	 * Register a new customer and log them in. Assumes the user is not already signed in.
	 *
	 * @param array $userdata The user data from Klarna.
	 * @return int|WP_Error The new user's ID or WP_Error.
	 */
	public function register_new_user( $userdata ) {
		$user_id = wp_insert_user( $userdata );
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error( 'register_new_user', 'could not create user' );
		}

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		do_action( 'woocommerce_created_customer', $user_id, $userdata, false );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return $user_id;
	}

	/**
	 * Extract the user data from the ID token.
	 *
	 * @param string $id_token The ID token.
	 * @return array A userdata array to be consumed by wp_insert_user.
	 */
	public function get_user_data( $id_token ) {
		$id_token = wp_parse_args(
			$id_token,
			array(
				'locale'          => str_replace( '-', '_', get_locale() ),
				'billing_address' => array(),
			)
		);

		$userdata = array(
			'role'        => 'customer',
			'user_login'  => sanitize_user( $id_token['email'] ),
			'user_pass'   => wp_generate_password(),
			'user_email'  => sanitize_email( $id_token['email'] ),
			'first_name'  => sanitize_text_field( $id_token['given_name'] ),
			'last_name'   => sanitize_text_field( $id_token['family_name'] ),
			'description' => __( 'Sign in with Klarna', 'klarna-payments-for-woocommerce' ),
			'locale'      => $id_token['locale'],
		);

		// Clean fields, and use default values to avoid undefined index.
		$billing_address = array_map(
			function ( $field ) {
				if ( empty( $field ) ) {
					return '';
				}
				return wc_clean( $field );
			},
			$id_token['billing_address']
		);

		$userdata['meta_input'] = array(
			'billing_first_name'  => $userdata['first_name'],
			'billing_last_name'   => $userdata['last_name'],
			'billing_city'        => $billing_address['city'] ?? '',
			'billing_state'       => $billing_address['region'] ?? '',
			'billing_country'     => $billing_address['country'] ?? '',
			'billing_postcode'    => $billing_address['postal_code'] ?? '',
			'billing_address_1'   => $billing_address['street_address'] ?? '',
			'billing_address_2'   => $billing_address['street_address_2'] ?? '',
			'billing_phone'       => $id_token['phone'] ?? '',
			'billing_email'       => $userdata['user_email'],
			'shipping_first_name' => $userdata['first_name'],
			'shipping_last_name'  => $userdata['last_name'],
			'shipping_city'       => $billing_address['city'] ?? '',
			'shipping_country'    => $billing_address['country'] ?? '',
			'shipping_state'      => $billing_address['region'] ?? '',
			'shipping_postcode'   => $billing_address['postal_code'] ?? '',
			'shipping_address_1'  => $billing_address['street_address'] ?? '',
			'shipping_address_2'  => $billing_address['street_address_2'] ?? '',
			'shipping_phone'      => $id_token['phone'] ?? '',
			'shipping_email'      => $userdata['user_email'],
		);

		// Remove empty fields (based on default value).
		$userdata['meta_input'] = array_filter(
			$userdata['meta_input'],
			function ( $field ) {
				return ! empty( $field );
			}
		);

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy public name, kept for backwards compatibility.
		/**
		 * Filters the user data extracted from the Klarna ID token before it is used to create or update a WooCommerce user.
		 *
		 * @param array $userdata The user data, including login, email and billing/shipping meta.
		 */
		return apply_filters( 'siwk_userdata', $userdata );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}
}
