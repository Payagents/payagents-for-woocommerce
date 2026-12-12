<?php
/**
 * Free REST discovery endpoints:
 *  - GET /wp-json/payagents/v1/products
 *  - GET /wp-json/payagents/v1/products/{sku}
 *  - GET /wp-json/payagents/v1/openapi.json
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Free, read-only catalog endpoints for agents.
 */
class PayAgents_REST_Products {

	const NAMESPACE = 'payagents/v1';

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_products' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'search'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'category'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'min_price' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'max_price' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'in_stock'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'      => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 50,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/products/(?P<sku>[^/]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_product' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'sku' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/openapi.json',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_openapi' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * GET /wp-json/payagents/v1/products
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_products( WP_REST_Request $request ) {
		$params          = method_exists( $request, 'get_query_params' ) ? (array) $request->get_query_params() : array();
		$result          = self::query_agent_products(
			array(
				'search'   => (string) $request->get_param( 'search' ),
				'category' => (string) $request->get_param( 'category' ),
				'page'     => max( 1, (int) $request->get_param( 'page' ) ),
				'per_page' => min( 50, max( 1, (int) $request->get_param( 'per_page' ) ) ),
				'filters'  => PayAgents_Catalog::parse_filters( $params ),
			)
		);
		$result['store'] = PayAgents_Catalog::store_info();
		$response        = new WP_REST_Response( $result, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}

	/**
	 * GET /wp-json/payagents/v1/products/{sku}
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_product( WP_REST_Request $request ) {
		$sku = urldecode( (string) $request->get_param( 'sku' ) );
		if ( '' === $sku ) {
			return new WP_REST_Response( array( 'error' => 'missing_sku' ), 400 );
		}

		$lookup     = preg_replace( '/:\d+$/', '', $sku );
		$product_id = wc_get_product_id_by_sku( $lookup );
		if ( ! $product_id && ctype_digit( $lookup ) ) {
			$product_id = (int) $lookup;
		}
		$product = $product_id ? wc_get_product( $product_id ) : false;

		// A variation SKU returns its parent listing (with all variations).
		if ( $product && $product->is_type( 'variation' ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}

		if ( ! $product || 'publish' !== $product->get_status() || ! self::is_product_agent_visible( $product ) ) {
			return new WP_REST_Response( array( 'error' => 'product_not_found' ), 404 );
		}
		if ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variable' ) ) {
			return new WP_REST_Response(
				array(
					'error'   => 'unsupported_product_type',
					'message' => 'Only simple and variable products are supported.',
				),
				400
			);
		}

		$detail          = self::serialize_product( $product, true );
		$detail['store'] = PayAgents_Catalog::store_info();
		$response        = new WP_REST_Response( $detail, 200 );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}

	/**
	 * GET /wp-json/payagents/v1/openapi.json
	 *
	 * @return WP_REST_Response
	 */
	public function get_openapi() {
		$spec = array(
			'openapi' => '3.1.0',
			'info'    => array(
				'title'       => get_bloginfo( 'name' ) . ' — PayAgents Agent Storefront API',
				'version'     => PAYAGENTS_WC_VERSION,
				'description' => 'Free product discovery and HTTP 402 (x402 + L402) autonomous agent checkout.',
			),
			'servers' => array(
				array( 'url' => untrailingslashit( rest_url( self::NAMESPACE ) ) ),
			),
			'paths'   => array(
				'/products'       => array(
					'get' => array(
						'operationId' => 'listProducts',
						'summary'     => 'Search agent-visible products (simple and variable), with attribute, price and stock filters',
						'description' => 'Attribute filters: attr_<name>=<value> (e.g. attr_size=9&attr_color=black&attr_width=wide; case-insensitive, matches attribute names or pa_ slugs). For variable products, matching_variations lists the options that satisfy every filter. Prices are decimals in the store currency.',
						'parameters'  => array(
							array(
								'name'        => 'search',
								'in'          => 'query',
								'description' => 'Shopper words, e.g. "black leather shoe". Each word may match name, description, category, brand, tags or option values; results match every word (partial_match=true when none do).',
								'schema'      => array( 'type' => 'string' ),
							),
							array(
								'name'        => 'category',
								'in'          => 'query',
								'description' => 'Category slug',
								'schema'      => array( 'type' => 'string' ),
							),
							array(
								'name'   => 'min_price',
								'in'     => 'query',
								'schema' => array( 'type' => 'number' ),
							),
							array(
								'name'   => 'max_price',
								'in'     => 'query',
								'schema' => array( 'type' => 'number' ),
							),
							array(
								'name'   => 'in_stock',
								'in'     => 'query',
								'schema' => array( 'type' => 'boolean' ),
							),
							array(
								'name'        => 'attr_{name}',
								'in'          => 'query',
								'description' => 'Attribute filter, e.g. attr_size=9',
								'schema'      => array( 'type' => 'string' ),
							),
							array(
								'name'   => 'page',
								'in'     => 'query',
								'schema' => array(
									'type'    => 'integer',
									'default' => 1,
								),
							),
							array(
								'name'   => 'per_page',
								'in'     => 'query',
								'schema' => array(
									'type'    => 'integer',
									'default' => 20,
									'maximum' => 50,
								),
							),
						),
						'responses'   => array(
							'200' => array( 'description' => 'Paginated compact product catalog' ),
						),
					),
				),
				'/products/{sku}' => array(
					'get' => array(
						'operationId' => 'getProductBySku',
						'summary'     => 'Get full product detail by SKU',
						'parameters'  => array(
							array(
								'name'     => 'sku',
								'in'       => 'path',
								'required' => true,
								'schema'   => array( 'type' => 'string' ),
							),
						),
						'responses'   => array(
							'200' => array( 'description' => 'Product detail' ),
							'404' => array( 'description' => 'Product not found' ),
						),
					),
				),
				'/checkout'       => array(
					'post' => array(
						'operationId' => 'agentCheckout',
						'summary'     => 'Create or complete an HTTP 402 agent order in a single round-trip',
						'requestBody' => array(
							'required' => true,
							'content'  => array(
								'application/json' => array(
									'schema' => array(
										'type'       => 'object',
										'required'   => array( 'items', 'shipping_address', 'email' ),
										'properties' => array(
											'items' => array(
												'type'     => 'array',
												'minItems' => 1,
												'items'    => array(
													'type' => 'object',
													'required' => array( 'sku', 'qty' ),
													'properties' => array(
														'sku'        => array(
															'type'        => 'string',
															'description' => 'Simple product SKU, variation SKU (from matching_variations), or a variable product SKU together with attributes',
														),
														'qty'        => array(
															'type' => 'integer',
															'minimum' => 1,
														),
														'attributes' => array(
															'type'                 => 'object',
															'description'          => 'For variable products: option values, e.g. {"Size":"9","Color":"Black"}',
															'additionalProperties' => array( 'type' => 'string' ),
														),
													),
												),
											),
											'shipping_address' => array(
												'type'     => 'object',
												'required' => array( 'name', 'line1', 'city', 'postcode', 'country' ),
												'properties' => array(
													'name' => array( 'type' => 'string' ),
													'line1' => array( 'type' => 'string' ),
													'line2' => array( 'type' => 'string' ),
													'city' => array( 'type' => 'string' ),
													'state' => array( 'type' => 'string' ),
													'postcode' => array( 'type' => 'string' ),
													'country' => array(
														'type' => 'string',
														'minLength' => 2,
														'maxLength' => 2,
													),
													'phone' => array( 'type' => 'string' ),
												),
											),
											'email' => array(
												'type'   => 'string',
												'format' => 'email',
											),
											'shipping_method' => array( 'type' => 'string' ),
										),
									),
								),
							),
						),
						'responses'   => array(
							'200' => array( 'description' => 'Payment verified and WooCommerce order completed' ),
							'402' => array(
								'description' => 'Payment required (x402 Payment-Required header + L402 WWW-Authenticate header)',
							),
							'400' => array( 'description' => 'Validation error, unsupported product type, or variation_required / variation_ambiguous (response includes "options")' ),
						),
					),
				),
			),
		);

		$response = new WP_REST_Response( $spec, 200 );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}

	/**
	 * Query agent-visible simple products using wc_get_products.
	 *
	 * @param array $args Query args.
	 * @return array
	 */
	public static function query_agent_products( $args = array() ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array(
				'items'       => array(),
				'page'        => 1,
				'per_page'    => 20,
				'total'       => 0,
				'total_pages' => 0,
			);
		}

		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$per_page = isset( $args['per_page'] ) ? min( 50, max( 1, (int) $args['per_page'] ) ) : 20;

		$filters   = isset( $args['filters'] ) && is_array( $args['filters'] ) ? $args['filters'] : array();
		$words     = ! empty( $args['search'] ) ? PayAgents_Catalog::search_words( sanitize_text_field( $args['search'] ) ) : array();
		$filtering = PayAgents_Catalog::has_filters( $filters ) || ! empty( $words );

		// With attribute/price/stock filters, scan a bounded candidate set and paginate after filtering.
		$wc_args = $filtering
			? array(
				'status'   => 'publish',
				'type'     => PayAgents_Catalog::supported_types(),
				'limit'    => PayAgents_Catalog::FILTER_SCAN_LIMIT,
				'page'     => 1,
				'paginate' => true,
			)
			: array(
				'status'   => 'publish',
				'type'     => PayAgents_Catalog::supported_types(),
				'limit'    => $per_page,
				'page'     => $page,
				'paginate' => true,
			);

		// Shopper-style search ("black leather shoe"): every word may match the name, description,
		// category, tag, brand or an attribute/option value. Ranked by how many words match.
		if ( ! empty( $words ) ) {
			$candidates = PayAgents_Catalog::search_candidate_ids( $words, PayAgents_Catalog::FILTER_SCAN_LIMIT );
			if ( empty( $candidates ) ) {
				return array(
					'items'       => array(),
					'page'        => $page,
					'per_page'    => $per_page,
					'total'       => 0,
					'total_pages' => 0,
				);
			}
			$wc_args['include'] = $candidates;
		}

		$vis_mode = (string) get_option( 'payagents_visibility_mode', 'all' );
		$vis_cats = (array) get_option( 'payagents_visible_categories', array() );
		$excl_ids = array_filter( array_map( 'absint', (array) get_option( 'payagents_excluded_product_ids', array() ) ) );

		if ( ! empty( $args['category'] ) ) {
			$wc_args['category'] = array( sanitize_text_field( $args['category'] ) );
		} elseif ( 'categories' === $vis_mode && ! empty( $vis_cats ) ) {
			$wc_args['category'] = array_map( 'sanitize_text_field', $vis_cats );
		}

		if ( 'exclude' === $vis_mode && ! empty( $excl_ids ) ) {
			$wc_args['exclude'] = $excl_ids;
		}

		$results = wc_get_products( $wc_args );
		$items   = array();
		foreach ( $results->products as $product ) {
			if ( ! self::is_product_agent_visible( $product ) ) {
				continue;
			}
			$serialized = PayAgents_Catalog::serialize( $product, false, $filters );
			if ( null === $serialized ) {
				continue;
			}
			if ( ! empty( $words ) ) {
				$serialized['_score'] = PayAgents_Catalog::search_score( $product, $words );
				if ( 0 === $serialized['_score'] ) {
					continue;
				}
			}
			$items[] = $serialized;
		}

		$partial = false;
		if ( ! empty( $words ) && ! empty( $items ) ) {
			$best = max( array_column( $items, '_score' ) );
			$full = count( $words );
			// Prefer products matching every word; otherwise return the closest matches and say so.
			$items   = array_values(
				array_filter(
					$items,
					static function ( $item ) use ( $best ) {
						return $item['_score'] === $best;
					}
				)
			);
			$partial = $best < $full;
			foreach ( $items as &$item ) {
				unset( $item['_score'] );
			}
			unset( $item );
		}

		if ( ! $filtering ) {
			return array(
				'items'       => $items,
				'page'        => $page,
				'per_page'    => $per_page,
				'total'       => (int) $results->total,
				'total_pages' => (int) $results->max_num_pages,
			);
		}

		$total = count( $items );
		$out   = array(
			'items'          => array_values( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ) ),
			'page'           => $page,
			'per_page'       => $per_page,
			'total'          => $total,
			'total_pages'    => (int) ceil( $total / $per_page ),
			// Filters are applied to the first FILTER_SCAN_LIMIT matching products; narrow with search/category on big catalogs.
			'scan_truncated' => (int) $results->total > PayAgents_Catalog::FILTER_SCAN_LIMIT,
		);
		if ( $partial ) {
			$out['partial_match'] = true; // No product matched every search word; these are the closest.
		}
		return $out;
	}

