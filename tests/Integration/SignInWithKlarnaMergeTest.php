<?php

declare(strict_types=1);

namespace Tests\Integration;

use Krokedil\Klarna\SignInWithKlarna\User;
use Tests\Support\IntegrationTestCase;

/**
 * What a first Sign in with Klarna does to an existing store account.
 *
 * @covers \Krokedil\Klarna\SignInWithKlarna\User::merge_with_existing_user
 */
class SignInWithKlarnaMergeTest extends IntegrationTestCase {

	public function test_the_account_settings_are_kept_and_only_the_address_is_updated(): void {
		$user_id = self::factory()->user->create(
			[
				'user_login'  => 'shopper',
				'user_email'  => 'shopper@example.com',
				'user_pass'   => 'the-shoppers-own-password',
				'role'        => 'subscriber',
				'first_name'  => 'Store',
				'last_name'   => 'Name',
				'description' => 'Wholesale buyer',
				'locale'      => 'en_US',
			]
		);
		update_user_meta( $user_id, 'shipping_address_1', 'Lagergatan 1' );

		$merged = $this->signInWithKlarna( 'shopper@example.com' );

		$this->assertSame( $user_id, $merged );
		$user = get_userdata( $user_id );
		$this->assertTrue( wp_check_password( 'the-shoppers-own-password', $user->user_pass, $user_id ), 'The customer keeps their password.' );
		$this->assertSame( [ 'subscriber' ], array_values( $user->roles ), 'A special role is not replaced with customer.' );
		$this->assertSame( 'shopper', $user->user_login );
		$this->assertSame( 'Store', $user->first_name );
		$this->assertSame( 'Name', $user->last_name );
		$this->assertSame( 'Wholesale buyer', $user->description );
		$this->assertSame( 'en_US', get_user_meta( $user_id, 'locale', true ) );

		$this->assertSame( 'Klarnagatan 2', get_user_meta( $user_id, 'billing_address_1', true ), 'The billing address comes from Klarna.' );
		$this->assertSame( 'Lagergatan 1', get_user_meta( $user_id, 'shipping_address_1', true ), 'A saved shipping address is not overwritten.' );
		$this->assertSame( 'Stockholm', get_user_meta( $user_id, 'shipping_city', true ), 'An empty shipping field is filled from Klarna.' );
	}

	private function signInWithKlarna( string $email ) {
		$user = new User( null );

		return $user->merge_with_existing_user(
			$user->get_user_data(
				[
					'email'           => $email,
					'given_name'      => 'Klarna',
					'family_name'     => 'Shopper',
					'locale'          => 'sv-SE',
					'billing_address' => [
						'street_address' => 'Klarnagatan 2',
						'postal_code'    => '11122',
						'city'           => 'Stockholm',
						'country'        => 'SE',
					],
				]
			)
		);
	}
}
