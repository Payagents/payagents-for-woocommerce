<?php
/**
 * Store Readiness Checker: validates discovery, REST reachability, CDN 402 no-cache,
 * product catalog completeness, shipping zones, and PayAgents connection state.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Readiness checks shown on the plugin's admin tab (connection, discovery, headers, catalog).
 */
class PayAgents_Readiness {

	/**
	 * Run all readiness diagnostics and return pass/fail/warn results.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function run_checks() {
		$checks   = array();
		$checks[] = $this->check_store_connection();
		$checks[] = $this->check_shipping_zones();
		$checks[] = $this->check_llms_txt();
		$checks[] = $this->check_well_known_x402();
		$checks[] = $this->check_rest_products();
		$checks[] = $this->check_checkout_nocache();
		$checks[] = $this->check_authorization_header();
		$checks[] = $this->check_product_metadata();
		return $checks;
	}

	/**
	 * Store is connected to PayAgents.
	 *
	 * @return array
	 */
	private function check_store_connection() {
		$store_id = (string) get_option( 'payagents_store_id', '' );
		$api_key  = (string) get_option( 'payagents_api_key', '' );
		$mode     = (string) get_option( 'payagents_settlement_mode', 'managed' );
		$addr     = (string) get_option( 'payagents_settlement_address', '' );

		$ok = '' !== $store_id && '' !== $api_key && ( 'managed' === $mode || '' !== $addr );
		return array(
			'label'   => __( 'PayAgents Store Connection & Settlement', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => $ok
				/* translators: 1: PayAgents store ID, 2: settlement mode. */
				? sprintf( __( 'Connected (Store ID: %1$s, Mode: %2$s)', 'payagents-for-woocommerce' ), $store_id, $mode )
				: __( 'Store is not connected or settlement address is missing. Save and click "Connect Store" on the Settings tab.', 'payagents-for-woocommerce' ),
		);
	}

	/**
	 * Shipping zones exist so agent orders can be shipped.
	 *
	 * @return array
	 */
	private function check_shipping_zones() {
		$zones   = class_exists( 'WC_Shipping_Zones' ) ? WC_Shipping_Zones::get_zones() : array();
		$default = class_exists( 'WC_Shipping_Zone' ) ? new WC_Shipping_Zone( 0 ) : null;
		$methods = $default ? $default->get_shipping_methods( true ) : array();
		$ok      = ! empty( $zones ) || ! empty( $methods );

		return array(
			'label'   => __( 'WooCommerce Shipping Zones Configured', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => $ok
				/* translators: %d: number of shipping zones. */
				? sprintf( __( '%d shipping zone(s) found.', 'payagents-for-woocommerce' ), count( $zones ) + ( ! empty( $methods ) ? 1 : 0 ) )
				: __( 'No enabled shipping zones or methods found. Configure WooCommerce -> Settings -> Shipping.', 'payagents-for-woocommerce' ),
		);
	}

	/**
	 * /llms.txt is reachable.
	 *
	 * @return array
	 */
	private function check_llms_txt() {
		$url = home_url( '/llms.txt' );
		$res = wp_remote_get( $url, array( 'timeout' => 8 ) );
		if ( is_wp_error( $res ) ) {
			return array(
				'label'   => __( '/llms.txt Reachable', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = wp_remote_retrieve_body( $res );
		$ok   = 200 === $code && false !== strpos( $body, 'PayAgents Agent Commerce' );

		return array(
			'label'   => __( '/llms.txt Reachable', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => $ok
				/* translators: %s: URL that was checked. */
				? sprintf( __( 'HTTP 200 OK at %s', 'payagents-for-woocommerce' ), $url )
				/* translators: 1: HTTP status code, 2: URL that was checked. */
				: sprintf( __( 'HTTP %1$d at %2$s (flush permalinks if 404).', 'payagents-for-woocommerce' ), $code, $url ),
		);
	}

	/**
	 * /.well-known/x402 is reachable.
	 *
	 * @return array
	 */
	private function check_well_known_x402() {
		$url = home_url( '/.well-known/x402' );
		$res = wp_remote_get( $url, array( 'timeout' => 8 ) );
		if ( is_wp_error( $res ) ) {
			return array(
				'label'   => __( '/.well-known/x402 Manifest Reachable', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$ct   = (string) wp_remote_retrieve_header( $res, 'content-type' );
		$ok   = 200 === $code && false !== stripos( $ct, 'application/json' );

		return array(
			'label'   => __( '/.well-known/x402 Manifest Reachable', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			/* translators: 1: HTTP status code, 2: response Content-Type. */
			'details' => sprintf( __( 'HTTP %1$d (Content-Type: %2$s)', 'payagents-for-woocommerce' ), $code, $ct ),
		);
	}

	/**
	 * Catalog REST endpoint responds.
	 *
	 * @return array
	 */
	private function check_rest_products() {
		$url = rest_url( 'payagents/v1/products' );
		$res = wp_remote_get( $url, array( 'timeout' => 8 ) );
		if ( is_wp_error( $res ) ) {
			return array(
				'label'   => __( 'REST API Catalog Unblocked', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => $res->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$ok   = 200 === $code;

		return array(
			'label'   => __( 'REST API Catalog Unblocked', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => $ok
				/* translators: %s: URL that was checked. */
				? sprintf( __( 'HTTP 200 OK at %s', 'payagents-for-woocommerce' ), $url )
				/* translators: 1: HTTP status code, 2: URL that was checked. */
				: sprintf( __( 'Unexpected HTTP %1$d at %2$s', 'payagents-for-woocommerce' ), $code, $url ),
		);
	}

	/**
	 * Checkout responses are not cached by the CDN.
	 *
	 * @return array
	 */
	private function check_checkout_nocache() {
		$url = rest_url( 'payagents/v1/checkout' );
		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array() ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array(
				'label'   => __( 'Checkout Endpoint Not Cached by CDN/Proxy', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => $res->get_error_message(),
			);
		}

		$code          = (int) wp_remote_retrieve_response_code( $res );
		$cache_control = (string) wp_remote_retrieve_header( $res, 'cache-control' );
		$cf_cache      = (string) wp_remote_retrieve_header( $res, 'cf-cache-status' );
		$x_cache       = (string) wp_remote_retrieve_header( $res, 'x-cache' );

		$has_nocache = false !== stripos( $cache_control, 'no-store' );
		$not_hit     = false === stripos( $cf_cache, 'HIT' ) && false === stripos( $x_cache, 'HIT' );
		$ok          = in_array( $code, array( 400, 402, 503 ), true ) && $has_nocache && $not_hit;

		return array(
			'label'   => __( 'Checkout Endpoint Not Cached by CDN/Proxy', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => sprintf(
				/* translators: 1: HTTP status code, 2: Cache-Control header, 3: CF-Cache-Status header. */
				__( 'HTTP %1$d | Cache-Control: %2$s | CF-Cache-Status: %3$s', 'payagents-for-woocommerce' ),
				$code,
				$cache_control ? $cache_control : 'none',
				$cf_cache ? $cf_cache : 'none'
			),
		);
	}

	/**
	 * Authorization header reaches WordPress (needed for L402).
	 *
	 * @return array
	 */
	private function check_authorization_header() {
		$base = rest_url( 'payagents/v1/auth-check' );
		$url  = $base . ( false !== strpos( $base, '?' ) ? '&' : '?' ) . '_=' . time();
		$res  = wp_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array(
					'Authorization' => 'L402 payagents-readiness-check',
				),
			)
		);

		if ( is_wp_error( $res ) ) {
			return array(
				'label'   => __( 'L402 Authorization Header Passthrough', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => $res->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$ok   = 200 === $code && is_array( $body ) && ! empty( $body['authorization_received'] );

		if ( $ok ) {
			return array(
				'label'   => __( 'L402 Authorization Header Passthrough', 'payagents-for-woocommerce' ),
				'ok'      => true,
				/* translators: %s: site URL that was tested. */
				'details' => sprintf( __( 'HTTP 200 OK — test Authorization: L402 header reached WordPress at %s.', 'payagents-for-woocommerce' ), $base ),
			);
		}

		$htaccess_rule = 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]';
		return array(
			'label'       => __( 'L402 Authorization Header Passthrough', 'payagents-for-woocommerce' ),
			'ok'          => false,
			'details'     => sprintf(
				/* translators: %d: HTTP status code. */
				__( 'Authorization header was stripped before reaching WordPress (HTTP %d). L402 Lightning retries will loop until your host passes it through. Add this rule to your Apache .htaccess file (WordPress already reads REDIRECT_HTTP_AUTHORIZATION):', 'payagents-for-woocommerce' ),
				$code
			),
			'fix_snippet' => $htaccess_rule,
		);
	}

	/**
	 * Products have the data agents need (price, description, weight, GTIN).
	 *
	 * @return array
	 */
	private function check_product_metadata() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array(
				'label'   => __( 'Product Catalog Data Quality', 'payagents-for-woocommerce' ),
				'ok'      => false,
				'details' => __( 'WooCommerce unavailable.', 'payagents-for-woocommerce' ),
			);
		}

		$products = wc_get_products(
			array(
				'status' => 'publish',
				'type'   => 'simple',
				'limit'  => 100,
			)
		);

		$missing_price = 0;
		$missing_desc  = 0;
		$missing_wt    = 0;
		$missing_gtin  = 0;

		foreach ( $products as $p ) {
			if ( '' === (string) $p->get_price() ) {
				++$missing_price;
			}
			if ( '' === trim( (string) ( $p->get_short_description() ? $p->get_short_description() : $p->get_description() ) ) ) {
				++$missing_desc;
			}
			if ( $p->needs_shipping() && '' === (string) $p->get_weight() ) {
				++$missing_wt;
			}
			$gtin = method_exists( $p, 'get_global_unique_id' ) ? (string) $p->get_global_unique_id() : (string) $p->get_meta( '_global_unique_id', true );
			if ( '' === $gtin ) {
				++$missing_gtin;
			}
		}

		$ok = ! empty( $products ) && 0 === $missing_price && 0 === $missing_desc;

		return array(
			'label'   => __( 'Product Catalog Data Quality', 'payagents-for-woocommerce' ),
			'ok'      => $ok,
			'details' => sprintf(
				/* translators: 1: products checked, 2-5: counts missing price, description, weight and GTIN. */
				__( 'Checked %1$d simple product(s): missing price=%2$d, missing description=%3$d, missing weight=%4$d, missing GTIN=%5$d.', 'payagents-for-woocommerce' ),
				count( $products ),
				$missing_price,
				$missing_desc,
				$missing_wt,
				$missing_gtin
			),
		);
	}
}
