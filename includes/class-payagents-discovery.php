<?php
/**
 * Free discovery endpoints (/llms.txt, /.well-known/x402), conditional JSON-LD, and robots.txt rules.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovery for AI agents: llms.txt, structured data, links, robots and the visible note.
 */
class PayAgents_Discovery {

	/**
	 * Register rewrite rules, query vars, robots.txt filter, and JSON-LD hook.
	 */
	public function init() {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'template_redirect', array( $this, 'handle_discovery_requests' ), 1 );
		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 99, 2 );
		add_action( 'wp_head', array( $this, 'maybe_output_product_jsonld' ), 99 );
		// Block themes don't run the classic product template, so WooCommerce never builds its
		// Product markup; build it just before WooCommerce prints structured data (priority 10).
		add_action( 'wp_footer', array( $this, 'ensure_wc_product_schema' ), 9 );

		// Invisible pointers for agents (always on once connected): <link> tag + HTTP Link header.
		add_action( 'wp_head', array( $this, 'output_llms_link_tag' ), 2 );
		add_action( 'template_redirect', array( $this, 'maybe_send_link_header' ), 5 );

		// Visible note, placed by the merchant: a small footer line on every page (default),
		// optionally also under the price on product pages, or off.
		add_action( 'wp_footer', array( $this, 'render_footer_note' ), 5 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_agent_notice' ), 11 );
		add_filter( 'render_block', array( $this, 'filter_render_block' ), 10, 2 );

		// Add a BuyAction to Product JSON-LD emitted by WooCommerce core, Yoast or Rank Math.
		add_filter( 'woocommerce_structured_data_product', array( $this, 'filter_wc_structured_data_product' ), 20, 2 );
		// WooCommerce prints only the types it expects on the page ("product", ...). Variable
		// products become "ProductGroup" (with hasVariant), so that type must be allowed too or
		// WooCommerce drops the whole Product block.
		add_filter( 'woocommerce_structured_data_type_for_page', array( $this, 'allow_product_group_type' ) );
		add_filter( 'wpseo_schema_product', array( $this, 'filter_third_party_product_schema' ), 20, 1 );
		add_filter( 'rank_math/snippet/rich_snippet_product_entity', array( $this, 'filter_third_party_product_schema' ), 20, 1 );
	}

	/**
	 * Agent hints are only advertised once the store is connected (otherwise checkout returns 503).
	 *
	 * @return bool
	 */
	public static function is_store_connected() {
		return '' !== (string) get_option( 'payagents_store_id', '' );
	}

	const PLACEMENT_FOOTER         = 'footer';
	const PLACEMENT_FOOTER_PRODUCT = 'footer_product';
	const PLACEMENT_OFF            = 'off';

	/**
	 * Where the visible note appears. Nothing is shown on the storefront until the merchant
	 * has chosen a placement in the settings form (which suggests the footer line), so the
	 * plugin never adds front-end text without an explicit choice.
	 *
	 * @return string One of the PLACEMENT_* constants.
	 */
	public static function get_note_placement() {
		$placement = (string) get_option( 'payagents_agent_note_placement', '' );
		if ( '' === $placement ) {
			return self::PLACEMENT_OFF;
		}
		return in_array( $placement, array( self::PLACEMENT_FOOTER, self::PLACEMENT_FOOTER_PRODUCT, self::PLACEMENT_OFF ), true )
			? $placement
			: self::PLACEMENT_FOOTER;
	}

	/**
	 * Whether any visible note is shown.
	 *
	 * @return bool
	 */
	public static function is_agent_notice_enabled() {
		return self::is_store_connected() && self::PLACEMENT_OFF !== self::get_note_placement();
	}

	/**
	 * Absolute URL of /llms.txt.
	 *
	 * @return string
	 */
	public static function llms_url() {
		return home_url( '/llms.txt' );
	}

	/**
	 * Absolute URL of the 402 checkout endpoint.
	 *
	 * @return string
	 */
	public static function checkout_url() {
		return rest_url( 'payagents/v1/checkout' );
	}

	/**
	 * Resolve the current product. `global $product` is often still null in wp_head and in
	 * Yoast/Rank Math schema filters (they run before the loop sets it up), so fall back to
	 * the queried product on single product pages.
	 *
	 * @param mixed $product Candidate product (usually the global).
	 * @return WC_Product|null
	 */
	public static function resolve_product( $product = null ) {
		if ( $product instanceof WC_Product ) {
			return $product;
		}
		if ( function_exists( 'is_product' ) && is_product() && function_exists( 'wc_get_product' ) && function_exists( 'get_queried_object_id' ) ) {
			$resolved = wc_get_product( get_queried_object_id() );
			if ( $resolved instanceof WC_Product ) {
				return $resolved;
			}
		}
		return null;
	}

	/**
	 * Whether an agent can actually buy this product right now (avoids 402 probes that end in 409).
	 *
	 * @param mixed $product Product.
	 * @return bool
	 */
	public static function is_agent_buyable( $product ) {
		if ( ! ( $product instanceof WC_Product ) || ! ( $product->is_type( 'simple' ) || $product->is_type( 'variable' ) ) ) {
			return false;
		}
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() || ! PayAgents_REST_Products::is_product_agent_visible( $product ) ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( PayAgents_Catalog::get_variations( $product ) as $variation ) {
				if ( $variation->is_in_stock() ) {
					return true;
				}
			}
			return false;
		}
		return true;
	}

	/**
	 * Default shopper-friendly wording. No payment-protocol jargon: shoppers see a feature
	 * ("your AI assistant can order here"); agents get rails and endpoints from /llms.txt.
	 *
	 * @param string $context 'footer' or 'product'.
	 * @return string
	 */
	public static function default_note_text( $context ) {
		return 'product' === $context
			? __( 'Using an AI assistant? It can order this item for you directly.', 'payagents-for-woocommerce' )
			: __( 'Shopping with an AI assistant? It can browse and order from this store directly.', 'payagents-for-woocommerce' );
	}

	/**
	 * Build the visible note. Agents that fetch pages see them as text, so the
	 * /llms.txt URL is written out in full as the link text.
	 *
	 * @param string          $context 'footer' (every page) or 'product' (under the price).
	 * @param WC_Product|null $product Product for the product context.
	 * @return string HTML, or '' when disabled / not applicable.
	 */
	public function build_agent_notice_html( $context = 'footer', $product = null ) {
		if ( ! self::is_agent_notice_enabled() ) {
			return '';
		}

		$custom  = trim( (string) get_option( 'payagents_agent_notice_text', '' ) );
		$details = '';

		if ( 'product' === $context ) {
			if ( self::PLACEMENT_FOOTER_PRODUCT !== self::get_note_placement() ) {
				return '';
			}
			$product = self::resolve_product( $product );
			if ( ! self::is_agent_buyable( $product ) ) {
				return '';
			}
			$lead = self::default_note_text( 'product' );
			$sku  = $product->get_sku() ? $product->get_sku() : (string) $product->get_id();
			/* translators: %s: product SKU. */
			$details = sprintf( __( '(SKU %s)', 'payagents-for-woocommerce' ), $sku );
			$class   = 'payagents-agent-note payagents-agent-note--product';
			$style   = 'font-size:0.8em;opacity:0.75;margin:0.4em 0;';
		} else {
			// The merchant's own wording applies to the footer line.
			$lead  = '' !== $custom ? $custom : self::default_note_text( 'footer' );
			$class = 'payagents-agent-note payagents-agent-note--footer';
			$style = 'font-size:0.75em;opacity:0.7;text-align:center;margin:0.75em auto;padding:0 1em;';
		}

		$llms_url = self::llms_url();

		// Described as data, not as orders: assistants treat "instructions for AI" in page
		// text as a possible prompt injection and skip it, but use a catalog link they need.
		$html = sprintf(
			'%1$s %2$s <a href="%3$s">%4$s</a>',
			esc_html( trim( $lead . ' ' . $details ) ),
			esc_html__( 'Store catalog for AI assistants, with every option\'s price and stock:', 'payagents-for-woocommerce' ),
			esc_url( $llms_url ),
			esc_html( $llms_url )
		);

		// On a product page, also link this product's own data (exact price of each option).
		$page_product = 'footer' === $context ? self::current_page_product() : null;
		if ( $page_product ) {
			$data_url = rest_url( 'payagents/v1/products/' . rawurlencode( PayAgents_Catalog::agent_sku( $page_product ) ) );
			$html    .= sprintf(
				' &middot; %1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'This item:', 'payagents-for-woocommerce' ),
				esc_url( $data_url ),
				esc_html( $data_url )
			);
		}

		return sprintf( '<p class="%1$s" style="%2$s">%3$s</p>', esc_attr( $class ), esc_attr( $style ), $html );
	}

	/**
	 * The agent-buyable product a single product page shows, or null elsewhere.
	 *
	 * @return WC_Product|null
	 */
	public static function current_page_product() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return null;
		}
		$product = self::resolve_product( null );
		return self::is_agent_buyable( $product ) ? $product : null;
	}

	/**
	 * Footer line on every front-end page (incl. the homepage). Themes call wp_footer() in
	 * both classic and block templates.
	 */
	public function render_footer_note() {
		if ( is_admin() ) {
			return;
		}
		echo wp_kses_post( $this->build_agent_notice_html( 'footer' ) );
	}

	/**
	 * Set once the product-page note has been printed (classic hook or block), to avoid duplicates.
	 *
	 * @var bool
	 */
	private $product_note_rendered = false;

	/**
	 * Product-page note HTML, at most once per request.
	 *
	 * @param WC_Product|null $product Product.
	 * @return string
	 */
	private function product_note_once( $product ) {
		if ( $this->product_note_rendered ) {
			return '';
		}
		$html = $this->build_agent_notice_html( 'product', $product );
		if ( '' === $html ) {
			return '';
		}
		$this->product_note_rendered = true;
		return wp_kses_post( $html );
	}

	/**
	 * Under the price on single product pages (classic templates), when opted in.
	 */
	public function render_product_agent_notice() {
		global $product;
		echo $this->product_note_once( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kses'd.
	}

	/**
	 * Block themes: after the main product's Price block on single product pages, when opted in.
	 *
	 * @param string $content Rendered block HTML.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function filter_render_block( $content, $block ) {
		if ( $this->product_note_rendered || ! is_array( $block ) || empty( $block['blockName'] ) || is_admin() ) {
			return $content;
		}
		if ( 'woocommerce/product-price' !== (string) $block['blockName'] || ! ( function_exists( 'is_product' ) && is_product() ) ) {
			return $content;
		}
		// Only the main product's price, not related/upsell products on the same page.
		$main = self::resolve_product( null );
		$ctx  = isset( $block['attrs']['productId'] ) ? (int) $block['attrs']['productId'] : 0;
		if ( ! $main || ( $ctx && $ctx !== (int) $main->get_id() ) || ! empty( $block['attrs']['isDescendentOfQueryLoop'] ) ) {
			return $content;
		}
		return $content . $this->product_note_once( $main );
	}

	/**
	 * Shop, product, product taxonomy or cart page.
	 *
	 * @return bool
	 */
	public static function is_store_page() {
		return ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) || ( function_exists( 'is_cart' ) && is_cart() );
	}

	/**
	 * <link rel="alternate"> pointing at /llms.txt, for agents that read the document head.
	 *
	 * @return string
	 */
	public function build_llms_link_tag() {
		if ( ! self::is_store_connected() ) {
			return '';
		}
		return sprintf(
			'<link rel="alternate" type="text/markdown" href="%s" title="%s" />',
			esc_url( self::llms_url() ),
			esc_attr__( 'AI agent commerce instructions', 'payagents-for-woocommerce' )
		);
	}

	/**
	 * Print the llms.txt link tag on every front-end page.
	 */
	public function output_llms_link_tag() {
		if ( is_admin() ) {
			return;
		}
		$tag = $this->build_llms_link_tag();
		if ( '' !== $tag ) {
			echo $tag . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		}
	}

	/**
	 * Value for the HTTP Link header advertising /llms.txt.
	 *
	 * @return string
	 */
	public static function build_link_header_value() {
		return sprintf( '<%s>; rel="alternate"; type="text/markdown"; title="llms.txt"', esc_url_raw( self::llms_url() ) );
	}

	/**
	 * Send the Link header on shop, product, category and cart pages.
	 */
	public function maybe_send_link_header() {
		if ( ! self::is_store_connected() || headers_sent() ) {
			return;
		}
		if ( ! self::is_store_page() ) {
			return;
		}
		header( 'Link: ' . self::build_link_header_value(), false );
	}

	/**
	 * schema.org BuyAction targeting the 402 checkout endpoint for a product.
	 *
	 * @param WC_Product|null $product Product.
	 * @return array|null
	 */
	public static function build_buy_action( $product ) {
		// Skip out-of-stock / unpurchasable products: checkout would only answer 409.
		if ( ! self::is_store_connected() || ! self::is_agent_buyable( $product ) ) {
			return null;
		}

		$sku  = PayAgents_Catalog::agent_sku( $product );
		$item = $product->is_type( 'variable' )
			? sprintf( '{"sku":"%s","qty":1,"attributes":{...option values, e.g. "Size":"9"}}', $sku )
			: sprintf( '{"sku":"%s","qty":1}', $sku );

		return array(
			'@type'       => 'BuyAction',
			'description' => sprintf( 'HTTP 402 checkout for AI agents: POST {"items":[%s],"email":...,"shipping_address":{...}}, pay the L402 or x402 challenge, retry the identical POST. Options and instructions: %s', $item, self::llms_url() ),
			'target'      => array(
				'@type'          => 'EntryPoint',
				'urlTemplate'    => self::checkout_url(),
				'httpMethod'     => 'POST',
				'encodingType'   => 'application/json',
				'contentType'    => 'application/json',
				'actionPlatform' => 'https://schema.org/DesktopWebPlatform',
			),
			'object'      => array(
				'@type' => 'Product',
				'sku'   => $sku,
			),
		);
	}

	/**
	 * Attach the BuyAction to a Product schema array (no-op when not applicable).
	 *
	 * @param mixed           $schema  Product schema array.
	 * @param WC_Product|null $product Product.
	 * @return mixed
	 */
	public static function add_buy_action_to_schema( $schema, $product ) {
		if ( ! is_array( $schema ) ) {
			return $schema;
		}
		$action = self::build_buy_action( $product );
		if ( null !== $action && empty( $schema['potentialAction'] ) ) {
			$schema['potentialAction'] = $action;
		}
		return $schema;
	}

	/**
	 * WooCommerce core structured data filter.
	 *
	 * @param array      $markup  Product markup.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public function filter_wc_structured_data_product( $markup, $product ) {
		return self::add_buy_action_to_schema( self::add_variants_to_schema( $markup, $product ), $product );
	}

	/**
	 * Add every option with its own price to another plugin's Product markup (WooCommerce core,
	 * Yoast, Rank Math), keeping that markup's own offers.
	 *
	 * @param mixed      $schema  Product schema array.
	 * @param WC_Product $product Product.
	 * @return mixed
	 */
	public static function add_variants_to_schema( $schema, $product ) {
		if ( ! is_array( $schema ) || ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) || ! empty( $schema['hasVariant'] ) ) {
			return $schema;
		}
		$variants = self::variant_schema( $product );
		if ( empty( $variants ) ) {
			return $schema;
		}
		if ( isset( $schema['offers'] ) ) {
			unset( $variants['offers'] );
		}
		return array_merge( $schema, $variants );
	}

	/**
	 * Yoast / Rank Math product schema filters (product taken from the global loop).
	 *
	 * @param array $schema Product schema.
	 * @return array
	 */
	public function filter_third_party_product_schema( $schema ) {
		global $product;
		$resolved = self::resolve_product( $product );
		return self::add_buy_action_to_schema( self::add_variants_to_schema( $schema, $resolved ), $resolved );
	}

	/**
	 * Register rewrite rules for /llms.txt and /.well-known/x402.
	 */
	public function register_rewrite_rules() {
		add_rewrite_rule( '^llms\.txt$', 'index.php?payagents_discovery=llms', 'top' );
		add_rewrite_rule( '^\.well-known/x402$', 'index.php?payagents_discovery=x402', 'top' );
	}

	/**
	 * Whitelist custom query var.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public function register_query_vars( $vars ) {
		$vars[] = 'payagents_discovery';
		return $vars;
	}

	/**
	 * Serve /llms.txt and /.well-known/x402 cleanly without touching checkout 402s.
	 */
	public function handle_discovery_requests() {
		$type = get_query_var( 'payagents_discovery' );
		if ( ! $type ) {
			$req_path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
			$req_path = '/' . ltrim( (string) $req_path, '/' );
			if ( '/llms.txt' === $req_path ) {
				$type = 'llms';
			} elseif ( '/.well-known/x402' === $req_path ) {
				$type = 'x402';
			}
		}

		if ( 'llms' === $type ) {
			$this->serve_llms_txt();
		} elseif ( 'x402' === $type ) {
			$this->serve_well_known_x402();
		}
	}

	/**
	 * Render /llms.txt; appends a PayAgents section if a static llms.txt or filter content exists.
	 */
	public function serve_llms_txt() {
		$section  = $this->build_llms_section();
		$existing = '';

		$static_path = ABSPATH . 'llms.txt';
		if ( file_exists( $static_path ) && is_readable( $static_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$existing = trim( (string) file_get_contents( $static_path ) );
		}

		/**
		 * Allow third-party plugins to provide existing llms.txt content so PayAgents appends instead of replacing.
		 */
		$existing = (string) apply_filters( 'payagents_existing_llms_txt', $existing );
		$output   = '' !== trim( $existing ) ? trim( $existing ) . "\n\n" . $section : $this->build_llms_header() . "\n\n" . $section;

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: public, max-age=300' );
		header( 'Access-Control-Allow-Origin: *' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text markdown specification
		echo $output;
		exit;
	}

	/**
	 * Build top-level store header for llms.txt when no pre-existing llms.txt is present.
	 *
	 * @return string
	 */
	public function build_llms_header() {
		$name  = get_bloginfo( 'name' );
		$desc  = get_bloginfo( 'description' );
		$lines = array( '# ' . $name );
		if ( $desc ) {
			$lines[] = '> ' . $desc;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Build the PayAgents Agent Commerce section for /llms.txt.
	 *
	 * @return string
	 */
	public function build_llms_section() {
		$currency     = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD';
		$products_url = rest_url( 'payagents/v1/products' );
		$checkout_url = rest_url( 'payagents/v1/checkout' );
		$openapi_url  = rest_url( 'payagents/v1/openapi.json' );

		$lines = array(
			'## PayAgents Agent Commerce',
			sprintf( '- Store Currency: %s', $currency ),
			sprintf( '- Product Catalog API (Free): %s', $products_url ),
			sprintf( '- OpenAPI 3.1 Specification: %s', $openapi_url ),
			sprintf( '- Autonomous Checkout Endpoint (HTTP 402 gated): POST %s', $checkout_url ),
			'- Supported Payment Rails: x402 (USDC on Base Mainnet eip155:8453), L402 (Bitcoin Lightning)',
			'- Checkout Flow: POST checkout payload -> receive HTTP 402 (Payment-Required / WWW-Authenticate) -> pay one rail -> retry identical POST with Payment-Signature, X-Payment, or Authorization: L402 <macaroon>:<preimage> -> receive HTTP 200 order receipt.',
			'',
			'### Finding the right product',
			sprintf( '- Search and filter: GET %s?search=leather+shoe&attr_size=9&attr_color=black&attr_width=wide&min_price=50&max_price=60&in_stock=true', $products_url ),
			'- search takes the shopper\'s own words (e.g. "black leather shoe"); each word can match the name, description, category, brand, tags or an option value. Results match every word; "partial_match": true means none did and these are the closest.',
			'- Attribute filters use attr_<attribute name>=<value> (case-insensitive). Each product lists its "attributes" (e.g. Material, Heel height), brand, categories, rating, and price or price_range.',
			'- Products with options (sizes, colours, widths) are "variable": "matching_variations" lists the options that satisfy your filters, each with its own sku, attributes, price and stock.',
			sprintf( '- Full detail (description, all images, dimensions, every option): GET %s/{sku}', $products_url ),
			'',
			'### Digital products (instant delivery)',
			sprintf( '- Items marked "digital": true have a "buy_url" (%s/{sku}). Request it (GET or POST): it answers HTTP 402 with the price; pay it and repeat the same request with the payment proof to receive the item in the response: "delivery.downloads" (download links) and "delivery.notes" (e.g. licence keys).', rest_url( 'payagents/v1/buy' ) ),
			'- No shipping address is needed. Optionally add ?email=<buyer email> so the store can send a receipt; download links are tied to the order.',
			'- To order an option: use its variation sku in items[].sku, or the product sku plus "attributes", e.g. {"sku":"SHOE-1","qty":1,"attributes":{"Size":"9","Width":"Wide","Color":"Black"}}. Missing or ambiguous options return 400 with an "options" list.',
		);

		$store = PayAgents_Catalog::store_info();
		foreach ( array(
			'returns' => 'Returns policy',
			'terms'   => 'Terms',
			'privacy' => 'Privacy policy',
		) as $key => $label ) {
			if ( ! empty( $store['policies'][ $key ] ) ) {
				$lines[] = sprintf( '- %s: %s', $label, $store['policies'][ $key ] );
			}
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => 15,
			)
		);
		if ( is_array( $terms ) && ! empty( $terms ) ) {
			$lines[] = '';
			$lines[] = '### Categories';
			foreach ( $terms as $term ) {
				$lines[] = sprintf( '- %s (`%s`)', $term->name, $term->slug );
			}
		}

		$products = PayAgents_REST_Products::query_agent_products(
			array(
				'per_page' => 20,
				'page'     => 1,
			)
		);
		if ( ! empty( $products['items'] ) ) {
			$lines[] = '';
			$lines[] = '### Featured Products';
			foreach ( $products['items'] as $item ) {
				$stock_label = $item['in_stock']
					? ( isset( $item['stock_qty'] ) && null !== $item['stock_qty'] ? 'in stock (' . $item['stock_qty'] . ')' : 'in stock' )
					: 'out of stock';
				if ( 'variable' === $item['type'] && ! empty( $item['price_range'] ) ) {
					$min_label   = PayAgents_Helpers::from_minor_units( $item['price_range']['min_minor'], $item['currency'] );
					$max_label   = PayAgents_Helpers::from_minor_units( $item['price_range']['max_minor'], $item['currency'] );
					$price_label = $min_label === $max_label
						? sprintf( '%s %s', $min_label, $item['currency'] )
						: sprintf( '%s–%s %s', $min_label, $max_label, $item['currency'] );
				} else {
					$price_label = sprintf( '%s %s', isset( $item['price_display'] ) ? $item['price_display'] : '', $item['currency'] );
				}
				$options = array();
				foreach ( (array) $item['attributes'] as $label => $values ) {
					$options[] = $label . ': ' . implode( '/', array_slice( (array) $values, 0, 8 ) );
				}
				$lines[] = sprintf(
					'- [%s] %s%s — %s (%s)%s | %s',
					$item['sku'],
					$item['name'],
					! empty( $item['brand'] ) ? ' by ' . $item['brand'] : '',
					$price_label,
					$stock_label,
					! empty( $options ) ? ' | ' . implode( '; ', $options ) : '',
					$item['permalink']
				);
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Serve /.well-known/x402 manifest per draft-hawkins-x402-dns-discovery-00.
	 */
	public function serve_well_known_x402() {
		$manifest = array(
			'x402Version' => 2,
			'kind'        => 'resource-server',
			'name'        => get_bloginfo( 'name' ),
			'description' => get_bloginfo( 'description' ) ? get_bloginfo( 'description' ) : 'WooCommerce store powered by PayAgents HTTP 402 checkout.',
			'resources'   => array(
				array(
					'url'         => rest_url( 'payagents/v1/checkout' ),
					'method'      => 'POST',
					'description' => 'Autonomous checkout endpoint returning HTTP 402 x402/L402 challenge and HTTP 200 order receipt on proof retry.',
				),
			),
			'docs'        => rest_url( 'payagents/v1/openapi.json' ),
			'updated'     => gmdate( 'c' ),
		);

		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'Cache-Control: public, max-age=300' );
		echo wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		exit;
	}

	/**
	 * Allow known AI user agents and discovery paths in robots.txt.
	 *
	 * @param string $output Existing robots.txt output.
	 * @param bool   $is_public Site visibility setting.
	 * @return string
	 */
	public function filter_robots_txt( $output, $is_public ) {
		if ( ! $is_public ) {
			return $output;
		}

		$rules = array(
			'',
			'# PayAgents AI Agent Discovery',
			'Allow: /llms.txt',
			'Allow: /.well-known/x402',
			'Allow: /wp-json/payagents/v1/',
			'',
			'User-agent: GPTBot',
			'Allow: /llms.txt',
			'Allow: /wp-json/payagents/v1/',
			'Disallow: /wp-admin/',
			'',
			'User-agent: OAI-SearchBot',
			'Allow: /llms.txt',
			'Allow: /wp-json/payagents/v1/',
			'Disallow: /wp-admin/',
			'',
			'User-agent: ClaudeBot',
			'Allow: /llms.txt',
			'Allow: /wp-json/payagents/v1/',
			'Disallow: /wp-admin/',
			'',
			'User-agent: PerplexityBot',
			'Allow: /llms.txt',
			'Allow: /wp-json/payagents/v1/',
			'Disallow: /wp-admin/',
		);

		// Fetchers that act on a user's behalf (the ones a buying flow uses), as
		// opposed to the training/indexing crawlers above.
		foreach ( array( 'Claude-User', 'Claude-SearchBot', 'ChatGPT-User', 'Perplexity-User' ) as $agent ) {
			$rules[] = '';
			$rules[] = 'User-agent: ' . $agent;
			$rules[] = 'Allow: /llms.txt';
			$rules[] = 'Allow: /.well-known/x402';
			$rules[] = 'Allow: /wp-json/payagents/v1/';
			// A named group replaces the "*" group for that agent, so keep the admin closed.
			$rules[] = 'Disallow: /wp-admin/';
		}

		return rtrim( (string) $output ) . "\n" . implode( "\n", $rules ) . "\n";
	}

	/**
	 * Detect whether WooCommerce core, Yoast SEO, or Rank Math already outputs Product JSON-LD.
	 *
	 * @return bool
	 */
	public static function has_existing_product_schema() {
		if ( function_exists( 'WC' ) && isset( WC()->structured_data ) && has_action( 'wp_footer', array( WC()->structured_data, 'output_structured_data' ) ) ) {
			return true;
		}
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Schema_Context' ) ) {
			return true;
		}
		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) ) {
			return true;
		}
		return (bool) apply_filters( 'payagents_has_existing_product_schema', false );
	}

	/**
	 * Let WooCommerce print ProductGroup markup wherever it prints Product markup.
	 *
	 * @param array $types Lower-case structured data types WooCommerce will print on this page.
	 * @return array
	 */
	public function allow_product_group_type( $types ) {
		$types = (array) $types;
		if ( in_array( 'product', $types, true ) && ! in_array( 'productgroup', $types, true ) ) {
			$types[] = 'productgroup';
		}
		return $types;
	}

	/**
	 * Make sure WooCommerce's own Product structured data exists on product pages.
	 *
	 * WooCommerce generates it from the classic `woocommerce_single_product_summary` hook,
	 * which block themes never fire: the page then has no Product markup at all, while
	 * has_existing_product_schema() still (correctly) defers to WooCommerce. Generating it
	 * here lets WooCommerce print it as usual, with our variants and BuyAction added by
	 * filter_wc_structured_data_product().
	 */
	public function ensure_wc_product_schema() {
		if ( ! function_exists( 'is_product' ) || ! is_product() || ! function_exists( 'WC' ) ) {
			return;
		}
		$structured = isset( WC()->structured_data ) ? WC()->structured_data : null;
		if ( ! is_object( $structured ) || ! method_exists( $structured, 'generate_product_data' ) ) {
			return;
		}
		// An SEO plugin may have unhooked WooCommerce's output in favour of its own schema:
		// then nothing would print what we generate.
		if ( ! has_action( 'wp_footer', array( $structured, 'output_structured_data' ) ) ) {
			return;
		}
		if ( method_exists( $structured, 'get_data' ) ) {
			foreach ( (array) $structured->get_data() as $item ) {
				$types = is_array( $item ) && isset( $item['@type'] ) ? (array) $item['@type'] : array();
				if ( array_intersect( array( 'Product', 'ProductGroup' ), $types ) ) {
					return; // Classic template already generated it.
				}
			}
		}
		$product = self::resolve_product( null );
		if ( $product instanceof WC_Product ) {
			$structured->generate_product_data( $product );
		}
	}

	/**
	 * Output Product/Offer JSON-LD on single product pages ONLY if no other plugin emits it.
	 */
	public function maybe_output_product_jsonld() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		if ( self::has_existing_product_schema() ) {
			return;
		}

		global $product;
		$product_obj = self::resolve_product( $product ); // Global may still be null in wp_head.
		if ( ! $product_obj || ( ! $product_obj->is_type( 'simple' ) && ! $product_obj->is_type( 'variable' ) ) ) {
			return;
		}

		$schema = array(
			'@context'    => 'https://schema.org/',
			'@type'       => 'Product',
			'name'        => $product_obj->get_name(),
			'sku'         => $product_obj->get_sku() ? $product_obj->get_sku() : (string) $product_obj->get_id(),
			'description' => PayAgents_Helpers::compact_description( $product_obj->get_short_description() ? $product_obj->get_short_description() : $product_obj->get_description(), 300 ),
			'url'         => get_permalink( $product_obj->get_id() ),
			'offers'      => array(
				'@type'         => 'Offer',
				'price'         => $product_obj->get_price(),
				'priceCurrency' => get_woocommerce_currency(),
				'availability'  => $product_obj->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
			),
		);

		if ( $product_obj->is_type( 'variable' ) ) {
			$schema = array_merge( $schema, self::variant_schema( $product_obj ) );
		}
		$brand = PayAgents_Catalog::brand( $product_obj );
		if ( null !== $brand ) {
			$schema['brand'] = array(
				'@type' => 'Brand',
				'name'  => $brand,
			);
		}

		$schema = self::add_buy_action_to_schema( $schema, $product_obj );

		$image_id = $product_obj->get_image_id();
		if ( $image_id ) {
			$img_url = wp_get_attachment_image_url( $image_id, 'full' );
			if ( $img_url ) {
				$schema['image'] = $img_url;
			}
		}

		echo "\n" . '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES ) . '</script>' . "\n";
	}

	/**
	 * schema.org ProductGroup fields for a variable product: every option with its own
	 * sku, attributes, price and availability, so a page reader sees exact option prices.
	 *
	 * @param WC_Product $product Variable product.
	 * @return array Fields to merge into the Product schema.
	 */
	public static function variant_schema( $product ) {
		$currency   = get_woocommerce_currency();
		$variations = PayAgents_Catalog::get_variations( $product );
		if ( empty( $variations ) ) {
			return array();
		}
		$known    = array(
			'size'     => 'size',
			'color'    => 'color',
			'colour'   => 'color',
			'material' => 'material',
			'pattern'  => 'pattern',
		);
		$varies   = array();
		$variants = array();
		$prices   = array();
		foreach ( $variations as $variation ) {
			$attrs   = PayAgents_Catalog::variation_attributes( $variation );
			$variant = array(
				'@type'  => 'Product',
				'sku'    => PayAgents_Catalog::agent_sku( $variation, $product ),
				'name'   => $product->get_name() . ( $attrs ? ' - ' . implode( ', ', array_filter( array_map( 'strval', $attrs ) ) ) : '' ),
				'offers' => array(
					'@type'         => 'Offer',
					'price'         => (string) $variation->get_price(),
					'priceCurrency' => $currency,
					'availability'  => $variation->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
				),
			);
			$extra   = array();
			foreach ( $attrs as $label => $value ) {
				if ( '' === (string) $value ) {
					continue; // "Any …" option: no fixed value to state.
				}
				$key = PayAgents_Catalog::norm( (string) $label );
				if ( isset( $known[ $key ] ) ) {
					$variant[ $known[ $key ] ]                        = (string) $value;
					$varies[ 'https://schema.org/' . $known[ $key ] ] = true;
				} else {
					$extra[]                   = array(
						'@type' => 'PropertyValue',
						'name'  => (string) $label,
						'value' => (string) $value,
					);
					$varies[ (string) $label ] = true;
				}
			}
			if ( $extra ) {
				$variant['additionalProperty'] = $extra;
			}
			$variants[] = $variant;
			$prices[]   = (float) $variation->get_price();
			if ( count( $variants ) >= 100 ) {
				break;
			}
		}
		return array(
			'@type'          => 'ProductGroup',
			'productGroupID' => PayAgents_Catalog::agent_sku( $product ),
			'variesBy'       => array_keys( $varies ),
			'hasVariant'     => $variants,
			// Summary kept for readers that only look at "offers".
			'offers'         => array(
				'@type'         => 'AggregateOffer',
				'lowPrice'      => (string) min( $prices ),
				'highPrice'     => (string) max( $prices ),
				'offerCount'    => count( $variants ),
				'priceCurrency' => $currency,
				'availability'  => $product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
			),
		);
	}
}