	/**
	 * Check whether a product passes merchant visibility rules.
	 *
	 * @param WC_Product $product Product object.
	 * @return bool
	 */
	public static function is_product_agent_visible( $product ) {
		$vis_mode = (string) get_option( 'payagents_visibility_mode', 'all' );
		if ( 'exclude' === $vis_mode ) {
			$excl_ids = array_map( 'absint', (array) get_option( 'payagents_excluded_product_ids', array() ) );
			if ( in_array( (int) $product->get_id(), $excl_ids, true ) ) {
				return false;
			}
		} elseif ( 'categories' === $vis_mode ) {
			$allowed_slugs = array_map( 'sanitize_text_field', (array) get_option( 'payagents_visible_categories', array() ) );
			if ( ! empty( $allowed_slugs ) ) {
				$terms = get_the_terms( $product->get_id(), 'product_cat' );
				$slugs = is_array( $terms ) ? wp_list_pluck( $terms, 'slug' ) : array();
				if ( empty( array_intersect( $allowed_slugs, $slugs ) ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Serialize a product for agents (see PayAgents_Catalog::serialize()).
	 *
	 * @param WC_Product $product WooCommerce product.
	 * @param bool       $full    Include full detail fields.
	 * @return array
	 */
	public static function serialize_product( $product, $full = false ) {
		$data = PayAgents_Catalog::serialize( $product, $full, array() );
		return is_array( $data ) ? $data : array();
	}
}
