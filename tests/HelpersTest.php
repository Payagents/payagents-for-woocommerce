<?php

use PHPUnit\Framework\TestCase;

class HelpersTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
	}

	public function test_to_minor_units_without_float_drift() {
		$this->assertSame( 1999, PayAgents_Helpers::to_minor_units( '19.99', 'USD' ) );
		$this->assertSame( 85000, PayAgents_Helpers::to_minor_units( '850.00', 'INR' ) );
		$this->assertSame( 1500, PayAgents_Helpers::to_minor_units( '1500', 'JPY' ) );
		$this->assertSame( 1250, PayAgents_Helpers::to_minor_units( '1.250', 'KWD' ) );
		$this->assertSame( 101, PayAgents_Helpers::to_minor_units( '1.005', 'USD' ) );
	}

	public function test_canonical_json_sorts_object_keys_recursively_and_preserves_list_order() {
		$a = array(
			'email' => 'agent@example.com',
			'items' => array(
				array( 'qty' => 2, 'sku' => 'SKU-A' ),
				array( 'qty' => 1, 'sku' => 'SKU-B' ),
			),
			'shipping_address' => array( 'postcode' => '110001', 'city' => 'Delhi' ),
		);
		$b = array(
			'shipping_address' => array( 'city' => 'Delhi', 'postcode' => '110001' ),
			'items' => array(
				array( 'sku' => 'SKU-A', 'qty' => 2 ),
				array( 'sku' => 'SKU-B', 'qty' => 1 ),
			),
			'email' => 'agent@example.com',
		);

		$this->assertSame(
			PayAgents_Helpers::canonical_json( $a ),
			PayAgents_Helpers::canonical_json( $b )
		);

		$key_a = PayAgents_Helpers::checkout_idempotency_key( 'POST', '/wp-json/payagents/v1/checkout', $a, 'store-1' );
		$key_b = PayAgents_Helpers::checkout_idempotency_key( 'POST', '/wp-json/payagents/v1/checkout', $b, 'store-1' );
		$this->assertSame( $key_a, $key_b );
	}

	public function test_extract_payment_headers_is_case_insensitive_and_ignores_bearer_jwt() {
		$headers = array(
			'payment-signature' => '  base64sig  ',
			'authorization'     => 'Bearer some-non-402-token',
		);
		$extracted = PayAgents_Helpers::extract_payment_headers( $headers );
		$this->assertSame( array( 'Payment-Signature' => 'base64sig' ), $extracted );

		$l402 = PayAgents_Helpers::extract_payment_headers( array( 'Authorization' => 'L402 mac:preimage' ) );
		$this->assertSame( array( 'Authorization' => 'L402 mac:preimage' ), $l402 );
	}

	public function test_client_ip_trusts_cloudflare_header_only_from_cloudflare() {
		// Direct request with a spoofed header: ignored.
		$this->assertSame( '203.0.113.7', PayAgents_Helpers::client_ip( array( 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4' ) ) );
		// Via a Cloudflare edge (IPv4 and IPv6): the real client.
		$this->assertSame( '198.51.100.20', PayAgents_Helpers::client_ip( array( 'REMOTE_ADDR' => '104.16.5.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.20' ) ) );
		$this->assertSame( '2001:db8::1', PayAgents_Helpers::client_ip( array( 'REMOTE_ADDR' => '2606:4700:10::6816:1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::1' ) ) );
		// Garbage header from Cloudflare range: fall back to the edge IP.
		$this->assertSame( '104.16.5.9', PayAgents_Helpers::client_ip( array( 'REMOTE_ADDR' => '104.16.5.9', 'HTTP_CF_CONNECTING_IP' => 'not-an-ip' ) ) );
		$this->assertSame( '0.0.0.0', PayAgents_Helpers::client_ip( array() ) );
	}

	public function test_ip_in_cidr() {
		$this->assertTrue( PayAgents_Helpers::ip_in_cidr( '104.23.255.255', '104.16.0.0/13' ) );
		$this->assertFalse( PayAgents_Helpers::ip_in_cidr( '104.24.0.0', '104.16.0.0/13' ) );
		$this->assertTrue( PayAgents_Helpers::ip_in_cidr( '162.159.1.1', '162.158.0.0/15' ) );
		$this->assertFalse( PayAgents_Helpers::ip_in_cidr( '10.0.0.1', '2606:4700::/32' ) );
		$this->assertTrue( PayAgents_Helpers::ip_in_cidr( '2a06:98c7:ffff::1', '2a06:98c0::/29' ) );
		$this->assertFalse( PayAgents_Helpers::ip_in_cidr( '2a06:98c8::1', '2a06:98c0::/29' ) );
	}
}
