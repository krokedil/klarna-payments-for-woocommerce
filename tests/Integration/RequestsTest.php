<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\IntegrationTestCase;

/**
 * How a request signs itself, where it is sent, and the payload builder behind it.
 * KP_Requests is abstract, so the routing runs through KP_Create_Session.
 *
 * @covers \KP_Requests::set_credentials
 * @covers \KP_Requests::get_base_url
 * @covers \KP_Requests::calculate_auth
 * @covers \KP_Order_Data
 */
class RequestsTest extends IntegrationTestCase {

	protected ?string $storeProfile = 'se';

	protected function setUp(): void {
		parent::setUp();

		$this->haveCustomerAddress( $this->swedishAddress(), $this->swedishAddress() );
	}

	/**
	 * Which merchant account a request signs itself with.
	 *
	 * @dataProvider provide_credential_resolution
	 */
	public function test_resolves_the_merchant_credentials( array $settings, string $country, array $expected ): void {
		$this->setKlarnaSettings( $settings );

		$this->assertSame( $expected, $this->decodedAuth( $country ) );
	}

	/** @return array<string, array{0: array, 1: string, 2: array}> */
	public function provide_credential_resolution(): array {
		$both_modes = [
			'merchant_id_se'        => 'live-mid',
			'shared_secret_se'      => 'live-secret',
			'test_merchant_id_se'   => 'test-mid',
			'test_shared_secret_se' => 'test-secret',
		];

		$combined_eu = [ 'test_merchant_id_eu' => 'mid-eu', 'test_shared_secret_eu' => 'secret-eu' ];

		return [
			'test mode signs with the test keys'          => [ array_merge( [ 'testmode' => 'yes' ], $both_modes ), 'SE', [ 'test-mid', 'test-secret' ] ],
			'live mode signs with the live keys'          => [ array_merge( [ 'testmode' => 'no' ], $both_modes ), 'SE', [ 'live-mid', 'live-secret' ] ],
			'country codes are case insensitive'          => [ array_merge( [ 'testmode' => 'yes' ], $both_modes ), 'se', [ 'test-mid', 'test-secret' ] ],
			'an EU country falls back to combined EU keys' => [ array_merge( [ 'testmode' => 'yes', 'combine_eu_credentials' => 'yes' ], $combined_eu ), 'DE', [ 'mid-eu', 'secret-eu' ] ],
			'combining off means no EU fallback'          => [ array_merge( [ 'testmode' => 'yes', 'combine_eu_credentials' => 'no' ], $combined_eu ), 'DE', [ '', '' ] ],
			'a non-EU country never uses EU keys'         => [ array_merge( [ 'testmode' => 'yes', 'combine_eu_credentials' => 'yes' ], $combined_eu ), 'US', [ '', '' ] ],
			'missing credentials sign with an empty pair' => [ [ 'testmode' => 'yes' ], 'SE', [ '', '' ] ],
			// WooCommerce settings sanitisation HTML-encodes ampersands and quotes.
			'an HTML-encoded secret is decoded first'     => [ [ 'testmode' => 'yes', 'test_merchant_id_se' => 'mid-se', 'test_shared_secret_se' => 'a&amp;b&quot;c' ], 'SE', [ 'mid-se', 'a&b"c' ] ],
		];
	}

	/**
	 * Which regional Klarna host a country's requests go to.
	 *
	 * @dataProvider provide_endpoint_routing
	 */
	public function test_routes_a_country_to_its_regional_endpoint( string $country, bool $testmode, string $expected ): void {
		$this->haveKlarnaCredentials( $country, [], $testmode );

		$this->assertSame( $expected, $this->request( $country )->config['base_url'] );
	}

	/** @return array<string, array{0: string, 1: bool, 2: string}> */
	public function provide_endpoint_routing(): array {
		return [
			'Europe'                              => [ 'SE', true, 'https://api.playground.klarna.com/' ],
			'North America'                       => [ 'US', true, 'https://api-na.playground.klarna.com/' ],
			'Oceania'                             => [ 'AU', true, 'https://api-oc.playground.klarna.com/' ],
			'live drops the playground subdomain' => [ 'US', false, 'https://api-na.klarna.com/' ],
			'an unknown country lands on Europe'  => [ 'JP', true, 'https://api.playground.klarna.com/' ],
		];
	}

	public function test_the_base_region_filter_can_override_the_endpoint(): void {
		$this->haveKlarnaCredentials( 'se' );

		add_filter( 'klarna_base_region', static fn() => '-na' );

		$this->assertSame( 'https://api-na.playground.klarna.com/', $this->request( 'SE' )->config['base_url'] );
	}

