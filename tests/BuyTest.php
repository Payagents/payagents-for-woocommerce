<?php

use PHPUnit\Framework\TestCase;

/**
 * Digital products: one request answers 402, the paid retry returns the item itself.
 */
class BuyTest extends TestCase {

	private $challenges = array();
	private $verifies   = array();
	private $verify_response;

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		update_option( 'payagents_store_id', '11111111-1111-1111-1111-111111111111' );
		update_option( 'payagents_api_key', 'pa_live_test' );
		update_option( 'woocommerce_currency', 'INR' );

		PayAgents_Test_State::$products = array(
			30 => new WC_Product(
				array(
					'id'             => 30,
					'sku'            => 'EBOOK-LN',
					'name'           => 'Lightning Field Guide (PDF)',
					'price'          => '3.00',
					'needs_shipping' => false,
					'managing_stock' => false,
					'downloads'      => array( 'f1' => 'lightning-field-guide.pdf' ),
					'purchase_note'  => '<p>Thanks! Your bonus code: <strong>LN-2026</strong></p>',
				)
			),
			31 => new WC_Product( array( 'id' => 31, 'sku' => 'TEE-BLK', 'name' => 'T-Shirt', 'price' => '5.00' ) ),
		);
		PayAgents_Test_State::$products_by_sku = array( 'EBOOK-LN' => 30, 'TEE-BLK' => 31 );

