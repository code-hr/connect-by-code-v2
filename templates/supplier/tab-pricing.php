<?php
/**
 * Tab Cijene: this supplier's own margin, minimum profit, VAT and rounding.
 *
 * @var string $cbc_supplier_tab
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-pricing<?php echo 'pricing' === $cbc_supplier_tab ? ' is-active' : ''; ?>" data-tab="pricing">
	<div class="cdc-wizard-main">
		<?php include CBC_PATH . 'templates/wizard/partial-pricing-card.php'; ?>

		<?php
		$cbc_tab_action = 'save';
		include CBC_PATH . 'templates/wizard/partial-tab-footer.php';
		?>
	</div>

	<aside class="cdc-wizard-sidebar">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong><?php echo esc_html__( 'Sažetak', 'connect-by-code' ); ?></strong>
			</div>
			<p class="cdc-summary-card__sub"><?php echo esc_html__( 'Marže ostaju u tvojoj trgovini.', 'connect-by-code' ); ?></p>
			<dl class="cdc-summary-card__list">
				<dt><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="margin">—</dd>
				<dt><?php echo esc_html__( 'Kategorija s maržom', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="catMargins">0</dd>
				<?php if ( License::allows_brand_margin() ) : ?>
				<dt><?php echo esc_html__( 'Brendova s maržom', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="brandMargins">0</dd>
				<?php endif; ?>
				<?php if ( License::allows_article_margin() ) : ?>
				<dt><?php echo esc_html__( 'Artikala s maržom', 'connect-by-code' ); ?></dt>
				<dd data-cbc-summary="articleMargins">0</dd>
				<?php endif; ?>
			</dl>
		</div>

		<?php include CBC_PATH . 'templates/wizard/partial-margin-order.php'; ?>
	</aside>
</div>