	/**
	 * Which properties survive the null-filtering on their way to Klarna.
	 *
	 * @dataProvider provide_remove_null_cases
	 *
	 * @param mixed $value The value to run through the filter.
	 */
	public function test_remove_null_decides_which_properties_survive( $value, bool $expected, string $message ): void {
		// Despite its name, the callback answers "keep this?", it is an array_filter() callback.
		$this->assertSame( $expected, (bool) \KP_Order_Data::remove_null( $value ), $message );
	}

	/** @return array<string, array{0: mixed, 1: bool, 2: string}> */
	public function provide_remove_null_cases(): array {
		return [
			'null'         => [ null, false, 'null is an absent property.' ],
			'empty array'  => [ [], false, 'An empty array is an absent property.' ],
			'filled array' => [ [ 'a' => 1 ], true, 'A populated array is kept.' ],
			'zero'         => [ 0, true, 'Zero is a real amount and must reach Klarna.' ],
			'empty string' => [ '', true, 'An empty string is kept.' ],
			'false'        => [ false, true, 'false is kept.' ],
			'negative int' => [ -10000, true, 'Negative amounts (gift cards) are kept.' ],
			'string'       => [ 'physical', true, 'A string is kept.' ],
		];
	}

	/**
	 * @dataProvider provide_product_url_settings
	 */
	public function test_product_image_urls_are_gated_by_the_setting( array $settings, ?string $expected ): void {
		$this->haveCartWith( [ $this->haveSimpleProduct() ] );

		// Built while the setting is off on purpose: it must be re-read per call.
		$this->setKlarnaSettings( [ 'send_product_urls' => 'no' ] );
		$order_data = new \KP_Order_Data( 'b2c' );

		$this->setKlarnaSettings( $settings );

		$this->assertSame( $expected, $order_data->maybe_allow_order_line_url( 'https://example.com/img.png' ) );
	}

	/** @return array<string, array{0: array, 1: string|null}> */
	public function provide_product_url_settings(): array {
		return [
			'absent defaults to withholding' => [ [], null ],
			'explicitly off'                 => [ [ 'send_product_urls' => 'no' ], null ],
			'switched on'                    => [ [ 'send_product_urls' => 'yes' ], 'https://example.com/img.png' ],
		];
	}

	/**
	 * The payload the interoperability token carries.
	 *
	 * @dataProvider provide_interoperability_scenarios
	 */
	public function test_the_interoperability_payload_matches_the_snapshot( string $scenario ): void {
		$placeholders = $this->arrangeInteroperability( $scenario );

		$this->assertMatchesSnapshot(
			( new \KP_Order_Data( 'b2c' ) )->get_klarna_order_lines_interoperability(),
			'interoperability-' . $scenario,
			$placeholders
		);
	}

	/** @return array<string, array{0: string}> */
	public function provide_interoperability_scenarios(): array {
		return [
			'SE with shipping'    => [ 'se' ],
			'US sales tax'        => [ 'us' ],
			'nothing to ship'     => [ 'virtual' ],
			'separate shipping address' => [ 'separate-shipping' ],
		];
	}

	/**
	 * @return array<string, scalar> The snapshot placeholders for the ids the scenario created.
	 */
	private function arrangeInteroperability( string $scenario ): array {
		if ( 'us' === $scenario ) {
			$this->deleteAllTaxRates();
			$this->configureUsStore();
			$this->haveCustomerAddress( $this->usAddress(), $this->usAddress() );
		}

		if ( 'separate-shipping' === $scenario ) {
			$this->haveCustomerAddress(
				$this->swedishAddress(),
				$this->swedishAddress(
					[ 'first_name' => 'Anna', 'last_name' => 'Andersson', 'address_1' => 'Kungsgatan 9', 'city' => 'Stockholm', 'postcode' => '111 43' ]
				)
			);
		}

		$product = $this->haveSimpleProduct(
			[
				'name'    => 'Klarna Test Product',
				'sku'     => 'kp-interop-1',
				'price'   => '100.00',
				'virtual' => 'virtual' === $scenario,
			]
		);

		$this->haveCartWith( [ [ $product, 2 ] ] );

		$placeholders = [ '<product-id>' => $product->get_id() ];

		// The rate id carries the shipping method's instance id, which MySQL does not
		// reuse after a rolled back test, so it depends on what ran before.
		if ( 'virtual' !== $scenario ) {
			$placeholders['<shipping-rate>'] = $this->haveChosenFlatRateShipping( 'us' === $scenario ? 'US' : 'SE', '50.00' );
		}

		return $placeholders;
	}

