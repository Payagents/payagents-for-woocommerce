<?php
/**
 * Admin settings view (escaped, nonce-protected).
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view included inside PayAgents_Admin::render_page(); variables are function-scoped.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$api_key            = (string) get_option( 'payagents_api_key', '' );
$masked_key         = '' !== $api_key ? substr( $api_key, 0, 10 ) . '••••••••' : '';
$api_url            = (string) get_option( 'payagents_api_url', PayAgents_Api_Client::DEFAULT_API_URL );
$store_id           = (string) get_option( 'payagents_store_id', '' );
$settlement_mode    = (string) get_option( 'payagents_settlement_mode', 'managed' );
$settlement_address = (string) get_option( 'payagents_settlement_address', '' );
$hold_ttl           = (int) get_option( 'payagents_hold_ttl_seconds', 900 );
$vis_mode           = (string) get_option( 'payagents_visibility_mode', 'all' );
$vis_cats           = (array) get_option( 'payagents_visible_categories', array() );
$excl_ids           = (array) get_option( 'payagents_excluded_product_ids', array() );
$approval_note      = (string) get_option( 'payagents_approval_note', '' );
// Suggest the footer line until the merchant has saved a choice (nothing shows before that).
$note_placement = '' === (string) get_option( 'payagents_agent_note_placement', '' ) ? PayAgents_Discovery::PLACEMENT_FOOTER : PayAgents_Discovery::get_note_placement();
$notice_text    = (string) get_option( 'payagents_agent_notice_text', '' );

$categories = get_terms(
	array(
		'taxonomy'   => 'product_cat',
		'hide_empty' => false,
	)
);
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:20px;">
	<?php wp_nonce_field( 'payagents_save_settings_nonce' ); ?>
	<input type="hidden" name="action" value="payagents_save_settings" />

	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="payagents_api_key"><?php esc_html_e( 'PayAgents API Key', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<input name="payagents_api_key" id="payagents_api_key" type="password" class="regular-text" value="<?php echo esc_attr( $masked_key ); ?>" autocomplete="off" />
				<p class="description"><?php esc_html_e( 'Enter your pa_live_ API key from app.payagents.io.', 'payagents-for-woocommerce' ); ?></p>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_api_url"><?php esc_html_e( 'PayAgents API Base URL', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<input name="payagents_api_url" id="payagents_api_url" type="url" class="regular-text" value="<?php echo esc_attr( $api_url ); ?>" />
			</td>
		</tr>

		<tr>
			<th scope="row"><?php esc_html_e( 'Store Connection Status', 'payagents-for-woocommerce' ); ?></th>
			<td>
				<?php if ( '' !== $store_id ) : ?>
					<span style="color:#008a20;font-weight:600;"><?php /* translators: %s: PayAgents store ID. */ echo esc_html( sprintf( __( 'Connected (Store ID: %s)', 'payagents-for-woocommerce' ), $store_id ) ); ?></span>
				<?php else : ?>
					<span style="color:#d63638;font-weight:600;"><?php esc_html_e( 'Not Connected', 'payagents-for-woocommerce' ); ?></span>
				<?php endif; ?>
				<p style="margin-top:8px;">
					<button type="submit" formaction="<?php echo esc_url( admin_url( 'admin-post.php?action=payagents_connect_store' ) ); ?>" name="action" value="payagents_connect_store" class="button button-secondary">
						<?php esc_html_e( 'Save & Connect Store to PayAgents', 'payagents-for-woocommerce' ); ?>
					</button>
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_settlement_mode"><?php esc_html_e( 'Settlement Mode', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<select name="payagents_settlement_mode" id="payagents_settlement_mode">
					<option value="managed" <?php selected( $settlement_mode, 'managed' ); ?>><?php esc_html_e( 'Managed (PayAgents Balance)', 'payagents-for-woocommerce' ); ?></option>
					<option value="lightning_address" <?php selected( $settlement_mode, 'lightning_address' ); ?>><?php esc_html_e( 'Non-Custodial Lightning Address (LNURL-pay)', 'payagents-for-woocommerce' ); ?></option>
					<option value="usdc_address" <?php selected( $settlement_mode, 'usdc_address' ); ?>><?php esc_html_e( 'Non-Custodial Base USDC Address', 'payagents-for-woocommerce' ); ?></option>
				</select>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_settlement_address"><?php esc_html_e( 'Settlement Address', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<input name="payagents_settlement_address" id="payagents_settlement_address" type="text" class="regular-text" value="<?php echo esc_attr( $settlement_address ); ?>" placeholder="you@getalby.com or 0x..." />
				<p class="description"><?php esc_html_e( 'Required when using Non-Custodial Lightning Address or Base USDC Address.', 'payagents-for-woocommerce' ); ?></p>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_hold_ttl_seconds"><?php esc_html_e( 'Stock & Rate Hold TTL (seconds)', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<input name="payagents_hold_ttl_seconds" id="payagents_hold_ttl_seconds" type="number" min="60" max="3600" value="<?php echo esc_attr( (string) $hold_ttl ); ?>" />
				<p class="description"><?php esc_html_e( 'Default: 900 seconds (15 minutes). Unpaid orders are automatically cancelled when expired.', 'payagents-for-woocommerce' ); ?></p>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_visibility_mode"><?php esc_html_e( 'Agent-Visible Products', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<select name="payagents_visibility_mode" id="payagents_visibility_mode">
					<option value="all" <?php selected( $vis_mode, 'all' ); ?>><?php esc_html_e( 'All published products', 'payagents-for-woocommerce' ); ?></option>
					<option value="categories" <?php selected( $vis_mode, 'categories' ); ?>><?php esc_html_e( 'Only selected categories', 'payagents-for-woocommerce' ); ?></option>
					<option value="exclude" <?php selected( $vis_mode, 'exclude' ); ?>><?php esc_html_e( 'All except excluded product IDs', 'payagents-for-woocommerce' ); ?></option>
				</select>

				<?php if ( is_array( $categories ) && ! empty( $categories ) ) : ?>
					<p><strong><?php esc_html_e( 'Categories (when "Only selected categories" is active):', 'payagents-for-woocommerce' ); ?></strong></p>
					<select name="payagents_visible_categories[]" multiple size="5" style="min-width:260px;">
						<?php foreach ( $categories as $payagents_cat ) : ?>
							<option value="<?php echo esc_attr( $payagents_cat->slug ); ?>" <?php echo in_array( $payagents_cat->slug, $vis_cats, true ) ? 'selected' : ''; ?>>
								<?php echo esc_html( $payagents_cat->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>

				<p>
					<label for="payagents_excluded_product_ids"><?php esc_html_e( 'Excluded Product IDs (comma-separated):', 'payagents-for-woocommerce' ); ?></label><br />
					<input name="payagents_excluded_product_ids" id="payagents_excluded_product_ids" type="text" class="regular-text" value="<?php echo esc_attr( implode( ',', $excl_ids ) ); ?>" />
				</p>
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_approval_note"><?php esc_html_e( 'Order Note Prefix', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<input name="payagents_approval_note" id="payagents_approval_note" type="text" class="regular-text" value="<?php echo esc_attr( $approval_note ); ?>" placeholder="[Agent Order]" />
			</td>
		</tr>

		<tr>
			<th scope="row"><label for="payagents_agent_note_placement"><?php esc_html_e( 'AI Assistant Note', 'payagents-for-woocommerce' ); ?></label></th>
			<td>
				<select name="payagents_agent_note_placement" id="payagents_agent_note_placement">
					<option value="footer" <?php selected( $note_placement, 'footer' ); ?>><?php esc_html_e( 'Small line in the footer of every page (recommended)', 'payagents-for-woocommerce' ); ?></option>
					<option value="footer_product" <?php selected( $note_placement, 'footer_product' ); ?>><?php esc_html_e( 'Footer line + short line under the price on product pages', 'payagents-for-woocommerce' ); ?></option>
					<option value="off" <?php selected( $note_placement, 'off' ); ?>><?php esc_html_e( 'Off (only invisible signals for AI assistants)', 'payagents-for-woocommerce' ); ?></option>
				</select>
				<p class="description">
					<?php esc_html_e( 'Shoppers increasingly ask AI assistants (ChatGPT, Claude, Perplexity…) to find and buy products. AI assistants read your pages as text, so this one line is what tells them they can order from your store. It reads to shoppers like: "Shopping with an AI assistant? It can browse and order from this store directly." No payment or crypto wording is shown to shoppers.', 'payagents-for-woocommerce' ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Nothing appears on your storefront until you save this choice.', 'payagents-for-woocommerce' ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Always on, whatever you choose here (invisible to shoppers): a link tag and HTTP header pointing to /llms.txt, product structured data, and robots.txt rules. With "Off", assistants can still find you, but less reliably.', 'payagents-for-woocommerce' ); ?>
				</p>
				<p>
					<label for="payagents_agent_notice_text"><?php esc_html_e( 'Footer wording (optional, in your store\'s voice; the catalog link for AI assistants is always added):', 'payagents-for-woocommerce' ); ?></label><br />
					<input name="payagents_agent_notice_text" id="payagents_agent_notice_text" type="text" class="large-text" value="<?php echo esc_attr( $notice_text ); ?>" placeholder="<?php echo esc_attr( PayAgents_Discovery::default_note_text( 'footer' ) ); ?>" />
				</p>
			</td>
		</tr>
	</table>

	<?php submit_button( __( 'Save Settings', 'payagents-for-woocommerce' ) ); ?>
</form>
