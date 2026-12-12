<?php
/**
 * HTTP client for PayAgents API endpoints (/v1/stores/connect, /v1/charge/challenge, /v1/charge/verify).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Client for the PayAgents API (store connection, charges, verification).
 */
class PayAgents_Api_Client {

	const DEFAULT_API_URL = 'https://api.payagents.io';

	/**
	 * Resolve configured PayAgents API base URL.
	 *
	 * @return string
	 */
	public static function get_base_url() {
		$configured = get_option( 'payagents_api_url', self::DEFAULT_API_URL );
		$configured = trim( (string) $configured );
		if ( '' === $configured ) {
			$configured = self::DEFAULT_API_URL;
		}
		return untrailingslashit( $configured );
	}

	/**
	 * Connect or update this WooCommerce store on PayAgents.
	 *
	 * @param string $api_key API key.
	 * @param array  $payload Store connection payload.
	 * @return array|WP_Error
	 */
	public function connect_store( $api_key, $payload ) {
		return $this->post( '/v1/stores/connect', $payload, $api_key );
	}

	/**
	 * Create or reuse a fiat rate-locked 402 challenge for an order.
	 *
	 * @param array $payload Challenge creation payload.
	 * @return array|WP_Error
	 */
	public function create_challenge( $payload ) {
		$api_key = (string) get_option( 'payagents_api_key', '' );
		return $this->post( '/v1/charge/challenge', $payload, $api_key );
	}

	/**
	 * Verify payment proof headers for a checkout retry.
	 *
	 * @param array $payload Verification payload ({ store_id, charge_id?, headers }).
	 * @return array|WP_Error
	 */
	public function verify_charge( $payload ) {
		$api_key = (string) get_option( 'payagents_api_key', '' );
		return $this->post( '/v1/charge/verify', $payload, $api_key );
	}

	/**
	 * Execute a POST request to PayAgents API and parse JSON response + status code.
	 *
	 * @param string $path    API path.
	 * @param array  $body    Request body.
	 * @param string $api_key Bearer API key.
	 * @return array|WP_Error
	 */
	private function post( $path, $body, $api_key ) {
		if ( '' === $api_key ) {
			return new WP_Error( 'payagents_missing_api_key', __( 'PayAgents API key is not configured.', 'payagents-for-woocommerce' ) );
		}

		$url      = self::get_base_url() . $path;
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->log( 'API error on ' . $path . ': ' . $response->get_error_message(), 'error' );
			return $response;
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$decoded  = json_decode( $raw_body, true );

		return array(
			'status' => $status,
			'body'   => is_array( $decoded ) ? $decoded : array( 'raw' => $raw_body ),
		);
	}

	/**
	 * Write diagnostic line to WooCommerce logger (source: payagents).
	 *
	 * @param string $message Log message.
	 * @param string $level   WC log level.
	 */
	private function log( $message, $level = 'info' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'payagents' ) );
		}
	}
}