		$this->challenges      = array();
		$this->verifies        = array();
		$this->verify_response = null;
		PayAgents_Test_State::$remote_post_handler = function ( $url, $args ) {
			$body = json_decode( $args['body'], true );
			if ( false !== strpos( $url, '/v1/charge/challenge' ) ) {
				$this->challenges[] = $body;
				$n                  = count( $this->challenges );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'charge_id' => 'chg-' . $n,
							'advertise' => array(
								'headers' => array( 'WWW-Authenticate' => 'L402 macaroon="m' . $n . '", invoice="lnbc' . $n . '"' ),
								'body'    => array( 'charge_id' => 'chg-' . $n, 'sats_amount' => 36 ),
							),
						)
					),
				);
			}
			if ( false !== strpos( $url, '/v1/charge/verify' ) ) {
				$this->verifies[] = $body;
				return $this->verify_response;
			}
			return new WP_Error( 'unexpected_url', $url );
		};
	}

	private function request( $sku, $headers = array(), $method = 'GET', $params = array() ) {
		$req         = new WP_REST_Request( null, $headers );
		$req->method = $method;
		$req->set_param( 'sku', $sku );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return $req;
	}

	private function paid_verify( $charge_id, $order_ref ) {
		$this->verify_response = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'paid' => true, 'rail' => 'l402', 'charge_id' => $charge_id, 'order_id' => $order_ref, 'payment_hash' => 'ph-1' ) ),
		);
	}

	public function test_unpaid_request_gets_402_with_item_and_creates_no_order() {
		$res = ( new PayAgents_REST_Checkout() )->handle_buy( $this->request( 'EBOOK-LN' ) );

		$this->assertSame( 402, $res->get_status() );
		$this->assertArrayHasKey( 'WWW-Authenticate', $res->get_headers() );
		$this->assertStringContainsString( 'no-store', $res->get_headers()['Cache-Control'] );
		$item = $res->get_data()['item'];
		$this->assertSame( 'EBOOK-LN', $item['sku'] );
		$this->assertSame( '3.00', $item['price'] );
		$this->assertCount( 0, PayAgents_Test_State::$orders, 'probes must not create WooCommerce orders' );

		$c = $this->challenges[0];
		$this->assertSame( 300, $c['fiat_amount'] );
		$this->assertSame( '/wp-json/payagents/v1/buy/EBOOK-LN', $c['resource'] );
		$this->assertSame( 'GET', $c['method'] );
		$this->assertStringStartsWith( 'buy:', $c['order_id'] );
	}

	public function test_each_request_gets_its_own_charge() {
		$ctrl = new PayAgents_REST_Checkout();
		$ctrl->handle_buy( $this->request( 'EBOOK-LN' ) );
		$ctrl->handle_buy( $this->request( 'EBOOK-LN' ) );
		$this->assertCount( 2, $this->challenges );
		$this->assertNotSame( $this->challenges[0]['order_id'], $this->challenges[1]['order_id'] );
		$this->assertNotSame( $this->challenges[0]['idempotency_key'], $this->challenges[1]['idempotency_key'] );
	}

	public function test_paid_retry_creates_completed_order_and_returns_the_item() {
		$ctrl = new PayAgents_REST_Checkout();
		$ctrl->handle_buy( $this->request( 'EBOOK-LN', array(), 'GET', array( 'email' => 'reader@example.com' ) ) );
		$this->paid_verify( 'chg-1', $this->challenges[0]['order_id'] );

		$res = $ctrl->handle_buy( $this->request( 'EBOOK-LN', array( 'Authorization' => 'L402 m1:preimage' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'paid', $data['status'] );
		$this->assertSame( 'lightning-field-guide.pdf', $data['delivery']['downloads'][0]['name'] );
		$this->assertStringContainsString( 'download_file=30', $data['delivery']['downloads'][0]['url'] );
		$this->assertStringContainsString( 'reader%40example.com', $data['delivery']['downloads'][0]['url'], 'email from the 402 request is kept' );
		$this->assertSame( 'Thanks! Your bonus code: LN-2026', $data['delivery']['notes'][0]['note'] );

		$this->assertCount( 1, PayAgents_Test_State::$orders );
		$order = reset( PayAgents_Test_State::$orders );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'chg-1', $order->get_meta( '_payagents_charge_id' ) );
		$this->assertArrayNotHasKey( 'charge_id', $this->verifies[0], 'omitted, never null: the backend schema rejects null' );
		$this->assertSame( '/wp-json/payagents/v1/buy/EBOOK-LN', $this->verifies[0]['resource'] );
		$this->assertSame( array(), PayAgents_Test_State::$transients ? array_filter( array_keys( PayAgents_Test_State::$transients ), function ( $k ) { return 0 === strpos( $k, 'payagents_buy_' ); } ) : array(), 'intent cleared' );
	}

	public function test_webhook_then_retry_does_not_duplicate_the_order() {
		$ctrl = new PayAgents_REST_Checkout();
		$ctrl->handle_buy( $this->request( 'EBOOK-LN' ) );
		$ref   = $this->challenges[0]['order_id'];
		$token = substr( $ref, 4 );

		$first = $ctrl->fulfil_buy_intent( $token, 'chg-1', 'l402', 'ph-1' ); // e.g. from the charge.paid webhook
		$this->assertInstanceOf( 'WC_Order', $first );
		$this->assertSame( 'ai-buyer@agent.invalid', $first->billing_email );

		$this->paid_verify( 'chg-1', $ref );
		$res = $ctrl->handle_buy( $this->request( 'EBOOK-LN', array( 'Authorization' => 'L402 m1:preimage' ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( $first->get_id(), $res->get_data()['order_id'] );
		$this->assertCount( 1, PayAgents_Test_State::$orders );
	}

	public function test_rejected_or_replayed_proof_is_passed_through() {
		$this->verify_response = array( 'response' => array( 'code' => 402 ), 'body' => json_encode( array( 'paid' => false, 'status' => 'already_consumed' ) ) );
		$res = ( new PayAgents_REST_Checkout() )->handle_buy( $this->request( 'EBOOK-LN', array( 'Authorization' => 'L402 old:proof' ) ) );
		$this->assertSame( 402, $res->get_status() );
		$this->assertSame( 'already_consumed', $res->get_data()['status'] );
		$this->assertCount( 0, PayAgents_Test_State::$orders );
	}

	public function test_physical_and_unknown_products_are_refused() {
		$ctrl = new PayAgents_REST_Checkout();
		$res  = $ctrl->handle_buy( $this->request( 'TEE-BLK' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'not_digital', $res->get_data()['error'] );
		$this->assertSame( 404, $ctrl->handle_buy( $this->request( 'NOPE' ) )->get_status() );
		$this->assertCount( 0, $this->challenges );
	}

	public function test_catalog_and_llms_point_agents_to_buy_url() {
		$data = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[30] );
		$this->assertTrue( $data['digital'] );
		$this->assertSame( 'https://shop.test/wp-json/payagents/v1/buy/EBOOK-LN', $data['buy_url'] );
		$this->assertArrayNotHasKey( 'buy_url', PayAgents_Catalog::serialize( PayAgents_Test_State::$products[31] ) );

		$llms = ( new PayAgents_Discovery() )->build_llms_section();
		$this->assertStringContainsString( 'Digital products (instant delivery)', $llms );
	}

	public function test_challenge_failure_drops_the_intent_and_bad_emails_fall_back() {
		PayAgents_Test_State::$remote_post_handler = function () {
			return array( 'response' => array( 'code' => 500 ), 'body' => json_encode( array( 'error' => 'boom' ) ) );
		};
		$res = ( new PayAgents_REST_Checkout() )->handle_buy( $this->request( 'EBOOK-LN', array(), 'GET', array( 'email' => 'not-an-email' ) ) );
		$this->assertSame( 502, $res->get_status() );
		$this->assertSame( array(), array_values( array_filter( array_keys( PayAgents_Test_State::$transients ), function ( $k ) { return 0 === strpos( $k, 'payagents_buy_' ); } ) ) );

		$this->setUp();
		$ctrl = new PayAgents_REST_Checkout();
		$ctrl->handle_buy( $this->request( 'EBOOK-LN', array(), 'GET', array( 'email' => 'not-an-email' ) ) );
		$token = substr( $this->challenges[0]['order_id'], 4 );
		$this->assertSame( 'ai-buyer@agent.invalid', PayAgents_Test_State::$transients[ 'payagents_buy_' . $token ]['email'] );
	}

	public function test_sku_with_plus_is_not_decoded_twice() {
		PayAgents_Test_State::$products[32]             = new WC_Product( array( 'id' => 32, 'sku' => 'C++GUIDE', 'name' => 'C++ Guide', 'price' => '1.00', 'needs_shipping' => false ) );
		PayAgents_Test_State::$products_by_sku['C++GUIDE'] = 32;
		$res = ( new PayAgents_REST_Checkout() )->handle_buy( $this->request( 'C++GUIDE' ) );
		$this->assertSame( 402, $res->get_status() );
		$this->assertSame( 'C++GUIDE', $res->get_data()['item']['sku'] );
	}
}
