<?php
/**
 * Tab Pregled: proizvodi, ciklusi, status, upozorenja, ručno pokretanje i zadnji zapisi u logu.
 *
 * @var string $cbc_supplier_id
 * @var array  $cbc_row Supplier_List::rows() row.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

$cbc_busy   = $cbc_row['progress']['running'];
$cbc_cycles = array(
	'offer'   => __( 'Cijene i zalihe', 'connect-by-code' ),
	'content' => __( 'Sadržaj', 'connect-by-code' ),
);
$cbc_levels = array(
	'info'    => __( 'Info', 'connect-by-code' ),
	'warning' => __( 'Upozorenje', 'connect-by-code' ),
	'error'   => __( 'Greška', 'connect-by-code' ),
);
?>
<div class="cdc-supplier-overview">
	<div class="cdc-stats">
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-products"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'U trgovini', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_row['products'] ? number_format_i18n( $cbc_row['products'] ) : '—' ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted"><span><?php echo esc_html( $cbc_row['source'] ); ?></span></p>
		</section>
		<?php foreach ( $cbc_cycles as $cbc_kind => $cbc_label ) : ?>
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-<?php echo 'offer' === $cbc_kind ? 'money-alt' : 'media-document'; ?>"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html( $cbc_label ); ?></span>
					<strong><?php echo esc_html( $cbc_row['cycles'][ $cbc_kind ]['last'] ?? '—' ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted"><span><?php echo esc_html( trim( ( $cbc_row['cycles'][ $cbc_kind ]['every'] ?? '' ) . ', ' . ( $cbc_row['cycles'][ $cbc_kind ]['next'] ?? '' ), ', ' ) ); ?></span></p>
		</section>
		<?php endforeach; ?>
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-heart"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_row['status']['label'] ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted"><span><?php echo esc_html( $cbc_row['status']['title'] ); ?></span></p>
		</section>
	</div>

	<div class="cdc-wizard-card">
		<div class="cdc-wizard-card__head">
			<span class="dashicons dashicons-update"></span>
			<div class="cdc-wizard-card__title">
				<strong><?php echo esc_html__( 'Pokreni sada', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Radi i kad je raspored isključen. Napredak se vidi iznad.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="cdc-wizard-card__body"><div style="display:flex;flex-wrap:wrap;gap:8px">
			<?php foreach ( array( 'offer' => __( 'Cijene i zalihe', 'connect-by-code' ), 'content' => __( 'Sadržaj kataloga', 'connect-by-code' ), 'full' => __( 'Puni uvoz', 'connect-by-code' ) ) as $cbc_kind => $cbc_label ) : ?>
			<button type="button" class="cdc-btn <?php echo 'offer' === $cbc_kind ? 'cdc-btn--primary' : 'cdc-btn--ghost'; ?>" data-cbc-run="<?php echo esc_attr( $cbc_supplier_id ); ?>" data-cbc-run-kind="<?php echo esc_attr( $cbc_kind ); ?>" <?php disabled( $cbc_busy ); ?>>
				<span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php echo esc_html( $cbc_label ); ?>
			</button>
			<?php endforeach; ?>
		</div></div>
	</div>

	<?php foreach ( $cbc_row['warnings'] as $cbc_notice_message ) : ?>
		<?php
		$cbc_notice_type = 'warning';
		include CBC_PATH . 'templates/partial-notice.php';
		?>
	<?php endforeach; ?>

	<h3 class="cdc-wizard-section-title"><?php echo esc_html__( 'Zadnji događaji', 'connect-by-code' ); ?>
		<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Admin::url( Admin::LOGS_PAGE, array( 'supplier' => $cbc_supplier_id ) ) ); ?>"><?php echo esc_html__( 'Svi zapisi', 'connect-by-code' ); ?> &rarr;</a>
	</h3>
	<div class="cdc-table">
		<table class="cdc-data-table">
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
					<td><span class="cdc-logs-badge<?php echo 'error' === $cbc_entry['level'] ? ' is-error' : ''; ?>"><?php echo esc_html( $cbc_levels[ $cbc_entry['level'] ] ?? $cbc_entry['level'] ); ?></span></td>
					<td><code><?php echo esc_html( $cbc_entry['event'] ); ?></code></td>
					<td><?php echo esc_html( $cbc_entry['message'] ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
</div>
