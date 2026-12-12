<?php
/**
 * Plugin Name:       PayAgents for WooCommerce
 * Plugin URI:        https://github.com/Payagents/payagents-for-woocommerce
 * Description:       Let AI assistants find your products accurately, and let AI agents buy them, paid in Bitcoin (Lightning) or USDC via HTTP 402.
 * Version:           1.0.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            PayAgents
 * Author URI:        https://payagents.io
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       payagents-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PAYAGENTS_WC_VERSION', '1.0.1' );
define( 'PAYAGENTS_WC_PLUGIN_FILE', __FILE__ );
define( 'PAYAGENTS_WC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PAYAGENTS_WC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-helpers.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-api-client.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-catalog.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-discovery.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-products.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-checkout.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-rest-webhook.php';
require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-plugin.php';

if ( is_admin() ) {
	require_once PAYAGENTS_WC_PLUGIN_DIR . 'admin/class-payagents-readiness.php';
	require_once PAYAGENTS_WC_PLUGIN_DIR . 'admin/class-payagents-admin.php';
}

register_activation_hook( __FILE__, array( 'PayAgents_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PayAgents_Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'PayAgents for WooCommerce requires WooCommerce 8.0 or higher to be installed and active.', 'payagents-for-woocommerce' ) .
						'</p></div>';
				}
			);
			return;
		}

		require_once PAYAGENTS_WC_PLUGIN_DIR . 'includes/class-payagents-gateway.php';
		PayAgents_Plugin::instance()->init();
	}
);
