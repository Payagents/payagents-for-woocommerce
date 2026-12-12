<?php
/**
 * Rich, agent-friendly catalog data: attributes, variations, brand, categories,
 * images, ratings, price ranges, attribute/price filtering, and resolving what
 * an agent asks for ("SHOE-1 in size 9, black") into a purchasable product.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Catalog data for agents: attributes, variations, filters and search.
 */
class PayAgents_Catalog {

	/** Max candidate products scanned when attribute/price filters are used. */
	const FILTER_SCAN_LIMIT = 300;

	/** Max images returned per product. */
	const MAX_IMAGES = 5;

	/**
	 * Product types agents can browse and buy.
	 *
	 * @return string[]
	 */
	public static function supported_types() {
		return array( 'simple', 'variable' );
	}

	/**
	 * Normalise a value for loose matching ("Black", "black", "pa_color" vs "color", "9" vs "9.0" stay distinct).
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function norm( $value ) {
		$value = strtolower( trim( (string) $value ) );
		$value = preg_replace( '/^(attribute_)?pa_/', '', $value );
		$value = preg_replace( '/[\s_]+/', '-', $value );
		return (string) $value;
	}

	/**
	 * Human label for an attribute slug (pa_size -> Size, custom 'width' -> Width).
	 *
	 * @param string $slug Attribute slug.
	 * @return string
	 */
	public static function attribute_label( $slug ) {
		if ( function_exists( 'wc_attribute_label' ) ) {
			$label = (string) wc_attribute_label( $slug );
			if ( '' !== $label && $label !== $slug ) {
				return $label;
			}
		}
		return ucwords( str_replace( array( 'pa_', '-', '_' ), array( '', ' ', ' ' ), (string) $slug ) );
	}

	/**
	 * Human label for a variation attribute value (taxonomy term slug -> term name).
	 *
	 * @param string $attr_slug Attribute slug (pa_size or custom).
	 * @param string $value     Stored value.
	 * @return string
	 */
	public static function attribute_value_label( $attr_slug, $value ) {
		$value = (string) $value;
		if ( 0 === strpos( (string) $attr_slug, 'pa_' ) && function_exists( 'get_term_by' ) ) {
			$term = get_term_by( 'slug', $value, $attr_slug );
			if ( $term && ! is_wp_error( $term ) && isset( $term->name ) ) {
				return self::plain( $term->name );
			}
		}
		return self::plain( $value );
	}

	/**
	 * Stored WordPress text as plain text ("Ashford &amp; Lane" -> "Ashford & Lane").
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function plain( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Visible product attributes as label => [values] (e.g. "Material" => ["Leather"]).
	 *
	 * @param WC_Product $product Product (simple or variable parent).
	 * @return array
	 */
	public static function product_attributes( $product ) {
		$out   = array();
		$attrs = method_exists( $product, 'get_attributes' ) ? (array) $product->get_attributes() : array();
		foreach ( $attrs as $slug => $attr ) {
			if ( is_object( $attr ) && method_exists( $attr, 'get_visible' ) && ! $attr->get_visible() && ! ( method_exists( $attr, 'get_variation' ) && $attr->get_variation() ) ) {
				continue;
			}
			// WooCommerce joins taxonomy terms with ", " and custom attribute values with " | ".
			$is_taxonomy = 0 === strpos( (string) $slug, 'pa_' );
			$raw         = (string) $product->get_attribute( $slug );
			$values      = array_values( array_filter( array_map( 'trim', explode( $is_taxonomy ? ',' : '|', $raw ) ), 'strlen' ) );
			if ( empty( $values ) ) {
				continue;
			}
			$values = array_map( array( __CLASS__, 'plain' ), $values );
			if ( count( $values ) === count( array_filter( $values, 'is_numeric' ) ) ) {
				sort( $values, SORT_NUMERIC ); // Sizes read 7, 8, 9, 10 rather than 10, 7, 8, 9.
			}
			// Custom attributes keep the merchant's own name ("Heel height"); taxonomy ones use their label.
			$label         = ( 0 !== strpos( (string) $slug, 'pa_' ) && is_object( $attr ) && method_exists( $attr, 'get_name' ) && '' !== (string) $attr->get_name() )
				? (string) $attr->get_name()
				: self::attribute_label( $slug );
			$out[ $label ] = array_values( $values );
		}
		return $out;
	}

