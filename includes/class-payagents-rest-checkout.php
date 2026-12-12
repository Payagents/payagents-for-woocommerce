<?php
/**
 * 402-gated single-round-trip checkout endpoint:
 *   POST /wp-json/payagents/v1/checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP 402 checkout and digital instant-buy endpoints.
 */
class PayAgents_REST_Checkout {

	const NAMESPACE = 'payagents/v1';

	/**
	 * Register checkout REST route.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/checkout',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_checkout' ),
				'permission_callback' => '__return_true',
			)
		);

		// Digital products: pay and receive the item in one request (download links / licence note).
		register_rest_route(
			self::NAMESPACE,
			'/buy/(?P<sku>[^/]+)',
			array(
				'methods'             => 'GET, POST',
				'callback'            => array( $this, 'handle_buy' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/auth-check',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_auth_check' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Lightweight readiness probe confirming the host passes Authorization headers to WordPress.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public function handle_auth_check( WP_REST_Request $request ) {
		$proof_headers = PayAgents_Helpers::extract_payment_headers( $request->get_headers() );
		return $this->nocache_response(
			array(
				'authorization_received' => ! empty( $proof_headers['Authorization'] ),
			),
			200
		);
	}

	/**
	 * Handle initial checkout challenge OR paid retry in one identical POST endpoint.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public function handle_checkout( WP_REST_Request $request ) {
		$store_id = (string) get_option( 'payagents_store_id', '' );
		$api_key  = (string) get_option( 'payagents_api_key', '' );
		if ( '' === $store_id || '' === $api_key ) {
			return $this->nocache_response(
				array(
					'error'   => 'store_not_connected',
					'message' => __( 'This WooCommerce store is not connected to PayAgents yet.', 'payagents-for-woocommerce' ),
				),
				503
			);
		}

		// 1. Rate-limit per client IP.
		$ip         = $this->get_client_ip();
		$ip_limited = $this->check_rate_limit( 'payagents_rl_ip_' . md5( $ip ), 30, 60 );
		if ( $ip_limited ) {
			return $ip_limited;
		}

		// 2. Parse & validate request body.
		$raw_body = $request->get_json_params();
		if ( ! is_array( $raw_body ) ) {
			return $this->nocache_response(
				array(
					'error'   => 'invalid_json',
					'message' => 'Expected JSON object.',
				),
				400
			);
		}

		$validated = $this->validate_checkout_payload( $raw_body );
		if ( is_wp_error( $validated ) ) {
			$err_data = $validated->get_error_data();
			$status   = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 400;
			$body     = array(
				'error'   => $validated->get_error_code(),
				'message' => $validated->get_error_message(),
			);
			// variation_required / variation_ambiguous / variation_not_found: tell the agent what it can pick.
			if ( is_array( $err_data ) && ! empty( $err_data['options'] ) ) {
				$body['options'] = $err_data['options'];
			}
			return $this->nocache_response( $body, $status );
		}

		// 3. Deterministic idempotency key from method + path + canonical JSON + store_id.
		$idempotency_key = PayAgents_Helpers::checkout_idempotency_key(
			'POST',
			'/wp-json/payagents/v1/checkout',
			$raw_body,
			$store_id
		);

		$idem_limited = $this->check_rate_limit( 'payagents_rl_idem_' . substr( $idempotency_key, 0, 24 ), 15, 60 );
		if ( $idem_limited ) {
			return $idem_limited;
		}

		// 4. Acquire per-idempotency-key advisory lock around find-or-create to prevent concurrent duplicate orders.
		$lock_acquired = $this->acquire_checkout_lock( $idempotency_key );
		if ( is_wp_error( $lock_acquired ) ) {
			$err_data = $lock_acquired->get_error_data();
			$status   = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 409;
			$res      = $this->nocache_response(
				array(
					'error'   => $lock_acquired->get_error_code(),
					'message' => $lock_acquired->get_error_message(),
				),
				$status
			);
			$res->header( 'Retry-After', '2' );
			return $res;
		}

		$proof_headers    = PayAgents_Helpers::extract_payment_headers( $request->get_headers() );
		$hold_ttl_seconds = max( 60, min( 3600, (int) get_option( 'payagents_hold_ttl_seconds', 900 ) ) );
		$existing_order   = null;
		$order            = null;
		$shipping_methods = array();

		try {
			$existing_order = $this->find_order_by_idempotency_key( $idempotency_key );

			// If already paid, return the saved receipt idempotently.
			if ( $existing_order && in_array( $existing_order->get_status(), array( 'processing', 'completed' ), true ) ) {
				return $this->nocache_response( $this->build_paid_receipt( $existing_order ), 200 );
			}

			// Initial challenge path (no proof headers): reuse live pending order or create a single guest order under the lock.
			if ( empty( $proof_headers ) ) {
				if ( $existing_order && 'pending' === $existing_order->get_status() ) {
					$expires_ts = (int) $existing_order->get_meta( '_payagents_expires_at', true );
					if ( $expires_ts > time() ) {
						$order            = $existing_order;
						$saved_methods    = $order->get_meta( '_payagents_shipping_methods', true );
						$shipping_methods = is_array( $saved_methods ) ? $saved_methods : array();
					} else {
						// Expired pending order still awaiting sweep -> cancel & release stock before creating fresh order.
						$this->cancel_expired_order( $existing_order );
					}
				}

				if ( ! $order ) {
					$created = $this->create_pending_order( $validated, $idempotency_key, $hold_ttl_seconds );
					if ( is_wp_error( $created ) ) {
						$err_data = $created->get_error_data();
						$status   = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 400;
						return $this->nocache_response(
							array(
								'error'   => $created->get_error_code(),
								'message' => $created->get_error_message(),
							),
							$status
						);
					}
					$order            = $created['order'];
					$shipping_methods = $created['shipping_methods'];
				}
			}
		} finally {
			$this->release_checkout_lock( $idempotency_key );
		}

		$api_client = new PayAgents_Api_Client();

		// 5. Verify payment proof headers (retry round-trip).
		if ( ! empty( $proof_headers ) ) {
			if ( ! $existing_order || 'pending' !== $existing_order->get_status() ) {
				return $this->nocache_response(
					array(
						'error'   => 'charge_not_found',
						'message' => 'No active pending checkout found for this request payload.',
					),
					404
				);
			}

			$charge_id      = (string) $existing_order->get_meta( '_payagents_charge_id', true );
			$verify_payload = array(
				'store_id' => $store_id,
				'headers'  => $proof_headers,
				'resource' => '/wp-json/payagents/v1/checkout',
				'method'   => 'POST',
			);
			if ( '' !== $charge_id ) {
				$verify_payload['charge_id'] = $charge_id; // Omitted (never null) when unknown: the verify schema rejects null.
			}
			$verify_res = $api_client->verify_charge( $verify_payload );

			if ( is_wp_error( $verify_res ) ) {
				return $this->nocache_response(
					array(
						'error'   => 'verification_unavailable',
						'message' => $verify_res->get_error_message(),
					),
					502
				);
			}

			$v_status = (int) $verify_res['status'];
			$v_body   = $verify_res['body'];

			if ( 200 === $v_status && ! empty( $v_body['paid'] ) ) {
				$rail         = isset( $v_body['rail'] ) ? sanitize_text_field( (string) $v_body['rail'] ) : 'x402';
				$tx_or_hash   = ! empty( $v_body['tx_hash'] ) ? (string) $v_body['tx_hash'] : (string) ( $v_body['payment_hash'] ?? '' );
				$resolved_cid = ! empty( $v_body['charge_id'] ) ? (string) $v_body['charge_id'] : $charge_id;

				$this->mark_order_paid( $existing_order, $rail, $tx_or_hash, $resolved_cid );

				return $this->nocache_response( $this->build_paid_receipt( $existing_order ), 200 );
			}

			return $this->nocache_response( $v_body, $v_status >= 400 ? $v_status : 402 );
		}

		// 6. Request or reuse rate-locked 402 challenge from PayAgents backend.
		$currency   = $order->get_currency();
		$fiat_minor = PayAgents_Helpers::to_minor_units( $order->get_total(), $currency );

		$challenge_res = $api_client->create_challenge(
			array(
				'store_id'         => $store_id,
				'fiat_amount'      => $fiat_minor,
				'currency'         => $currency,
				'order_id'         => (string) $order->get_id(),
				'idempotency_key'  => $idempotency_key,
				'hold_ttl_seconds' => $hold_ttl_seconds,
				'resource'         => '/wp-json/payagents/v1/checkout',
				'method'           => 'POST',
			)
		);

		if ( is_wp_error( $challenge_res ) || (int) $challenge_res['status'] >= 400 ) {
			$err_msg = is_wp_error( $challenge_res )
				? $challenge_res->get_error_message()
				: (string) ( $challenge_res['body']['error'] ?? 'challenge_failed' );
			return $this->nocache_response(
				array(
					'error'   => 'charge_creation_failed',
					'message' => $err_msg,
				),
				502
			);
		}

		$c_body    = $challenge_res['body'];
		$charge_id = isset( $c_body['charge_id'] ) ? sanitize_text_field( (string) $c_body['charge_id'] ) : '';
		$expires   = isset( $c_body['expires_at'] ) ? strtotime( (string) $c_body['expires_at'] ) : ( time() + $hold_ttl_seconds );

		if ( '' !== $charge_id ) {
			$fresh_order = wc_get_order( $order->get_id() );
			$target      = $fresh_order instanceof WC_Order ? $fresh_order : $order;
			$target->update_meta_data( '_payagents_charge_id', $charge_id );
			$target->update_meta_data( '_payagents_expires_at', $expires );
			$target->save();
		}

		$adv      = isset( $c_body['advertise'] ) && is_array( $c_body['advertise'] ) ? $c_body['advertise'] : array();
		$adv_body = isset( $adv['body'] ) && is_array( $adv['body'] ) ? $adv['body'] : array();
		$adv_hdrs = isset( $adv['headers'] ) && is_array( $adv['headers'] ) ? $adv['headers'] : array();

		$adv_body['available_shipping_methods'] = $shipping_methods;

		$response = $this->nocache_response( $adv_body, 402 );
		foreach ( $adv_hdrs as $h_name => $h_val ) {
			if ( is_string( $h_name ) && is_string( $h_val ) ) {
				$response->header( $h_name, $h_val );
			}
		}

		return $response;
	}

	/**
	 * Validate and sanitize checkout JSON payload and product inventory.
	 *
	 * @param array $raw Raw decoded JSON.
	 * @return array|WP_Error
	 */
	private function validate_checkout_payload( $raw ) {
		if ( empty( $raw['items'] ) || ! is_array( $raw['items'] ) ) {
			return new WP_Error( 'invalid_items', 'items must be a non-empty array.', array( 'status' => 400 ) );
		}
		if ( empty( $raw['shipping_address'] ) || ! is_array( $raw['shipping_address'] ) ) {
			return new WP_Error( 'invalid_shipping_address', 'shipping_address is required.', array( 'status' => 400 ) );
		}

		$email = isset( $raw['email'] ) ? sanitize_email( (string) $raw['email'] ) : '';
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', 'A valid customer email is required.', array( 'status' => 400 ) );
		}

