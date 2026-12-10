<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * The KOM metabox actions dropdown.
 *
 * @covers \Krokedil\Klarna\OrderManagement\MetaBox
 */
class MetaBoxTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	/**
	 * The dropdown should only offer an action the handler would carry out.
	 *
	 * @dataProvider provide_order_states
	 */
	public function test_the_dropdown_only_offers_an_action_the_order_can_take( string $op, string $state, bool $expected ): void {
		// The metabox only renders an unpaid order when it is on-hold.
		$order = $this->haveCapturableKlarnaOrder( 'unpaid' === $state ? [ 'status' => 'on-hold' ] : [] );

		if ( 'disconnected' === $state ) {
			$order->update_meta_data( '_kom_disconnect', 'yes' );
		} elseif ( 'unpaid' === $state ) {
			$order->set_date_paid( null );
		}
		$order->save();

		$klarna_order = (object) [ 'status' => 'AUTHORIZED', 'fraud_status' => 'ACCEPTED' ];
		$actions      = [ 'capture' => true, 'cancel' => true, 'sync' => true, 'any' => true ];
		$method       = "want_output_{$op}";

		$this->assertSame( $expected, KP_WC()->order_management->metabox->$method( $order->get_id(), $klarna_order, $actions ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: bool}> */
	public function provide_order_states(): array {
		return [
			'capture, eligible'     => [ 'capture', 'eligible', true ],
			'capture, disconnected' => [ 'capture', 'disconnected', false ],
			'capture, unpaid'       => [ 'capture', 'unpaid', false ],
			'cancel, eligible'      => [ 'cancel', 'eligible', true ],
			'cancel, disconnected'  => [ 'cancel', 'disconnected', false ],
			'cancel, unpaid'        => [ 'cancel', 'unpaid', false ],
		];
	}

	/**
	 * The export button sits with the diagnostic info, above the collapsed Advanced section.
	 *
	 * @dataProvider provide_session_ids
	 */
	public function test_the_export_button_sits_above_the_advanced_section( string $session_id ): void {
		$order = $this->haveCapturableKlarnaOrder();
		$order->update_meta_data( '_kp_session_id', $session_id );
		$order->save();
		$this->willRetrieveKlarnaOrder();

		$html   = $this->renderMetabox( $order );
		$button = strpos( $html, 'krokedil-support-export-order' );

		$this->assertSame( 1, substr_count( $html, 'krokedil-support-export-order' ) );
		$this->assertLessThan( strpos( $html, 'kom-advanced' ), $button, 'The button is printed before the Advanced section.' );

		if ( '' !== $session_id ) {
			$this->assertGreaterThan( strpos( $html, 'Scheduled actions' ), $button, 'The button is printed after Scheduled actions.' );
		}
	}

	/** @return array<string, array{0: string}> */
	public function provide_session_ids(): array {
		return [
			'with scheduled actions' => [ 'klarna-session-123' ],
			'without a session id'   => [ '' ],
		];
	}

	/**
	 * The export button is still offered when the metabox has no Klarna order to show.
	 *
	 * @dataProvider provide_states_without_standard_content
	 */
	public function test_the_export_button_is_shown_without_standard_content( string $state ): void {
		$order = $this->haveCapturableKlarnaOrder();

		if ( 'not finalized' === $state ) {
			$order->set_date_paid( null );
			$order->set_status( 'pending' );
		} elseif ( 'no Klarna reference' === $state ) {
			$order->set_transaction_id( '' );
			$order->delete_meta_data( '_wc_klarna_order_id' );
		} else {
			$this->willFailToRetrieveKlarnaOrder();
		}
		$order->save();

		$this->assertSame( 1, substr_count( $this->renderMetabox( $order ), 'krokedil-support-export-order' ) );
	}

	/** @return array<string, array{0: string}> */
	public function provide_states_without_standard_content(): array {
		return [
			'not finalized'       => [ 'not finalized' ],
			'retrieval failed'    => [ 'retrieval failed' ],
			'no Klarna reference' => [ 'no Klarna reference' ],
		];
	}

	/** Renders the metabox the way the order edit page does, with the order as the global post. */
	private function renderMetabox( \WC_Order $order ): string {
		if ( kp_is_hpos_enabled() ) {
			// kp_get_the_ID() reads filter_input() under HPOS, which is empty in CLI.
			$this->markTestSkipped( 'The metabox finds its order through the request under HPOS.' );
		}

		$GLOBALS['post'] = get_post( $order->get_id() );

		ob_start();
		KP_WC()->order_management->metabox->render_metabox( $GLOBALS['post'] );

		return (string) ob_get_clean();
	}
}
