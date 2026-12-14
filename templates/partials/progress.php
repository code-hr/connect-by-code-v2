<?php
/**
 * Progress of each supplier's cycle and the alert when "run now" fails; admin.js refreshes it through
 * cbc_progress. The result of a run is a server alert after the reload (Supplier_List::result_alert).
 * The wizard's probe uses the same bar with an empty id (no alert).
 *
 * @var list<array<string, mixed>> $cbc_rows Supplier_List::rows(), or the probe: id '', label '',
 *                                           progress (running, busy, percent, title, phase).
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

foreach ( $cbc_rows as $cbc_row ) :
	$cbc_p = $cbc_row['progress'];
	?>
<div class="progress" data-cbc-progress="<?php echo esc_attr( $cbc_row['id'] ); ?>"<?php echo $cbc_p['running'] ? '' : ' hidden'; ?>>
	<div class="progress__head">
		<span class="progress__icon" aria-hidden="true"></span>
		<div class="progress__copy">
			<h2><span data-cbc-progress-title><?php echo esc_html( $cbc_p['title'] ); ?></span><?php echo '' !== $cbc_row['label'] ? ': ' . esc_html( $cbc_row['label'] ) : ''; ?></h2>
			<p data-cbc-progress-phase><?php echo esc_html( $cbc_p['phase'] ); ?></p>
		</div>
	</div>
	<div class="progress__row">
		<div class="progress__bar<?php echo $cbc_p['busy'] ? ' is-busy' : ''; ?>" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( (string) $cbc_p['percent'] ); ?>" data-cbc-progress-bar>
			<span data-cbc-progress-fill style="width:<?php echo esc_attr( (string) ( $cbc_p['busy'] ? 30 : $cbc_p['percent'] ) ); ?>%"></span>
		</div>
		<strong data-cbc-progress-pct><?php echo esc_html( $cbc_p['busy'] ? '' : $cbc_p['percent'] . '%' ); ?></strong>
	</div>
</div>
<?php if ( '' !== $cbc_row['id'] ) : ?>
<div class="alert alert--error" role="alert" data-cbc-progress-result="<?php echo esc_attr( $cbc_row['id'] ); ?>" hidden>
	<span class="alert__icon" aria-hidden="true"></span>
	<p data-cbc-progress-text></p>
	<button type="button" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-cbc-alert-close></button>
</div>
<?php endif; ?>
<?php endforeach; ?>
