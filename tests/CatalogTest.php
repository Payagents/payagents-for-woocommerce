<?php

use PHPUnit\Framework\TestCase;

/**
 * Rich catalog data, variable products, filters and option resolution — the
 * "black leather shoe, size 9, wide, $50–60" flow.
 */
class CatalogTest extends TestCase {

	protected function setUp(): void {
		PayAgents_Test_State::reset();
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'payagents_store_id', 'store-uuid' );
		update_option( 'payagents_api_key', 'pa_live_test' );

		// Variable shoe: Size (taxonomy), Width (custom), Color (taxonomy) vary; Material doesn't.
		$shoe = new WC_Product(
			array(
				'id'                => 100,
				'sku'               => 'SHOE-1',
				'name'              => 'Derby Leather Shoe',
				'type'              => 'variable',
				'price'             => '55.00',
				'short_description' => 'Soft-sole leather derby with a 1 inch heel.',
				'rating'            => 4.6,
				'review_count'      => 37,
				'children'          => array( 101, 102, 103, 104 ),
				'attrs'             => array(
					'pa_size'     => array( 'values' => array( '9', '10' ), 'variation' => true ),
					'width'       => array( 'values' => array( 'Regular', 'Wide' ), 'variation' => true ),
					'pa_color'    => array( 'values' => array( 'Black', 'Brown' ), 'variation' => true ),
					'material'    => array( 'values' => array( 'Leather' ) ),
					'heel-height' => array( 'values' => array( '1 inch' ) ),
				),
			)
		);
		$v = function ( $id, $sku, $size, $width, $color, $price, $in_stock = true ) {
			return new WC_Product(
				array(
					'id'             => $id,
					'sku'            => $sku,
					'name'           => 'Derby Leather Shoe',
					'type'           => 'variation',
					'parent_id'      => 100,
					'price'          => $price,
					'in_stock'       => $in_stock,
					'stock_quantity' => $in_stock ? 4 : 0,
					'attrs'          => array( 'pa_size' => $size, 'width' => $width, 'pa_color' => $color ),
				)
			);
		};
		$sneaker = new WC_Product(
			array(
				'id'    => 200,
				'sku'   => 'SNEAK-1',
				'name'  => 'Canvas Sneaker',
				'type'  => 'simple',
				'price' => '40.00',
				'attrs' => array( 'material' => array( 'values' => array( 'Canvas' ) ) ),
			)
		);

