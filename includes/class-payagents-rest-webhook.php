<?php
/**
 * Webhook receiver endpoint: POST /wp-json/payagents/v1/webhook
 * Handles charge.paid (backup completion) and charge.expired (cancel order & release stock).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Receives signed PayAgents webhooks (charge.paid / charge.expired).
 */
class PayAgents_REST_Webhook {

	const NAMESPACE = 'payagents/v1';

	/**
	 * Register webhook REST route.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/webhook',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Verify HMAC-SHA256(${timestamp}.${raw_body}) + 5m skew and process event.
	 *
	 * @param WP_REST_Request $request Incoming webhook request.
	 * @return WP_REST_Response
	 */
	public function handle_webhook( WP_REST_Request $request ) {
		$secret    = (string) get_option( 'payagents_webhook_secret', '' );
		$signature = (string) $request->get_header( 'x-payagents-signature' );
		$timestamp = (string) $request->get_header( 'x-payagents-timestamp' );
		$raw_body  = $request->get_body();

		if ( ! PayAgents_Helpers::verify_webhook_signature( $secret, $timestamp, $signature, $raw_body, 300 ) ) {
			$this->log( 'Webhook signature/timestamp verification failed.', 'warning' );
			return new WP_REST_Response( array( 'error' => 'invalid_signature' ), 401 );
		}

		// Replay protection inside the 5-minute signature window: each signed delivery is
		// processed once. Backend retries are re-signed with a new timestamp, and the
		// handlers below are idempotent, so legitimate retries still go through.
		$replay_key = 'payagents_wh_' . substr( hash( 'sha256', $timestamp . '|' . strtolower( trim( $signature ) ) ), 0, 40 );
		if ( false !== get_transient( $replay_key ) ) {
			return new WP_REST_Response(
				array(
					'received'  => true,
					'duplicate' => true,
				),
				200
			);
		}
		set_transient( $replay_key, 1, 15 * MINUTE_IN_SECONDS );

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) || empty( $payload['event'] ) ) {
			return new WP_REST_Response( array( 'error' => 'invalid_payload' ), 400 );
		}

		$event     = sanitize_text_field( (string) $payload['event'] );
		$charge_id = isset( $payload['charge_id'] ) ? sanitize_text_field( (string) $payload['charge_id'] ) : '';
		$order_id  = isset( $payload['order_id'] ) ? absint( $payload['order_id'] ) : 0;

		if ( '' === $charge_id ) {
			$this->log( sprintf( 'Webhook %s: missing charge_id (order_id=%d).', $event, $order_id ), 'warning' );
			return new WP_REST_Response(
				array(
					'received' => true,
					'matched'  => false,
				),
				200
			);
		}

		// Paid digital purchase whose buyer never came back for the item: create the order now
		// so the merchant sees the sale (the buyer's download access is on the order).
		$order_ref = isset( $payload['order_id'] ) ? (string) $payload['order_id'] : '';
		if ( 'charge.expired' === $event && 0 === strpos( $order_ref, PayAgents_REST_Checkout::BUY_INTENT_PREFIX ) ) {
			// Unpaid digital purchase: nothing in WooCommerce to cancel, just drop the intent.
			delete_transient( 'payagents_buy_' . sanitize_text_field( substr( $order_ref, strlen( PayAgents_REST_Checkout::BUY_INTENT_PREFIX ) ) ) );
			return new WP_REST_Response(
				array(
					'received' => true,
					'matched'  => true,
				),
				200
			);
		}
		if ( 'charge.paid' === $event && 0 === strpos( $order_ref, PayAgents_REST_Checkout::BUY_INTENT_PREFIX ) ) {
			$fulfilled = ( new PayAgents_REST_Checkout() )->fulfil_buy_intent(
				sanitize_text_field( substr( $order_ref, strlen( PayAgents_REST_Checkout::BUY_INTENT_PREFIX ) ) ),
				$charge_id,
				isset( $payload['rail'] ) ? sanitize_text_field( (string) $payload['rail'] ) : 'x402',
				! empty( $payload['tx_hash'] ) ? sanitize_text_field( (string) $payload['tx_hash'] ) : sanitize_text_field( (string) ( $payload['payment_hash'] ?? '' ) )
			);
			if ( is_wp_error( $fulfilled ) ) {
				$this->log( sprintf( 'Webhook charge.paid for digital purchase %s could not be fulfilled: %s', $charge_id, $fulfilled->get_error_message() ), 'error' );
				return new WP_REST_Response(
					array(
						'received' => true,
						'matched'  => false,
					),
					200
				);
			}
			return new WP_REST_Response(
				array(
					'received' => true,
					'order_id' => $fulfilled->get_id(),
				),
				200
			);
		}

		$order = $this->resolve_order( $order_id, $charge_id );
		if ( ! $order ) {
			$this->log( sprintf( 'Webhook %s: order not found or _payagents_charge_id mismatch (order_id=%d, charge_id=%s).', $event, $order_id, $charge_id ), 'info' );
			return new WP_REST_Response(
				array(
					'received' => true,
					'matched'  => false,
				),
				200
			);
		}

		$stored_charge_id = (string) $order->get_meta( '_payagents_charge_id', true );
		if ( '' === $stored_charge_id || ! hash_equals( $charge_id, $stored_charge_id ) ) {
			$this->log(
				sprintf(
					'Webhook %s: refusing to act on order #%d because stored _payagents_charge_id (%s) does not match event charge_id (%s).',
					$event,
					$order->get_id(),
					$stored_charge_id,
					$charge_id
				),
				'warning'
			);
			return new WP_REST_Response(
				array(
					'received' => true,
					'matched'  => false,
				),
				200
			);
		}

		$checkout = new PayAgents_REST_Checkout();

		if ( 'charge.paid' === $event ) {
			if ( 'pending' === $order->get_status() ) {
				$rail       = isset( $payload['rail'] ) ? sanitize_text_field( (string) $payload['rail'] ) : 'x402';
				$tx_or_hash = ! empty( $payload['tx_hash'] )
					? sanitize_text_field( (string) $payload['tx_hash'] )
					: sanitize_text_field( (string) ( $payload['payment_hash'] ?? '' ) );

				$checkout->mark_order_paid( $order, $rail, $tx_or_hash, $charge_id );
				$this->log( sprintf( 'Webhook charge.paid completed order #%d (rail=%s).', $order->get_id(), $rail ), 'info' );
			}
			return new WP_REST_Response(
				array(
					'received' => true,
					'order_id' => $order->get_id(),
				),
				200
			);
		}

		if ( 'charge.expired' === $event ) {
			if ( 'pending' === $order->get_status() ) {
				$checkout->cancel_expired_order( $order );
				$this->log( sprintf( 'Webhook charge.expired cancelled pending order #%d and released stock.', $order->get_id() ), 'info' );
			}
			return new WP_REST_Response(
				array(
					'received' => true,
					'order_id' => $order->get_id(),
				),
				200
			);
		}

		return new WP_REST_Response(
			array(
				'received' => true,
				'ignored'  => true,
			),
			200
		);
	}

	/**
	 * Lookup order by ID or _payagents_charge_id meta (HPOS-compatible),
	 * only matching orders whose _payagents_charge_id equals $charge_id.
	 *
	 * @param int    $order_id  Order ID.
	 * @param string $charge_id Charge UUID.
	 * @return WC_Order|null
	 */
	private function resolve_order( $order_id, $charge_id ) {
		if ( '' === $charge_id ) {
			return null;
		}
		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$stored_charge_id = (string) $order->get_meta( '_payagents_charge_id', true );
				if ( '' !== $stored_charge_id && hash_equals( $charge_id, $stored_charge_id ) ) {
					return $order;
				}
			}
		}
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_payagents_charge_id',
				'meta_value' => $charge_id,
			)
		);
		if ( ! empty( $orders ) ) {
			$stored_charge_id = (string) $orders[0]->get_meta( '_payagents_charge_id', true );
			if ( '' !== $stored_charge_id && hash_equals( $charge_id, $stored_charge_id ) ) {
				return $orders[0];
			}
		}
		return null;
	}

	/**
	 * Log via WooCommerce logger (source: payagents).
	 *
	 * @param string $message Message.
	 * @param string $level   Log level.
	 */
	private function log( $message, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'payagents' ) );
		}
	}
}
