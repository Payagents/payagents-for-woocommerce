<?php
/**
 * Admin settings page (WooCommerce -> PayAgents) with Connect Store handler and nonces.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin settings page: connect the store, visibility and note settings.
 */
class PayAgents_Admin {

	/**
	 * Register admin menu and form handlers.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_payagents_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'admin_post_payagents_connect_store', array( $this, 'handle_connect_store' ) );
	}

	/**
	 * Add submenu under WooCommerce -> PayAgents.
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'PayAgents', 'payagents-for-woocommerce' ),
			__( 'PayAgents', 'payagents-for-woocommerce' ),
			'manage_woocommerce',
			'payagents',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Render Settings / Readiness tabs.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'payagents-for-woocommerce' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab        = in_array( $active_tab, array( 'settings', 'readiness' ), true ) ? $active_tab : 'settings';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['payagents_notice'] ) ? sanitize_key( wp_unslash( $_GET['payagents_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error_msg = isset( $_GET['payagents_error'] ) ? sanitize_text_field( wp_unslash( $_GET['payagents_error'] ) ) : '';

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'PayAgents for WooCommerce', 'payagents-for-woocommerce' ) . '</h1>';

		if ( 'saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'PayAgents settings saved.', 'payagents-for-woocommerce' ) . '</p></div>';
		} elseif ( 'connected' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Store connected to PayAgents successfully.', 'payagents-for-woocommerce' ) . '</p></div>';
		} elseif ( '' !== $error_msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error_msg ) . '</p></div>';
		}

		echo '<nav class="nav-tab-wrapper">';
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( admin_url( 'admin.php?page=payagents&tab=settings' ) ),
			'settings' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Settings & Connection', 'payagents-for-woocommerce' )
		);
		printf(
			'<a href="%s" class="nav-tab %s">%s</a>',
			esc_url( admin_url( 'admin.php?page=payagents&tab=readiness' ) ),
			'readiness' === $tab ? 'nav-tab-active' : '',
			esc_html__( 'Readiness Check', 'payagents-for-woocommerce' )
		);
		echo '</nav>';

		if ( 'readiness' === $tab ) {
			$readiness = ( new PayAgents_Readiness() )->run_checks();
			include PAYAGENTS_WC_PLUGIN_DIR . 'admin/views/readiness-tab.php';
		} else {
			include PAYAGENTS_WC_PLUGIN_DIR . 'admin/views/settings-page.php';
		}

		echo '</div>';
	}

	/**
	 * Save plugin settings safely with nonce and capability checks.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'payagents-for-woocommerce' ) );
		}
		check_admin_referer( 'payagents_save_settings_nonce' );

		$this->persist_form_options();

		wp_safe_redirect( admin_url( 'admin.php?page=payagents&tab=settings&payagents_notice=saved' ) );
		exit;
	}

	/**
	 * Save settings and invoke POST /v1/stores/connect on PayAgents API.
	 */
	public function handle_connect_store() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'payagents-for-woocommerce' ) );
		}
		check_admin_referer( 'payagents_save_settings_nonce' );

		$this->persist_form_options();

		$api_key            = (string) get_option( 'payagents_api_key', '' );
		$settlement_mode    = (string) get_option( 'payagents_settlement_mode', 'managed' );
		$settlement_address = (string) get_option( 'payagents_settlement_address', '' );

		$payload = array(
			'site_url'        => home_url(),
			'currency'        => get_woocommerce_currency(),
			'settlement_mode' => $settlement_mode,
			'plugin_version'  => PAYAGENTS_WC_VERSION,
		);
		if ( 'lightning_address' === $settlement_mode ) {
			$payload['lightning_address'] = $settlement_address;
		} elseif ( 'usdc_address' === $settlement_mode ) {
			$payload['usdc_address'] = $settlement_address;
		}

		$client = new PayAgents_Api_Client();
		$res    = $client->connect_store( $api_key, $payload );

		if ( is_wp_error( $res ) ) {
			wp_safe_redirect(
				admin_url( 'admin.php?page=payagents&tab=settings&payagents_error=' . rawurlencode( $res->get_error_message() ) )
			);
			exit;
		}

		if ( (int) $res['status'] >= 400 || empty( $res['body']['store_id'] ) ) {
			$err = isset( $res['body']['error'] ) ? (string) $res['body']['error'] : 'Failed to connect store.';
			wp_safe_redirect(
				admin_url( 'admin.php?page=payagents&tab=settings&payagents_error=' . rawurlencode( $err ) )
			);
			exit;
		}

		update_option( 'payagents_store_id', sanitize_text_field( (string) $res['body']['store_id'] ) );
		if ( ! empty( $res['body']['webhook_secret'] ) ) {
			update_option( 'payagents_webhook_secret', sanitize_text_field( (string) $res['body']['webhook_secret'] ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=payagents&tab=settings&payagents_notice=connected' ) );
		exit;
	}

	/**
	 * Persist sanitized POST fields into WordPress options.
	 */
	private function persist_form_options() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer in caller
		$api_key = isset( $_POST['payagents_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['payagents_api_key'] ) ) : '';
		if ( '' !== $api_key && false === strpos( $api_key, '••••' ) ) {
			update_option( 'payagents_api_key', $api_key );
		}

		$api_url = isset( $_POST['payagents_api_url'] ) ? esc_url_raw( wp_unslash( $_POST['payagents_api_url'] ) ) : PayAgents_Api_Client::DEFAULT_API_URL;
		update_option( 'payagents_api_url', $api_url ? $api_url : PayAgents_Api_Client::DEFAULT_API_URL );

		$mode = isset( $_POST['payagents_settlement_mode'] ) ? sanitize_key( wp_unslash( $_POST['payagents_settlement_mode'] ) ) : 'managed';
		if ( ! in_array( $mode, array( 'managed', 'lightning_address', 'usdc_address' ), true ) ) {
			$mode = 'managed';
		}
		update_option( 'payagents_settlement_mode', $mode );

		$address = isset( $_POST['payagents_settlement_address'] ) ? sanitize_text_field( wp_unslash( $_POST['payagents_settlement_address'] ) ) : '';
		update_option( 'payagents_settlement_address', $address );

		$ttl = isset( $_POST['payagents_hold_ttl_seconds'] ) ? absint( wp_unslash( $_POST['payagents_hold_ttl_seconds'] ) ) : 900;
		$ttl = max( 60, min( 3600, $ttl ) );
		update_option( 'payagents_hold_ttl_seconds', $ttl );

		$vis_mode = isset( $_POST['payagents_visibility_mode'] ) ? sanitize_key( wp_unslash( $_POST['payagents_visibility_mode'] ) ) : 'all';
		if ( ! in_array( $vis_mode, array( 'all', 'categories', 'exclude' ), true ) ) {
			$vis_mode = 'all';
		}
		update_option( 'payagents_visibility_mode', $vis_mode );

		$vis_cats = isset( $_POST['payagents_visible_categories'] ) && is_array( $_POST['payagents_visible_categories'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['payagents_visible_categories'] ) )
			: array();
		update_option( 'payagents_visible_categories', $vis_cats );

		$excl_raw = isset( $_POST['payagents_excluded_product_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['payagents_excluded_product_ids'] ) ) : '';
		$excl_ids = array_filter( array_map( 'absint', array_map( 'trim', explode( ',', $excl_raw ) ) ) );
		update_option( 'payagents_excluded_product_ids', $excl_ids );

		$note = isset( $_POST['payagents_approval_note'] ) ? sanitize_text_field( wp_unslash( $_POST['payagents_approval_note'] ) ) : '';
		update_option( 'payagents_approval_note', $note );

		$placement = isset( $_POST['payagents_agent_note_placement'] ) ? sanitize_key( wp_unslash( $_POST['payagents_agent_note_placement'] ) ) : 'off';
		if ( ! in_array( $placement, array( 'footer', 'footer_product', 'off' ), true ) ) {
			$placement = 'off';
		}
		update_option( 'payagents_agent_note_placement', $placement );

		$notice_text = isset( $_POST['payagents_agent_notice_text'] ) ? sanitize_text_field( wp_unslash( $_POST['payagents_agent_notice_text'] ) ) : '';
		update_option( 'payagents_agent_notice_text', $notice_text );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
