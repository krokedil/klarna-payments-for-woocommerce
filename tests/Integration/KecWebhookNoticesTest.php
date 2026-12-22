<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\Klarna\ExpressCheckout\Settings;
use Krokedil\Klarna\ExpressCheckout\WebhookSetup;
use Tests\Support\IntegrationTestCase;

/**
 * The notice a webhook action leaves for the settings page it redirects to.
 *
 * @covers \Krokedil\Klarna\ExpressCheckout\WebhookSetup
 * @covers \Krokedil\Klarna\ExpressCheckout\Settings::maybe_show_messages
 * @covers \Krokedil\Klarna\ExpressCheckout\Settings::maybe_show_errors
 */
class KecWebhookNoticesTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	/** @var int The admin who runs the webhook actions. */
	private $admin;

	protected function setUp(): void {
		parent::setUp();

		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );

		// No webhook or signing key stored, so neither action reaches Klarna.
		delete_option( 'kec_webhook' );
		delete_option( 'kec_signing_key' );
	}

	protected function tearDown(): void {
		unset( $_GET['kec_action'], $_GET['nonce'], $_GET['kec_messages'], $_GET['kec_errors'] );

		parent::tearDown();
	}

	/**
	 * The outcome reaches the settings page through the server, shown once, and
	 * never through the URL.
	 *
	 * @dataProvider provide_actions
	 */
	public function test_a_webhook_action_reports_back_to_the_user_who_ran_it( string $action, string $type, string $notice ): void {
		$location = $this->runWebhookAction( $action );

		$this->assertStringNotContainsString( 'kec_messages', $location );
		$this->assertStringNotContainsString( 'kec_errors', $location );
		$this->assertStringEndsWith( '#klarna-payments-settings-kec_settings', $location );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( '', $this->renderNotices( $type ), 'Another admin saw the notice.' );

		wp_set_current_user( $this->admin );
		$this->assertStringContainsString( $notice, $this->renderNotices( $type ) );
		$this->assertSame( '', $this->renderNotices( $type ), 'The notice was shown again on the next page load.' );
		$this->assertNoKlarnaRequests();
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public function provide_actions(): array {
		return [
			'a message' => [ WebhookSetup::DELETE_WEBHOOK_ACTION, 'messages', 'No webhook is registered, so there was nothing to remove.' ],
			'an error'  => [ WebhookSetup::SIMULATE_WEBHOOK_ACTION, 'errors', 'No webhook is registered, so no test webhook could be sent.' ],
		];
	}

	/**
	 * A notice an earlier action left unshown, say in a tab that was closed,
	 * is not shown alongside the next action's.
	 */
	public function test_only_the_last_action_is_reported(): void {
		$this->runWebhookAction( WebhookSetup::DELETE_WEBHOOK_ACTION );
		$this->runWebhookAction( WebhookSetup::SIMULATE_WEBHOOK_ACTION );

		$this->assertSame( '', $this->renderNotices( 'messages' ), 'The earlier action\'s message was shown.' );
		$this->assertStringContainsString( 'No webhook is registered, so no test webhook could be sent.', $this->renderNotices( 'errors' ) );
	}

	/**
	 * A link carrying its own notice text, the way the settings page used to be
	 * told what to show, shows nothing.
	 */
	public function test_a_notice_in_the_url_is_ignored(): void {
		$forged = base64_encode( wp_json_encode( [ 'Klarna needs you to re-enter your credentials at evil.example' ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$_GET['kec_messages'] = $forged;
		$_GET['kec_errors']   = $forged;

		$this->assertSame( '', $this->renderNotices( 'messages' ) . $this->renderNotices( 'errors' ) );
	}

	/** Runs a webhook action the way its settings button does, and returns where it redirected to. */
	private function runWebhookAction( string $action ): string {
		$_GET['kec_action'] = $action;
		$_GET['nonce']      = wp_create_nonce( "kec_{$action}" );

		// The action exits after redirecting, so the redirect is where the test takes over.
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new \RuntimeException( $location );
			}
		);

		try {
			( new WebhookSetup( KP_WC()->klarna_express_checkout ) )->maybe_process_webhook_action();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		$this->fail( 'The webhook action did not redirect back to the settings page.' );
	}

	/** The notices the settings page renders for the current user. */
	private function renderNotices( string $type ): string {
		ob_start();
		'errors' === $type ? Settings::maybe_show_errors() : Settings::maybe_show_messages();

		return trim( (string) ob_get_clean() );
	}
}
