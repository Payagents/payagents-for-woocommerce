<?php

use PHPUnit\Framework\TestCase;

class DiscoveryTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		update_option( 'woocommerce_currency', 'INR' );

		PayAgents_Test_State::$products = array(
			10 => new WC_Product(
				array(
					'id'                => 10,
					'sku'               => 'COFFEE-250',
					'name'              => 'Single Origin Roast',
					'type'              => 'simple',
					'price'             => '499.00',
					'short_description' => '<p>Freshly roasted <strong>Arabica</strong> beans.</p>',
					'stock_quantity'    => 12,
				)
			),
		);
	}

	public function test_llms_section_and_products_endpoint_are_free_and_compact() {
		$disc    = new PayAgents_Discovery();
		$section = $disc->build_llms_section();

		$this->assertStringContainsString( '## PayAgents Agent Commerce', $section );
		$this->assertStringContainsString( 'COFFEE-250', $section );
		$this->assertStringContainsString( 'Single Origin Roast', $section );

		$catalog = PayAgents_REST_Products::query_agent_products();
		$this->assertCount( 1, $catalog['items'] );
		$item = $catalog['items'][0];
		$this->assertSame( 49900, $item['price_minor'] );
		$this->assertSame( 'INR', $item['currency'] );
		$this->assertSame( 'Freshly roasted Arabica beans.', $item['short_description'] );
	}

	public function test_robots_txt_allows_ai_agents_and_discovery_paths() {
		$disc = new PayAgents_Discovery();
		$out  = $disc->filter_robots_txt( "User-agent: *\nDisallow: /wp-admin/\n", true );

		$this->assertStringContainsString( 'Allow: /llms.txt', $out );
		$this->assertStringContainsString( 'Allow: /.well-known/x402', $out );
		$this->assertStringContainsString( 'User-agent: ClaudeBot', $out );
		$this->assertStringContainsString( 'User-agent: GPTBot', $out );
	}

	public function test_robots_txt_allows_user_initiated_fetchers_but_keeps_admin_closed() {
		$disc = new PayAgents_Discovery();
		$out  = $disc->filter_robots_txt( "User-agent: *\nDisallow: /wp-admin/\n", true );

		foreach ( array( 'Claude-User', 'Claude-SearchBot', 'ChatGPT-User', 'Perplexity-User' ) as $agent ) {
			$this->assertStringContainsString( "User-agent: {$agent}\nAllow: /llms.txt\nAllow: /.well-known/x402\nAllow: /wp-json/payagents/v1/\nDisallow: /wp-admin/", $out );
		}
	}

	public function test_agent_hints_are_off_until_store_is_connected() {
		$disc    = new PayAgents_Discovery();
		$product = PayAgents_Test_State::$products[10];

		$this->assertSame( '', $disc->build_agent_notice_html( 'product', $product ) );
		$this->assertSame( '', $disc->build_agent_notice_html( 'footer' ) );
		$this->assertSame( '', $disc->build_llms_link_tag() );
		$this->assertNull( PayAgents_Discovery::build_buy_action( $product ) );
	}

	public function test_llms_link_tag_and_link_header_value() {
		update_option( 'payagents_store_id', 'store-uuid' );
		$disc = new PayAgents_Discovery();

		$this->assertSame(
			'<link rel="alternate" type="text/markdown" href="https://shop.test/llms.txt" title="AI agent commerce instructions" />',
			$disc->build_llms_link_tag()
		);
		$this->assertSame(
			'<https://shop.test/llms.txt>; rel="alternate"; type="text/markdown"; title="llms.txt"',
			PayAgents_Discovery::build_link_header_value()
		);
	}

	public function test_buy_action_targets_checkout_endpoint() {
		update_option( 'payagents_store_id', 'store-uuid' );
		$action = PayAgents_Discovery::build_buy_action( PayAgents_Test_State::$products[10] );

		$this->assertSame( 'BuyAction', $action['@type'] );
		$this->assertSame( 'https://shop.test/wp-json/payagents/v1/checkout', $action['target']['urlTemplate'] );
		$this->assertSame( 'POST', $action['target']['httpMethod'] );
		$this->assertSame( 'application/json', $action['target']['contentType'] );
		$this->assertSame( 'COFFEE-250', $action['object']['sku'] );
		$this->assertStringContainsString( 'https://shop.test/llms.txt', $action['description'] );
	}

	public function test_buy_action_is_added_to_existing_product_schema_without_overwriting() {
		update_option( 'payagents_store_id', 'store-uuid' );
		$disc    = new PayAgents_Discovery();
		$product = PayAgents_Test_State::$products[10];

		$markup = $disc->filter_wc_structured_data_product( array( '@type' => 'Product', 'name' => 'Single Origin Roast' ), $product );
		$this->assertSame( 'BuyAction', $markup['potentialAction']['@type'] );
		$this->assertSame( 'Single Origin Roast', $markup['name'] );

		$existing = array( '@type' => 'Product', 'potentialAction' => array( '@type' => 'OrderAction' ) );
		$this->assertSame( 'OrderAction', PayAgents_Discovery::add_buy_action_to_schema( $existing, $product )['potentialAction']['@type'] );

		$this->assertSame( 'not-an-array', PayAgents_Discovery::add_buy_action_to_schema( 'not-an-array', $product ) );
	}

	public function test_resolve_product_falls_back_to_queried_product_when_global_is_null() {
		$this->assertNull( PayAgents_Discovery::resolve_product( null ) );

		PayAgents_Test_State::$flags['is_product'] = true;
		PayAgents_Test_State::$flags['queried_id'] = 10;
		$this->assertSame( PayAgents_Test_State::$products[10], PayAgents_Discovery::resolve_product( null ) );

		$other = new WC_Product( array( 'id' => 99, 'sku' => 'X' ) );
		$this->assertSame( $other, PayAgents_Discovery::resolve_product( $other ) );
	}

	public function test_third_party_schema_filter_uses_queried_product_when_global_is_null() {
		update_option( 'payagents_store_id', 'store-uuid' );
		PayAgents_Test_State::$flags['is_product'] = true;
		PayAgents_Test_State::$flags['queried_id'] = 10;
		$GLOBALS['product'] = null;

		$schema = ( new PayAgents_Discovery() )->filter_third_party_product_schema( array( '@type' => 'Product' ) );
		$this->assertSame( 'COFFEE-250', $schema['potentialAction']['object']['sku'] );
	}

	public function test_all_bot_groups_keep_wp_admin_disallowed() {
		$out = ( new PayAgents_Discovery() )->filter_robots_txt( "User-agent: *\nDisallow: /wp-admin/\n", true );
		foreach ( array( 'GPTBot', 'OAI-SearchBot', 'ClaudeBot', 'PerplexityBot' ) as $bot ) {
			$this->assertStringContainsString( "User-agent: {$bot}\nAllow: /llms.txt\nAllow: /wp-json/payagents/v1/\nDisallow: /wp-admin/", $out );
		}
	}

	public function test_footer_note_is_off_until_the_merchant_chooses_it_then_on_every_page() {
		update_option( 'payagents_store_id', 'store-uuid' );
		$disc = new PayAgents_Discovery();

		// WordPress.org: no front-end output without an explicit merchant choice.
		$this->assertSame( PayAgents_Discovery::PLACEMENT_OFF, PayAgents_Discovery::get_note_placement() );
		ob_start();
		$disc->render_footer_note();
		$this->assertSame( '', ob_get_clean() );

		update_option( 'payagents_agent_note_placement', 'footer' );
		$this->assertSame( PayAgents_Discovery::PLACEMENT_FOOTER, PayAgents_Discovery::get_note_placement() );

		ob_start();
		$disc->render_footer_note(); // no WooCommerce page flags set: e.g. the homepage
		$html = ob_get_clean();

		$this->assertStringContainsString( 'payagents-agent-note--footer', $html );
		$this->assertStringContainsString( 'Shopping with an AI assistant? It can browse and order from this store directly.', $html );
		$this->assertStringContainsString( '>https://shop.test/llms.txt</a>', $html );
		foreach ( array( 'L402', 'x402', 'Lightning', 'USDC', 'crypto', 'PayAgents', 'POST' ) as $jargon ) {
			$this->assertStringNotContainsString( $jargon, $html, "shopper-facing note must not mention {$jargon}" );
		}
	}

	public function test_product_note_is_opt_in() {
		update_option( 'payagents_store_id', 'store-uuid' );
		$disc    = new PayAgents_Discovery();
		$product = PayAgents_Test_State::$products[10];

		$this->assertSame( '', $disc->build_agent_notice_html( 'product', $product ), 'default placement = footer only' );

		update_option( 'payagents_agent_note_placement', 'footer_product' );
		$html = $disc->build_agent_notice_html( 'product', $product );
		$this->assertStringContainsString( 'Using an AI assistant? It can order this item for you directly. (SKU COFFEE-250)', $html );
		$this->assertStringContainsString( '>https://shop.test/llms.txt</a>', $html );
		$this->assertStringNotContainsString( 'L402', $html );
	}

	public function test_placement_off_hides_visible_notes_but_keeps_invisible_signals() {
		update_option( 'payagents_store_id', 'store-uuid' );
		update_option( 'payagents_agent_note_placement', 'off' );
		$disc = new PayAgents_Discovery();

		$this->assertSame( '', $disc->build_agent_notice_html( 'footer' ) );
		$this->assertSame( '', $disc->build_agent_notice_html( 'product', PayAgents_Test_State::$products[10] ) );
		$this->assertStringContainsString( 'rel="alternate"', $disc->build_llms_link_tag() );
		$this->assertNotNull( PayAgents_Discovery::build_buy_action( PayAgents_Test_State::$products[10] ) );
	}

	public function test_legacy_disabled_toggle_maps_to_off_and_bad_values_fall_back_to_footer() {
		update_option( 'payagents_agent_notice_enabled', 'no' );
		$this->assertSame( PayAgents_Discovery::PLACEMENT_OFF, PayAgents_Discovery::get_note_placement() );
		update_option( 'payagents_agent_notice_enabled', 'yes' );
		$this->assertSame( PayAgents_Discovery::PLACEMENT_OFF, PayAgents_Discovery::get_note_placement(), 'unset stays off whatever the legacy toggle says' );

		update_option( 'payagents_agent_note_placement', 'banner' );
		$this->assertSame( PayAgents_Discovery::PLACEMENT_FOOTER, PayAgents_Discovery::get_note_placement() );
	}

	public function test_custom_wording_applies_to_footer_and_is_escaped() {
		update_option( 'payagents_store_id', 'store-uuid' );
		update_option( 'payagents_agent_notice_text', 'Your AI assistant can shop <b>here</b> too.' );
		update_option( 'payagents_agent_note_placement', 'footer' );
		$html = ( new PayAgents_Discovery() )->build_agent_notice_html( 'footer' );

		$this->assertStringContainsString( 'Your AI assistant can shop &lt;b&gt;here&lt;/b&gt; too.', $html );
		$this->assertStringContainsString( 'https://shop.test/llms.txt', $html );
	}

	public function test_product_note_skips_non_buyable_products() {
		update_option( 'payagents_store_id', 'store-uuid' );
		update_option( 'payagents_agent_note_placement', 'footer_product' );
		$disc = new PayAgents_Discovery();

		$variable = new WC_Product( array( 'id' => 11, 'sku' => 'VAR-1', 'type' => 'variable', 'price' => '10' ) );
		$oos      = new WC_Product( array( 'id' => 12, 'sku' => 'OOS-1', 'type' => 'simple', 'price' => '5', 'in_stock' => false ) );
		$this->assertSame( '', $disc->build_agent_notice_html( 'product', $variable ) );
		$this->assertSame( '', $disc->build_agent_notice_html( 'product', $oos ) );
		$this->assertNull( PayAgents_Discovery::build_buy_action( $oos ) );

		update_option( 'payagents_visibility_mode', 'exclude' );
		update_option( 'payagents_excluded_product_ids', array( 10 ) );
		$this->assertSame( '', $disc->build_agent_notice_html( 'product', PayAgents_Test_State::$products[10] ) );
		$this->assertNull( PayAgents_Discovery::build_buy_action( PayAgents_Test_State::$products[10] ) );
	}

	public function test_block_theme_product_price_gets_note_once_for_main_product_only() {
		update_option( 'payagents_store_id', 'store-uuid' );
		update_option( 'payagents_agent_note_placement', 'footer_product' );
		PayAgents_Test_State::$flags['is_product'] = true;
		PayAgents_Test_State::$flags['queried_id'] = 10;
		$disc = new PayAgents_Discovery();

		$related = $disc->filter_render_block( '<span>$9</span>', array( 'blockName' => 'woocommerce/product-price', 'attrs' => array( 'isDescendentOfQueryLoop' => true ) ) );
		$this->assertSame( '<span>$9</span>', $related );

		$main = $disc->filter_render_block( '<span>$499</span>', array( 'blockName' => 'woocommerce/product-price', 'attrs' => array() ) );
		$this->assertStringStartsWith( '<span>$499</span><p class="payagents-agent-note payagents-agent-note--product"', $main );

		$again = $disc->filter_render_block( '<span>$499</span>', array( 'blockName' => 'woocommerce/product-price', 'attrs' => array() ) );
		$this->assertSame( '<span>$499</span>', $again );

		$cart = $disc->filter_render_block( '<div>cart</div>', array( 'blockName' => 'woocommerce/cart', 'attrs' => array() ) );
		$this->assertSame( '<div>cart</div>', $cart, 'no notes injected into cart/shop blocks any more' );
	}

	public function test_customer_facing_payment_title_is_neutral_and_merchant_editable() {
		$this->assertSame( 'AI assistant checkout', PayAgents_Helpers::customer_facing_payment_title() );

		update_option( 'woocommerce_payagents_settings', array( 'title' => 'PayAgents (L402/x402)' ) );
		$this->assertSame( 'AI assistant checkout', PayAgents_Helpers::customer_facing_payment_title(), 'old default is migrated' );

		update_option( 'woocommerce_payagents_settings', array( 'title' => 'Ordered via AI assistant' ) );
		$this->assertSame( 'Ordered via AI assistant', PayAgents_Helpers::customer_facing_payment_title() );
	}

	public function test_json_ld_deduplication_skips_when_existing_schema_detected() {
		PayAgents_Test_State::$actions['wp_footer'] = true;
		$GLOBALS['payagents_test_wc']->structured_data = new stdClass();
		$this->assertTrue( PayAgents_Discovery::has_existing_product_schema() );

		PayAgents_Test_State::reset();
		$this->assertFalse( PayAgents_Discovery::has_existing_product_schema() );
	}
}
