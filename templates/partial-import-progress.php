<?php
/**
 * Napredak ciklusa po dobavljaču i obavijest kad ručno pokrenut uvoz završi dok je stranica otvorena.
 * admin.js ga osvježava preko cbc_progress.
 *
 * @var list<array<string, mixed>> $cbc_rows Supplier_List::rows().
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

foreach ( $cbc_rows as $cbc_row ) :
	$cbc_p = $cbc_row['progress'];
	?>
<div class="cdc-sync-progress" data-cbc-progress="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-cbc-at="<?php echo esc_attr( (string) $cbc_p['at'] ); ?>"<?php echo $cbc_p['running'] ? '' : ' hidden'; ?>>
	<div class="cdc-sync-progress__head">
		<span class="cdc-sync-progress__icon" aria-hidden="true">
			<span class="dashicons dashicons-update"></span>
		</span>
		<div class="cdc-sync-progress__copy">
			<h2><span data-cbc-progress-title><?php echo esc_html( $cbc_p['title'] ); ?></span>: <?php echo esc_html( $cbc_row['label'] ); ?></h2>
			<p data-cbc-progress-phase><?php echo esc_html( $cbc_p['phase'] ); ?></p>
		</div>
	</div>
	<div class="cdc-sync-progress__bar-row">
		<div class="cdc-sync-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"
			aria-valuenow="<?php echo esc_attr( (string) $cbc_p['percent'] ); ?>" data-cbc-progress-bar>
			<span class="cdc-sync-progress__fill" data-cbc-progress-fill style="width:<?php echo esc_attr( (string) $cbc_p['percent'] ); ?>%"></span>
		</div>
		<strong class="cdc-sync-progress__pct" data-cbc-progress-pct><?php echo esc_html( $cbc_p['percent'] . '%' ); ?></strong>
	</div>
</div>
<div class="cdc-notice" data-cbc-progress-result="<?php echo esc_attr( $cbc_row['id'] ); ?>" hidden role="status">
	<span class="cdc-notice__icon dashicons dashicons-yes" data-cbc-alert-icon></span>
	<p data-cbc-progress-text></p>
	<button type="button" class="cdc-notice__close" data-cbc-alert-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php endforeach; ?>
