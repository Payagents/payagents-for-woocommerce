<?php

use PHPUnit\Framework\TestCase;

class WebhookTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		update_option( 'payagents_webhook_secret', 'whsec_woo_secret' );
	}

	private function sign( $secret, $ts, $raw_body ) {
		return 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $raw_body, $secret );
	}

	public function test_verify_webhook_signature_rejects_skew_and_tampered_body() {
		$raw = '{"event":"charge.paid","order_id":100}';
		$ts  = (string) time();
		$sig = $this->sign( 'whsec_woo_secret', $ts, $raw );

		$this->assertTrue( PayAgents_Helpers::verify_webhook_signature( 'whsec_woo_secret', $ts, $sig, $raw, 300, (int) $ts + 60 ) );
		$this->assertFalse( PayAgents_Helpers::verify_webhook_signature( 'whsec_woo_secret', $ts, $sig, $raw, 300, (int) $ts + 305 ) );
		$this->assertFalse( PayAgents_Helpers::verify_webhook_signature( 'whsec_woo_secret', $ts, $sig, '{"event":"charge.paid","order_id":999}', 300, (int) $ts ) );
	}

	public function test_webhook_charge_paid_completes_pending_order() {
		$order = wc_create_order();
		$order->update_meta_data( '_payagents_charge_id', 'chg-1' );
		$order->save();

		$raw = wp_json_encode(
			array(
				'event'     => 'charge.paid',
				'charge_id' => 'chg-1',
				'order_id'  => $order->get_id(),
				'rail'      => 'x402',
				'tx_hash'   => '0xTx123',
			)
		);
		$ts  = (string) time();
		$req = new WP_REST_Request(
			null,
			array(
				'X-PayAgents-Timestamp' => $ts,
				'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw ),
			),
			$raw
		);

		$res = ( new PayAgents_REST_Webhook() )->handle_webhook( $req );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'AI assistant checkout', $order->get_payment_method_title() );
		$this->assertSame( 'x402', $order->get_meta( '_payagents_paid_rail', true ) );
	}

	public function test_webhook_charge_expired_cancels_pending_order_and_releases_stock() {
		$order = wc_create_order();
		$order->update_meta_data( '_payagents_charge_id', 'chg-2' );
		$order->save();

		$raw = wp_json_encode(
			array(
				'event'     => 'charge.expired',
				'charge_id' => 'chg-2',
				'order_id'  => $order->get_id(),
			)
		);
		$ts  = (string) time();
		$req = new WP_REST_Request(
			null,
			array(
				'X-PayAgents-Timestamp' => $ts,
				'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw ),
			),
			$raw
		);

		$res = ( new PayAgents_REST_Webhook() )->handle_webhook( $req );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'cancelled', $order->get_status() );
		$this->assertContains( $order->get_id(), PayAgents_Test_State::$stock_released );
	}

	public function test_webhook_rejects_invalid_signature_with_401() {
		$raw = '{"event":"charge.paid","order_id":100}';
		$req = new WP_REST_Request(
			null,
			array(
				'X-PayAgents-Timestamp' => (string) time(),
				'X-PayAgents-Signature' => 'sha256=deadbeef',
			),
			$raw
		);

		$res = ( new PayAgents_REST_Webhook() )->handle_webhook( $req );
		$this->assertSame( 401, $res->get_status() );
	}

	public function test_webhook_ignores_order_when_charge_id_does_not_match_stored_meta() {
		$order_a = wc_create_order();
		$order_a->update_meta_data( '_payagents_charge_id', 'chg-real' );
		$order_a->save();

		$order_b = wc_create_order();
		$order_b->update_meta_data( '_payagents_charge_id', 'chg-other' );
		$order_b->save();

		// Mismatched charge_id targeting order_b must NOT mark order_b paid.
		$raw_mismatch = wp_json_encode(
			array(
				'event'     => 'charge.paid',
				'charge_id' => 'chg-unknown',
				'order_id'  => $order_b->get_id(),
				'rail'      => 'x402',
				'tx_hash'   => '0xBad',
			)
		);
		$ts  = (string) time();
		$req = new WP_REST_Request(
			null,
			array(
				'X-PayAgents-Timestamp' => $ts,
				'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw_mismatch ),
			),
			$raw_mismatch
		);

		$res = ( new PayAgents_REST_Webhook() )->handle_webhook( $req );
		$this->assertSame( 200, $res->get_status() );
		$this->assertFalse( $res->get_data()['matched'] );
		$this->assertSame( 'pending', $order_a->get_status() );
		$this->assertSame( 'pending', $order_b->get_status() );

		// If order_id points to order_b but charge_id is chg-real, only order_a is completed.
		$raw_match = wp_json_encode(
			array(
				'event'     => 'charge.paid',
				'charge_id' => 'chg-real',
				'order_id'  => $order_b->get_id(),
				'rail'      => 'x402',
				'tx_hash'   => '0xReal',
			)
		);
		$req2 = new WP_REST_Request(
			null,
			array(
				'X-PayAgents-Timestamp' => $ts,
				'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw_match ),
			),
			$raw_match
		);
		$res2 = ( new PayAgents_REST_Webhook() )->handle_webhook( $req2 );
		$this->assertSame( 200, $res2->get_status() );
		$this->assertSame( $order_a->get_id(), $res2->get_data()['order_id'] );
		$this->assertSame( 'processing', $order_a->get_status() );
		$this->assertSame( 'pending', $order_b->get_status() );
	}

	public function test_replayed_signed_delivery_is_processed_once() {
		$order = wc_create_order();
		$order->update_meta_data( '_payagents_charge_id', 'chg-9' );
		$order->save();
		$raw = wp_json_encode( array( 'event' => 'charge.paid', 'charge_id' => 'chg-9', 'order_id' => $order->get_id(), 'rail' => 'l402', 'payment_hash' => 'ph' ) );
		$ts  = (string) time();
		$hdr = array( 'X-PayAgents-Timestamp' => $ts, 'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw ) );

		$first = ( new PayAgents_REST_Webhook() )->handle_webhook( new WP_REST_Request( null, $hdr, $raw ) );
		$this->assertSame( $order->get_id(), $first->get_data()['order_id'] );
		$notes = count( $order->notes );

		$again = ( new PayAgents_REST_Webhook() )->handle_webhook( new WP_REST_Request( null, $hdr, $raw ) );
		$this->assertSame( 200, $again->get_status() );
		$this->assertTrue( $again->get_data()['duplicate'] );
		$this->assertSame( $notes, count( $order->notes ), 'no second processing' );
	}

	public function test_expired_webhook_never_cancels_an_order_that_was_paid_meanwhile() {
		$order = wc_create_order();
		$order->update_meta_data( '_payagents_charge_id', 'chg-10' );
		$order->save();
		( new PayAgents_REST_Checkout() )->mark_order_paid( $order, 'x402', '0xabc', 'chg-10' );

		$raw = wp_json_encode( array( 'event' => 'charge.expired', 'charge_id' => 'chg-10', 'order_id' => $order->get_id() ) );
		$ts  = (string) time();
		$res = ( new PayAgents_REST_Webhook() )->handle_webhook( new WP_REST_Request( null, array( 'X-PayAgents-Timestamp' => $ts, 'X-PayAgents-Signature' => $this->sign( 'whsec_woo_secret', $ts, $raw ) ), $raw ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'processing', $order->get_status() );
	}
}
