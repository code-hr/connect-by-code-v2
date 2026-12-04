<?php
/**
 * Napredak uvoza po dobavljaču, uz obavijest kad uvoz završi dok je stranica otvorena.
 *
 * @var list<array<string, mixed>> $cbc_rows Imports::rows().
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

foreach ( $cbc_rows as $cbc_row ) :
	$cbc_import = is_array( $cbc_row['import'] ) ? $cbc_row['import'] : null;
	$cbc_busy   = null !== $cbc_import && $cbc_import['busy'];
	$cbc_soft   = null !== $cbc_import && ! empty( $cbc_import['soft'] );
	$cbc_pct    = null !== $cbc_import && ! $cbc_soft ? (int) $cbc_import['percent'] : 0;
	?>
<div class="cdc-sync-progress<?php echo $cbc_soft ? ' is-soft' : ''; ?>" data-cbc-import="<?php echo esc_attr( $cbc_row['id'] ); ?>"<?php echo $cbc_busy ? '' : ' hidden'; ?>>
	<div class="cdc-sync-progress__head">
		<span class="cdc-sync-progress__icon" aria-hidden="true">
			<span class="dashicons dashicons-update"></span>
		</span>
		<div class="cdc-sync-progress__copy">
			<h2 data-cbc-import-title>
				<?php echo esc_html( ( null !== $cbc_import ? $cbc_import['label'] : __( 'Uvoz u tijeku', 'connect-by-code' ) ) . ': ' . $cbc_row['label'] ); ?>
			</h2>
			<p data-cbc-import-phase><?php echo esc_html( null !== $cbc_import ? $cbc_import['phase'] : '' ); ?></p>
		</div>
	</div>
	<div class="cdc-sync-progress__bar-row">
		<div class="cdc-sync-progress__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"
			aria-valuenow="<?php echo esc_attr( (string) $cbc_pct ); ?>" data-cbc-import-bar>
			<span class="cdc-sync-progress__fill" data-cbc-import-fill style="width:<?php echo esc_attr( $cbc_soft ? '100' : (string) $cbc_pct ); ?>%"></span>
		</div>
		<strong class="cdc-sync-progress__pct" data-cbc-import-pct><?php echo esc_html( $cbc_soft ? '' : $cbc_pct . '%' ); ?></strong>
	</div>
	<div class="cdc-sync-progress__meta">
		<span class="cdc-sync-progress__times">
			<?php echo esc_html__( 'Prošlo vremena:', 'connect-by-code' ); ?>
			<strong data-cbc-import-elapsed><?php echo esc_html( null !== $cbc_import ? $cbc_import['elapsed'] : '0 s' ); ?></strong>
			<span class="cdc-sync-progress__sep" aria-hidden="true">|</span>
			<?php echo esc_html__( 'Procijenjeno preostalo:', 'connect-by-code' ); ?>
			<strong data-cbc-import-remaining><?php echo esc_html( null !== $cbc_import ? $cbc_import['remaining'] : '—' ); ?></strong>
		</span>
	</div>
</div>
<div class="cdc-notice cdc-notice--success" data-cbc-import-result="<?php echo esc_attr( $cbc_row['id'] ); ?>" hidden role="status">
	<span class="cdc-notice__icon dashicons dashicons-yes"></span>
	<p data-cbc-import-result-text></p>
	<button type="button" class="cdc-notice__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php endforeach; ?>
