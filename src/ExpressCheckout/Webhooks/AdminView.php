<?php

namespace Krokedil\Klarna\ExpressCheckout\Webhooks;

use Krokedil\Klarna\ExpressCheckout\WebhookSetup;
use Krokedil\Klarna\Utilities\ApiCredentialsUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the webhook section of the KEC settings: one row per Klarna account, plus what else this site knows of.
 */
class AdminView {
	/**
	 * Get the overall webhook status of the store's current mode.
	 *
	 * @return string 'created' when every account with One step has a webhook, 'partial' when some do, otherwise 'none'.
	 */
	public static function overall_status() {
		$accounts = CredentialSets::accounts( CredentialSets::current() );
		$created  = 0;
		$needed   = 0;

		foreach ( $accounts as $set ) {
			if ( null !== Manager::active_entry( $set ) ) {
				++$created;
				++$needed;
			} elseif ( Manager::is_one_step_available( $set ) ) {
				++$needed;
			}
		}

		if ( 0 === $created ) {
			return 'none';
		}

		return $needed === $created ? 'created' : 'partial';
	}

	/**
	 * Output the webhook section rows.
	 *
	 * @param array $section The field arguments.
	 *
	 * @return void
	 */
	public static function render( $section ) {
		$class    = $section['class'] ?? '';
		$accounts = CredentialSets::accounts( CredentialSets::current() );
		$shown    = array();
		$missing  = 0;
		?>
		<tr class="kp_settings__text_info <?php echo esc_attr( $class ); ?>">
			<td colspan="2" class="forminp">
				<?php if ( empty( $accounts ) ) : ?>
					<p><?php esc_html_e( 'Add your Klarna credentials before creating the webhook.', 'klarna-payments-for-woocommerce' ); ?></p>
				<?php else : ?>
					<table class="widefat striped kec-webhooks">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Credentials', 'klarna-payments-for-woocommerce' ); ?></th>
								<th><?php esc_html_e( 'Webhook', 'klarna-payments-for-woocommerce' ); ?></th>
								<th class="kec-webhooks__actions"></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $accounts as $set ) {
								$entry = self::account_entry( $set );

								if ( null !== $entry ) {
									$shown[ $entry['id'] ] = true;
								}

								if ( ( null === $entry && Manager::is_one_step_available( $set ) ) || ( null !== $entry && Registry::STATUS_ACTIVE !== $entry['status'] ) ) {
									++$missing;
								}

								self::render_account_row( $set, $entry );
							}
							?>
						</tbody>
					</table>
					<p class="kec-webhooks__footer">
						<?php if ( $missing > 1 ) : ?>
							<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::CREATE_WEBHOOK_ACTION ) ); ?>" class="button button-primary">
								<?php esc_html_e( 'Create all missing webhooks', 'klarna-payments-for-woocommerce' ); ?>
							</a>
						<?php endif; ?>
						<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::SYNC_WEBHOOKS_ACTION ) ); ?>" class="button-link">
							<?php esc_html_e( 'Check webhooks with Klarna', 'klarna-payments-for-woocommerce' ); ?>
						</a>
						<?php self::render_synced_at(); ?>
					</p>
				<?php endif; ?>
				<?php
				self::render_other_entries( $shown );
				self::render_unknown();
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Output the notices of the last action or settings save.
	 *
	 * @return void
	 */
	public static function render_notices() {
		$notices = WebhookSetup::pull_notices();

		foreach ( $notices['errors'] as $message ) {
			self::render_notice( $message, 'error' );
		}

		foreach ( $notices['messages'] as $message ) {
			self::render_notice( $message, 'success' );
		}
	}

	/**
	 * Output one notice row.
	 *
	 * @param string $message The message.
	 * @param string $type    'error' or 'success'.
	 *
	 * @return void
	 */
	public static function render_notice( $message, $type ) {
		?>
		<tr class="kp_settings__text_info">
			<td class="forminp">
				<p class="notice notice-<?php echo esc_attr( $type ); ?> kec-webhooks__notice">
					<?php echo esc_html( $message ); ?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Get the entry to show for an account: the active one, else one deleted in Klarna.
	 *
	 * @param array $set The credential set of the account.
	 *
	 * @return array|null
	 */
	private static function account_entry( $set ) {
		$active = Manager::active_entry( $set );
		if ( null !== $active ) {
			return $active;
		}

		foreach ( Registry::for_account( $set['testmode'], $set['merchant_id'] ) as $entry ) {
			if ( Registry::STATUS_MISSING === $entry['status'] ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Output the row of one account.
	 *
	 * @param array      $set   The credential set of the account.
	 * @param array|null $entry The account's entry, if any.
	 *
	 * @return void
	 */
	private static function render_account_row( $set, $entry ) {
		?>
		<tr>
			<td><?php self::render_credentials( $set['countries'], $set['merchant_id'], $set['testmode'] ); ?></td>
			<td>
				<?php if ( null === $entry && ! Manager::is_one_step_available( $set ) ) : ?>
					<strong><?php esc_html_e( 'Not needed', 'klarna-payments-for-woocommerce' ); ?></strong>
					<span class="kec-webhooks__detail"><?php esc_html_e( 'One step Express Checkout is not available for these credentials.', 'klarna-payments-for-woocommerce' ); ?></span>
				<?php else : ?>
					<strong><?php echo esc_html( self::describe_status( $entry ) ); ?></strong>
					<?php self::render_webhook_details( $entry ); ?>
				<?php endif; ?>
			</td>
			<td class="kec-webhooks__actions">
				<?php if ( null === $entry && ! Manager::is_one_step_available( $set ) ) : ?>
					<?php // Nothing to offer, Klarna does not offer One step to these credentials. ?>
				<?php elseif ( null === $entry ) : ?>
					<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::CREATE_WEBHOOK_ACTION, $set['country_code'] ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Create Webhook', 'klarna-payments-for-woocommerce' ); ?>
					</a>
				<?php elseif ( Registry::STATUS_MISSING === $entry['status'] || 'DISABLED' === $entry['remote_status'] ) : ?>
					<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::RECREATE_WEBHOOK_ACTION, $entry['id'] ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Recreate Webhook', 'klarna-payments-for-woocommerce' ); ?>
					</a>
				<?php else : ?>
					<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::SIMULATE_WEBHOOK_ACTION, $entry['id'] ) ); ?>" class="button-link">
						<?php esc_html_e( 'Test Webhook', 'klarna-payments-for-woocommerce' ); ?>
					</a>
					<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::DELETE_WEBHOOK_ACTION, $entry['id'] ) ); ?>" class="button-link button-link-delete" onclick="return confirm('<?php echo esc_js( sprintf( /* translators: %s: the credentials the webhook belongs to, for example "Sweden". */ __( 'Remove the webhook for %s from Klarna? One step Express Checkout orders paid with these credentials are not confirmed until a new webhook is created.', 'klarna-payments-for-woocommerce' ), self::describe_countries( $set['countries'] ) ) ); ?>');">
						<?php esc_html_e( 'Remove Webhook', 'klarna-payments-for-woocommerce' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Output this site's entries that belong to no configured account of the current mode.
	 *
	 * @param array $shown The IDs of the entries already shown.
	 *
	 * @return void
	 */
	private static function render_other_entries( $shown ) {
		$entries = array_diff_key( Registry::all(), $shown );

		// A half created entry is retried by the next create, and has no webhook to show.
		$entries = array_filter(
			$entries,
			function ( $entry ) {
				return '' !== $entry['webhook_id'];
			}
		);

		if ( empty( $entries ) ) {
			return;
		}
		?>
		<h4><?php esc_html_e( 'Other webhooks created by this site', 'klarna-payments-for-woocommerce' ); ?></h4>
		<table class="widefat striped kec-webhooks">
			<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php
					$for_this_site = Registry::is_for_this_site( $entry );
					$can_remove    = $for_this_site && null !== Manager::credentials_for( $entry );
					?>
					<tr>
						<td><?php self::render_credentials( array( $entry['credentials_country'] ), $entry['merchant_id'], $entry['testmode'] ); ?></td>
						<td>
							<?php echo esc_html( self::describe_entry( $entry, $for_this_site, $can_remove ) ); ?>
							<?php self::render_webhook_details( $entry ); ?>
						</td>
						<td class="kec-webhooks__actions">
							<?php if ( $can_remove ) : ?>
								<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::DELETE_WEBHOOK_ACTION, $entry['id'] ) ); ?>" class="button-link button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Remove this webhook from Klarna?', 'klarna-payments-for-woocommerce' ) ); ?>');">
									<?php esc_html_e( 'Remove Webhook', 'klarna-payments-for-woocommerce' ); ?>
								</a>
							<?php else : ?>
								<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::FORGET_WEBHOOK_ACTION, $entry['id'] ) ); ?>" class="button-link button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'This only removes the webhook from this site. It stays in Klarna. Continue?', 'klarna-payments-for-woocommerce' ) ); ?>');">
									<?php esc_html_e( 'Forget', 'klarna-payments-for-woocommerce' ); ?>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Describe why an entry is not listed with an account.
	 *
	 * @param array $entry         The entry.
	 * @param bool  $for_this_site Whether it delivers to this site.
	 * @param bool  $can_remove    Whether configured credentials can remove it.
	 *
	 * @return string
	 */
	private static function describe_entry( $entry, $for_this_site, $can_remove ) {
		if ( ! $for_this_site ) {
			/* translators: %s: the URL the webhook delivers to. */
			return sprintf( __( 'Delivers to another site, %s. This happens when the database was copied from that site. Forget it here, and remove it from the other site if it is no longer used.', 'klarna-payments-for-woocommerce' ), $entry['url'] );
		}

		if ( $can_remove ) {
			return __( 'Created with credentials of the other environment.', 'klarna-payments-for-woocommerce' );
		}

		return __( 'The credentials it was created with are no longer configured, so it cannot be removed from Klarna here. Notifications it sends are still accepted until it is forgotten.', 'klarna-payments-for-woocommerce' );
	}

	/**
	 * Output the webhooks found in Klarna on this site's URL that this site did not create.
	 *
	 * @return void
	 */
	private static function render_unknown() {
		$webhooks = Registry::get_unknown()['webhooks'];

		if ( empty( $webhooks ) ) {
			return;
		}
		?>
		<h4><?php esc_html_e( 'Found in Klarna, not created by this site', 'klarna-payments-for-woocommerce' ); ?></h4>
		<p class="description">
			<?php esc_html_e( 'These webhooks send notifications to this site, but this site does not have their signing keys, so their notifications are rejected. They may be left from an earlier installation or a restored backup. They are never removed automatically.', 'klarna-payments-for-woocommerce' ); ?>
		</p>
		<table class="widefat striped kec-webhooks">
			<tbody>
				<?php foreach ( $webhooks as $webhook ) : ?>
					<tr>
						<td><?php self::render_credentials( array( $webhook['credentials_country'] ), $webhook['merchant_id'], $webhook['testmode'] ); ?></td>
						<td>
							<strong><?php echo esc_html( self::describe_remote_status( $webhook['remote_status'] ) ); ?></strong>
							<?php self::render_webhook_id( $webhook['webhook_id'] ); ?>
						</td>
						<td class="kec-webhooks__actions">
							<a href="<?php echo esc_url( WebhookSetup::get_action_url( WebhookSetup::DELETE_UNKNOWN_WEBHOOK_ACTION, $webhook['webhook_id'] ) ); ?>" class="button-link button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Remove this webhook from Klarna? Anything else relying on it stops receiving notifications.', 'klarna-payments-for-woocommerce' ) ); ?>');">
								<?php esc_html_e( 'Remove from Klarna', 'klarna-payments-for-woocommerce' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Output the credential set, its environment and merchant ID.
	 *
	 * @param string[] $countries   The settings country codes using the account.
	 * @param string   $merchant_id The merchant ID.
	 * @param bool     $testmode    The environment.
	 *
	 * @return void
	 */
	private static function render_credentials( $countries, $merchant_id, $testmode ) {
		?>
		<strong><?php echo esc_html( self::describe_countries( $countries ) ); ?></strong>
		<span class="kec-webhooks__environment kec-webhooks__environment--<?php echo esc_attr( $testmode ? 'test' : 'live' ); ?>"><?php echo esc_html( self::describe_environment( $testmode ) ); ?></span>
		<span class="kec-webhooks__detail">
			<?php
			/* translators: %s: the Klarna merchant ID. */
			echo esc_html( sprintf( __( 'Merchant ID: %s', 'klarna-payments-for-woocommerce' ), '' !== $merchant_id ? $merchant_id : __( 'unknown', 'klarna-payments-for-woocommerce' ) ) );
			?>
		</span>
		<?php
	}

	/**
	 * Output the webhook ID, when it was created and what Klarna reported for it.
	 *
	 * @param array|null $entry The entry, if any.
	 *
	 * @return void
	 */
	private static function render_webhook_details( $entry ) {
		if ( null === $entry || '' === $entry['webhook_id'] ) {
			return;
		}
		?>
		<span class="kec-webhooks__detail">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: the date the webhook was created, 2: what Klarna last reported, for example "Enabled in Klarna". */
					__( 'Created %1$s · %2$s', 'klarna-payments-for-woocommerce' ),
					wp_date( get_option( 'date_format' ), (int) $entry['created_at'] ),
					self::describe_remote_status( $entry['remote_status'] )
				)
			);
			?>
		</span>
		<?php
		self::render_last_test( $entry );
		self::render_webhook_id( $entry['webhook_id'] );
	}

	/**
	 * Output the outcome of the last test of a webhook, if it was tested.
	 *
	 * @param array $entry The entry.
	 *
	 * @return void
	 */
	private static function render_last_test( $entry ) {
		if ( empty( $entry['last_test_at'] ) ) {
			return;
		}

		$ago = human_time_diff( (int) $entry['last_test_at'] );

		switch ( $entry['last_test_result'] ) {
			case Manager::TEST_RECEIVED:
				/* translators: %s: how long ago, for example "5 minutes". */
				$text  = sprintf( __( 'Last test: received %s ago', 'klarna-payments-for-woocommerce' ), $ago );
				$state = 'ok';
				break;
			case Manager::TEST_NOT_RECEIVED:
				/* translators: %s: how long ago, for example "5 minutes". */
				$text  = sprintf( __( 'Last test: not received by this site, %s ago', 'klarna-payments-for-woocommerce' ), $ago );
				$state = 'failed';
				break;
			default:
				/* translators: %s: how long ago, for example "5 minutes". */
				$text  = sprintf( __( 'Last test: refused by Klarna, %s ago', 'klarna-payments-for-woocommerce' ), $ago );
				$state = 'failed';
		}
		?>
		<span class="kec-webhooks__detail kec-webhooks__test kec-webhooks__test--<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $text ); ?></span>
		<?php
	}

	/**
	 * Output a webhook ID shortened to the start of its unique part. The full ID shows on hover.
	 *
	 * @param string $webhook_id The webhook ID.
	 *
	 * @return void
	 */
	private static function render_webhook_id( $webhook_id ) {
		$parts = explode( ':', $webhook_id );
		$short = (string) end( $parts );
		$short = strlen( $short ) > 8 ? substr( $short, 0, 8 ) . '…' : $short;
		?>
		<code class="kec-webhooks__id" title="<?php echo esc_attr( $webhook_id ); ?>">
			<?php
			/* translators: %s: the start of the webhook ID. */
			echo esc_html( sprintf( __( 'ID %s', 'klarna-payments-for-woocommerce' ), $short ) );
			?>
		</code>
		<?php
	}

	/**
	 * Name the credentials a settings country code belongs to, including the other countries using the same account.
	 *
	 * @param string $country_code The settings country code.
	 *
	 * @return string
	 */
	public static function account_name( $country_code ) {
		$account = self::account_for( $country_code );

		return self::describe_countries( null !== $account ? $account['countries'] : array( $country_code ) );
	}

	/**
	 * Get the account of the store's mode that a settings country code uses.
	 *
	 * @param string $country_code The settings country code.
	 *
	 * @return array|null The account, with 'countries' listing every set code using it. Null if not configured.
	 */
	public static function account_for( $country_code ) {
		foreach ( CredentialSets::accounts( CredentialSets::current() ) as $set ) {
			if ( in_array( $country_code, $set['countries'], true ) ) {
				return $set;
			}
		}

		return null;
	}

	/**
	 * Name the credential sets an account is used for, the way the credential settings name them.
	 *
	 * @param string[] $countries The settings country codes.
	 *
	 * @return string
	 */
	private static function describe_countries( $countries ) {
		$names = \KP_Form_Fields::available_countries();
		$label = array();

		foreach ( $countries as $country_code ) {
			if ( '' === (string) $country_code ) {
				$label[] = __( 'Unknown credentials', 'klarna-payments-for-woocommerce' );
			} elseif ( ApiCredentialsUtility::EU_COUNTRY_CODE === $country_code ) {
				$label[] = __( 'Europe (combined)', 'klarna-payments-for-woocommerce' );
			} else {
				$label[] = $names[ $country_code ] ?? ( \KP_Form_Fields::$kp_form_auto_countries[ $country_code ]['name'] ?? strtoupper( $country_code ) );
			}
		}

		return implode( ', ', $label );
	}

	/**
	 * Name an environment.
	 *
	 * @param bool $testmode The environment.
	 *
	 * @return string
	 */
	private static function describe_environment( $testmode ) {
		return $testmode ? __( 'Test', 'klarna-payments-for-woocommerce' ) : __( 'Live', 'klarna-payments-for-woocommerce' );
	}

	/**
	 * Describe the status of a row's webhook.
	 *
	 * @param array|null $entry The entry, if any.
	 *
	 * @return string
	 */
	private static function describe_status( $entry ) {
		if ( null === $entry ) {
			return __( 'Not created', 'klarna-payments-for-woocommerce' );
		}

		if ( Registry::STATUS_MISSING === $entry['status'] ) {
			return __( 'Deleted in Klarna', 'klarna-payments-for-woocommerce' );
		}

		if ( 'DISABLED' === $entry['remote_status'] ) {
			return __( 'Disabled in Klarna', 'klarna-payments-for-woocommerce' );
		}

		return __( 'Active', 'klarna-payments-for-woocommerce' );
	}

	/**
	 * Describe the status Klarna last reported for a webhook.
	 *
	 * @param string $remote_status The status, for example ENABLED. Empty if not checked yet.
	 *
	 * @return string
	 */
	private static function describe_remote_status( $remote_status ) {
		if ( 'ENABLED' === $remote_status ) {
			return __( 'Enabled in Klarna', 'klarna-payments-for-woocommerce' );
		}

		if ( 'DISABLED' === $remote_status ) {
			return __( 'Disabled in Klarna', 'klarna-payments-for-woocommerce' );
		}

		if ( '' === $remote_status ) {
			return __( 'Not checked with Klarna yet', 'klarna-payments-for-woocommerce' );
		}

		return $remote_status;
	}

	/**
	 * Output when the webhooks were last checked with Klarna.
	 *
	 * @return void
	 */
	private static function render_synced_at() {
		$synced_at = Registry::get_unknown()['synced_at'];

		if ( 0 === $synced_at ) {
			return;
		}
		?>
		<span class="description">
			<?php
			/* translators: %s: how long ago, for example "5 minutes". */
			echo esc_html( sprintf( __( 'Last checked %s ago.', 'klarna-payments-for-woocommerce' ), human_time_diff( $synced_at ) ) );
			?>
		</span>
		<?php
	}
}