		PayAgents_Test_State::$products = array(
			100 => $shoe,
			101 => $v( 101, 'SHOE-1-9-W-BLK', '9', 'Wide', 'black', '55.00' ),
			102 => $v( 102, '', '9', 'Regular', 'black', '55.00' ), // no own SKU -> SHOE-1:102
			103 => $v( 103, 'SHOE-1-10-W-BRN', '10', 'Wide', 'brown', '58.00', false ),
			104 => $v( 104, 'SHOE-1-9-W-BRN', '9', 'Wide', 'brown', '65.00' ),
			200 => $sneaker,
		);
		PayAgents_Test_State::$products_by_sku = array(
			'SHOE-1'          => 100,
			'SHOE-1-9-W-BLK'  => 101,
			'SHOE-1-10-W-BRN' => 103,
			'SHOE-1-9-W-BRN'  => 104,
			'SNEAK-1'         => 200,
		);
		PayAgents_Test_State::$term_names = array(
			'pa_color' => array( 'black' => 'Black', 'brown' => 'Brown' ),
			'pa_size'  => array( '9' => '9', '10' => '10' ),
		);
		PayAgents_Test_State::$terms = array(
			100 => array( 'product_cat' => array( 'Shoes' ), 'product_brand' => array( 'Acme' ) ),
		);
		PayAgents_Test_State::$shipping_rates = array(
			'flat_rate:1' => new WC_Shipping_Rate( 'flat_rate:1', 'flat_rate', 'Standard', '5.00' ),
		);
	}

	private function find_item( $items, $sku ) {
		foreach ( $items as $item ) {
			if ( $item['sku'] === $sku ) {
				return $item;
			}
		}
		return null;
	}

	public function test_variable_product_is_serialized_with_attributes_brand_rating_and_price_range() {
		$data = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, array() );

		$this->assertSame( 'variable', $data['type'] );
		$this->assertSame( 'Acme', $data['brand'] );
		$this->assertSame( array( 'Shoes' ), $data['categories'] );
		$this->assertSame( array( 'Leather' ), ( (array) $data['attributes'] )['Material'] );
		$this->assertSame( array( '1 inch' ), ( (array) $data['attributes'] )['Heel Height'] );
		$this->assertSame( array( 'average' => 4.6, 'count' => 37 ), $data['rating'] );
		$this->assertSame( array( 'min_minor' => 5500, 'max_minor' => 6500 ), $data['price_range'] );
		$this->assertSame( 4, $data['variation_count'] );

		$blk = $this->find_item( $data['matching_variations'], 'SHOE-1-9-W-BLK' );
		$this->assertSame( array( 'Size' => '9', 'Width' => 'Wide', 'Color' => 'Black' ), $blk['attributes'] );
		$this->assertSame( 5500, $blk['price_minor'] );
		$this->assertNotNull( $this->find_item( $data['matching_variations'], 'SHOE-1:102' ), 'variation without own SKU gets parent:id' );
	}

	public function test_shoe_query_size_9_wide_black_50_to_60_in_stock() {
		$filters = PayAgents_Catalog::parse_filters(
			array( 'attr_size' => '9', 'attr_width' => 'WIDE', 'attr_color' => 'black', 'min_price' => '50', 'max_price' => '60', 'in_stock' => 'true' )
		);
		$result = PayAgents_REST_Products::query_agent_products( array( 'filters' => $filters ) );

		$this->assertCount( 1, $result['items'], 'canvas sneaker has no size/width/color -> excluded' );
		$shoe = $result['items'][0];
		$this->assertSame( 'SHOE-1', $shoe['sku'] );
		$this->assertCount( 1, $shoe['matching_variations'] );
		$this->assertSame( 'SHOE-1-9-W-BLK', $shoe['matching_variations'][0]['sku'] );
		$this->assertSame( 1, $result['total'] );
		$this->assertFalse( $result['scan_truncated'] );
	}

	public function test_filters_exclude_out_of_stock_and_out_of_budget_options() {
		$brown_wide = PayAgents_Catalog::parse_filters( array( 'attr_color' => 'brown', 'attr_width' => 'wide', 'in_stock' => '1' ) );
		$data       = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $brown_wide );
		$this->assertSame( array( 'SHOE-1-9-W-BRN' ), array_column( $data['matching_variations'], 'sku' ), 'size 10 brown is out of stock' );

		$cheap = PayAgents_Catalog::parse_filters( array( 'attr_color' => 'brown', 'max_price' => '60', 'in_stock' => '1' ) );
		$this->assertNull( PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $cheap ), 'only in-stock brown is $65' );

		$budget = PayAgents_Catalog::parse_filters( array( 'min_price' => '30', 'max_price' => '45' ) );
		$result = PayAgents_REST_Products::query_agent_products( array( 'filters' => $budget ) );
		$this->assertSame( array( 'SNEAK-1' ), array_column( $result['items'], 'sku' ) );
	}

	public function test_attribute_filters_accept_pa_slugs_and_attributes_map() {
		$by_slug = PayAgents_Catalog::parse_filters( array( 'attr_pa_size' => '9', 'attr_pa_color' => 'Black', 'attr_width' => 'regular' ) );
		$data    = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $by_slug );
		$this->assertSame( array( 'SHOE-1:102' ), array_column( $data['matching_variations'], 'sku' ) );

		// Product-level attributes (Material, Heel height) combine with variation ones (Size, Width, Color).
		$by_map = PayAgents_Catalog::parse_filters( array( 'attributes' => array( 'Size' => '9', 'Heel Height' => '1 inch' ) ) );
		$data   = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $by_map );
		$this->assertSame( array( 'SHOE-1-9-W-BLK', 'SHOE-1:102', 'SHOE-1-9-W-BRN' ), array_column( $data['matching_variations'], 'sku' ) );

		$shoe_query = PayAgents_Catalog::parse_filters( array( 'attr_size' => '9', 'attr_width' => 'wide', 'attr_color' => 'black', 'attr_material' => 'leather', 'max_price' => '60' ) );
		$data       = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $shoe_query );
		$this->assertSame( array( 'SHOE-1-9-W-BLK' ), array_column( $data['matching_variations'], 'sku' ) );

		$wrong_material = PayAgents_Catalog::parse_filters( array( 'attr_size' => '9', 'attr_material' => 'suede' ) );
		$this->assertNull( PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100], false, $wrong_material ) );
	}

	public function test_resolve_accepts_product_level_attributes_alongside_options() {
		$r = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '9', 'Width' => 'Wide', 'Color' => 'Black', 'Material' => 'Leather' ) );
		$this->assertSame( 101, $r['product']->get_id() );
		$this->assertSame( 'variation_not_found', PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '9', 'Width' => 'Wide', 'Color' => 'Black', 'Material' => 'Suede' ) )->get_error_code() );
	}

	public function test_products_without_skus_are_orderable_by_listed_id() {
		PayAgents_Test_State::$products[300] = new WC_Product(
			array( 'id' => 300, 'sku' => '', 'name' => 'Plain Tee', 'type' => 'variable', 'price' => '20.00', 'children' => array( 301 ),
				'attrs' => array( 'pa_size' => array( 'values' => array( 'M' ), 'variation' => true ) ) )
		);
		PayAgents_Test_State::$products[301] = new WC_Product(
			array( 'id' => 301, 'sku' => '', 'name' => 'Plain Tee', 'type' => 'variation', 'parent_id' => 300, 'price' => '20.00', 'attrs' => array( 'pa_size' => 'M' ) )
		);
		PayAgents_Test_State::$products[400] = new WC_Product( array( 'id' => 400, 'sku' => '', 'name' => 'Mug', 'type' => 'simple', 'price' => '9.00' ) );

		$listed = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[300] );
		$this->assertSame( '300', $listed['sku'] );
		$this->assertSame( '300:301', $listed['matching_variations'][0]['sku'] );

		$this->assertSame( 301, PayAgents_Catalog::resolve_purchasable( '300:301' )['product']->get_id() );
		$this->assertSame( 301, PayAgents_Catalog::resolve_purchasable( '300', array( 'Size' => 'M' ) )['product']->get_id() );
		$this->assertSame( 400, PayAgents_Catalog::resolve_purchasable( '400' )['product']->get_id() );
	}

	public function test_concrete_option_beats_any_option_and_any_values_must_be_chosen() {
		$shoe                = PayAgents_Test_State::$products[100];
		PayAgents_Test_State::$products[105] = new WC_Product(
			array( 'id' => 105, 'sku' => 'SHOE-1-10-ANYW-BLK', 'name' => 'Derby Leather Shoe', 'type' => 'variation', 'parent_id' => 100,
				'price' => '57.00', 'attrs' => array( 'pa_size' => '10', 'width' => '', 'pa_color' => 'black' ) )
		);
		PayAgents_Test_State::$products[106] = new WC_Product(
			array( 'id' => 106, 'sku' => 'SHOE-1-9-ANYW-BLK', 'name' => 'Derby Leather Shoe', 'type' => 'variation', 'parent_id' => 100,
				'price' => '50.00', 'attrs' => array( 'pa_size' => '9', 'width' => '', 'pa_color' => 'black' ) )
		);
		PayAgents_Test_State::$products_by_sku['SHOE-1-10-ANYW-BLK'] = 105;
		PayAgents_Test_State::$products_by_sku['SHOE-1-9-ANYW-BLK']  = 106;
		$children   = $shoe->get_children();
		$children[] = 105;
		$children[] = 106;
		$shoe->set_children( $children );

		// 9 / Wide / Black matches both 101 (exact) and 106 (Any width): the exact one wins.
		$exact = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '9', 'Width' => 'Wide', 'Color' => 'Black' ) );
		$this->assertSame( 101, $exact['product']->get_id() );

		// Only the "Any width" option fits size 10 black, but width still has to be chosen.
		$needs_width = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '10', 'Color' => 'Black' ) );
		$this->assertSame( 'variation_ambiguous', $needs_width->get_error_code() );
		$this->assertStringContainsString( 'width', strtolower( $needs_width->get_error_message() ) );

		$chosen = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '10', 'Width' => 'Narrow', 'Color' => 'Black' ) );
		$this->assertSame( 105, $chosen['product']->get_id() );
	}

	public function test_resolve_variation_by_sku_parent_id_and_attributes() {
		$by_sku = PayAgents_Catalog::resolve_purchasable( 'SHOE-1-9-W-BLK' );
		$this->assertSame( 101, $by_sku['product']->get_id() );
		$this->assertSame( 100, $by_sku['parent']->get_id() );

		$by_id = PayAgents_Catalog::resolve_purchasable( 'SHOE-1:102' );
		$this->assertSame( 102, $by_id['product']->get_id() );

		$by_attrs = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'size' => '9', 'WIDTH' => 'wide', 'pa_color' => 'BLACK' ) );
		$this->assertSame( 101, $by_attrs['product']->get_id() );

		$simple = PayAgents_Catalog::resolve_purchasable( 'SNEAK-1' );
		$this->assertSame( 200, $simple['product']->get_id() );
		$this->assertNull( $simple['parent'] );
	}

	public function test_resolve_errors_return_pickable_options() {
		$required = PayAgents_Catalog::resolve_purchasable( 'SHOE-1' );
		$this->assertSame( 'variation_required', $required->get_error_code() );
		$this->assertCount( 4, $required->get_error_data()['options'] );

		$ambiguous = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '9' ) );
		$this->assertSame( 'variation_ambiguous', $ambiguous->get_error_code() );
		$this->assertStringContainsString( 'width', strtolower( $ambiguous->get_error_message() ) );

		$none = PayAgents_Catalog::resolve_purchasable( 'SHOE-1', array( 'Size' => '12', 'Width' => 'Wide', 'Color' => 'Black' ) );
		$this->assertSame( 'variation_not_found', $none->get_error_code() );

		$this->assertSame( 'unknown_variation', PayAgents_Catalog::resolve_purchasable( 'SHOE-1:999' )->get_error_code() );
		$this->assertSame( 'unknown_sku', PayAgents_Catalog::resolve_purchasable( 'NOPE' )->get_error_code() );
	}

	public function test_checkout_buys_the_variation_from_parent_sku_and_attributes() {
		PayAgents_Test_State::$remote_post_handler = function ( $url, $args ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'charge_id'  => 'chg-shoe',
						'expires_at' => gmdate( 'c', time() + 900 ),
						'advertise'  => array( 'status' => 402, 'headers' => array(), 'body' => array( 'charge_id' => 'chg-shoe' ) ),
					)
				),
			);
		};
		$body = array(
			'items'            => array( array( 'sku' => 'SHOE-1', 'qty' => 1, 'attributes' => array( 'Size' => '9', 'Width' => 'Wide', 'Color' => 'Black' ) ) ),
			'email'            => 'buyer@example.com',
			'shipping_address' => array( 'name' => 'Ada Lovelace', 'line1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'postcode' => '73301', 'country' => 'US' ),
		);

		$res = ( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $body ) );
		$this->assertSame( 402, $res->get_status() );

		$order = end( PayAgents_Test_State::$orders );
		$this->assertSame( 101, $order->items[0]['product']->get_id(), 'the variation, not the parent, is on the order' );
		$this->assertSame( array( 'attribute_pa_size' => '9', 'attribute_width' => 'Wide', 'attribute_pa_color' => 'black' ), $order->items[0]['args']['variation'] );
		$this->assertSame( array( 100, 1, 101, array( 'attribute_pa_size' => '9', 'attribute_width' => 'Wide', 'attribute_pa_color' => 'black' ) ), PayAgents_Test_State::$wc_runtime['added'][0] );
	}

	public function test_checkout_variation_errors_include_options() {
		$body = array(
			'items'            => array( array( 'sku' => 'SHOE-1', 'qty' => 1, 'attributes' => array( 'Size' => '9' ) ) ),
			'email'            => 'buyer@example.com',
			'shipping_address' => array( 'name' => 'Ada', 'line1' => '1 Main St', 'city' => 'Austin', 'postcode' => '73301', 'country' => 'US' ),
		);
		$res = ( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $body ) );

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'variation_ambiguous', $res->get_data()['error'] );
		$this->assertNotEmpty( $res->get_data()['options'] );
	}

	public function test_out_of_stock_variation_is_refused_at_checkout() {
		$body = array(
			'items'            => array( array( 'sku' => 'SHOE-1-10-W-BRN', 'qty' => 1 ) ),
			'email'            => 'buyer@example.com',
			'shipping_address' => array( 'name' => 'Ada', 'line1' => '1 Main St', 'city' => 'Austin', 'postcode' => '73301', 'country' => 'US' ),
		);
		$res = ( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $body ) );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'out_of_stock', $res->get_data()['error'] );
	}

	public function test_any_value_variation_takes_the_requested_value() {
		PayAgents_Test_State::$products[102]->attrs['width'] = ''; // "Any Width" variation
		PayAgents_Test_State::$remote_post_handler = function () {
			return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'charge_id' => 'c', 'advertise' => array( 'headers' => array(), 'body' => array() ) ) ) );
		};
		$body = array(
			'items'            => array( array( 'sku' => 'SHOE-1:102', 'qty' => 1, 'attributes' => array( 'Width' => 'Extra Wide' ) ) ),
			'email'            => 'buyer@example.com',
			'shipping_address' => array( 'name' => 'Ada', 'line1' => '1 Main St', 'city' => 'Austin', 'postcode' => '73301', 'country' => 'US' ),
		);
		( new PayAgents_REST_Checkout() )->handle_checkout( new WP_REST_Request( $body ) );

		$order = end( PayAgents_Test_State::$orders );
		$this->assertSame( 'Extra Wide', $order->items[0]['args']['variation']['attribute_width'] );
	}

	public function test_product_detail_by_variation_sku_returns_parent_with_store_policies() {
		update_option( 'woocommerce_refund_returns_page_id', 77 );
		$req = new WP_REST_Request();
		$req->set_param( 'sku', 'SHOE-1-9-W-BLK' );
		$res  = ( new PayAgents_REST_Products() )->get_product( $req );
		$data = $res->get_data();

		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'SHOE-1', $data['sku'] );
		$this->assertCount( 4, $data['matching_variations'] );
		$this->assertSame( 'https://shop.test/product/77', $data['store']['policies']['returns'] );
		$this->assertSame( 'USD', $data['store']['currency'] );
	}

	public function test_llms_lists_options_price_range_and_how_to_filter() {
		$section = ( new PayAgents_Discovery() )->build_llms_section();

		$this->assertStringContainsString( '[SHOE-1] Derby Leather Shoe by Acme — 55.00–65.00 USD', $section );
		$this->assertStringContainsString( 'Size: 9/10', $section );
		$this->assertStringContainsString( 'attr_size=9', $section );
		$this->assertStringContainsString( '"attributes":{"Size":"9","Width":"Wide","Color":"Black"}', $section );
	}

	public function test_buy_action_for_variable_product_explains_attributes() {
		$action = PayAgents_Discovery::build_buy_action( PayAgents_Test_State::$products[100] );
		$this->assertStringContainsString( '"attributes"', $action['description'] );
		$this->assertSame( 'SHOE-1', $action['object']['sku'] );
	}

	public function test_minor_unit_round_trip() {
		$this->assertSame( '55.00', PayAgents_Helpers::from_minor_units( 5500, 'USD' ) );
		$this->assertSame( '0.05', PayAgents_Helpers::from_minor_units( 5, 'USD' ) );
		$this->assertSame( '500', PayAgents_Helpers::from_minor_units( 500, 'JPY' ) );
		$this->assertSame( 5500, PayAgents_Helpers::to_minor_units( PayAgents_Helpers::from_minor_units( 5500, 'USD' ), 'USD' ) );
	}

	public function test_search_matches_words_across_name_category_brand_and_options() {
		// "shoes" (plural) + colour option + material: the derby matches every word, the sneaker none.
		$res = PayAgents_REST_Products::query_agent_products( array( 'search' => 'Black leather shoes' ) );
		$this->assertSame( array( 'SHOE-1' ), array_column( $res['items'], 'sku' ) );
		$this->assertArrayNotHasKey( 'partial_match', $res );
		$this->assertArrayNotHasKey( '_score', $res['items'][0] );

		// Brand only lives in a taxonomy term, not in the product text.
		$this->assertSame( array( 'SHOE-1' ), array_column( PayAgents_REST_Products::query_agent_products( array( 'search' => 'acme' ) )['items'], 'sku' ) );

		// Option values on variations count too ("wide" is only a Width value).
		$this->assertSame( array( 'SHOE-1' ), array_column( PayAgents_REST_Products::query_agent_products( array( 'search' => 'wide shoe' ) )['items'], 'sku' ) );

		// Search combines with filters.
		$res = PayAgents_REST_Products::query_agent_products( array( 'search' => 'leather shoe', 'filters' => PayAgents_Catalog::parse_filters( array( 'attr_size' => '9', 'attr_width' => 'wide', 'attr_color' => 'black' ) ) ) );
		$this->assertSame( array( 'SHOE-1-9-W-BLK' ), array_column( $res['items'][0]['matching_variations'], 'sku' ) );

		// Nothing matches every word: closest products, flagged.
		$res = PayAgents_REST_Products::query_agent_products( array( 'search' => 'canvas sandal' ) );
		$this->assertSame( array( 'SNEAK-1' ), array_column( $res['items'], 'sku' ) );
		$this->assertTrue( $res['partial_match'] );

		$this->assertSame( 0, PayAgents_REST_Products::query_agent_products( array( 'search' => 'umbrella' ) )['total'] );
	}

	public function test_search_words_are_normalized() {
		$this->assertSame( array( 'black', 'leather', 'shoe', 'size', '9' ), PayAgents_Catalog::search_words( 'Black leather shoes, size 9' ) );
		$this->assertSame( array( 'watch', 'automatic' ), PayAgents_Catalog::search_words( 'watches with an automatic' ) );
		$this->assertSame( 'dress', PayAgents_Catalog::stem( 'dresses' ) );
		$this->assertSame( 'glass', PayAgents_Catalog::stem( 'glass' ) );
	}

	public function test_custom_attribute_values_and_entities_are_clean() {
		PayAgents_Test_State::$terms[100]['product_brand'] = array( 'Ashford &amp; Lane' );
		PayAgents_Test_State::$terms[100]['product_cat']   = array( 'Shoes &amp; Boots' );
		PayAgents_Test_State::$products[100]->attrs['includes'] = array( 'values' => array( 'Cream, wax and cloth' ) );
		PayAgents_Test_State::$products[100]->attrs['pa_size']  = array( 'values' => array( '10', '11', '7', '9' ), 'variation' => true );

		$data  = PayAgents_Catalog::serialize( PayAgents_Test_State::$products[100] );
		$attrs = (array) $data['attributes'];
		$this->assertSame( 'Ashford & Lane', $data['brand'] );
		$this->assertSame( array( 'Shoes & Boots' ), $data['categories'] );
		$this->assertSame( array( 'Regular', 'Wide' ), $attrs['Width'], 'custom values are " | " separated in WooCommerce' );
		$this->assertSame( array( 'Cream, wax and cloth' ), $attrs['Includes'], 'commas inside a custom value are kept' );
		$this->assertSame( array( '7', '9', '10', '11' ), $attrs['Size'] );
	}

	public function test_footer_note_describes_a_catalog_and_links_the_product_data_on_product_pages() {
		update_option( 'payagents_agent_note_placement', 'footer' );
		$disc = new PayAgents_Discovery();

		$home = $disc->build_agent_notice_html( 'footer' );
		$this->assertStringContainsString( 'Store catalog for AI assistants', $home );
		$this->assertStringNotContainsString( 'Instructions', $home, 'imperative wording reads as a prompt injection to assistants' );
		$this->assertStringNotContainsString( 'This item:', $home );

		PayAgents_Test_State::$flags['is_product'] = true;
		PayAgents_Test_State::$flags['queried_id'] = 100;
		$page = $disc->build_agent_notice_html( 'footer' );
		$this->assertStringContainsString( 'This item: <a href="https://shop.test/wp-json/payagents/v1/products/SHOE-1">', $page );
		foreach ( array( 'L402', 'x402', 'crypto', 'PayAgents' ) as $jargon ) {
			$this->assertStringNotContainsString( $jargon, $page );
		}
	}

	public function test_variable_product_schema_lists_every_option_with_its_price() {
		$schema = PayAgents_Discovery::variant_schema( PayAgents_Test_State::$products[100] );
		$this->assertSame( 'ProductGroup', $schema['@type'] );
		$this->assertSame( 'SHOE-1', $schema['productGroupID'] );
		$this->assertSame( array( 'https://schema.org/size', 'Width', 'https://schema.org/color' ), $schema['variesBy'] );
		$this->assertCount( 4, $schema['hasVariant'] );

		$first = $schema['hasVariant'][0];
		$this->assertSame( 'SHOE-1-9-W-BLK', $first['sku'] );
		$this->assertSame( '9', $first['size'] );
		$this->assertSame( 'Black', $first['color'] );
		$this->assertSame( array( array( '@type' => 'PropertyValue', 'name' => 'Width', 'value' => 'Wide' ) ), $first['additionalProperty'] );
		$this->assertSame( '55.00', $first['offers']['price'] );
		$this->assertSame( 'https://schema.org/OutOfStock', $schema['hasVariant'][2]['offers']['availability'] );
		$this->assertSame( 'AggregateOffer', $schema['offers']['@type'] );
	}

	public function test_woocommerce_product_markup_gets_variants() {
		$disc   = new PayAgents_Discovery();
		$markup = $disc->filter_wc_structured_data_product(
			array( '@type' => 'Product', 'name' => 'Derby Leather Shoe', 'offers' => array( array( '@type' => 'AggregateOffer', 'lowPrice' => '55.00' ) ) ),
			PayAgents_Test_State::$products[100]
		);
		$this->assertSame( 'ProductGroup', $markup['@type'] );
		$this->assertCount( 4, $markup['hasVariant'] );
		$this->assertSame( '55.00', $markup['offers'][0]['lowPrice'], 'WooCommerce offers kept' );

		$simple = $disc->filter_wc_structured_data_product( array( '@type' => 'Product' ), PayAgents_Test_State::$products[200] );
		$this->assertSame( 'Product', $simple['@type'] );
		$this->assertArrayNotHasKey( 'hasVariant', $simple );
	}

	public function test_variant_schema_skips_any_values_and_reaches_third_party_schema() {
		PayAgents_Test_State::$products[105] = new WC_Product(
			array( 'id' => 105, 'sku' => 'SHOE-1-ANYW', 'name' => 'Derby Leather Shoe', 'type' => 'variation', 'parent_id' => 100, 'price' => '57.00', 'attrs' => array( 'pa_size' => '10', 'width' => '', 'pa_color' => 'black' ) )
		);
		$shoe       = PayAgents_Test_State::$products[100];
		$children   = $shoe->get_children();
		$children[] = 105;
		$shoe->set_children( $children );

		$variants = PayAgents_Discovery::variant_schema( $shoe )['hasVariant'];
		$any      = end( $variants );
		$this->assertSame( '10', $any['size'] );
		$this->assertArrayNotHasKey( 'additionalProperty', $any, '"Any width" states no width' );

		PayAgents_Test_State::$flags['is_product'] = true;
		PayAgents_Test_State::$flags['queried_id'] = 100;
		$yoast = ( new PayAgents_Discovery() )->filter_third_party_product_schema( array( '@type' => 'Product', 'name' => 'Derby' ) );
		$this->assertSame( 'ProductGroup', $yoast['@type'] );
		$this->assertCount( 5, $yoast['hasVariant'] );
	}

	public function test_search_matches_parent_categories_of_a_subcategory() {
		// Real store layout: the product sits in "Shoes > Men > Formal" and never says "shoe".
		PayAgents_Test_State::$cat_parents = array( 'Formal' => 'Men', 'Men' => 'Shoes' );
		PayAgents_Test_State::$products[500] = new WC_Product(
			array(
				'id'    => 500,
				'sku'   => 'FW-DERBY',
				'name'  => 'Ashford Leather Derby',
				'price' => '6.00',
				'attrs' => array(
					'pa_color' => array( 'values' => array( 'Black', 'Dark Brown' ) ),
					'material' => array( 'values' => array( 'Leather' ) ),
				),
			)
		);
		PayAgents_Test_State::$products_by_sku['FW-DERBY'] = 500;
		PayAgents_Test_State::$terms[500]                  = array( 'product_cat' => array( 'Formal' ) );

		$this->assertSame( array( 'Formal', 'Men', 'Shoes' ), PayAgents_Catalog::category_path_names( 500 ) );

		$res = PayAgents_REST_Products::query_agent_products( array( 'search' => 'black leather shoe' ) );
		$this->assertContains( 'FW-DERBY', array_column( $res['items'], 'sku' ) );
		$this->assertArrayNotHasKey( 'partial_match', $res, 'every word matched via the category path' );

		// Serialized categories still list only the product's own category.
		$this->assertSame( array( 'Formal' ), PayAgents_Catalog::serialize( PayAgents_Test_State::$products[500] )['categories'] );
	}

	public function test_block_themes_get_woocommerce_product_schema_generated() {
		$sd                                         = new PayAgents_Test_Structured_Data();
		$GLOBALS['payagents_test_wc']->structured_data = $sd;
		PayAgents_Test_State::$flags['is_product']   = true;
		PayAgents_Test_State::$flags['queried_id']   = 100;
		$disc                                       = new PayAgents_Discovery();

		// An SEO plugin unhooked WooCommerce's output: generating would be wasted work.
		$disc->ensure_wc_product_schema();
		$this->assertSame( array(), $sd->generated );

		// WooCommerce prints structured data on wp_footer (the normal case).
		PayAgents_Test_State::$actions['wp_footer'] = true;

		// Block theme: WooCommerce built nothing, so we ask it to.
		$disc->ensure_wc_product_schema();
		$this->assertSame( array( 100 ), $sd->generated );

		// Classic theme (or second call): data already there, nothing generated twice.
		$disc->ensure_wc_product_schema();
		$this->assertSame( array( 100 ), $sd->generated );

		// Not a product page: nothing.
		$sd2                                         = new PayAgents_Test_Structured_Data();
		$GLOBALS['payagents_test_wc']->structured_data = $sd2;
		PayAgents_Test_State::$flags['is_product']   = false;
		$disc->ensure_wc_product_schema();
		$this->assertSame( array(), $sd2->generated );
	}

	public function test_category_children_are_expanded_but_other_taxonomies_are_not() {
		PayAgents_Test_State::$cat_parents = array( 'Formal' => 'Men', 'Men' => 'Shoes' );
		PayAgents_Test_State::$terms[600] = array( 'product_cat' => array( 'Formal' ) );
		PayAgents_Test_State::$terms[601] = array( 'product_tag' => array( 'shoe-care' ) );

		$ids = PayAgents_Catalog::search_candidate_ids( array( 'shoe' ), 50 );
		$this->assertContains( 600, $ids, 'found through Shoes > Men > Formal via get_term_children()' );
		$this->assertContains( 601, $ids, 'tag matched directly' );
		$this->assertSame( array(), get_term_children( payagents_test_term_id( 'shoe-care' ), 'product_tag' ) );
	}

	public function test_woocommerce_is_allowed_to_print_product_group_markup() {
		$disc = new PayAgents_Discovery();
		// Product pages: WooCommerce's list gains "productgroup" (it lower-cases @type to match).
		$this->assertSame( array( 'product', 'review', 'breadcrumblist', 'order', 'productgroup' ), $disc->allow_product_group_type( array( 'product', 'review', 'breadcrumblist', 'order' ) ) );
		// Pages without products: unchanged.
		$this->assertSame( array( 'breadcrumblist', 'order' ), $disc->allow_product_group_type( array( 'breadcrumblist', 'order' ) ) );
		// Idempotent.
		$this->assertSame( array( 'product', 'productgroup' ), $disc->allow_product_group_type( array( 'product', 'productgroup' ) ) );
		// The variable product markup we produce is indeed a ProductGroup.
		$markup = $disc->filter_wc_structured_data_product( array( '@type' => 'Product', 'name' => 'Derby' ), PayAgents_Test_State::$products[100] );
		$this->assertSame( 'productgroup', strtolower( $markup['@type'] ) );
	}
}
