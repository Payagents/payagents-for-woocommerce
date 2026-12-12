<?php
/**
 * WooCommerce Payment Gateway registration for PayAgents (L402/x402).
 * Hidden from human web checkout in v1; used on agent-placed orders so
 * reporting, refunds, and admin order screens reflect the payment method cleanly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Payment method recorded on orders paid by AI agents (hidden from human checkout).
 */
class PayAgents_WC_Gateway extends WC_Payment_Gateway {

	/**
	 * Set up the gateway.
	 */
	public function __construct() {
		$this->id                 = 'payagents';
		$this->method_title       = __( 'PayAgents (L402/x402)', 'payagents-for-woocommerce' );
		$this->method_description = __( 'Autonomous AI agent payments settled via HTTP 402 (x402 USDC on Base and L402 Bitcoin Lightning).', 'payagents-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = PayAgents_Helpers::customer_facing_payment_title();
		$this->description = $this->get_option( 'description', __( 'Ordered and paid by the customer\'s AI assistant.', 'payagents-for-woocommerce' ) );
		$this->enabled     = 'yes';

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Gateway settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'title' => array(
				'title'       => __( 'Title shown to customers', 'payagents-for-woocommerce' ),
				'type'        => 'text',
				'default'     => __( 'AI assistant checkout', 'payagents-for-woocommerce' ),
				'description' => __( 'Appears in order emails, invoices and My Account. The payment rail (Lightning or USDC) and proof are kept in the admin-only order note.', 'payagents-for-woocommerce' ),
			),
		);
	}

	/**
	 * Hidden from human web checkout in v1.
	 *
	 * @return bool
	 */
	public function is_available() {
		return false;
	}
}