	/**
	 * Variation attributes as label => value (e.g. "Size" => "9", "Width" => "Wide").
	 * An empty value means "any" (WooCommerce "Any Size…" variations).
	 *
	 * @param WC_Product $variation Variation.
	 * @return array
	 */
	public static function variation_attributes( $variation ) {
		$out = array();
		foreach ( (array) $variation->get_attributes() as $slug => $value ) {
			$slug                                  = preg_replace( '/^attribute_/', '', (string) $slug );
			$out[ self::attribute_label( $slug ) ] = '' === (string) $value ? '' : self::attribute_value_label( $slug, $value );
		}
		return $out;
	}

	/**
	 * Purchasable, published variations of a variable product.
	 *
	 * @param WC_Product $product Variable product.
	 * @return WC_Product[]
	 */
	public static function get_variations( $product ) {
		$out = array();
		if ( ! $product->is_type( 'variable' ) ) {
			return $out;
		}
		foreach ( (array) $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation || ( method_exists( $variation, 'get_status' ) && 'publish' !== $variation->get_status() ) ) {
				continue;
			}
			if ( ! $variation->is_purchasable() ) {
				continue;
			}
			$out[] = $variation;
		}
		return $out;
	}

	/**
	 * SKU agents use to order a product or variation. Variations without their own SKU
	 * get "<parent sku>:<variation id>" (accepted by checkout).
	 *
	 * @param WC_Product      $product Product or variation.
	 * @param WC_Product|null $parent_product  Parent for variations.
	 * @return string
	 */
	public static function agent_sku( $product, $parent_product = null ) {
		$own = (string) $product->get_sku();
		if ( '' !== $own && ( ! $parent_product || $own !== (string) $parent_product->get_sku() ) ) {
			return $own;
		}
		if ( $parent_product ) {
			return self::agent_sku( $parent_product ) . ':' . $product->get_id();
		}
		return '' !== $own ? $own : (string) $product->get_id();
	}

	/**
	 * Brand from WooCommerce Brands (product_brand), or a brand/pa_brand attribute.
	 *
	 * @param WC_Product $product Product.
	 * @return string|null
	 */
	public static function brand( $product ) {
		$terms = get_the_terms( $product->get_id(), 'product_brand' );
		if ( is_array( $terms ) && ! empty( $terms ) && isset( $terms[0]->name ) ) {
			return self::plain( $terms[0]->name );
		}
		foreach ( array( 'pa_brand', 'brand' ) as $slug ) {
			$value = trim( (string) $product->get_attribute( $slug ) );
			if ( '' !== $value ) {
				return self::plain( $value );
			}
		}
		return null;
	}

	/**
	 * Term names for a taxonomy.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $taxonomy   Taxonomy.
	 * @return string[]
	 */
	public static function term_names( $product_id, $taxonomy ) {
		$terms = get_the_terms( $product_id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$names = array();
		foreach ( $terms as $term ) {
			if ( isset( $term->name ) ) {
				$names[] = self::plain( $term->name );
			}
		}
		return $names;
	}

	/**
	 * A product's categories with all their parents ("Formal" also yields "Men" and "Shoes"),
	 * so a search for "shoe" finds products filed in a subcategory.
	 *
	 * @param int $product_id Product ID.
	 * @return string[]
	 */
	public static function category_path_names( $product_id ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$names = array();
		foreach ( $terms as $term ) {
			if ( isset( $term->name ) ) {
				$names[] = self::plain( $term->name );
			}
			if ( isset( $term->term_id ) && function_exists( 'get_ancestors' ) ) {
				foreach ( (array) get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' ) as $ancestor_id ) {
					$ancestor = get_term( (int) $ancestor_id, 'product_cat' );
					if ( $ancestor && ! is_wp_error( $ancestor ) && isset( $ancestor->name ) ) {
						$names[] = self::plain( $ancestor->name );
					}
				}
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Main image plus gallery, absolute URLs, capped.
	 *
	 * @param WC_Product $product Product.
	 * @return string[]
	 */
	public static function images( $product ) {
		$ids  = array_merge(
			array( (int) $product->get_image_id() ),
			method_exists( $product, 'get_gallery_image_ids' ) ? array_map( 'intval', (array) $product->get_gallery_image_ids() ) : array()
		);
		$urls = array();
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$url = wp_get_attachment_image_url( $id, 'full' );
			if ( $url ) {
				$urls[] = $url;
			}
			if ( count( $urls ) >= self::MAX_IMAGES ) {
				break;
			}
		}
		return $urls;
	}

	/**
	 * Price fields for a single purchasable (simple product or variation), in minor units.
	 *
	 * @param WC_Product $product  Product or variation.
	 * @param string     $currency Currency.
	 * @return array
	 */
	public static function price_fields( $product, $currency ) {
		$price   = (string) $product->get_price();
		$regular = method_exists( $product, 'get_regular_price' ) ? (string) $product->get_regular_price() : $price;
		$on_sale = method_exists( $product, 'is_on_sale' ) ? (bool) $product->is_on_sale() : false;
		return array(
			'price_minor'         => PayAgents_Helpers::to_minor_units( $price, $currency ),
			'price_display'       => $price,
			'regular_price_minor' => '' !== $regular ? PayAgents_Helpers::to_minor_units( $regular, $currency ) : null,
			'on_sale'             => $on_sale,
		);
	}

	/**
	 * Serialize one variation.
	 *
	 * @param WC_Product $variation Variation.
	 * @param WC_Product $parent_product    Parent.
	 * @param string     $currency  Currency.
	 * @return array
	 */
	public static function serialize_variation( $variation, $parent_product, $currency ) {
		$img = (int) $variation->get_image_id();
		$url = $img ? wp_get_attachment_image_url( $img, 'full' ) : null;
		return array_merge(
			array(
				'sku'        => self::agent_sku( $variation, $parent_product ),
				'attributes' => self::variation_attributes( $variation ),
			),
			self::price_fields( $variation, $currency ),
			array(
				'in_stock'  => $variation->is_in_stock(),
				'stock_qty' => $variation->managing_stock() ? $variation->get_stock_quantity() : null,
				'image_url' => $url ? $url : null,
			),
			self::digital_fields( $variation, $parent_product )
		);
	}

	/**
	 * For digital (unshipped) items: a one-request buy URL that returns the item once paid.
	 *
	 * @param WC_Product      $product Simple product or variation.
	 * @param WC_Product|null $parent_product  Variable parent for variations.
	 * @return array
	 */
	public static function digital_fields( $product, $parent_product = null ) {
		if ( $product->needs_shipping() ) {
			return array();
		}
		return array(
			'digital' => true,
			'buy_url' => rest_url( 'payagents/v1/buy/' . rawurlencode( self::agent_sku( $product, $parent_product ) ) ),
		);
	}

	/**
	 * Does a variation (or simple product) satisfy attribute + price + stock filters?
	 *
	 * @param array      $attr_filters norm(label) => norm(value).
	 * @param WC_Product $product      Simple product or variation.
	 * @param array      $attrs        label => value(s) for that product.
	 * @param array      $filters      min_price_minor, max_price_minor, in_stock.
	 * @param string     $currency     Currency.
	 * @return bool
	 */
	public static function matches( $attr_filters, $product, $attrs, $filters, $currency ) {
		if ( ! empty( $filters['in_stock'] ) && ! $product->is_in_stock() ) {
			return false;
		}
		$price = PayAgents_Helpers::to_minor_units( $product->get_price(), $currency );
		if ( isset( $filters['min_price_minor'] ) && null !== $filters['min_price_minor'] && $price < $filters['min_price_minor'] ) {
			return false;
		}
		if ( isset( $filters['max_price_minor'] ) && null !== $filters['max_price_minor'] && $price > $filters['max_price_minor'] ) {
			return false;
		}

		$normalized = array();
		foreach ( $attrs as $label => $values ) {
			$normalized[ self::norm( $label ) ] = array_map( array( __CLASS__, 'norm' ), (array) $values );
		}
		foreach ( $attr_filters as $want_label => $want_value ) {
			if ( ! isset( $normalized[ $want_label ] ) ) {
				return false;
			}
			$have = $normalized[ $want_label ];
			// '' = "any value" on a variation.
			if ( ! in_array( $want_value, $have, true ) && ! in_array( '', $have, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Attributes a variation effectively has: the parent's product-level attributes
	 * (e.g. Material, Heel height) overlaid with the variation's own (e.g. Size, Width).
	 * Keys are normalized labels.
	 *
	 * @param array $parent_attrs label => values from product_attributes().
	 * @param array $v_attrs      label => value from variation_attributes().
	 * @return array
	 */
	public static function effective_variation_attributes( $parent_attrs, $v_attrs ) {
		$out = array();
		foreach ( (array) $parent_attrs as $label => $values ) {
			$out[ self::norm( (string) $label ) ] = $values;
		}
		foreach ( (array) $v_attrs as $label => $value ) {
			$out[ self::norm( (string) $label ) ] = $value;
		}
		return $out;
	}

	/**
	 * Serialize a product for agents. For variable products, `matching_variations` lists the
	 * variations that satisfy the filters (all purchasable ones when no filters are given).
	 *
	 * @param WC_Product $product Product.
	 * @param bool       $full    Include full detail.
	 * @param array      $filters Optional filters (see query_agent_products()).
	 * @return array|null Null when filters exclude the product.
	 */
	public static function serialize( $product, $full = false, $filters = array() ) {
		$currency     = get_woocommerce_currency();
		$attr_filters = isset( $filters['attributes'] ) ? (array) $filters['attributes'] : array();
		$attributes   = self::product_attributes( $product );
		$rating_count = method_exists( $product, 'get_review_count' ) ? (int) $product->get_review_count() : 0;
		$gtin         = method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '';
		if ( '' === $gtin ) {
			$gtin = (string) $product->get_meta( '_global_unique_id', true );
		}
		$images = self::images( $product );

		$data = array(
			'id'                => (int) $product->get_id(),
			'sku'               => self::agent_sku( $product ),
			'type'              => $product->is_type( 'variable' ) ? 'variable' : 'simple',
			'name'              => $product->get_name(),
			'brand'             => self::brand( $product ),
			'categories'        => self::term_names( $product->get_id(), 'product_cat' ),
			'short_description' => PayAgents_Helpers::compact_description(
				$product->get_short_description() ? $product->get_short_description() : $product->get_description(),
				300
			),
			'attributes'        => (object) $attributes,
			'currency'          => $currency,
			'in_stock'          => $product->is_in_stock(),
			'rating'            => $rating_count > 0
				? array(
					'average' => round( (float) $product->get_average_rating(), 2 ),
					'count'   => $rating_count,
				)
				: null,
			'image_url'         => ! empty( $images ) ? $images[0] : null,
			'permalink'         => get_permalink( $product->get_id() ),
			'gtin'              => '' !== $gtin ? $gtin : null,
		);

		if ( $product->is_type( 'variable' ) ) {
			$variations = array();
			$prices     = array();
			foreach ( self::get_variations( $product ) as $variation ) {
				$v_attrs = self::effective_variation_attributes( $attributes, self::variation_attributes( $variation ) );
				if ( ( ! empty( $attr_filters ) || ! empty( $filters['in_stock'] ) || isset( $filters['min_price_minor'] ) || isset( $filters['max_price_minor'] ) )
					&& ! self::matches( $attr_filters, $variation, $v_attrs, $filters, $currency ) ) {
					continue;
				}
				$serialized   = self::serialize_variation( $variation, $product, $currency );
				$variations[] = $serialized;
				$prices[]     = $serialized['price_minor'];
			}
			if ( empty( $variations ) && ( ! empty( $attr_filters ) || ! empty( $filters['in_stock'] ) || isset( $filters['min_price_minor'] ) || isset( $filters['max_price_minor'] ) ) ) {
				return null;
			}
			$data['price_range']         = empty( $prices )
				? null
				: array(
					'min_minor' => min( $prices ),
					'max_minor' => max( $prices ),
				);
			$data['variation_count']     = count( $variations );
			$data['matching_variations'] = $full ? $variations : array_slice( $variations, 0, 10 );
			$data['how_to_order']        = 'Order a variation by its sku, or send the product sku with "attributes" (e.g. {"Size":"9","Color":"Black"}).';
		} else {
			if ( ( ! empty( $attr_filters ) || ! empty( $filters['in_stock'] ) || isset( $filters['min_price_minor'] ) || isset( $filters['max_price_minor'] ) )
				&& ! self::matches( $attr_filters, $product, $attributes, $filters, $currency ) ) {
				return null;
			}
			$data              = array_merge( $data, self::price_fields( $product, $currency ), self::digital_fields( $product ) );
			$data['stock_qty'] = $product->managing_stock() ? $product->get_stock_quantity() : null;
		}

		if ( $full ) {
			$data['description']       = PayAgents_Helpers::compact_description( $product->get_description(), 3000 );
			$data['tags']              = self::term_names( $product->get_id(), 'product_tag' );
			$data['images']            = $images;
			$data['weight']            = $product->get_weight() ? (string) $product->get_weight() : null;
			$data['weight_unit']       = get_option( 'woocommerce_weight_unit', 'kg' );
			$data['dimensions']        = self::dimensions( $product );
			$data['requires_shipping'] = $product->needs_shipping();
			$data['sold_individually'] = method_exists( $product, 'is_sold_individually' ) ? (bool) $product->is_sold_individually() : false;
		}

		return $data;
	}

	/**
	 * Dimensions with unit, or null when none set.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	public static function dimensions( $product ) {
		$l = method_exists( $product, 'get_length' ) ? (string) $product->get_length() : '';
		$w = method_exists( $product, 'get_width' ) ? (string) $product->get_width() : '';
		$h = method_exists( $product, 'get_height' ) ? (string) $product->get_height() : '';
		if ( '' === $l && '' === $w && '' === $h ) {
			return null;
		}
		return array(
			'length' => '' !== $l ? $l : null,
			'width'  => '' !== $w ? $w : null,
			'height' => '' !== $h ? $h : null,
			'unit'   => get_option( 'woocommerce_dimension_unit', 'cm' ),
		);
	}

	/**
	 * Store-level facts agents need to compare stores (currency, units, policy pages).
	 *
	 * @return array
	 */
	public static function store_info() {
		$page_url = static function ( $option ) {
			$id = (int) get_option( $option, 0 );
			if ( $id <= 0 ) {
				return null;
			}
			$url = get_permalink( $id );
			return $url ? $url : null;
		};
		return array(
			'name'           => get_bloginfo( 'name' ),
			'currency'       => get_woocommerce_currency(),
			'weight_unit'    => get_option( 'woocommerce_weight_unit', 'kg' ),
			'dimension_unit' => get_option( 'woocommerce_dimension_unit', 'cm' ),
			'policies'       => array(
				'returns' => $page_url( 'woocommerce_refund_returns_page_id' ),
				'terms'   => $page_url( 'woocommerce_terms_page_id' ),
				'privacy' => $page_url( 'wp_page_for_privacy_policy' ),
			),
		);
	}

	/**
	 * Parse filters from a request-like array: attr_<name>=value pairs or attributes[Name]=value,
	 * min_price / max_price (decimal, store currency), in_stock.
	 *
	 * @param array $params Raw query params.
	 * @return array
	 */
	public static function parse_filters( $params ) {
		$currency = get_woocommerce_currency();
		$attrs    = array();

		if ( isset( $params['attributes'] ) && is_array( $params['attributes'] ) ) {
			foreach ( $params['attributes'] as $name => $value ) {
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$attrs[ self::norm( sanitize_text_field( (string) $name ) ) ] = self::norm( sanitize_text_field( (string) $value ) );
				}
			}
		}
		foreach ( $params as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'attr_' ) && is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$attrs[ self::norm( substr( (string) $key, 5 ) ) ] = self::norm( sanitize_text_field( (string) $value ) );
			}
		}

		$price = static function ( $raw ) use ( $currency ) {
			$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
			return ( '' !== $raw && is_numeric( $raw ) ) ? PayAgents_Helpers::to_minor_units( $raw, $currency ) : null;
		};

		$in_stock = isset( $params['in_stock'] ) ? filter_var( $params['in_stock'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) : null;

		return array(
			'attributes'      => $attrs,
			'min_price_minor' => isset( $params['min_price'] ) ? $price( $params['min_price'] ) : null,
			'max_price_minor' => isset( $params['max_price'] ) ? $price( $params['max_price'] ) : null,
			'in_stock'        => (bool) $in_stock,
		);
	}

	/**
	 * Whether any narrowing filter is active (needs a scan instead of a plain paginated query).
	 *
	 * @param array $filters Parsed filters.
	 * @return bool
	 */
	public static function has_filters( $filters ) {
		return ! empty( $filters['attributes'] ) || ! empty( $filters['in_stock'] )
			|| null !== ( $filters['min_price_minor'] ?? null ) || null !== ( $filters['max_price_minor'] ?? null );
	}

	/**
	 * Resolve a checkout line into a purchasable simple product or variation.
	 *
	 * Accepts: a simple product SKU; a variation SKU; "<parent sku>:<variation id>"; or a
	 * variable product SKU plus `attributes` (label or slug => value, case-insensitive).
	 *
	 * @param string $sku        Requested SKU.
	 * @param array  $attributes Requested attributes (for variable parents).
	 * @return array|WP_Error { product: WC_Product (simple or variation), parent: WC_Product|null }
	 */
	public static function resolve_purchasable( $sku, $attributes = array() ) {
		$sku          = (string) $sku;
		$variation_id = 0;
		if ( preg_match( '/^(.+):(\d+)$/', $sku, $m ) ) {
			$sku          = $m[1];
			$variation_id = (int) $m[2];
		}

		$product_id = wc_get_product_id_by_sku( $sku );
		// Products without a SKU are listed by their numeric id (see agent_sku()).
		if ( ! $product_id && ctype_digit( $sku ) ) {
			$product_id = (int) $sku;
		}
		$product = $product_id ? wc_get_product( $product_id ) : false;
		if ( ! $product ) {
			return new WP_Error( 'unknown_sku', "Unknown or unavailable SKU: {$sku}.", array( 'status' => 404 ) );
		}

		// A variation SKU resolves to the variation itself.
		$parent = null;
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent ) {
				return new WP_Error( 'unknown_sku', "Unknown or unavailable SKU: {$sku}.", array( 'status' => 404 ) );
			}
		}

		$listing = $parent ? $parent : $product;
		if ( 'publish' !== $listing->get_status() || ! PayAgents_REST_Products::is_product_agent_visible( $listing ) ) {
			return new WP_Error( 'unknown_sku', "Unknown or unavailable SKU: {$sku}.", array( 'status' => 404 ) );
		}
		if ( ! in_array( $listing->is_type( 'variable' ) ? 'variable' : ( $listing->is_type( 'simple' ) ? 'simple' : 'other' ), self::supported_types(), true ) ) {
			return new WP_Error( 'unsupported_product_type', "SKU {$sku} is not a simple or variable product (unsupported).", array( 'status' => 400 ) );
		}

		if ( $parent ) {
			return array(
				'product' => $product,
				'parent'  => $parent,
			);
		}

		if ( $product->is_type( 'simple' ) ) {
			return array(
				'product' => $product,
				'parent'  => null,
			);
		}

		// Variable parent: pick a variation by id or by attributes.
		$variations = self::get_variations( $product );
		if ( $variation_id ) {
			foreach ( $variations as $variation ) {
				if ( (int) $variation->get_id() === $variation_id ) {
					return array(
						'product' => $variation,
						'parent'  => $product,
					);
				}
			}
			return new WP_Error( 'unknown_variation', "Variation {$variation_id} not found for SKU {$sku}.", array( 'status' => 404 ) );
		}

		$wanted = array();
		foreach ( (array) $attributes as $name => $value ) {
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$wanted[ self::norm( (string) $name ) ] = self::norm( (string) $value );
			}
		}

		$options = array();
		foreach ( $variations as $variation ) {
			$options[] = array(
				'sku'        => self::agent_sku( $variation, $product ),
				'attributes' => self::variation_attributes( $variation ),
				'in_stock'   => $variation->is_in_stock(),
			);
		}

		if ( empty( $wanted ) ) {
			return new WP_Error(
				'variation_required',
				"SKU {$sku} has options. Send a variation sku, or this sku with \"attributes\" (e.g. {\"Size\":\"9\"}).",
				array(
					'status'  => 400,
					'options' => array_slice( $options, 0, 50 ),
				)
			);
		}

		$variation_labels = array_map( array( __CLASS__, 'norm' ), array_keys( self::variation_attributes_template( $product ) ) );
		$parent_attrs     = self::product_attributes( $product );
		$matches          = array();
		foreach ( $variations as $variation ) {
			$own   = self::variation_attributes( $variation );
			$attrs = self::effective_variation_attributes( $parent_attrs, $own );
			if ( ! self::matches( $wanted, $variation, $attrs, array(), get_woocommerce_currency() ) ) {
				continue;
			}
			// Specificity: how many requested values this variation names exactly (vs "Any …").
			$exact = 0;
			foreach ( $own as $label => $value ) {
				$key = self::norm( (string) $label );
				if ( '' !== (string) $value && isset( $wanted[ $key ] ) && self::norm( (string) $value ) === $wanted[ $key ] ) {
					++$exact;
				}
			}
			$matches[] = array(
				'variation' => $variation,
				'own'       => $own,
				'exact'     => $exact,
			);
		}

		if ( empty( $matches ) ) {
			return new WP_Error(
				'variation_not_found',
				"No option of SKU {$sku} matches the requested attributes.",
				array(
					'status'  => 404,
					'options' => array_slice( $options, 0, 50 ),
				)
			);
		}

		// A concrete option beats an "Any …" option for the same request.
		$best    = max( array_column( $matches, 'exact' ) );
		$matches = array_values(
			array_filter(
				$matches,
				static function ( $m ) use ( $best ) {
					return $m['exact'] === $best;
				}
			)
		);

		$missing = array_values( array_diff( $variation_labels, array_keys( $wanted ) ) );
		if ( count( $matches ) > 1 ) {
			return new WP_Error(
				'variation_ambiguous',
				'More than one option matches.' . ( ! empty( $missing ) ? ' Also specify: ' . implode( ', ', $missing ) . '.' : ' Order one of the listed option skus.' ),
				array(
					'status'  => 400,
					'options' => array_slice( $options, 0, 50 ),
				)
			);
		}

		// An "Any …" attribute must still be chosen so the order line says what to ship.
		$unchosen = array();
		foreach ( $matches[0]['own'] as $label => $value ) {
			if ( '' === (string) $value && ! isset( $wanted[ self::norm( (string) $label ) ] ) ) {
				$unchosen[] = $label;
			}
		}
		if ( ! empty( $unchosen ) ) {
			return new WP_Error(
				'variation_ambiguous',
				'This option needs a value for: ' . implode( ', ', $unchosen ) . '.',
				array(
					'status'  => 400,
					'options' => array_slice( $options, 0, 50 ),
				)
			);
		}

		return array(
			'product' => $matches[0]['variation'],
			'parent'  => $product,
		);
	}

	/**
	 * Attribute labels used for variations on a variable product (label => true).
	 *
	 * @param WC_Product $product Variable product.
	 * @return array
	 */
	public static function variation_attributes_template( $product ) {
		$out = array();
		foreach ( (array) $product->get_attributes() as $slug => $attr ) {
			if ( is_object( $attr ) && method_exists( $attr, 'get_variation' ) && ! $attr->get_variation() ) {
				continue;
			}
			$out[ self::attribute_label( $slug ) ] = true;
		}
		return $out;
	}

	/**
	 * Shopper search text as normalized words: "Black leather shoes, size 9" -> [black, leather, shoe, size, 9].
	 *
	 * @param string $search Search text.
	 * @return string[]
	 */
	public static function search_words( $search ) {
		$stop  = array( 'a', 'an', 'and', 'the', 'for', 'with', 'in', 'of', 'to', 'on', 'or', 'me', 'my', 'i', 'some', 'any', 'pair', 'under', 'below', 'over' );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $search ) : strtolower( (string) $search ), -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $words as $word ) {
			if ( in_array( $word, $stop, true ) ) {
				continue;
			}
			$out[] = self::stem( $word );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Crude singular form so "shoes" finds "Shoe" and "watches" finds "Watch".
	 *
	 * @param string $word Lowercase word.
	 * @return string
	 */
	public static function stem( $word ) {
		$len = strlen( $word );
		if ( $len > 4 && preg_match( '/(ches|shes|sses|xes)$/', $word ) ) {
			return substr( $word, 0, -2 );
		}
		if ( $len > 3 && 's' === substr( $word, -1 ) && 'ss' !== substr( $word, -2 ) ) {
			return substr( $word, 0, -1 );
		}
		return $word;
	}

	/**
	 * Everything a shopper might search a product by: name, descriptions, categories,
	 * tags, brand, and attribute names and values (including option values like "Wide").
	 *
	 * @param WC_Product $product Product.
	 * @return string Lowercase text.
	 */
	public static function search_haystack( $product ) {
		$parts = array(
			$product->get_name(),
			$product->get_short_description(),
			$product->get_description(),
			(string) self::brand( $product ),
		);
		$parts = array_merge( $parts, self::category_path_names( $product->get_id() ), self::term_names( $product->get_id(), 'product_tag' ) );
		foreach ( self::product_attributes( $product ) as $label => $values ) {
			$parts[] = $label;
			$parts   = array_merge( $parts, (array) $values );
		}
		$text = self::plain( wp_strip_all_tags( implode( ' ', array_map( 'strval', $parts ) ) ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
	}

	/**
	 * How many search words a product matches.
	 *
	 * @param WC_Product $product Product.
	 * @param string[]   $words   Words from search_words().
	 * @return int
	 */
	public static function search_score( $product, $words ) {
		$haystack = self::search_haystack( $product );
		$score    = 0;
		foreach ( $words as $word ) {
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '/u', $haystack ) ) {
				++$score;
			}
		}
		return $score;
	}

	/**
	 * Candidate product ids for a search: products whose text matches any word, plus products
	 * in categories, tags, brands or attribute terms whose name matches any word.
	 *
	 * @param string[] $words Words.
	 * @param int      $limit Max candidates.
	 * @return int[]
	 */
	public static function search_candidate_ids( $words, $limit ) {
		$ids        = array();
		$taxonomies = array( 'product_cat', 'product_tag', 'product_brand' );
		if ( function_exists( 'wc_get_attribute_taxonomy_names' ) ) {
			$taxonomies = array_merge( $taxonomies, (array) wc_get_attribute_taxonomy_names() );
		}
		if ( function_exists( 'taxonomy_exists' ) ) {
			$taxonomies = array_values( array_filter( $taxonomies, 'taxonomy_exists' ) );
		}
		foreach ( $words as $word ) {
			$found = wc_get_products(
				array(
					'status' => 'publish',
					'type'   => self::supported_types(),
					's'      => $word,
					'limit'  => $limit,
					'return' => 'ids',
				)
			);
			$ids   = array_merge( $ids, array_map( 'intval', (array) $found ) );

			if ( ! empty( $taxonomies ) && function_exists( 'get_terms' ) && function_exists( 'get_objects_in_term' ) ) {
				$term_ids = get_terms(
					array(
						'taxonomy'   => $taxonomies,
						'name__like' => $word,
						'fields'     => 'ids',
						'hide_empty' => false,
					)
				);
				$term_ids = is_array( $term_ids ) ? array_map( 'intval', $term_ids ) : array();
				// Products are usually filed in subcategories: include the children of a matching
				// category ("Shoes" covers "Shoes > Men > Formal"). Only categories have children.
				if ( in_array( 'product_cat', $taxonomies, true ) && function_exists( 'get_term_children' ) ) {
					$cat_ids = get_terms(
						array(
							'taxonomy'   => 'product_cat',
							'name__like' => $word,
							'fields'     => 'ids',
							'hide_empty' => false,
						)
					);
					foreach ( is_array( $cat_ids ) ? $cat_ids : array() as $cat_id ) {
						$children = get_term_children( (int) $cat_id, 'product_cat' );
						if ( is_array( $children ) ) {
							$term_ids = array_merge( $term_ids, array_map( 'intval', $children ) );
						}
					}
				}
				$term_ids = array_values( array_unique( $term_ids ) );
				if ( ! empty( $term_ids ) ) {
					$objects = get_objects_in_term( $term_ids, $taxonomies );
					if ( is_array( $objects ) ) {
						$ids = array_merge( $ids, array_map( 'intval', $objects ) );
					}
				}
			}
			if ( count( array_unique( $ids ) ) >= $limit ) {
				break;
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, $limit );
	}
}
