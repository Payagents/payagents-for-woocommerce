<?php
/**
 * PHPUnit bootstrap with lightweight WordPress & WooCommerce test doubles.
 */

define( 'ABSPATH', __DIR__ . '/../' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
define( 'PAYAGENTS_WC_VERSION', '1.0.0' );
define( 'PAYAGENTS_WC_PLUGIN_FILE', __DIR__ . '/../payagents-for-woocommerce.php' );
define( 'PAYAGENTS_WC_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'PAYAGENTS_WC_PLUGIN_URL', 'https://example.test/wp-content/plugins/payagents-for-woocommerce/' );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

/**
 * In-memory WP/WC test store reset before every test.
 */
class PayAgents_Test_State {
	public static $options = array();
	public static $transients = array();
	public static $orders = array();
	public static $next_order_id = 100;
	public static $products = array();
	public static $products_by_sku = array();
	public static $shipping_rates = array();
	public static $remote_post_handler = null;
	public static $remote_get_handler = null;
	public static $logs = array();
	public static $stock_reserved = array();
	public static $stock_released = array();
	public static $actions = array();
	public static $filters = array();
	public static $flags = array();
	public static $wc_runtime = array();
	public static $terms = array();
	public static $cat_parents = array();
	public static $term_names = array();

	public static function reset() {
		self::$options             = array();
		self::$transients          = array();
		self::$orders              = array();
		self::$next_order_id       = 100;
		self::$products            = array();
		self::$products_by_sku     = array();
		self::$shipping_rates      = array();
		self::$remote_post_handler = null;
		self::$remote_get_handler  = null;
		self::$logs                = array();
		self::$stock_reserved      = array();
		self::$stock_released      = array();
		self::$actions             = array();
		self::$filters             = array();
		self::$flags               = array();
		self::$terms               = array();
		self::$cat_parents         = array();
		self::$term_names          = array();
		self::$wc_runtime          = array( 'loaded' => 0, 'location' => null, 'added' => array(), 'emptied' => 0, 'notices_cleared' => 0, 'shipping_throws' => false );
		if ( isset( $GLOBALS['payagents_test_wc'] ) ) {
			$GLOBALS['payagents_test_wc']->structured_data = null;
			$GLOBALS['payagents_test_wc']->session  = null;
			$GLOBALS['payagents_test_wc']->customer = null;
			$GLOBALS['payagents_test_wc']->cart     = null;
		}
		$GLOBALS['wpdb']           = null;
	}
}

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
}

class WP_REST_Request {
	private $headers = array();
	private $json = null;
	private $raw_body = '';
	private $params = array();
	public function __construct( $json = null, $headers = array(), $raw_body = '' ) {
		$this->json     = $json;
		$this->headers  = $headers;
		$this->raw_body = null !== $raw_body && '' !== $raw_body ? $raw_body : ( null !== $json ? json_encode( $json ) : '' );
	}
	public $method = 'POST';
	public function get_method() { return $this->method; }
	public function get_params() { return $this->params; }
	public function set_param( $k, $v ) { $this->params[ $k ] = $v; }
	public function get_param( $k ) { return isset( $this->params[ $k ] ) ? $this->params[ $k ] : null; }
	public function get_json_params() { return $this->json; }
	public function get_headers() { return $this->headers; }
	public function get_header( $name ) {
		$lower = strtolower( $name );
		foreach ( $this->headers as $k => $v ) {
			if ( strtolower( $k ) === $lower ) {
				return is_array( $v ) ? (string) reset( $v ) : (string) $v;
			}
		}
		return '';
	}
	public function get_body() { return $this->raw_body; }
}

class WP_REST_Response {
	public $data;
	public $status;
	public $headers = array();
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( $key, $value ) {
		$this->headers[ $key ] = $value;
	}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
	public function get_headers() { return $this->headers; }
}

class WC_Product {
	public $id;
	public $sku;
	public $name;
	public $type = 'simple';
	public $status = 'publish';
	public $price = '10.00';
	public $short_description = 'Short desc';
	public $description = 'Full description';
	public $in_stock = true;
	public $managing_stock = true;
	public $stock_quantity = 5;
	public $needs_shipping = true;
	public $weight = '0.5';
	public $gtin = '0123456789012';
	public $sold_individually = false;
	public $regular_price = null;
	public $on_sale = false;
	public $rating = 0;
	public $review_count = 0;
	public $parent_id = 0;
	public $children = array();
	/** Simple/variable: slug => array( 'values' => [..], 'variation' => bool, 'visible' => bool ). Variation: slug => value. */
	public $attrs = array();
	public function __construct( $props = array() ) {
		foreach ( $props as $k => $v ) { $this->$k = $v; }
	}
	public function get_id() { return $this->id; }
	public function is_sold_individually() { return $this->sold_individually; }
	public function get_sku() { return $this->sku; }
	public function get_name() { return $this->name; }
	public function get_status() { return $this->status; }
	public function is_type( $t ) { return $this->type === $t; }
	public function get_price() { return $this->price; }
	public function get_short_description() { return $this->short_description; }
	public function get_description() { return $this->description; }
	public function is_purchasable() { return true; }
	public $purchase_note = '';
	public function get_purchase_note() { return $this->purchase_note; }
	public function is_in_stock() { return $this->in_stock; }
	public function managing_stock() { return $this->managing_stock; }
	public function get_stock_quantity() { return $this->stock_quantity; }
	public function has_enough_stock( $qty ) { return ! $this->managing_stock || $this->stock_quantity >= $qty; }
	public function needs_shipping() { return $this->needs_shipping; }
	public function get_weight() { return $this->weight; }
	public function get_image_id() { return 0; }
	public function get_global_unique_id() { return $this->gtin; }
	public function get_meta( $k, $single = true ) { return '_global_unique_id' === $k ? $this->gtin : ''; }
	public function get_regular_price() { return null === $this->regular_price ? $this->price : $this->regular_price; }
	public function is_on_sale() { return $this->on_sale; }
	public function get_average_rating() { return $this->rating; }
	public function get_review_count() { return $this->review_count; }
	public function get_gallery_image_ids() { return array(); }
	public function get_length() { return ''; }
	public function get_width() { return ''; }
	public function get_height() { return ''; }
	public function get_parent_id() { return $this->parent_id; }
	public function get_children() { return $this->children; }
	public function set_children( $c ) { $this->children = $c; }
	public function get_attributes() {
		if ( 'variation' === $this->type ) {
			return $this->attrs;
		}
		$out = array();
		foreach ( $this->attrs as $slug => $def ) {
			$out[ $slug ] = new PayAgents_Test_Attribute( $def );
		}
		return $out;
	}
	public function get_attribute( $slug ) {
		// Like WooCommerce: taxonomy terms joined with ", ", custom values with " | ".
		return isset( $this->attrs[ $slug ]['values'] ) ? implode( 0 === strpos( $slug, 'pa_' ) ? ', ' : ' | ', $this->attrs[ $slug ]['values'] ) : '';
	}
}

class PayAgents_Test_Attribute {
	private $def;
	public function __construct( $def ) { $this->def = $def; }
	public function get_visible() { return isset( $this->def['visible'] ) ? (bool) $this->def['visible'] : true; }
	public function get_variation() { return ! empty( $this->def['variation'] ); }
}

class WC_Shipping_Rate {
	public $id;
	public $method_id;
	public $label;
	public $cost;
	public function __construct( $id, $method_id, $label, $cost ) {
		$this->id = $id; $this->method_id = $method_id; $this->label = $label; $this->cost = $cost;
	}
	public function get_id() { return $this->id; }
	public function get_method_id() { return $this->method_id; }
	public function get_label() { return $this->label; }
	public function get_cost() { return $this->cost; }
}

class WC_Order_Item_Shipping {
	public $rate;
	public function set_shipping_rate( $rate ) { $this->rate = $rate; }
}

class PayAgents_Test_Order_Item {
	private $product;
	public function __construct( $product ) { $this->product = $product; }
	public function get_product() { return $this->product; }
}

class WC_Order {
	public $id;
	public $status = 'pending';
	public $currency = 'INR';
	public $total = '0.00';
	public $items = array();
	public $shipping_items = array();
	public $meta = array();
	public $notes = array();
	public $payment_method = '';
	public $payment_method_title = '';
	public $order_key = 'wc_order_test';
	public $deleted = false;
	public function __construct( $id ) { $this->id = $id; }
	public function get_id() { return $this->id; }
	public function get_status() { return $this->status; }
	public function get_currency() { return $this->currency; }
	public function get_total() { return $this->total; }
	public function get_order_key() { return $this->order_key; }
	public function get_payment_method_title() { return $this->payment_method_title; }
	public function set_address( $addr, $type = 'billing' ) {}
	public $billing_email = '';
	public $downloadable_items = null;
	public function set_billing_email( $email ) { $this->billing_email = $email; }
	public function get_items() {
		return array_map( function ( $it ) { return new PayAgents_Test_Order_Item( $it['product'] ); }, $this->items );
	}
	public function get_downloadable_items() {
		if ( null !== $this->downloadable_items ) {
			return $this->downloadable_items;
		}
		// Like WooCommerce: paid orders expose each downloadable product's files.
		if ( ! in_array( $this->status, array( 'processing', 'completed' ), true ) ) {
			return array();
		}
		$out = array();
		foreach ( $this->items as $it ) {
			foreach ( (array) ( $it['product']->downloads ?? array() ) as $file_id => $name ) {
				$out[] = array( 'download_name' => $name, 'product_name' => $it['product']->get_name(), 'download_url' => 'https://shop.test/?download_file=' . $it['product']->get_id() . '&order=' . $this->order_key . '&email=' . rawurlencode( $this->billing_email ) . '&key=' . $file_id, 'downloads_remaining' => '', 'access_expires' => null );
			}
		}
		return $out;
	}
	public function set_payment_method( $m ) { $this->payment_method = $m; }
	public function set_payment_method_title( $t ) { $this->payment_method_title = $t; }
	public function set_created_via( $v ) {}
	public function add_product( $product, $qty, $args = array() ) {
		$this->items[] = array( 'product' => $product, 'qty' => $qty, 'args' => $args );
		return count( $this->items );
	}
	public function add_item( $item ) { $this->shipping_items[] = $item; }
	public function calculate_totals( $taxes = true ) {
		$sum = 0.0;
		foreach ( $this->items as $it ) { $sum += (float) $it['product']->get_price() * $it['qty']; }
		foreach ( $this->shipping_items as $si ) { $sum += (float) $si->rate->get_cost(); }
		if ( $taxes ) { $sum = round( $sum * 1.18, 2 ); }
		$this->total = number_format( $sum, 2, '.', '' );
	}
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function get_meta( $k, $single = true ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function payment_complete( $tx = '' ) { $this->status = 'processing'; }
	public function update_status( $status, $note = '' ) { $this->status = $status; if ( $note ) $this->notes[] = $note; }
	public function save() { PayAgents_Test_State::$orders[ $this->id ] = $this; return $this->id; }
	public function delete( $force = false ) { $this->deleted = true; unset( PayAgents_Test_State::$orders[ $this->id ] ); }
}

class WC_Payment_Gateway {
	public $id; public $method_title; public $method_description; public $has_fields; public $supports; public $title; public $description; public $enabled; public $form_fields;
	public function init_form_fields() {}
	public function init_settings() {}
	public function get_option( $k, $default = '' ) { return $default; }
	public function process_admin_options() {}
}

class PayAgents_Test_Cart {
	public $contents = array();
	public function empty_cart( $clear_persistent = true ) { $this->contents = array(); PayAgents_Test_State::$wc_runtime['emptied']++; }
	public function add_to_cart( $product_id, $qty = 1, $variation_id = 0, $variation = array() ) {
		$this->contents[] = array( $product_id, $qty );
		PayAgents_Test_State::$wc_runtime['added'][] = $variation_id ? array( $product_id, $qty, $variation_id, $variation ) : array( $product_id, $qty );
		return 'key';
	}
	public function calculate_totals() {}
}

class PayAgents_Test_Customer {
	public function set_shipping_location( $country, $state = '', $postcode = '', $city = '' ) { PayAgents_Test_State::$wc_runtime['location'] = array( $country, $state, $postcode, $city ); }
	public function set_billing_location( $country, $state = '', $postcode = '', $city = '' ) {}
}

function wc_load_cart() {
	PayAgents_Test_State::$wc_runtime['loaded']++;
	WC()->session  = new stdClass();
	WC()->customer = new PayAgents_Test_Customer();
	WC()->cart     = new PayAgents_Test_Cart();
}
function wc_clear_notices() { PayAgents_Test_State::$wc_runtime['notices_cleared']++; }

class PayAgents_Test_Shipping {
	public function calculate_shipping( $packages ) {
		if ( ! empty( PayAgents_Test_State::$wc_runtime['shipping_throws'] ) ) {
			throw new RuntimeException( 'carrier rate API down' );
		}
		if ( empty( PayAgents_Test_State::$shipping_rates ) ) {
			return array( array( 'rates' => array() ) );
		}
		return array( array( 'rates' => PayAgents_Test_State::$shipping_rates ) );
	}
}

class PayAgents_Test_Structured_Data {
	public $data      = array();
	public $generated = array();
	public function get_data() { return $this->data; }
	public function generate_product_data( $product = null ) {
		$this->generated[] = $product->get_id();
		$this->data[]      = array( '@type' => 'Product', 'name' => $product->get_name() );
	}
}

class PayAgents_Test_WC {
	public $structured_data = null;
	// REST context: WooCommerce does not load these; checkout calls wc_load_cart() when they're null.
	public $session  = null;
	public $customer = null;
	public $cart     = null;
	public function shipping() { return new PayAgents_Test_Shipping(); }
}

$GLOBALS['payagents_test_wc'] = new PayAgents_Test_WC();
function WC() { return $GLOBALS['payagents_test_wc']; }

function __( $text, $domain = 'default' ) { return $text; }
function esc_html__( $text, $domain = 'default' ) { return $text; }
function get_option( $key, $default = false ) { return array_key_exists( $key, PayAgents_Test_State::$options ) ? PayAgents_Test_State::$options[ $key ] : $default; }
function update_option( $key, $val ) { PayAgents_Test_State::$options[ $key ] = $val; return true; }
function get_transient( $key ) { return array_key_exists( $key, PayAgents_Test_State::$transients ) ? PayAgents_Test_State::$transients[ $key ] : false; }
function delete_transient( $key ) { unset( PayAgents_Test_State::$transients[ $key ] ); return true; }
function set_transient( $key, $val, $exp = 0 ) { PayAgents_Test_State::$transients[ $key ] = $val; return true; }
function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function sanitize_email( $email ) { return filter_var( trim( (string) $email ), FILTER_SANITIZE_EMAIL ); }
function is_email( $email ) { return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function wp_unslash( $val ) { return $val; }
function absint( $val ) { return abs( (int) $val ); }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
function wp_json_encode( $data, $opts = 0 ) { return json_encode( $data, $opts ); }
function wp_strip_all_tags( $str ) { return trim( strip_tags( (string) $str ) ); }
function get_bloginfo( $k ) { return 'name' === $k ? 'Test Store' : 'Agent Test Store'; }
function get_woocommerce_currency() { return get_option( 'woocommerce_currency', 'INR' ); }
function home_url( $path = '' ) { return 'https://shop.test/' . ltrim( (string) $path, '/' ); }
function rest_url( $path = '' ) { return 'https://shop.test/wp-json/' . ltrim( $path, '/' ); }
function get_permalink( $id ) { return 'https://shop.test/product/' . $id; }
function wp_get_attachment_image_url( $id, $size = 'full' ) { return null; }
// Term ids are crc32 of the term name (see payagents_test_term_id()); categories form a tree
// through PayAgents_Test_State::$cat_parents[ child name ] = parent name.
function get_terms( $args ) {
	if ( empty( $args['name__like'] ) ) {
		return array();
	}
	$taxes = (array) $args['taxonomy'];
	$names = array();
	foreach ( PayAgents_Test_State::$terms as $pid => $by_tax ) {
		foreach ( $by_tax as $tax => $term_names ) {
			if ( in_array( $tax, $taxes, true ) ) {
				$names = array_merge( $names, (array) $term_names );
			}
		}
	}
	if ( in_array( 'product_cat', $taxes, true ) ) {
		$names = array_merge( $names, array_keys( PayAgents_Test_State::$cat_parents ), array_values( PayAgents_Test_State::$cat_parents ) );
	}
	$out = array();
	foreach ( array_unique( $names ) as $name ) {
		if ( false !== stripos( $name, $args['name__like'] ) ) {
			$out[] = payagents_test_term_id( $name );
		}
	}
	return $out;
}
function get_term_children( $term_id, $tax ) {
	if ( 'product_cat' !== $tax ) {
		return array();
	}
	$parent = payagents_test_term_name( $term_id );
	$out    = array();
	foreach ( array_keys( PayAgents_Test_State::$cat_parents ) as $child ) {
		$walk = $child;
		while ( isset( PayAgents_Test_State::$cat_parents[ $walk ] ) ) {
			$walk = PayAgents_Test_State::$cat_parents[ $walk ];
			if ( $walk === $parent ) {
				$out[] = payagents_test_term_id( $child );
				break;
			}
		}
	}
	return $out;
}
function get_objects_in_term( $term_ids, $taxonomies ) {
	$ids = array_map( 'intval', (array) $term_ids );
	$out = array();
	foreach ( PayAgents_Test_State::$terms as $pid => $by_tax ) {
		foreach ( $by_tax as $tax => $term_names ) {
			if ( ! in_array( $tax, (array) $taxonomies, true ) ) {
				continue;
			}
			foreach ( (array) $term_names as $name ) {
				if ( in_array( payagents_test_term_id( $name ), $ids, true ) ) {
					$out[] = (int) $pid;
				}
			}
		}
	}
	return array_values( array_unique( $out ) );
}
function payagents_test_term_id( $name ) { return abs( crc32( (string) $name ) ); }
function get_the_terms( $id, $tax ) {
	if ( empty( PayAgents_Test_State::$terms[ $id ][ $tax ] ) ) {
		return false;
	}
	return array_map( function ( $name ) { return (object) array( 'term_id' => payagents_test_term_id( $name ), 'name' => $name, 'slug' => strtolower( $name ) ); }, PayAgents_Test_State::$terms[ $id ][ $tax ] );
}
// Category tree for tests: PayAgents_Test_State::$cat_parents[ child name ] = parent name.
function payagents_test_term_name( $term_id ) {
	$names = array_merge( array_keys( PayAgents_Test_State::$cat_parents ), array_values( PayAgents_Test_State::$cat_parents ) );
	foreach ( PayAgents_Test_State::$terms as $by_tax ) {
		foreach ( $by_tax as $term_names ) {
			$names = array_merge( $names, (array) $term_names );
		}
	}
	foreach ( $names as $n ) {
		if ( payagents_test_term_id( $n ) === (int) $term_id ) {
			return $n;
		}
	}
	return null;
}
function get_ancestors( $term_id, $tax, $type = '' ) {
	$out  = array();
	$name = payagents_test_term_name( $term_id );
	while ( null !== $name && isset( PayAgents_Test_State::$cat_parents[ $name ] ) ) {
		$name  = PayAgents_Test_State::$cat_parents[ $name ];
		$out[] = payagents_test_term_id( $name );
	}
	return $out;
}
function get_term( $term_id, $tax = '' ) {
	$name = payagents_test_term_name( $term_id );
	return null === $name ? null : (object) array( 'term_id' => (int) $term_id, 'name' => $name );
}
function get_term_by( $field, $value, $tax ) {
	return isset( PayAgents_Test_State::$term_names[ $tax ][ $value ] ) ? (object) array( 'name' => PayAgents_Test_State::$term_names[ $tax ][ $value ] ) : false;
}
function wc_attribute_label( $slug ) {
	// Like WooCommerce without a product context: taxonomy attributes get their label, custom ones come back unchanged.
	return 0 === strpos( $slug, 'pa_' ) ? ucfirst( substr( $slug, 3 ) ) : $slug;
}
function sanitize_title( $s ) { return strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', trim( (string) $s ) ) ); }
function wp_list_pluck( $list, $field ) { return array(); }
function register_rest_route( $ns, $route, $args ) {}
function add_action( $tag, $cb, $p = 10, $a = 1 ) {}
function add_filter( $tag, $cb, $p = 10, $a = 1 ) {}
function has_action( $tag, $cb = false ) { return isset( PayAgents_Test_State::$actions[ $tag ] ); }
function apply_filters( $tag, $val ) { return isset( PayAgents_Test_State::$filters[ $tag ] ) ? call_user_func( PayAgents_Test_State::$filters[ $tag ], $val ) : $val; }
function add_rewrite_rule( $r, $q, $a = 'top' ) {}
function get_query_var( $k ) { return ''; }
function is_product() { return ! empty( PayAgents_Test_State::$flags['is_product'] ); }
function get_queried_object_id() { return isset( PayAgents_Test_State::$flags['queried_id'] ) ? (int) PayAgents_Test_State::$flags['queried_id'] : 0; }
function is_admin() { return false; }
function is_woocommerce() { return ! empty( PayAgents_Test_State::$flags['is_woocommerce'] ); }
function is_cart() { return ! empty( PayAgents_Test_State::$flags['is_cart'] ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $s, $d = 'default' ) { return esc_attr( $s ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $u ) { return (string) $u; }
function wp_kses_post( $s ) { return (string) $s; }

function wc_get_product_id_by_sku( $sku ) {
	return isset( PayAgents_Test_State::$products_by_sku[ $sku ] ) ? PayAgents_Test_State::$products_by_sku[ $sku ] : 0;
}
function wc_get_product( $id ) {
	return isset( PayAgents_Test_State::$products[ $id ] ) ? PayAgents_Test_State::$products[ $id ] : false;
}
function wc_get_products( $args ) {
	$types = isset( $args['type'] ) ? (array) $args['type'] : array( 'simple', 'variable' );
	$items = array_values(
		array_filter(
			PayAgents_Test_State::$products,
			function ( $p ) use ( $types, $args ) {
				if ( ! in_array( $p->type, $types, true ) ) {
					return false;
				}
				if ( isset( $args['include'] ) && ! in_array( $p->get_id(), (array) $args['include'], true ) ) {
					return false;
				}
				if ( isset( $args['s'] ) ) {
					$text = strtolower( $p->get_name() . ' ' . $p->get_short_description() . ' ' . $p->get_description() );
					if ( false === strpos( $text, strtolower( $args['s'] ) ) ) {
						return false;
					}
				}
				return true;
			}
		)
	);
	if ( isset( $args['return'] ) && 'ids' === $args['return'] ) {
		return array_map( function ( $p ) { return $p->get_id(); }, $items );
	}
	if ( empty( $args['paginate'] ) ) {
		return $items;
	}
	$res = new stdClass();
	$res->products = $items;
	$res->total = count( $res->products );
	$res->max_num_pages = 1;
	return $res;
}
function wc_create_order( $args = array() ) {
	$id = PayAgents_Test_State::$next_order_id++;
	$order = new WC_Order( $id );
	$order->currency = get_woocommerce_currency();
	return $order;
}
function wc_get_order( $id ) {
	return isset( PayAgents_Test_State::$orders[ $id ] ) ? PayAgents_Test_State::$orders[ $id ] : false;
}
function wc_get_orders( $args ) {
	$out = array();
	foreach ( PayAgents_Test_State::$orders as $o ) {
		if ( ! empty( $args['meta_key'] ) && $o->get_meta( $args['meta_key'] ) === $args['meta_value'] ) {
			$out[] = $o;
		}
	}
	if ( isset( $args['order'] ) && 'DESC' === strtoupper( (string) $args['order'] ) ) {
		usort(
			$out,
			function ( $a, $b ) {
				return $b->get_id() <=> $a->get_id();
			}
		);
	}
	if ( isset( $args['limit'] ) && (int) $args['limit'] > 0 ) {
		$out = array_slice( $out, 0, (int) $args['limit'] );
	}
	return $out;
}
function wc_reserve_stock_for_order( $order, $mins = 15 ) {
	PayAgents_Test_State::$stock_reserved[] = array( 'order_id' => $order->get_id(), 'minutes' => $mins );
}
function wc_release_stock_for_order( $order ) {
	PayAgents_Test_State::$stock_released[] = $order->get_id();
}
function wc_get_logger() {
	return new class {
		public function log( $level, $msg, $ctx = array() ) {
			PayAgents_Test_State::$logs[] = array( 'level' => $level, 'msg' => $msg, 'ctx' => $ctx );
		}
	};
}
function wp_remote_get( $url, $args = array() ) {
	if ( is_callable( PayAgents_Test_State::$remote_get_handler ) ) {
		return call_user_func( PayAgents_Test_State::$remote_get_handler, $url, $args );
	}
	return new WP_Error( 'no_mock', 'No wp_remote_get mock configured' );
}
function wp_remote_post( $url, $args = array() ) {
	if ( is_callable( PayAgents_Test_State::$remote_post_handler ) ) {
		return call_user_func( PayAgents_Test_State::$remote_post_handler, $url, $args );
	}
	return new WP_Error( 'no_mock', 'No wp_remote_post mock configured' );
}
function wp_remote_retrieve_response_code( $res ) { return isset( $res['response']['code'] ) ? $res['response']['code'] : 200; }
function wp_remote_retrieve_body( $res ) { return isset( $res['body'] ) ? $res['body'] : ''; }
function wp_remote_retrieve_header( $res, $header ) {
	if ( empty( $res['headers'] ) || ! is_array( $res['headers'] ) ) {
		return '';
	}
	$lower = strtolower( (string) $header );
	foreach ( $res['headers'] as $k => $v ) {
		if ( strtolower( (string) $k ) === $lower ) {
			return is_array( $v ) ? (string) reset( $v ) : (string) $v;
		}
	}
	return '';
}

require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-helpers.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-api-client.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-gateway.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-catalog.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-discovery.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-products.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-checkout.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-webhook.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'admin/class-payagents-readiness.php';
