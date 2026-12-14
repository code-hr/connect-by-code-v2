<?php
/**
 * Tab Pregled: products, cycles, status, warnings, run now and the latest log entries.
 *
 * @var string $cbc_supplier_id
 * @var array  $cbc_row Supplier_List::rows() row.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Lifecycle;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

$cbc_busy   = $cbc_row['progress']['running'];
$cbc_cycles = array(
	'offer'   => array( 'money', __( 'Cijene i zalihe', 'connect-by-code' ) ),
	'content' => array( 'document', __( 'Sadržaj', 'connect-by-code' ) ),
);
$cbc_runs   = array(
	'offer'   => __( 'Cijene i zalihe', 'connect-by-code' ),
	'content' => __( 'Sadržaj kataloga', 'connect-by-code' ),
	'full'    => __( 'Puni uvoz', 'connect-by-code' ),
);
$cbc_levels = array(
	'info'    => __( 'Info', 'connect-by-code' ),
	'warning' => __( 'Upozorenje', 'connect-by-code' ),
	'error'   => __( 'Greška', 'connect-by-code' ),
);
?>
<div class="supplier__summary">
	<?php
	// Warnings first, under the shell's alerts; products without an offer with the current count and the way to Postavke.
	foreach ( Alerts::all()[ $cbc_supplier_id ] ?? array() as $cbc_code => $cbc_alert ) {
		if ( 'migration' === $cbc_code ) {
			continue; // The page header already lists every migration difference.
		}

		$cbc_alert_type = 'warning';
		[ $cbc_alert_title, $cbc_alert_message ] = 'lifecycle' === $cbc_code ? Lifecycle::notice( Lifecycle::orphan_count( $cbc_supplier_id ) ) : array( '', $cbc_alert['message'] );
		$cbc_alert_url   = 'lifecycle' === $cbc_code ? Supplier_Page::url( $cbc_supplier_id, 'settings' ) . '#cbc-supplier-effect' : '';
		$cbc_alert_label = __( 'Pregledaj učinak u postavkama', 'connect-by-code' );
		include CBC_PATH . 'templates/partials/alert.php';
	}
	unset( $cbc_alert_title, $cbc_alert_url, $cbc_alert_label );
	?>

	<div class="stats">
		<section class="stats__card">
			<div class="stats__top">
				<div>
					<span><?php echo esc_html__( 'U trgovini', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_row['products'] ? number_format_i18n( $cbc_row['products'] ) : '—' ); ?></strong>
				</div>
			</div>
			<p class="stats__foot is-muted"><?php echo esc_html( $cbc_row['source'] ); ?></p>
		</section>
		<?php foreach ( $cbc_cycles as $cbc_kind => [ $cbc_icon, $cbc_label ] ) : ?>
		<section class="stats__card stats__card--<?php echo esc_attr( $cbc_icon ); ?>">
			<div class="stats__top">
				<div>
					<span><?php echo esc_html( $cbc_label ); ?></span>
					<strong><?php echo esc_html( $cbc_row['cycles'][ $cbc_kind ]['last'] ?? '—' ); ?></strong>
				</div>
			</div>
			<p class="stats__foot is-muted"><?php echo esc_html( trim( ( $cbc_row['cycles'][ $cbc_kind ]['every'] ?? '' ) . ', ' . ( $cbc_row['cycles'][ $cbc_kind ]['next'] ?? '' ), ', ' ) ); ?></p>
		</section>
		<?php endforeach; ?>
		<section class="stats__card stats__card--heart">
			<div class="stats__top">
				<div>
					<span><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_row['status']['label'] ); ?></strong>
				</div>
			</div>
			<p class="stats__foot is-muted"><?php echo esc_html( $cbc_row['status']['title'] ); ?></p>
		</section>
	</div>

	<div class="panel">
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Pokreni sada', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Radi i kad je raspored isključen. Napredak se vidi iznad.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="supplier__run">
				<?php foreach ( $cbc_runs as $cbc_kind => $cbc_label ) : ?>
				<button type="button" class="btn <?php echo 'offer' === $cbc_kind ? 'btn--primary' : 'btn--ghost'; ?> btn--play" data-cbc-run="<?php echo esc_attr( $cbc_supplier_id ); ?>" data-cbc-run-kind="<?php echo esc_attr( $cbc_kind ); ?>" <?php disabled( $cbc_busy ); ?>><?php echo esc_html( $cbc_label ); ?></button>
				<?php endforeach; ?>
			</div>
		</div>
	</div>

	<h3 class="supplier__subtitle"><?php echo esc_html__( 'Zadnji događaji', 'connect-by-code' ); ?>
		<a class="btn btn--link" href="<?php echo esc_url( Admin::url( Admin::LOGS_PAGE, array( 'supplier' => $cbc_supplier_id ) ) ); ?>"><?php echo esc_html__( 'Svi zapisi', 'connect-by-code' ); ?></a>
	</h3>
	<table class="table">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Vrijeme', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Razina', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Događaj', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Poruka', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( Log::query( array( 'supplier' => $cbc_supplier_id, 'limit' => 10 ) ) as $cbc_entry ) : ?>
			<tr>
				<td><?php echo esc_html( mysql2date( 'j.n.Y. H:i', $cbc_entry['created'] ) ); ?></td>
				<td><span class="supplier__level<?php echo 'error' === $cbc_entry['level'] ? ' is-error' : ''; ?>"><?php echo esc_html( $cbc_levels[ $cbc_entry['level'] ] ?? $cbc_entry['level'] ); ?></span></td>
				<td><code><?php echo esc_html( $cbc_entry['event'] ); ?></code></td>
				<td><?php echo esc_html( $cbc_entry['message'] ); ?></td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</div>
