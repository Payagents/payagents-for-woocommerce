<?php
/**
 * Readiness Check tab view.
 *
 * @var array $readiness
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view included inside PayAgents_Admin::render_page(); variables are function-scoped.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div style="margin-top:20px;max-width:900px;">
	<p><?php esc_html_e( 'Verify that your WooCommerce store, discovery files, CDN cache rules, and product data are ready for autonomous AI agents.', 'payagents-for-woocommerce' ); ?></p>
	<table class="widefat striped">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Check', 'payagents-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Status', 'payagents-for-woocommerce' ); ?></th>
				<th><?php esc_html_e( 'Details', 'payagents-for-woocommerce' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $readiness as $item ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $item['label'] ); ?></strong></td>
					<td>
						<?php if ( ! empty( $item['ok'] ) ) : ?>
							<span style="display:inline-block;padding:2px 8px;border-radius:4px;background:#edfaef;color:#008a20;font-weight:600;"><?php esc_html_e( 'PASS', 'payagents-for-woocommerce' ); ?></span>
						<?php else : ?>
							<span style="display:inline-block;padding:2px 8px;border-radius:4px;background:#fcf0f1;color:#d63638;font-weight:600;"><?php esc_html_e( 'FAIL', 'payagents-for-woocommerce' ); ?></span>
						<?php endif; ?>
					</td>
					<td>
						<?php echo esc_html( $item['details'] ); ?>
						<?php if ( ! empty( $item['fix_snippet'] ) ) : ?>
							<pre style="margin:6px 0 0;padding:6px 8px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:3px;font-size:12px;overflow-x:auto;"><code><?php echo esc_html( $item['fix_snippet'] ); ?></code></pre>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
