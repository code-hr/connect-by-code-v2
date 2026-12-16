<?php
/**
 * Logovi — veze, katalozi, cijene i zalihe, dobavljači, uvozi i licenca.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters of a read-only page.
$cbc_type     = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
$cbc_supplier = isset( $_GET['supplier'] ) ? sanitize_key( wp_unslash( $_GET['supplier'] ) ) : '';
$cbc_search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
$cbc_paged    = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
// phpcs:enable

$cbc_filters = array(
	''      => __( 'Svi', 'connect-by-code' ),
	'error' => __( 'Greške', 'connect-by-code' ),
) + Log::types();

$cbc_suppliers = array( '0' => __( 'Svi dobavljači', 'connect-by-code' ) );

foreach ( Sources::all() as $cbc_id => $cbc_source ) {
	$cbc_suppliers[ (string) $cbc_id ] = (string) $cbc_source['label'];
}

$cbc_suppliers += Log::suppliers();

if ( ! isset( $cbc_filters[ $cbc_type ] ) ) {
	$cbc_type = '';
}

if ( ! isset( $cbc_suppliers[ $cbc_supplier ] ) || '0' === $cbc_supplier ) {
	$cbc_supplier = '';
}

$cbc_args = array(
	'type'     => $cbc_type,
	'supplier' => $cbc_supplier,
	's'        => $cbc_search,
	'page'     => $cbc_paged,
);

$cbc_logs     = Log::query( $cbc_args );
$cbc_counts   = Log::counts( $cbc_args );
$cbc_summary  = Log::summary();
$cbc_problems = Alerts::problems();
$cbc_filtered = '' !== $cbc_type || '' !== $cbc_supplier || '' !== $cbc_search;

$cbc_url = static function ( array $changes ) use ( $cbc_args ): string {
	$args = array_filter(
		array(
			'page'     => 'connect-by-code-logs',
			'type'     => $changes['type'] ?? $cbc_args['type'],
			'supplier' => $cbc_args['supplier'],
			's'        => $cbc_args['s'],
			'paged'    => $changes['paged'] ?? 0,
		)
	);

	if ( isset( $args['paged'] ) && 1 === $args['paged'] ) {
		unset( $args['paged'] );
	}

	return admin_url( 'admin.php?' . http_build_query( $args ) );
};

$cbc_head_title    = 'Logovi';
$cbc_head_subtitle = 'Uvozi, ažuriranja, dobavljači i licenca. Čuvaju se 30 dana.';
$cbc_head_new_url  = '';
$cbc_head_extra    = ! current_user_can( Admin::ADMIN ) ? '' : '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
	. '<input type="hidden" name="action" value="cbc_clear_logs">'
	. wp_nonce_field( Admin::NONCE, 'cbc_nonce', true, false )
	. '<button type="submit" class="cdc-btn cdc-btn--ghost" data-cdc-confirm="' . esc_attr__( 'Brišu se svi zapisi. To se ne može poništiti.', 'connect-by-code' ) . '" data-cdc-confirm-title="' . esc_attr__( 'Očistiti logove?', 'connect-by-code' ) . '" data-cdc-confirm-ok="' . esc_attr__( 'Očisti', 'connect-by-code' ) . '" data-cdc-confirm-danger>'
	. '<span class="dashicons dashicons-trash"></span> '
	. esc_html__( 'Očisti logove', 'connect-by-code' )
	. '</button></form>';
$cbc_chevron       = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
$cbc_cleared       = isset( $_GET['cbc_cleared'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- flash after POST.
?>
<div class="wrap cdc-logs">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( $cbc_cleared ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Logovi su očišćeni.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<div class="cdc-stats">
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-media-text"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Događaji danas', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $cbc_summary['today'] ) ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-clock"></span>
				<span><?php echo esc_html( $cbc_summary['today'] > 0 ? __( 'Uvozi, ažuriranja i greške, od ponoći', 'connect-by-code' ) : __( 'Danas još bez zapisa', 'connect-by-code' ) ); ?></span>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-warning"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Greške (7 dana)', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $cbc_summary['errors'] ) ); ?></strong>
				</div>
			</div>
			<?php if ( $cbc_summary['errors'] > 0 ) : ?>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-filter"></span>
				<span><a href="<?php echo esc_url( $cbc_url( array( 'type' => 'error' ) ) ); ?>"><?php echo esc_html__( 'Prikaži greške', 'connect-by-code' ); ?></a></span>
			</p>
			<?php else : ?>
			<p class="cdc-stats__foot is-ok">
				<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
				<span><?php echo esc_html__( 'Bez grešaka', 'connect-by-code' ); ?></span>
			</p>
			<?php endif; ?>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-update"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Zadnji upis', 'connect-by-code' ); ?></span>
					<?php if ( null !== $cbc_summary['import'] ) : ?>
					<strong><?php echo esc_html( Format::when( (int) $cbc_summary['import']['time'] ) ); ?></strong>
					<?php else : ?>
					<strong class="is-empty">&mdash;</strong>
					<?php endif; ?>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-clock"></span>
				<span><?php echo esc_html( null !== $cbc_summary['import'] ? ( '' !== (string) $cbc_summary['import']['message'] ? (string) $cbc_summary['import']['message'] : (string) $cbc_summary['import']['label'] ) : __( 'Proizvodi još nisu upisani', 'connect-by-code' ) ); ?></span>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-groups"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Otvoreni problemi', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( count( $cbc_problems ) ) ); ?></strong>
				</div>
			</div>
			<?php if ( array() !== $cbc_problems ) : ?>
			<p class="cdc-stats__foot">
				<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
				<span>
					<?php
					$cbc_first = $cbc_problems[0];
					echo esc_html( ( '' !== $cbc_first['label'] ? $cbc_first['label'] . ': ' : '' ) . $cbc_first['title'] );
					?>
				</span>
			</p>
			<?php else : ?>
			<p class="cdc-stats__foot is-ok">
				<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
				<span><?php echo esc_html__( 'Svi dobavljači su u redu', 'connect-by-code' ); ?></span>
			</p>
			<?php endif; ?>
		</section>
	</div>

	<div class="cdc-filter-bar">
		<div class="cdc-filters">
			<?php foreach ( $cbc_filters as $cbc_key => $cbc_label ) : ?>
			<a class="cdc-btn cdc-btn--ghost<?php echo $cbc_type === $cbc_key ? ' active' : ''; ?>"
				href="<?php echo esc_url( $cbc_url( array( 'type' => $cbc_key ) ) ); ?>">
				<span><?php echo esc_html( $cbc_label ); ?> <small>(<?php echo esc_html( number_format_i18n( $cbc_counts[ $cbc_key ] ?? 0 ) ); ?>)</small></span>
			</a>
			<?php endforeach; ?>
		</div>
		<form class="cdc-logs__tools" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="connect-by-code-logs">
			<?php if ( '' !== $cbc_type ) : ?>
			<input type="hidden" name="type" value="<?php echo esc_attr( $cbc_type ); ?>">
			<?php endif; ?>
			<div class="cdc-dropdown" aria-label="<?php echo esc_attr__( 'Dobavljač', 'connect-by-code' ); ?>">
				<input type="hidden" name="supplier" value="<?php echo esc_attr( '' !== $cbc_supplier ? $cbc_supplier : '0' ); ?>">
				<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
					<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_suppliers[ '' !== $cbc_supplier ? $cbc_supplier : '0' ] ); ?></span>
					<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</button>
				<ul class="cdc-dropdown__menu" role="listbox">
					<?php foreach ( $cbc_suppliers as $cbc_key => $cbc_label ) : ?>
						<?php $cbc_on = (string) $cbc_key === ( '' !== $cbc_supplier ? $cbc_supplier : '0' ); ?>
					<li class="cdc-dropdown__option<?php echo $cbc_on ? ' is-selected' : ''; ?>" role="option" data-value="<?php echo esc_attr( (string) $cbc_key ); ?>" aria-selected="<?php echo $cbc_on ? 'true' : 'false'; ?>">
						<?php echo esc_html( $cbc_label ); ?>
					</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="cdc-search">
				<input type="text" name="s" value="<?php echo esc_attr( $cbc_search ); ?>"
					placeholder="<?php echo esc_attr__( 'Pretraži poruke…', 'connect-by-code' ); ?>">
				<button class="cdc-button" type="submit">
					<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
						<path
							d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
							stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
					</svg>
				</button>
			</div>
		</form>
	</div>

	<div class="cdc-table<?php echo array() !== $cbc_logs['rows'] ? ' has-foot' : ''; ?>">
		<table class="cdc-data-table cdc-logs-table">
			<thead>
				<tr>
					<th class="cdc-logs-table__time"><?php echo esc_html__( 'Vrijeme', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__duration"><?php echo esc_html__( 'Trajanje', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__supplier"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__type"><?php echo esc_html__( 'Vrsta', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__message"><?php echo esc_html__( 'Poruka', 'connect-by-code' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( array() === $cbc_logs['rows'] ) : ?>
				<tr class="cdc-data-table__empty-row">
					<td colspan="5">
						<div class="cdc-data-table__empty">
							<img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>"
								alt="<?php echo esc_attr__( 'Još nema zapisa', 'connect-by-code' ); ?>">
							<div class="cdc-data-table__empty-content">
								<?php if ( $cbc_filtered ) : ?>
								<strong><?php echo esc_html__( 'Nema zapisa za ovaj filter', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Promijeni filter, dobavljača ili pretragu da vidiš ostale događaje.', 'connect-by-code' ); ?></p>
								<div class="cdc-data-table__actions">
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-logs' ) ); ?>"
										class="cdc-btn cdc-btn--primary">
										<span><?php echo esc_html__( 'Prikaži sve', 'connect-by-code' ); ?></span>
									</a>
								</div>
								<?php else : ?>
								<strong><?php echo esc_html__( 'Još nema zapisa', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Pojavit će se kad trgovina uveze nove proizvode ili ažurira postojeće.', 'connect-by-code' ); ?></p>
								<div class="cdc-data-table__actions">
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-suppliers' ) ); ?>"
										class="cdc-btn cdc-btn--primary">
										<span class="dashicons dashicons-groups"></span>
										<span><?php echo esc_html__( 'Dobavljači', 'connect-by-code' ); ?></span>
									</a>
								</div>
								<div class="info-sections">
									<div class="info-section">
										<span class="dashicons dashicons-admin-plugins"></span>
										<p><?php echo esc_html__( 'Greške veze, kataloga i cijena', 'connect-by-code' ); ?></p>
									</div>
									<div class="info-section">
										<span class="dashicons dashicons-update"></span>
										<p><?php echo esc_html__( 'Ažurirane cijene i zalihe', 'connect-by-code' ); ?></p>
									</div>
									<div class="info-section">
										<span class="dashicons dashicons-products"></span>
										<p><?php echo esc_html__( 'Novi proizvodi u trgovini', 'connect-by-code' ); ?></p>
									</div>
								</div>
								<?php endif; ?>
							</div>
						</div>
					</td>
				</tr>
				<?php else : ?>
					<?php foreach ( $cbc_logs['rows'] as $cbc_row ) : ?>
				<tr class="<?php echo $cbc_row['is_error'] ? 'is-error' : ''; ?>">
					<td class="cdc-logs-table__time">
						<time datetime="<?php echo esc_attr( gmdate( 'c', (int) $cbc_row['time'] ) ); ?>" title="<?php echo esc_attr( Format::moment( (int) $cbc_row['time'] ) ); ?>">
							<?php echo esc_html( Format::when( (int) $cbc_row['time'] ) ); ?>
						</time>
					</td>
					<td class="cdc-logs-table__duration">
						<?php echo esc_html( null !== $cbc_row['seconds'] ? Format::duration( (int) $cbc_row['seconds'] ) : '—' ); ?>
					</td>
					<td class="cdc-logs-table__supplier">
						<?php if ( '' !== $cbc_row['supplier'] && null !== Sources::get( $cbc_row['supplier'] ) ) : ?>
						<a href="<?php echo esc_url( Supplier_Page::url( $cbc_row['supplier'] ) ); ?>"><?php echo esc_html( $cbc_row['label'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( '' !== $cbc_row['label'] ? $cbc_row['label'] : '—' ); ?>
						<?php endif; ?>
					</td>
					<td class="cdc-logs-table__type">
						<span class="cdc-logs-badge<?php echo $cbc_row['is_error'] ? ' is-error' : ''; ?>"><?php echo esc_html( $cbc_row['type_label'] ); ?></span>
					</td>
					<td class="cdc-logs-table__message">
						<strong><?php echo esc_html( $cbc_row['title'] ); ?></strong>
						<?php if ( '' !== $cbc_row['message'] ) : ?>
						<span><?php echo esc_html( $cbc_row['message'] ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( array() !== $cbc_logs['rows'] ) : ?>
		<div class="cdc-logs-table__foot">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: rows on this page, 2: all rows */
						__( 'Prikazano %1$s od %2$s zapisa', 'connect-by-code' ),
						number_format_i18n( count( $cbc_logs['rows'] ) ),
						number_format_i18n( $cbc_logs['total'] )
					)
				);
				?>
			</p>
			<?php if ( $cbc_logs['pages'] > 1 ) : ?>
			<nav class="cdc-logs-table__pager" aria-label="<?php echo esc_attr__( 'Stranice logova', 'connect-by-code' ); ?>">
				<?php
				$cbc_page = $cbc_logs['page'];
				$cbc_to   = min( $cbc_logs['pages'], max( 1, $cbc_page - 2 ) + 4 );
				$cbc_from = max( 1, $cbc_to - 4 );
				?>
				<?php if ( $cbc_page > 1 ) : ?>
				<a href="<?php echo esc_url( $cbc_url( array( 'paged' => $cbc_page - 1 ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Prethodna', 'connect-by-code' ); ?>">&lt;</a>
				<?php else : ?>
				<span class="is-disabled">&lt;</span>
				<?php endif; ?>
				<?php for ( $cbc_i = $cbc_from; $cbc_i <= $cbc_to; $cbc_i++ ) : ?>
					<?php if ( $cbc_i === $cbc_page ) : ?>
				<span class="is-current" aria-current="page"><?php echo esc_html( (string) $cbc_i ); ?></span>
					<?php else : ?>
				<a href="<?php echo esc_url( $cbc_url( array( 'paged' => $cbc_i ) ) ); ?>"><?php echo esc_html( (string) $cbc_i ); ?></a>
					<?php endif; ?>
				<?php endfor; ?>
				<?php if ( $cbc_page < $cbc_logs['pages'] ) : ?>
				<a href="<?php echo esc_url( $cbc_url( array( 'paged' => $cbc_page + 1 ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Sljedeća', 'connect-by-code' ); ?>">&gt;</a>
				<?php else : ?>
				<span class="is-disabled">&gt;</span>
				<?php endif; ?>
			</nav>
			<?php endif; ?>
		</div>
		<?php endif; ?>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
