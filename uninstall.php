<?php
/**
 * Uninstall cleanup for PayAgents for WooCommerce.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$payagents_options = array(
	'payagents_api_key',
	'payagents_api_url',
	'payagents_store_id',
	'payagents_webhook_secret',
	'payagents_settlement_mode',
	'payagents_settlement_address',
	'payagents_hold_ttl_seconds',
	'payagents_visibility_mode',
	'payagents_visible_categories',
	'payagents_excluded_product_ids',
	'payagents_approval_note',
	'payagents_agent_notice_enabled',
	'payagents_agent_notice_text',
	'payagents_agent_note_placement',
);

foreach ( $payagents_options as $payagents_option ) {
	delete_option( $payagents_option );
}

// Short-lived state: rate-limit buckets, digital-purchase intents, webhook replay keys.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off cleanup of this plugin's transients on uninstall.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_payagents_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_payagents_' ) . '%'
	)
);
