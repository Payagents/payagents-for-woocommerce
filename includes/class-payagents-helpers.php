<?php
/**
 * Pure helper functions for canonical JSON hashing, money minor-unit conversion,
 * and header extraction. Prefixed with payagents_ / PayAgents_.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared helpers: money units, headers, signatures, client IP.
 */
class PayAgents_Helpers {

	/**
	 * ISO-4217 minor unit decimal counts.
	 *
	 * @param string $currency Three-letter currency code.
	 * @return int
	 */
	public static function currency_decimals( $currency ) {
		$code = strtoupper( trim( (string) $currency ) );
		$zero = array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );
		if ( in_array( $code, $zero, true ) ) {
			return 0;
		}
		$three = array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' );
		if ( in_array( $code, $three, true ) ) {
			return 3;
		}
		return 2;
	}

	/**
	 * Convert a decimal price string or number into integer minor units without float drift.
	 *
	 * @param string|int|float $amount   Decimal price amount (e.g. "19.99").
	 * @param string           $currency ISO-4217 code.
	 * @return int
	 */
	public static function to_minor_units( $amount, $currency ) {
		$decimals = self::currency_decimals( $currency );
		$raw      = trim( (string) $amount );
		if ( '' === $raw || ! preg_match( '/^-?\d+(\.\d+)?$/', $raw ) ) {
			return 0;
		}

		$negative = ( '-' === $raw[0] );
		if ( $negative ) {
			$raw = substr( $raw, 1 );
		}

		$parts = explode( '.', $raw, 2 );
		$whole = $parts[0];
		$frac  = isset( $parts[1] ) ? $parts[1] : '';

		if ( 0 === $decimals ) {
			$minor = (int) $whole;
		} else {
			$padded = substr( str_pad( $frac, $decimals, '0', STR_PAD_RIGHT ), 0, $decimals );
			$minor  = (int) ( $whole . $padded );
			// Round half-up if extra fractional digits exist beyond $decimals.
			if ( strlen( $frac ) > $decimals && (int) $frac[ $decimals ] >= 5 ) {
				++$minor;
			}
		}

		return $negative ? -$minor : $minor;
	}

	/**
	 * Inverse of to_minor_units(): integer minor units -> decimal string ("1999", "USD" -> "19.99").
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency ISO-4217 code.
	 * @return string
	 */
	public static function from_minor_units( $minor, $currency ) {
		$decimals = self::currency_decimals( $currency );
		$minor    = (int) $minor;
		$sign     = $minor < 0 ? '-' : '';
		$abs      = (string) abs( $minor );
		if ( 0 === $decimals ) {
			return $sign . $abs;
		}
		$abs = str_pad( $abs, $decimals + 1, '0', STR_PAD_LEFT );
		return $sign . substr( $abs, 0, -$decimals ) . '.' . substr( $abs, -$decimals );
	}

	/**
	 * Recursively sort associative array keys for deterministic JSON serialization.
	 * Indexed lists preserve element order.
	 *
	 * @param mixed $value Value to canonicalize.
	 * @return mixed
	 */
	public static function canonicalize_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array() === $value ) {
			return array();
		}

		// Check if list (0..n-1 sequential integer keys).
		$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( $is_list ) {
			return array_map( array( __CLASS__, 'canonicalize_value' ), $value );
		}

		ksort( $value, SORT_STRING );
		$sorted = array();
		foreach ( $value as $k => $v ) {
			$sorted[ $k ] = self::canonicalize_value( $v );
		}
		return $sorted;
	}

	/**
	 * Encode value to deterministic canonical JSON string.
	 *
	 * @param mixed $value Input data.
	 * @return string
	 */
	public static function canonical_json( $value ) {
		$canonical = self::canonicalize_value( $value );
		$flags     = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		if ( function_exists( 'wp_json_encode' ) ) {
			return (string) wp_json_encode( $canonical, $flags );
		}
		return (string) json_encode( $canonical, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fallback when WordPress is not loaded (unit tests).
	}

	/**
	 * Compute deterministic SHA-256 idempotency key for checkout requests.
	 *
	 * @param string $method   HTTP method (uppercase).
	 * @param string $path     Request path.
	 * @param array  $body     Decoded request payload.
	 * @param string $store_id Connected PayAgents store UUID.
	 * @return string
	 */
	public static function checkout_idempotency_key( $method, $path, $body, $store_id ) {
		$canonical_body = self::canonical_json( $body );
		$input          = strtoupper( $method ) . "\n" . $path . "\n" . $canonical_body . "\n" . $store_id;
		return hash( 'sha256', $input );
	}

	/**
	 * Verify HMAC-SHA256 webhook signature over `${timestamp}.${raw_body}` within skew tolerance.
	 *
	 * @param string   $secret        Webhook signing secret.
	 * @param string   $timestamp     Unix epoch seconds string from header.
	 * @param string   $signature     `sha256=<hex>` header value.
	 * @param string   $raw_body      Exact raw HTTP request body.
	 * @param int      $tolerance_sec Allowed clock skew (default 300s).
	 * @param int|null $now           Optional current timestamp for unit tests.
	 * @return bool
	 */
	public static function verify_webhook_signature( $secret, $timestamp, $signature, $raw_body, $tolerance_sec = 300, $now = null ) {
		if ( '' === $secret || '' === $timestamp || '' === $signature ) {
			return false;
		}
		if ( ! ctype_digit( (string) $timestamp ) ) {
			return false;
		}

		$ts           = (int) $timestamp;
		$current_time = null !== $now ? (int) $now : time();
		if ( abs( $current_time - $ts ) > (int) $tolerance_sec ) {
			return false;
		}

		$signed_payload = $ts . '.' . $raw_body;
		$expected       = 'sha256=' . hash_hmac( 'sha256', $signed_payload, $secret );

		$normalized = strtolower( trim( (string) $signature ) );
		if ( 0 !== strpos( $normalized, 'sha256=' ) ) {
			$normalized = 'sha256=' . $normalized;
		}

		return hash_equals( $expected, $normalized );
	}

	/**
	 * Extract payment proof headers from a WP_REST_Request or associative header map.
	 *
	 * @param array $headers Normalized headers (lowercase or mixed-case).
	 * @return array<string, string>
	 */
	public static function extract_payment_headers( $headers ) {
		$out = array();
		foreach ( $headers as $key => $val ) {
			$lower = strtolower( (string) $key );
			$value = is_array( $val ) ? (string) reset( $val ) : (string) $val;
			if ( '' === trim( $value ) ) {
				continue;
			}
			if ( 'payment-signature' === $lower ) {
				$out['Payment-Signature'] = trim( $value );
			} elseif ( 'x-payment' === $lower ) {
				$out['X-Payment'] = trim( $value );
			} elseif ( 'authorization' === $lower ) {
				if ( preg_match( '/^(L402|x402)\s+/i', trim( $value ) ) ) {
					$out['Authorization'] = trim( $value );
				}
			}
		}
		return $out;
	}

	/**
	 * Strip HTML and truncate description to <= $max_len chars cleanly.
	 *
	 * @param string $html    Raw HTML or text.
	 * @param int    $max_len Maximum character length.
	 * @return string
	 */
	public static function compact_description( $html, $max_len = 300 ) {
		$text = wp_strip_all_tags( (string) $html );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		if ( mb_strlen( $text, 'UTF-8' ) <= $max_len ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $max_len - 3, 'UTF-8' ) ) . '...';
	}

	/**
	 * Payment method title shown to customers (order emails, invoices, My Account) and in the
	 * order list. Neutral on purpose: no protocol or crypto names. The merchant can change it
	 * under WooCommerce → Settings → Payments → PayAgents; the rail and proof stay in the
	 * admin-only order note.
	 *
	 * @return string
	 */
	public static function customer_facing_payment_title() {
		$settings = get_option( 'woocommerce_payagents_settings', array() );
		$title    = is_array( $settings ) && ! empty( $settings['title'] ) ? trim( (string) $settings['title'] ) : '';
		// Installs that never changed the old default get the new neutral one.
		if ( '' === $title || 'PayAgents (L402/x402)' === $title ) {
			$title = __( 'AI assistant checkout', 'payagents-for-woocommerce' );
		}
		return $title;
	}

	/**
	 * Cloudflare's published edge ranges (https://www.cloudflare.com/ips/). Filterable via
	 * payagents_trusted_proxy_ranges for other CDNs / reverse proxies.
	 *
	 * @return string[]
	 */
	public static function trusted_proxy_ranges() {
		$ranges = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);
		return function_exists( 'apply_filters' ) ? (array) apply_filters( 'payagents_trusted_proxy_ranges', $ranges ) : $ranges;
	}

	/**
	 * Whether an IP (v4 or v6) falls inside a CIDR range.
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr Range, e.g. 104.16.0.0/13.
	 * @return bool
	 */
	public static function ip_in_cidr( $ip, $cidr ) {
		$parts = explode( '/', (string) $cidr, 2 );
		$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$addr  = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
		$full = intdiv( $bits, 8 );
		if ( $full > 0 && 0 !== substr_compare( $net, $addr, 0, $full ) ) {
			return false;
		}
		$rem = $bits % 8;
		if ( 0 === $rem ) {
			return true;
		}
		$mask = chr( ( 0xff << ( 8 - $rem ) ) & 0xff );
		return ( $net[ $full ] & $mask ) === ( $addr[ $full ] & $mask );
	}

	/**
	 * The buyer's IP for rate limiting. Proxy headers are only trusted when the request
	 * actually comes from a trusted proxy (Cloudflare by default); otherwise anyone could
	 * send CF-Connecting-IP and get a fresh rate-limit bucket on every request.
	 *
	 * @param array|null $server $_SERVER (injectable for tests).
	 * @return string
	 */
	public static function client_ip( $server = null ) {
		$server = null === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';
		$remote = false !== filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '0.0.0.0';
		$ip     = $remote;

		if ( ! empty( $server['HTTP_CF_CONNECTING_IP'] ) ) {
			$forwarded = trim( (string) $server['HTTP_CF_CONNECTING_IP'] );
			if ( false !== filter_var( $forwarded, FILTER_VALIDATE_IP ) ) {
				foreach ( self::trusted_proxy_ranges() as $range ) {
					if ( self::ip_in_cidr( $remote, $range ) ) {
						$ip = $forwarded;
						break;
					}
				}
			}
		}
		// Hosts behind another reverse proxy can supply the real client IP here.
		return function_exists( 'apply_filters' ) ? (string) apply_filters( 'payagents_client_ip', $ip, $server ) : $ip;
	}
}