		$addr_raw = $raw['shipping_address'];
		$required = array( 'name', 'line1', 'city', 'postcode', 'country' );
		foreach ( $required as $field ) {
			if ( empty( $addr_raw[ $field ] ) || ! is_string( $addr_raw[ $field ] ) ) {
				return new WP_Error( 'invalid_shipping_address', "shipping_address.{$field} is required.", array( 'status' => 400 ) );
			}
		}

		$country = strtoupper( sanitize_text_field( (string) $addr_raw['country'] ) );
		if ( 2 !== strlen( $country ) ) {
			return new WP_Error( 'invalid_country', 'shipping_address.country must be a 2-letter ISO code.', array( 'status' => 400 ) );
		}

		$clean_items = array();
		foreach ( $raw['items'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['sku'] ) || ! isset( $entry['qty'] ) ) {
				return new WP_Error( 'invalid_item', 'Each item must include sku and qty.', array( 'status' => 400 ) );
			}
			$sku = sanitize_text_field( (string) $entry['sku'] );
			$qty = (int) $entry['qty'];
			if ( $qty <= 0 || $qty > 1000 ) {
				return new WP_Error( 'invalid_qty', "Invalid quantity for SKU {$sku}.", array( 'status' => 400 ) );
			}

			$wanted_attrs = array();
			if ( isset( $entry['attributes'] ) && is_array( $entry['attributes'] ) ) {
				foreach ( $entry['attributes'] as $attr_name => $attr_value ) {
					if ( is_scalar( $attr_value ) ) {
						$wanted_attrs[ sanitize_text_field( (string) $attr_name ) ] = sanitize_text_field( (string) $attr_value );
					}
				}
			}

