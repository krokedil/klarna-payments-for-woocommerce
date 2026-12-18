<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * The bounds on the endpoint the checkout page reports client side problems to.
 * kp_wc_log_js() itself reads the message with filter_input( INPUT_POST ), which
 * stays null in CLI, so the handler belongs to E2E.
 *
 * @covers \KP_AJAX::truncate_log_js_message
 * @covers \KP_AJAX::log_js_budget_spent
 * @covers \KP_AJAX::log_js_identity
 */
class AjaxLoggingTest extends IntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		// The notice about dropped messages goes through KP_Logger, which reads 'logging'
		// off the raw settings option without a fallback.
		$this->setKlarnaSettings( [ 'logging' => 'yes' ] );
	}

	public function test_a_message_within_the_cap_is_logged_as_sent(): void {
		$message = str_repeat( 'a', \KP_AJAX::LOG_JS_MAX_LENGTH );

		$this->assertSame( $message, \KP_AJAX::truncate_log_js_message( $message ) );
	}

	public function test_an_oversized_message_is_cut_down_to_the_cap(): void {
		$bounded = \KP_AJAX::truncate_log_js_message( str_repeat( 'a', 50000 ) );

		$this->assertStringEndsWith( ' [truncated]', $bounded );
		$this->assertSame(
			\KP_AJAX::LOG_JS_MAX_LENGTH,
			mb_strlen( str_replace( ' [truncated]', '', $bounded ) ),
			'What survives the cut is the first LOG_JS_MAX_LENGTH characters.'
		);
	}

	public function test_an_oversized_message_is_never_cut_mid_character(): void {
		// Four byte characters: a byte-wise cut would leave a broken one at the end.
		$bounded = \KP_AJAX::truncate_log_js_message( str_repeat( '😀', 50000 ) );

		$this->assertSame( $bounded, wp_check_invalid_utf8( $bounded, true ) );
	}

	public function test_a_session_may_log_up_to_its_budget(): void {
		$spent = [];

		for ( $i = 0; $i < \KP_AJAX::LOG_JS_MAX_MESSAGES; $i++ ) {
			$spent[] = \KP_AJAX::log_js_budget_spent( 'sess-budget' );
		}

		$this->assertSame( [], array_filter( $spent ), 'Nothing is dropped inside the budget.' );
	}

	public function test_a_session_past_its_budget_is_dropped(): void {
		for ( $i = 0; $i < \KP_AJAX::LOG_JS_MAX_MESSAGES; $i++ ) {
			\KP_AJAX::log_js_budget_spent( 'sess-flooded' );
		}

		$this->assertTrue( \KP_AJAX::log_js_budget_spent( 'sess-flooded' ) );
		$this->assertTrue( \KP_AJAX::log_js_budget_spent( 'sess-flooded' ), 'And stays dropped.' );
	}

	/**
	 * A message reported before a Klarna session exists still has to be counted against
	 * something. It must not be the WooCommerce customer id, which a request sending no
	 * session cookie is handed afresh every time.
	 */
	public function test_a_message_without_a_klarna_session_is_counted_against_the_caller(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

		for ( $i = 0; $i < \KP_AJAX::LOG_JS_MAX_MESSAGES; $i++ ) {
			$this->assertFalse( \KP_AJAX::log_js_budget_spent( null ) );
		}

		$this->assertTrue( \KP_AJAX::log_js_budget_spent( null ), 'The same caller keeps the same budget across requests.' );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.11';

		$this->assertFalse( \KP_AJAX::log_js_budget_spent( null ), 'A different caller has its own budget.' );
	}

	/**
	 * The budget and the log line name the same thing, so a dropped message can be traced back
	 * to the messages that spent the budget.
	 */
	public function test_a_message_is_labelled_by_whatever_it_is_counted_against(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.20';

		$this->assertSame( 'sess-labelled', \KP_AJAX::log_js_identity( 'sess-labelled' ) );
	}

	/**
	 * A caller without a Klarna session is labelled by a hash of their IP address, so the address
	 * itself never ends up in the log.
	 */
	public function test_a_caller_without_a_klarna_session_is_not_labelled_by_their_ip_address(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.30';

		$label = \KP_AJAX::log_js_identity( null );

		$this->assertStringNotContainsString( '203.0.113.30', $label );
		$this->assertMatchesRegularExpression( '/^visitor-[0-9a-f]{12}$/', $label );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.31';

		$this->assertNotSame( $label, \KP_AJAX::log_js_identity( null ), 'A different caller gets a different label.' );
	}

	/**
	 * Forwarding headers are whatever the caller sends, so a new value in them must not buy a new budget.
	 */
	public function test_a_caller_cannot_renew_their_budget_with_forwarding_headers(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.40';

		for ( $i = 0; $i < \KP_AJAX::LOG_JS_MAX_MESSAGES; $i++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = "198.51.100.{$i}";
			$_SERVER['HTTP_X_REAL_IP']       = "198.51.100.{$i}";
			\KP_AJAX::log_js_budget_spent( null );
		}

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.200';
		$_SERVER['HTTP_X_REAL_IP']       = '198.51.100.200';

		$spent = \KP_AJAX::log_js_budget_spent( null );

		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] );

		$this->assertTrue( $spent );
	}

	/**
	 * Behind a proxy every shopper arrives from the proxy's address, so a store that has one can opt in to
	 * counting by the address the proxy forwards.
	 */
	public function test_a_store_behind_a_proxy_can_count_by_the_forwarded_address(): void {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
		add_filter( 'kp_log_js_rate_limit_proxy_support', '__return_true' );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
		$first                           = \KP_AJAX::log_js_identity( null );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.2';
		$second                          = \KP_AJAX::log_js_identity( null );

		remove_filter( 'kp_log_js_rate_limit_proxy_support', '__return_true' );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$this->assertNotSame( $first, $second, 'Two shoppers behind the same proxy get their own budget.' );
	}

	public function test_one_session_cannot_spend_another_sessions_budget(): void {
		for ( $i = 0; $i < \KP_AJAX::LOG_JS_MAX_MESSAGES; $i++ ) {
			\KP_AJAX::log_js_budget_spent( 'sess-noisy' );
		}

		$this->assertFalse( \KP_AJAX::log_js_budget_spent( 'sess-quiet' ) );
	}
}
