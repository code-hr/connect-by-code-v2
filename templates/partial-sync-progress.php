<?php
/**
 * Combined sync progress on Pregled.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

$cbc_board     = Runner::board();
$cbc_sync      = is_array( $cbc_board['combined'] ?? null ) ? $cbc_board['combined'] : array();
$cbc_sync_jobs = is_array( $cbc_board['jobs'] ?? null ) ? $cbc_board['jobs'] : array();
$cbc_sync_pct  = (int) ( $cbc_sync['pct'] ?? 0 );
$cbc_sync_on   = ! empty( $cbc_sync_jobs );
?>
<div class="cdc-sync-progress" data-cbc-sync-progress<?php echo $cbc_sync_on ? '' : ' hidden'; ?>>
	<div class="cdc-sync-progress__head">
		<span class="cdc-sync-progress__icon" aria-hidden="true">
			<span class="dashicons dashicons-update"></span>
		</span>
		<div class="cdc-sync-progress__copy">
			<h2><?php echo esc_html__( 'Sinkronizacija u tijeku', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Sinkronizacija se izvršava u pozadini.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="cdc-sync-progress__bar-row">
		<div class="cdc-sync-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"
			aria-valuenow="<?php echo $cbc_sync_pct; ?>" data-cbc-sync-bar>
			<span class="cdc-sync-progress__fill" data-cbc-sync-fill
				style="width:<?php echo $cbc_sync_pct; ?>%"></span>
		</div>
		<strong class="cdc-sync-progress__pct" data-cbc-sync-pct><?php echo $cbc_sync_pct; ?>%</strong>
	</div>
	<div class="cdc-sync-progress__meta">
		<span data-cbc-sync-phase><?php echo esc_html( (string) ( $cbc_sync['phase_label'] ?? '' ) ); ?></span>
		<span class="cdc-sync-progress__times">
			<?php echo esc_html__( 'Prošlo vremena:', 'connect-by-code' ); ?>
			<strong data-cbc-sync-elapsed><?php echo esc_html( (string) ( $cbc_sync['elapsed_label'] ?? '0 s' ) ); ?></strong>
			<span class="cdc-sync-progress__sep" aria-hidden="true">|</span>
			<?php echo esc_html__( 'Procijenjeno preostalo:', 'connect-by-code' ); ?>
			<strong data-cbc-sync-remaining><?php echo esc_html( (string) ( $cbc_sync['remaining_label'] ?? '—' ) ); ?></strong>
		</span>
	</div>
</div>
<div class="cdc-notice cdc-notice--success" data-cbc-sync-result="ok" hidden role="status">
	<span class="cdc-notice__icon dashicons dashicons-yes"></span>
	<p data-cbc-sync-result-text></p>
	<button type="button" class="cdc-notice__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<div class="cdc-notice cdc-notice--error" data-cbc-sync-result="fail" hidden role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p data-cbc-sync-result-text></p>
	<button type="button" class="cdc-notice__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