			// Simple SKU, variation SKU, "<parent>:<variation id>", or variable SKU + attributes.
			$resolved = PayAgents_Catalog::resolve_purchasable( $sku, $wanted_attrs );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$product = $resolved['product'];
			$parent  = $resolved['parent'];

			if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				return new WP_Error( 'out_of_stock', "SKU {$sku} is out of stock.", array( 'status' => 409 ) );
			}
			if ( $qty > 1 && method_exists( $product, 'is_sold_individually' ) && $product->is_sold_individually() ) {
				return new WP_Error(
					'sold_individually',
					sprintf( 'SKU %s can only be bought one at a time (qty must be 1).', $sku ),
					array( 'status' => 400 )
				);
			}
			if ( $product->managing_stock() && ! $product->has_enough_stock( $qty ) ) {
				return new WP_Error(
					'insufficient_stock',
					sprintf( 'Requested qty %d exceeds available stock for SKU %s.', $qty, $sku ),
					array( 'status' => 409 )
				);
			}

			$clean_items[] = array(
				'product'    => $product,
				'parent'     => $parent,
				'attributes' => $wanted_attrs,
				'sku'        => $sku,
				'qty'        => $qty,
			);
		}

		$full_name  = sanitize_text_field( (string) $addr_raw['name'] );
		$name_parts = preg_split( '/\s+/', trim( $full_name ), 2 );
		$first_name = $name_parts[0];
		$last_name  = isset( $name_parts[1] ) ? $name_parts[1] : '';

		return array(
			'items'            => $clean_items,
			'email'            => $email,
			'shipping_method'  => isset( $raw['shipping_method'] ) ? sanitize_text_field( (string) $raw['shipping_method'] ) : '',
			'shipping_address' => array(
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'address_1'  => sanitize_text_field( (string) $addr_raw['line1'] ),
				'address_2'  => isset( $addr_raw['line2'] ) ? sanitize_text_field( (string) $addr_raw['line2'] ) : '',
				'city'       => sanitize_text_field( (string) $addr_raw['city'] ),
				'state'      => isset( $addr_raw['state'] ) ? sanitize_text_field( (string) $addr_raw['state'] ) : '',
				'postcode'   => sanitize_text_field( (string) $addr_raw['postcode'] ),
				'country'    => $country,
				'phone'      => isset( $addr_raw['phone'] ) ? sanitize_text_field( (string) $addr_raw['phone'] ) : '',
				'email'      => $email,
			),
		);
	}

	/**
	 * Create pending guest WooCommerce order, calculate shipping & tax, and reserve stock.
	 *
	 * @param array  $validated        Sanitized checkout data.
	 * @param string $idempotency_key  Deterministic SHA-256 key.
	 * @param int    $hold_ttl_seconds Hold duration in seconds.
	 * @return array|WP_Error
	 */
	private function create_pending_order( $validated, $idempotency_key, $hold_ttl_seconds ) {
		$order = wc_create_order(
			array(
				'status'      => 'pending',
				'customer_id' => 0,
			)
		);
		if ( is_wp_error( $order ) ) {
			return $order;
		}

		$order->set_address( $validated['shipping_address'], 'billing' );
		$order->set_address( $validated['shipping_address'], 'shipping' );
		$order->set_billing_email( $validated['email'] );
		$order->set_payment_method( 'payagents' );
		$order->set_payment_method_title( PayAgents_Helpers::customer_facing_payment_title() );
		$order->set_created_via( 'payagents_agent_checkout' );

		$package_contents = array();
		$contents_cost    = 0.0;
		$needs_shipping   = false;

		foreach ( $validated['items'] as $entry ) {
			/** @var WC_Product $product */
			$product   = $entry['product'];
			$qty       = (int) $entry['qty'];
			$item_args = ! empty( $entry['parent'] ) ? array( 'variation' => self::variation_cart_attributes( $product, $entry['attributes'] ) ) : array();
			$item_id   = $order->add_product( $product, $qty, $item_args );

			if ( $product->needs_shipping() ) {
				$needs_shipping = true;
			}

			$line_subtotal                          = (float) $product->get_price() * $qty;
			$contents_cost                         += $line_subtotal;
			$is_variation                           = ! empty( $entry['parent'] );
			$package_contents[ 'item_' . $item_id ] = array(
				'product_id'   => $is_variation ? $entry['parent']->get_id() : $product->get_id(),
				'variation_id' => $is_variation ? $product->get_id() : 0,
				'variation'    => $is_variation ? self::variation_cart_attributes( $product, $entry['attributes'] ) : array(),
				'quantity'     => $qty,
				'line_total'   => $line_subtotal,
				'data'         => $product,
			);
		}

		// Calculate shipping rates using WooCommerce shipping zones.
		$available_methods = array();
		if ( $needs_shipping && function_exists( 'WC' ) && WC()->shipping() ) {
			$package = array(
				'contents'        => $package_contents,
				'contents_cost'   => $contents_cost,
				'applied_coupons' => array(),
				'user'            => array( 'ID' => 0 ),
				'destination'     => array(
					'country'   => $validated['shipping_address']['country'],
					'state'     => $validated['shipping_address']['state'],
					'postcode'  => $validated['shipping_address']['postcode'],
					'city'      => $validated['shipping_address']['city'],
					'address'   => $validated['shipping_address']['address_1'],
					'address_2' => $validated['shipping_address']['address_2'],
				),
				'cart_subtotal'   => $contents_cost,
			);

			$this->prepare_wc_runtime_for_shipping( $validated );
			try {
				$shipping_packages = WC()->shipping()->calculate_shipping( array( $package ) );
			} finally {
				$this->reset_wc_runtime_cart();
			}
			$rates = isset( $shipping_packages[0]['rates'] ) ? $shipping_packages[0]['rates'] : array();

			$chosen_rate = null;
			$requested   = $validated['shipping_method'];

			foreach ( $rates as $rate_id => $rate ) {
				/** @var WC_Shipping_Rate $rate */
				$available_methods[] = array(
					'id'           => (string) $rate->get_id(),
					'label'        => (string) $rate->get_label(),
					'cost_minor'   => PayAgents_Helpers::to_minor_units( $rate->get_cost(), $order->get_currency() ),
					'cost_display' => (string) $rate->get_cost(),
				);

				if ( '' !== $requested && ( $rate->get_id() === $requested || $rate->get_method_id() === $requested ) ) {
					$chosen_rate = $rate;
				}
			}

			if ( ! $chosen_rate && ! empty( $rates ) ) {
				// Default to cheapest available shipping rate.
				foreach ( $rates as $rate ) {
					if ( null === $chosen_rate || (float) $rate->get_cost() < (float) $chosen_rate->get_cost() ) {
						$chosen_rate = $rate;
					}
				}
			}

			if ( '' !== $requested && ! $chosen_rate ) {
				$order->delete( true );
				return new WP_Error( 'invalid_shipping_method', 'Requested shipping_method is not available for this destination.', array( 'status' => 400 ) );
			}

			if ( $chosen_rate ) {
				$shipping_item = new WC_Order_Item_Shipping();
				$shipping_item->set_shipping_rate( $chosen_rate );
				$order->add_item( $shipping_item );
			}
		}

		$order->calculate_totals( true );
		$order->update_meta_data( '_payagents_idempotency_key', $idempotency_key );
		$order->update_meta_data( '_payagents_expires_at', time() + $hold_ttl_seconds );
		$order->update_meta_data( '_payagents_agent', '1' );
		$order->update_meta_data( '_payagents_shipping_methods', $available_methods );
		$order->save();

		// Reserve stock for hold TTL using WooCommerce core stock reservation.
		if ( function_exists( 'wc_reserve_stock_for_order' ) ) {
			try {
				wc_reserve_stock_for_order( $order, (int) ceil( $hold_ttl_seconds / 60 ) );
			} catch ( \Exception $e ) {
				$order->delete( true );
				return new WP_Error( 'stock_reservation_failed', $e->getMessage(), array( 'status' => 409 ) );
			}
		}

		return array(
			'order'            => $order,
			'shipping_methods' => $available_methods,
		);
	}

	/**
	 * Build a <= 64-character MySQL advisory lock name for an idempotency key.
	 *
	 * @param string $idempotency_key 64-char SHA-256 hex key.
	 * @return string
	 */
	private function get_lock_name( $idempotency_key ) {
		return 'payagents_' . substr( (string) $idempotency_key, 0, 54 );
	}

	/**
	 * Acquire a per-idempotency-key MySQL advisory lock (GET_LOCK, 5s timeout).
	 *
	 * @param string $idempotency_key Idempotency hash.
	 * @return true|WP_Error
	 */
	private function acquire_checkout_lock( $idempotency_key ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return true;
		}

		$lock_name = $this->get_lock_name( $idempotency_key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 5 ) );

		if ( '1' !== (string) $acquired ) {
			$status = '0' === (string) $acquired ? 409 : 503;
			return new WP_Error(
				'checkout_locked',
				__( 'Another identical checkout request is currently in progress. Please retry shortly.', 'payagents-for-woocommerce' ),
				array( 'status' => $status )
			);
		}

		return true;
	}

	/**
	 * Release the per-idempotency-key MySQL advisory lock.
	 *
	 * @param string $idempotency_key Idempotency hash.
	 */
	private function release_checkout_lock( $idempotency_key ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$lock_name = $this->get_lock_name( $idempotency_key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory lock; nothing to cache.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	/**
	 * REST requests don't load WooCommerce's session/customer/cart, but shipping
	 * calculation needs them: WC_Shipping caches rates in WC()->session (fatal
	 * "get() on null" otherwise) and methods like free_shipping (min amount) read
	 * WC()->cart. Load them, point the customer at the buyer's address (shipping
	 * tax + zone matching), and mirror the order's items into the cart so
	 * cart-based rules see the real subtotal.
	 *
	 * @param array $validated Sanitized checkout data.
	 */
	private function prepare_wc_runtime_for_shipping( $validated ) {
		if ( function_exists( 'wc_load_cart' ) && ( null === WC()->session || null === WC()->customer || null === WC()->cart ) ) {
			wc_load_cart();
		}

		$addr = $validated['shipping_address'];
		if ( WC()->customer ) {
			WC()->customer->set_shipping_location( $addr['country'], $addr['state'], $addr['postcode'], $addr['city'] );
			WC()->customer->set_billing_location( $addr['country'], $addr['state'], $addr['postcode'], $addr['city'] );
		}

		if ( WC()->cart ) {
			WC()->cart->empty_cart( false );
			foreach ( $validated['items'] as $entry ) {
				if ( ! empty( $entry['parent'] ) ) {
					WC()->cart->add_to_cart( $entry['parent']->get_id(), (int) $entry['qty'], $entry['product']->get_id(), self::variation_cart_attributes( $entry['product'], $entry['attributes'] ) );
				} else {
					WC()->cart->add_to_cart( $entry['product']->get_id(), (int) $entry['qty'] );
				}
			}
			// Also runs the cart's own shipping calculation once; fine for flat-rate/free shipping.
			// Revisit if live carrier-rate plugins (extra API calls) become common.
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Clear the temporary cart so no agent cart state lingers in the WC session.
	 */
	private function reset_wc_runtime_cart() {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart( false );
		}
		// Don't leave add_to_cart()/calculate_totals() notices in the agent's WC session.
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
	}

	/**
	 * Variation attributes in WooCommerce cart/package form (attribute_pa_size => 9).
	 *
	 * @param WC_Product $variation Variation.
	 * @param array      $wanted    Attributes the agent asked for (fills "Any …" values).
	 * @return array
	 */
	private static function variation_cart_attributes( $variation, $wanted = array() ) {
		$wanted_norm = array();
		foreach ( (array) $wanted as $name => $value ) {
			$wanted_norm[ PayAgents_Catalog::norm( (string) $name ) ] = (string) $value;
		}
		$out = array();
		foreach ( (array) $variation->get_attributes() as $key => $value ) {
			$slug = preg_replace( '/^attribute_/', '', (string) $key );
			// "Any …" variations store '' — use the value the agent asked for.
			if ( '' === (string) $value ) {
				$label_key = PayAgents_Catalog::norm( PayAgents_Catalog::attribute_label( $slug ) );
				$slug_key  = PayAgents_Catalog::norm( $slug );
				if ( isset( $wanted_norm[ $label_key ] ) ) {
					$value = function_exists( 'sanitize_title' ) && 0 === strpos( $slug, 'pa_' ) ? sanitize_title( $wanted_norm[ $label_key ] ) : $wanted_norm[ $label_key ];
				} elseif ( isset( $wanted_norm[ $slug_key ] ) ) {
					$value = function_exists( 'sanitize_title' ) && 0 === strpos( $slug, 'pa_' ) ? sanitize_title( $wanted_norm[ $slug_key ] ) : $wanted_norm[ $slug_key ];
				}
			}
			$out[ 'attribute_' . $slug ] = $value;
		}
		return $out;
	}

	/**
	 * Find order by _payagents_idempotency_key (HPOS-compatible).
	 * Orders by ID DESC so same-second recreated holds never lose to an older cancelled order.
	 *
	 * @param string $idempotency_key Idempotency hash.
	 * @return WC_Order|null
	 */
	public function find_order_by_idempotency_key( $idempotency_key ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 10,
				'meta_key'   => '_payagents_idempotency_key',
				'meta_value' => $idempotency_key,
				'orderby'    => 'ID',
				'order'      => 'DESC',
			)
		);
		if ( empty( $orders ) ) {
			return null;
		}
		foreach ( $orders as $order ) {
			if ( in_array( $order->get_status(), array( 'processing', 'completed', 'pending', 'on-hold' ), true ) ) {
				return $order;
			}
		}
		return $orders[0];
	}

	/**
	 * Complete order payment and record rail, proof hash, and note.
	 *
	 * @param WC_Order $order      Order instance.
	 * @param string   $rail       'x402' or 'l402'.
	 * @param string   $tx_or_hash On-chain tx hash or Lightning payment hash.
	 * @param string   $charge_id  PayAgents charge UUID.
	 */
	public function mark_order_paid( WC_Order $order, $rail, $tx_or_hash, $charge_id ) {
		// The paid retry and the charge.paid webhook can race; serialize per order and re-read.
		$lock_key = hash( 'sha256', 'order|' . $order->get_id() );
		if ( is_wp_error( $this->acquire_checkout_lock( $lock_key ) ) ) {
			return;
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh instanceof WC_Order && $fresh !== $order && in_array( $fresh->get_status(), array( 'processing', 'completed' ), true ) ) {
				return;
			}
			$this->mark_order_paid_locked( $order, $rail, $tx_or_hash, $charge_id );
		} finally {
			$this->release_checkout_lock( $lock_key );
		}
	}

	/**
	 * Mark paid; caller holds the order lock.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $rail       Rail.
	 * @param string   $tx_or_hash Proof.
	 * @param string   $charge_id  Charge id.
	 */
	private function mark_order_paid_locked( WC_Order $order, $rail, $tx_or_hash, $charge_id ) {
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return;
		}

		// Admin-only label for the order note; customers (emails, invoices, My Account) only see the
		// neutral gateway title, never protocol names.
		$label = 'l402' === strtolower( $rail ) ? 'PayAgents (L402)' : 'PayAgents (x402)';
		$order->set_payment_method( 'payagents' );
		$order->set_payment_method_title( PayAgents_Helpers::customer_facing_payment_title() );
		$order->update_meta_data( '_payagents_paid_rail', strtolower( $rail ) );
		$order->update_meta_data( '_payagents_tx_hash', $tx_or_hash );
		if ( '' !== $charge_id ) {
			$order->update_meta_data( '_payagents_charge_id', $charge_id );
		}

		$note_prefix = trim( (string) get_option( 'payagents_approval_note', '' ) );
		$note        = sprintf(
			'%sPaid via %s. Proof: %s | Charge ID: %s',
			'' !== $note_prefix ? $note_prefix . ' ' : '',
			$label,
			$tx_or_hash ? $tx_or_hash : 'n/a',
			$charge_id ? $charge_id : 'n/a'
		);
		$order->add_order_note( $note );
		$order->payment_complete( $tx_or_hash );
		$order->save();
	}

	/**
	 * Cancel an expired pending order and release reserved stock.
	 *
	 * @param WC_Order $order Pending order.
	 */
	public function cancel_expired_order( WC_Order $order ) {
		// Never cancel an order that a concurrent payment just completed.
		$lock_key = hash( 'sha256', 'order|' . $order->get_id() );
		if ( is_wp_error( $this->acquire_checkout_lock( $lock_key ) ) ) {
			return;
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			$check = $fresh instanceof WC_Order ? $fresh : $order;
			if ( 'pending' !== $check->get_status() || 'pending' !== $order->get_status() ) {
				return;
			}
			if ( function_exists( 'wc_release_stock_for_order' ) ) {
				wc_release_stock_for_order( $order );
			}
			$order->update_status(
				'cancelled',
				__( 'PayAgents 402 hold expired without payment; stock released.', 'payagents-for-woocommerce' )
			);
		} finally {
			$this->release_checkout_lock( $lock_key );
		}
	}

	/**
	 * Prefix for the PayAgents order_id of a digital purchase that has no WooCommerce order yet.
	 */
	const BUY_INTENT_PREFIX = 'buy:';

	/**
	 * Whether a product is delivered without shipping (virtual and/or downloadable).
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	public static function is_digital( $product ) {
		return $product instanceof WC_Product && ! $product->needs_shipping();
	}

	/**
	 * GET|POST /buy/{sku}: instant purchase of a digital product.
	 *
	 * Without proof: 402 with a fresh charge (one per request, so one buyer's proof can never
	 * unlock another buyer's item). No WooCommerce order is created for unpaid probes.
	 * With proof: verify, then create + complete the order and return the item itself
	 * (download links and the product's purchase note) in the 200 response.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_buy( WP_REST_Request $request ) {
		$store_id = (string) get_option( 'payagents_store_id', '' );
		$api_key  = (string) get_option( 'payagents_api_key', '' );
		if ( '' === $store_id || '' === $api_key ) {
			return $this->nocache_response(
				array(
					'error'   => 'store_not_connected',
					'message' => __( 'This WooCommerce store is not connected to PayAgents yet.', 'payagents-for-woocommerce' ),
				),
				503
			);
		}

		$ip_limited = $this->check_rate_limit( 'payagents_rl_buy_' . md5( $this->get_client_ip() ), 20, 60 );
		if ( $ip_limited ) {
			return $ip_limited;
		}

		$sku  = (string) $request->get_param( 'sku' ); // Route captures are already URL-decoded.
		$json = $request->get_json_params();
		$json = is_array( $json ) ? $json : array();

		// Options for variable digital products: ?attr_<name>=value or {"attributes":{...}}.
		$attributes = isset( $json['attributes'] ) && is_array( $json['attributes'] ) ? $json['attributes'] : array();
		$params     = method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		foreach ( $params as $key => $value ) {
			if ( is_string( $key ) && 0 === strpos( $key, 'attr_' ) && is_scalar( $value ) ) {
				$attributes[ substr( $key, 5 ) ] = (string) $value;
			}
		}

		$resolved = PayAgents_Catalog::resolve_purchasable( $sku, $attributes );
		if ( is_wp_error( $resolved ) ) {
			$data = $resolved->get_error_data();
			$body = array(
				'error'   => $resolved->get_error_code(),
				'message' => $resolved->get_error_message(),
			);
			if ( is_array( $data ) && ! empty( $data['options'] ) ) {
				$body['options'] = $data['options'];
			}
			return $this->nocache_response( $body, is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400 );
		}
		$product = $resolved['product'];
		$parent  = $resolved['parent'];

		if ( ! self::is_digital( $product ) ) {
			return $this->nocache_response(
				array(
					'error'   => 'not_digital',
					'message' => 'This product is shipped. Order it with POST ' . rest_url( 'payagents/v1/checkout' ) . ' and a shipping_address.',
				),
				400
			);
		}
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return $this->nocache_response(
				array(
					'error'   => 'unavailable',
					'message' => 'This item is not available right now.',
				),
				409
			);
		}

		$resource      = '/wp-json/payagents/v1/buy/' . rawurlencode( $sku );
		$method        = strtoupper( (string) ( method_exists( $request, 'get_method' ) ? $request->get_method() : 'GET' ) );
		$method        = in_array( $method, array( 'GET', 'POST' ), true ) ? $method : 'GET';
		$proof_headers = PayAgents_Helpers::extract_payment_headers( $request->get_headers() );
		$api_client    = new PayAgents_Api_Client();

		if ( ! empty( $proof_headers ) ) {
			// No charge_id: the backend correlates from the proof (x402 extra.chargeId / L402 macaroon).
			// It must be omitted, not null; the verify schema rejects null.
			$verify_res = $api_client->verify_charge(
				array(
					'store_id' => $store_id,
					'headers'  => $proof_headers,
					'resource' => $resource,
					'method'   => $method,
				)
			);
			if ( is_wp_error( $verify_res ) ) {
				return $this->nocache_response(
					array(
						'error'   => 'verification_unavailable',
						'message' => $verify_res->get_error_message(),
					),
					502
				);
			}
			$v_status = (int) $verify_res['status'];
			$v_body   = is_array( $verify_res['body'] ) ? $verify_res['body'] : array();
			if ( 200 !== $v_status || empty( $v_body['paid'] ) || empty( $v_body['charge_id'] ) ) {
				return $this->nocache_response( $v_body, $v_status >= 400 ? $v_status : 402 );
			}

			$order_ref = isset( $v_body['order_id'] ) ? (string) $v_body['order_id'] : '';
			$token     = 0 === strpos( $order_ref, self::BUY_INTENT_PREFIX ) ? substr( $order_ref, strlen( self::BUY_INTENT_PREFIX ) ) : '';
			$order     = $this->fulfil_buy_intent(
				$token,
				sanitize_text_field( (string) $v_body['charge_id'] ),
				isset( $v_body['rail'] ) ? sanitize_text_field( (string) $v_body['rail'] ) : 'x402',
				! empty( $v_body['tx_hash'] ) ? (string) $v_body['tx_hash'] : (string) ( $v_body['payment_hash'] ?? '' ),
				array(
					'product'    => $product,
					'parent'     => $parent,
					'attributes' => $attributes,
					'email'      => $this->buyer_email( $request, $json ),
				)
			);
			if ( is_wp_error( $order ) ) {
				return $this->nocache_response(
					array(
						'error'   => $order->get_error_code(),
						'message' => $order->get_error_message(),
					),
					500
				);
			}
			return $this->nocache_response( $this->build_paid_receipt( $order ), 200 );
		}

		// Challenge: a fresh charge per request; the purchase intent waits in a transient.
		$currency = get_woocommerce_currency();
		$price    = function_exists( 'wc_get_price_including_tax' ) ? wc_get_price_including_tax( $product ) : $product->get_price();
		$minor    = PayAgents_Helpers::to_minor_units( $price, $currency );
		$token    = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$hold_ttl = max( 60, min( 3600, (int) get_option( 'payagents_hold_ttl_seconds', 900 ) ) );

		set_transient(
			'payagents_buy_' . $token,
			array(
				'product_id'  => $product->get_id(),
				'attributes'  => $attributes,
				'email'       => $this->buyer_email( $request, $json ),
				'price_minor' => $minor,
				'currency'    => $currency,
			),
			$hold_ttl + 3600 // Outlives the charge so a late webhook can still fulfil it.
		);

		$challenge_res = $api_client->create_challenge(
			array(
				'store_id'         => $store_id,
				'fiat_amount'      => $minor,
				'currency'         => $currency,
				'order_id'         => self::BUY_INTENT_PREFIX . $token,
				'idempotency_key'  => hash( 'sha256', 'buy|' . $store_id . '|' . $token ),
				'hold_ttl_seconds' => $hold_ttl,
				'resource'         => $resource,
				'method'           => $method,
			)
		);
		if ( is_wp_error( $challenge_res ) || (int) $challenge_res['status'] >= 400 ) {
			delete_transient( 'payagents_buy_' . $token );
			return $this->nocache_response(
				array(
					'error'   => 'charge_creation_failed',
					'message' => is_wp_error( $challenge_res ) ? $challenge_res->get_error_message() : (string) ( $challenge_res['body']['error'] ?? 'challenge_failed' ),
				),
				502
			);
		}

		$c_body   = $challenge_res['body'];
		$adv      = isset( $c_body['advertise'] ) && is_array( $c_body['advertise'] ) ? $c_body['advertise'] : array();
		$adv_body = isset( $adv['body'] ) && is_array( $adv['body'] ) ? $adv['body'] : array();
		$adv_hdrs = isset( $adv['headers'] ) && is_array( $adv['headers'] ) ? $adv['headers'] : array();

		$adv_body['item'] = array(
			'sku'      => PayAgents_Catalog::agent_sku( $product, $parent ),
			'name'     => $product->get_name(),
			'price'    => PayAgents_Helpers::from_minor_units( $minor, $currency ),
			'currency' => $currency,
			'delivery' => 'Delivered in the paid response (download links and/or licence details).',
		);

		$response = $this->nocache_response( $adv_body, 402 );
		foreach ( $adv_hdrs as $h_name => $h_val ) {
			if ( is_string( $h_name ) && is_string( $h_val ) ) {
				$response->header( $h_name, $h_val );
			}
		}
		return $response;
	}

	/**
	 * Buyer email for download access; a non-deliverable placeholder when the agent sends none.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param array           $json    JSON body.
	 * @return string
	 */
	private function buyer_email( $request, $json ) {
		$email = isset( $json['email'] ) ? (string) $json['email'] : (string) $request->get_param( 'email' );
		$email = sanitize_email( $email );
		return ( '' !== $email && is_email( $email ) ) ? $email : 'ai-buyer@agent.invalid';
	}

	/**
	 * Create (once) and complete the order for a paid digital purchase. Safe to call from the
	 * paid retry and from the charge.paid webhook; the charge id is the de-duplication key.
	 *
	 * @param string $token     Intent token ('' when unknown).
	 * @param string $charge_id PayAgents charge id.
	 * @param string $rail      Rail.
	 * @param string $proof     Tx hash or payment hash.
	 * @param array  $fallback  product/parent/attributes/email from the current request, used when the intent expired.
	 * @return WC_Order|WP_Error
	 */
	public function fulfil_buy_intent( $token, $charge_id, $rail, $proof, $fallback = array() ) {
		$lock_key = hash( 'sha256', 'buy-charge|' . $charge_id );
		$locked   = $this->acquire_checkout_lock( $lock_key );
		if ( is_wp_error( $locked ) ) {
			return $locked;
		}
		try {
			$existing = wc_get_orders(
				array(
					'limit'      => 1,
					'meta_key'   => '_payagents_charge_id',
					'meta_value' => $charge_id,
				)
			);
			if ( ! empty( $existing ) ) {
				return $existing[0];
			}

			$intent  = '' !== $token ? get_transient( 'payagents_buy_' . $token ) : false;
			$product = is_array( $intent ) && ! empty( $intent['product_id'] ) ? wc_get_product( (int) $intent['product_id'] ) : ( isset( $fallback['product'] ) ? $fallback['product'] : null );
			if ( ! $product instanceof WC_Product ) {
				return new WP_Error( 'buy_intent_not_found', 'Payment received but the purchased item could not be identified. The store has been notified.' );
			}
			$attributes = is_array( $intent ) && isset( $intent['attributes'] ) ? (array) $intent['attributes'] : ( isset( $fallback['attributes'] ) ? (array) $fallback['attributes'] : array() );
			$email      = is_array( $intent ) && ! empty( $intent['email'] ) ? (string) $intent['email'] : ( isset( $fallback['email'] ) ? (string) $fallback['email'] : 'ai-buyer@agent.invalid' );

			$order = wc_create_order(
				array(
					'status'      => 'pending',
					'customer_id' => 0,
				)
			);
			if ( is_wp_error( $order ) ) {
				return $order;
			}
			$item_args = $product->is_type( 'variation' ) ? array( 'variation' => self::variation_cart_attributes( $product, $attributes ) ) : array();
			$order->add_product( $product, 1, $item_args );
			$order->set_billing_email( $email );
			$order->set_created_via( 'payagents_agent_checkout' );
			$order->calculate_totals();
			$order->update_meta_data( '_payagents_charge_id', $charge_id );
			$order->update_meta_data( '_payagents_buy_token', $token );
			$order->update_meta_data( '_payagents_digital_purchase', 'yes' );
			if ( is_array( $intent ) && isset( $intent['price_minor'] ) ) {
				$charged = (int) $intent['price_minor'];
				$total   = PayAgents_Helpers::to_minor_units( $order->get_total(), $order->get_currency() );
				if ( $charged !== $total ) {
					$order->add_order_note( sprintf( 'PayAgents charged %s %s; order total is %s.', PayAgents_Helpers::from_minor_units( $charged, $order->get_currency() ), $order->get_currency(), $order->get_total() ) );
				}
			}
			$order->save();
			$this->mark_order_paid( $order, $rail, $proof, $charge_id );
			if ( '' !== $token && function_exists( 'delete_transient' ) ) {
				delete_transient( 'payagents_buy_' . $token );
			}
			return $order;
		} finally {
			$this->release_checkout_lock( $lock_key );
		}
	}

	/**
	 * What the buyer receives for digital items: download links and purchase notes.
	 *
	 * @param WC_Order $order Paid order.
	 * @return array|null
	 */
	private function build_delivery( WC_Order $order ) {
		$downloads = array();
		if ( method_exists( $order, 'get_downloadable_items' ) ) {
			foreach ( (array) $order->get_downloadable_items() as $d ) {
				if ( empty( $d['download_url'] ) ) {
					continue;
				}
				$downloads[] = array(
					'name'                => isset( $d['download_name'] ) ? (string) $d['download_name'] : ( isset( $d['product_name'] ) ? (string) $d['product_name'] : 'Download' ),
					'url'                 => (string) $d['download_url'],
					'downloads_remaining' => isset( $d['downloads_remaining'] ) && '' !== $d['downloads_remaining'] ? $d['downloads_remaining'] : null,
					'access_expires'      => ! empty( $d['access_expires'] ) ? (string) ( is_object( $d['access_expires'] ) && method_exists( $d['access_expires'], 'date' ) ? $d['access_expires']->date( 'c' ) : $d['access_expires'] ) : null,
				);
			}
		}
		$notes = array();
		if ( method_exists( $order, 'get_items' ) ) {
			foreach ( (array) $order->get_items() as $item ) {
				$product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;
				if ( $product instanceof WC_Product && method_exists( $product, 'get_purchase_note' ) ) {
					$note = trim( PayAgents_Catalog::plain( wp_strip_all_tags( (string) $product->get_purchase_note() ) ) );
					if ( '' !== $note ) {
						$notes[] = array(
							'item' => $product->get_name(),
							'note' => $note,
						);
					}
				}
			}
		}
		if ( empty( $downloads ) && empty( $notes ) ) {
			return null;
		}
		return array(
			'downloads' => $downloads,
			'notes'     => $notes,
		);
	}

	/**
	 * Build 200 OK JSON receipt for paid orders.
	 *
	 * @param WC_Order $order Paid order.
	 * @return array
	 */
	private function build_paid_receipt( WC_Order $order ) {
		$currency = $order->get_currency();
		$receipt  = array(
			'order_id' => $order->get_id(),
			'status'   => 'paid',
			'total'    => array(
				'amount'   => PayAgents_Helpers::to_minor_units( $order->get_total(), $currency ),
				'display'  => (string) $order->get_total(),
				'currency' => $currency,
			),
			'rail'     => (string) $order->get_meta( '_payagents_paid_rail', true ),
			'receipt'  => array(
				'charge_id'      => (string) $order->get_meta( '_payagents_charge_id', true ),
				'proof'          => (string) $order->get_meta( '_payagents_tx_hash', true ),
				'order_key'      => $order->get_order_key(),
				'payment_method' => $order->get_payment_method_title(),
			),
		);
		$delivery = $this->build_delivery( $order );
		if ( null !== $delivery ) {
			$receipt['delivery'] = $delivery;
		}
		return $receipt;
	}

	/**
	 * Wrap response with Cache-Control: no-store and Vary headers so CDNs never cache 402s.
	 *
	 * @param array $data   Response JSON body.
	 * @param int   $status HTTP status code.
	 * @return WP_REST_Response
	 */
	private function nocache_response( $data, $status ) {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'Vary', 'Authorization, Payment-Signature, X-Payment' );
		return $response;
	}

	/**
	 * Transient-based fixed-window rate limiter.
	 *
	 * @param string $key     Transient key.
	 * @param int    $limit   Max hits per window.
	 * @param int    $window  Window in seconds.
	 * @return WP_REST_Response|null
	 */
	private function check_rate_limit( $key, $limit, $window ) {
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			$res = $this->nocache_response(
				array(
					'error'   => 'rate_limit_exceeded',
					'message' => 'Too many checkout requests. Please retry shortly.',
				),
				429
			);
			$res->header( 'Retry-After', (string) $window );
			return $res;
		}
		set_transient( $key, $count + 1, $window );
		return null;
	}

	/**
	 * Resolve requester IP safely.
	 *
	 * @return string
	 */
	private function get_client_ip() {
		return PayAgents_Helpers::client_ip();
	}
}
