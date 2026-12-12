<?php

use PHPUnit\Framework\TestCase;

class CheckoutTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		update_option( 'payagents_store_id', '11111111-1111-1111-1111-111111111111' );
		update_option( 'payagents_api_key', 'pa_live_test' );
		update_option( 'woocommerce_currency', 'INR' );

		$simple = new WC_Product(
			array(
				'id'             => 10,
				'sku'            => 'TEE-BLK',
				'name'           => 'Agent T-Shirt',
				'type'           => 'simple',
				'price'          => '500.00',
				'stock_quantity' => 5,
			)
		);
		$variable = new WC_Product(
			array(
				'id'   => 11,
				'sku'  => 'VAR-SHIRT',
				'name' => 'Variable Shirt',
				'type' => 'variable',
			)
		);
		PayAgents_Test_State::$products        = array( 10 => $simple, 11 => $variable );
		PayAgents_Test_State::$products_by_sku = array( 'TEE-BLK' => 10, 'VAR-SHIRT' => 11 );
		PayAgents_Test_State::$shipping_rates  = array(
			'flat_rate:1' => new WC_Shipping_Rate( 'flat_rate:1', 'flat_rate', 'Standard Shipping', '100.00' ),
		);
	}

	private function sample_payload( $sku = 'TEE-BLK', $qty = 1 ) {
		return array(
			'items'            => array( array( 'sku' => $sku, 'qty' => $qty ) ),
			'email'            => 'buyer@example.com',
			'shipping_address' => array(
				'name'     => 'Ada Lovelace',
				'line1'    => '123 MG Road',
				'city'     => 'Bengaluru',
				'state'    => 'KA',
				'postcode' => '560001',
				'country'  => 'IN',
			),
		);
	}

	public function test_full_single_round_trip_checkout_402_then_retry_200_idempotent() {
		$challenge_calls = 0;
		$verify_calls    = 0;

		PayAgents_Test_State::$remote_post_handler = function ( $url, $args ) use ( &$challenge_calls, &$verify_calls ) {
			if ( false !== strpos( $url, '/v1/charge/challenge' ) ) {
				++$challenge_calls;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'charge_id'  => 'chg-abc',
							'expires_at' => gmdate( 'c', time() + 900 ),
							'advertise'  => array(
								'status'  => 402,
								'headers' => array(
									'Payment-Required'  => base64_encode( '{"x402Version":2,"accepts":[]}' ),
									'WWW-Authenticate'  => 'L402 macaroon="mac", invoice="lnbc1"',
								),
								'body'    => array(
									'charge_id'   => 'chg-abc',
									'usdc_amount' => '8330000',
									'sats_amount' => 8330,
								),
							),
						)
					),
				);
			}
			if ( false !== strpos( $url, '/v1/charge/verify' ) ) {
				++$verify_calls;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'paid'      => true,
							'rail'      => 'x402',
							'charge_id' => 'chg-abc',
							'tx_hash'   => '0xRealTx',
						)
					),
				);
			}
			return new WP_Error( 'unexpected_url', $url );
		};

		$ctrl    = new PayAgents_REST_Checkout();
		$payload = $this->sample_payload();

		// 1. Initial POST -> 402 with Cache-Control: no-store + Payment-Required + WWW-Authenticate
		$res1 = $ctrl->handle_checkout( new WP_REST_Request( $payload ) );
		$this->assertSame( 402, $res1->get_status() );
		$hdrs1 = $res1->get_headers();
		$this->assertStringContainsString( 'no-store', $hdrs1['Cache-Control'] );
		$this->assertArrayHasKey( 'Payment-Required', $hdrs1 );
		$this->assertArrayHasKey( 'WWW-Authenticate', $hdrs1 );
		$this->assertNotEmpty( $res1->get_data()['available_shipping_methods'] );
		$this->assertCount( 1, PayAgents_Test_State::$orders );
		$this->assertCount( 1, PayAgents_Test_State::$stock_reserved );

		// 2. Identical POST without proof -> reuses existing order (no duplicate order)
		$res_dup = $ctrl->handle_checkout( new WP_REST_Request( $payload ) );
		$this->assertSame( 402, $res_dup->get_status() );
		$this->assertCount( 1, PayAgents_Test_State::$orders );

		// 3. Retry identical POST WITH Payment-Signature -> 200 paid
		$res2 = $ctrl->handle_checkout( new WP_REST_Request( $payload, array( 'Payment-Signature' => 'b64proof' ) ) );
		$this->assertSame( 200, $res2->get_status() );
		$data2 = $res2->get_data();
		$this->assertSame( 'paid', $data2['status'] );
		$this->assertSame( 'x402', $data2['rail'] );
		$this->assertSame( 1, $verify_calls );

		// 4. Repeated paid retry -> returns cached 200 without calling verify again
		$res3 = $ctrl->handle_checkout( new WP_REST_Request( $payload, array( 'Payment-Signature' => 'b64proof' ) ) );
		$this->assertSame( 200, $res3->get_status() );
		$this->assertSame( 1, $verify_calls );
	}

	private function stub_challenge_only() {
		PayAgents_Test_State::$remote_post_handler = function ( $url, $args ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'charge_id'  => 'chg-rt',
						'expires_at' => gmdate( 'c', time() + 900 ),
						'advertise'  => array( 'status' => 402, 'headers' => array(), 'body' => array( 'charge_id' => 'chg-rt' ) ),
					)
				),
			);
		};
	}

	public function test_rest_shipping_loads_wc_runtime_mirrors_items_and_cleans_up() {
		$this->stub_challenge_only();
		$res = ( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $this->sample_payload( 'TEE-BLK', 2 ) ) );

		$this->assertSame( 402, $res->get_status() );
		$rt = PayAgents_Test_State::$wc_runtime;
		$this->assertSame( 1, $rt['loaded'], 'wc_load_cart() called when session/customer/cart are null (REST context)' );
		$this->assertSame( array( 'IN', 'KA', '560001', 'Bengaluru' ), $rt['location'] );
		$this->assertSame( array( array( 10, 2 ) ), $rt['added'], 'order items mirrored into the cart for cart-based shipping rules' );
		$this->assertGreaterThanOrEqual( 2, $rt['emptied'], 'cart emptied before mirroring and again after calculation' );
		$this->assertSame( array(), WC()->cart->contents, 'no agent cart state left behind' );
		$this->assertSame( 1, $rt['notices_cleared'] );
	}

	public function test_rest_shipping_cleans_up_even_when_shipping_calculation_throws() {
		$this->stub_challenge_only();
		PayAgents_Test_State::$wc_runtime['shipping_throws'] = true;

		$thrown = null;
		try {
			( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $this->sample_payload() ) );
		} catch ( RuntimeException $e ) {
			$thrown = $e;
		}

		$this->assertNotNull( $thrown );
		$this->assertSame( array(), WC()->cart->contents, 'finally{} emptied the temporary cart' );
		$this->assertSame( 1, PayAgents_Test_State::$wc_runtime['notices_cleared'] );
	}

	public function test_rejects_qty_above_one_for_sold_individually_products() {
		PayAgents_Test_State::$products[10]->sold_individually = true;
		$ctrl = new PayAgents_REST_Checkout();

		$res = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'TEE-BLK', 2 ) ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'sold_individually', $res->get_data()['error'] );

		$this->stub_challenge_only();
		$ok = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'TEE-BLK', 1 ) ) );
		$this->assertSame( 402, $ok->get_status() );
	}

	public function test_rejects_variable_products_unknown_skus_and_excess_quantity() {
		$ctrl = new PayAgents_REST_Checkout();

		$var_res = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'VAR-SHIRT', 1 ) ) );
		$this->assertSame( 400, $var_res->get_status() );
		$this->assertSame( 'variation_required', $var_res->get_data()['error'], 'variable products need an option (sku or attributes)' );

		$unk_res = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'MISSING', 1 ) ) );
		$this->assertSame( 404, $unk_res->get_status() );

		$qty_res = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'TEE-BLK', 99 ) ) );
		$this->assertSame( 409, $qty_res->get_status() );
		$this->assertSame( 'insufficient_stock', $qty_res->get_data()['error'] );
	}

	public function test_checkout_acquires_and_releases_mysql_lock_within_64_chars_and_handles_contention() {
		$queries = array();
		$GLOBALS['wpdb'] = new class( $queries ) {
			public $queries;
			public $next_lock = '1';
			public function __construct( &$queries ) {
				$this->queries = &$queries;
			}
			public function prepare( $sql, ...$args ) {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args );
			}
			public function get_var( $sql ) {
				$this->queries[] = $sql;
				if ( false !== strpos( $sql, 'GET_LOCK' ) ) {
					return $this->next_lock;
				}
				return '1';
			}
		};

		PayAgents_Test_State::$remote_post_handler = function () {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'charge_id'  => 'chg-lock-1',
						'expires_at' => gmdate( 'c', time() + 900 ),
						'advertise'  => array(
							'status'  => 402,
							'headers' => array( 'Payment-Required' => 'b64' ),
							'body'    => array( 'charge_id' => 'chg-lock-1' ),
						),
					)
				),
			);
		};

		$ctrl = new PayAgents_REST_Checkout();
		$res  = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload() ) );
		$this->assertSame( 402, $res->get_status() );
		$this->assertCount( 2, $queries );
		$this->assertStringContainsString( 'GET_LOCK(', $queries[0] );
		$this->assertStringContainsString( 'RELEASE_LOCK(', $queries[1] );
		preg_match( "/GET_LOCK\('([^']+)'/", $queries[0], $m );
		$this->assertNotEmpty( $m[1] );
		$this->assertLessThanOrEqual( 64, strlen( $m[1] ) );

		// Contention timeout -> 409 checkout_locked, no second order created.
		$GLOBALS['wpdb']->next_lock = '0';
		$busy = $ctrl->handle_checkout( new WP_REST_Request( $this->sample_payload( 'TEE-BLK', 2 ) ) );
		$this->assertSame( 409, $busy->get_status() );
		$this->assertSame( 'checkout_locked', $busy->get_data()['error'] );
		$this->assertCount( 1, PayAgents_Test_State::$orders );
	}

	public function test_auth_check_detects_l402_header_presence_or_stripping() {
		$ctrl = new PayAgents_REST_Checkout();

		$stripped = $ctrl->handle_auth_check( new WP_REST_Request( null, array() ) );
		$this->assertSame( 200, $stripped->get_status() );
		$this->assertFalse( $stripped->get_data()['authorization_received'] );

		$ok = $ctrl->handle_auth_check( new WP_REST_Request( null, array( 'Authorization' => 'L402 payagents-readiness-check' ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertTrue( $ok->get_data()['authorization_received'] );
	}
}