	public function test_a_base64_authorization_token_is_url_encoded_in_the_endpoint(): void {
		$this->haveKlarnaCredentials( 'se' );

		$token     = 'aB3+dE/fG9==';
		$arguments = [ 'country' => 'SE', 'order_id' => null, 'auth_token' => $token ];

		$this->assertSame( 'payments/v1/authorizations/' . rawurlencode( $token ) . '/order', ( new \KP_Place_Order( $arguments ) )->endpoint );
		$this->assertSame( '/payments/v1/authorizations/' . rawurlencode( $token ) . '/customer-token', ( new \KP_Create_Customer_Token( $arguments ) )->endpoint );
	}

	/**
	 * The plugins API rejects an older key sent without its username, so every key is paired with it.
	 * The settings page posts the username as client_id, the stored credentials as merchant_id.
	 *
	 * @dataProvider provide_feature_check_credentials
	 */
	public function test_the_feature_check_signs_with_username_and_password( array $credentials, string $expected ): void {
		$this->willRespondWith( [], 200, '/features' );

		KP_WC()->api->get_unavailable_features( $credentials + [ 'country_code' => 'se', 'mode' => 'test' ] );

		$this->assertSame( $expected, $this->klarnaRequestTo( '/features' )['headers']['Authorization'] );
	}

	/** @return array<string, array{0: array, 1: string}> */
	public function provide_feature_check_credentials(): array {
		return [
			'new key, stored credentials'         => [ [ 'merchant_id' => 'PK123_abc', 'shared_secret' => 'klarna_test_api_x' ], 'Basic ' . base64_encode( 'PK123_abc:klarna_test_api_x' ) ],
			'old key, stored credentials'         => [ [ 'merchant_id' => 'PK123_abc', 'shared_secret' => 'oldsecret' ], 'Basic ' . base64_encode( 'PK123_abc:oldsecret' ) ],
			'old key, settings page'              => [ [ 'client_id' => 'PK123_abc', 'shared_secret' => 'oldsecret' ], 'Basic ' . base64_encode( 'PK123_abc:oldsecret' ) ],
			'old key, entity encoded by the form' => [ [ 'client_id' => 'PK123_abc', 'shared_secret' => 'a&amp;b&#039;c' ], 'Basic ' . base64_encode( "PK123_abc:a&b'c" ) ],
		];
	}

	public function test_the_feature_check_needs_a_username_before_calling_klarna(): void {
		$response = KP_WC()->api->get_unavailable_features( [ 'shared_secret' => 'klarna_test_api_x', 'country_code' => 'se', 'mode' => 'test' ] );

		$this->assertWPError( $response );
		$this->assertSame( 'missing_merchant_id', $response->get_error_code() );
		$this->assertSame( [], $this->klarnaRequestsTo( '/features' ) );
	}

	/**
	 * Klarna segments its API traffic by integration and platform version from this header.
	 * A KEC request never carries the KP session, since the two are unrelated.
	 *
	 * @dataProvider provide_tagged_requests
	 */
	public function test_a_request_tags_itself_with_the_integration_metadata( string $endpoint, string $kind, ?string $session_reference ): void {
		$this->haveKlarnaCredentials( 'se' );
		$this->haveCartWith( [ [ $this->haveSimpleProduct( [ 'price' => '100.00' ] ), 1 ] ] );
		$this->willRespondWith( [ 'session_id' => 'kp-session-1', 'client_token' => 'token', 'signing_key_id' => 'key-1' ] );

		switch ( $kind ) {
			case 'create-session':
				$this->request( 'SE' )->request();
				break;
			case 'update-session':
				( new \KP_Update_Session( [ 'country' => 'SE', 'order_id' => null, 'session_id' => 'kp-session-1', 'include_address' => false ] ) )->request();
				break;
			case 'express-checkout':
				( new \Krokedil\Klarna\ExpressCheckout\Requests\Notification\CreateSigningKey( [ 'country' => 'SE' ] ) )->request();
				break;
		}

		$this->assertIntegrationMetadata( $this->klarnaRequestTo( $endpoint ), $session_reference );
	}

	/** @return array<string, array{0: string, 1: string, 2: ?string}> */
	public function provide_tagged_requests(): array {
		return [
			'payments, no session yet'      => [ 'payments/v1/sessions', 'create-session', null ],
			'payments, existing session'    => [ 'payments/v1/sessions/kp-session-1', 'update-session', 'kp-session-1' ],
			'express checkout, no session'  => [ 'v2/notification/signing-keys', 'express-checkout', null ],
		];
	}

	private function request( string $country ): \KP_Create_Session {
		return new \KP_Create_Session( [ 'country' => $country, 'order_id' => null, 'include_address' => false ] );
	}

	/**
	 * The Basic auth header decoded back into a merchant id / shared secret pair.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function decodedAuth( string $country ): array {
		$header = $this->request( $country )->calculate_auth();

		$this->assertStringStartsWith( 'Basic ', $header );

		return explode( ':', base64_decode( substr( $header, strlen( 'Basic ' ) ) ), 2 );
	}
}
