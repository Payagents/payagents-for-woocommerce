<?php
/**
 * Main plugin coordinator wiring discovery, REST endpoints, gateway, and admin UI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin bootstrap: wires hooks, routes and the gateway.
 */
class PayAgents_Plugin {

	/** @var PayAgents_Plugin|null */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return PayAgents_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Activation hook: register rewrite rules and flush.
	 */
	public static function activate() {
		$discovery = new PayAgents_Discovery();
		$discovery->register_rewrite_rules();
		flush_rewrite_rules();
	}

	/**
	 * Deactivation hook: flush rewrite rules.
	 */
	public static function deactivate() {
		flush_rewrite_rules();
	}

	/**
	 * Wire hooks and subsystems.
	 */
	public function init() {
		// Translations load automatically from translate.wordpress.org (WordPress 4.6+); no
		// load_plugin_textdomain() call, which Plugin Check flags for directory plugins.

		$discovery = new PayAgents_Discovery();
		$discovery->init();

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateway' ) );

		if ( is_admin() ) {
			$admin = new PayAgents_Admin();
			$admin->init();
		}
	}

	/**
	 * Register REST API routes under payagents/v1.
	 */
	public function register_rest_routes() {
		( new PayAgents_REST_Products() )->register_routes();
		( new PayAgents_REST_Checkout() )->register_routes();
		( new PayAgents_REST_Webhook() )->register_routes();
	}

	/**
	 * Register PayAgents payment gateway with WooCommerce.
	 *
	 * @param array $gateways Existing gateways.
	 * @return array
	 */
	public function register_gateway( $gateways ) {
		$gateways[] = 'PayAgents_WC_Gateway';
		return $gateways;
	}
}
