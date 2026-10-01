<?php
/**
 * Logovi — povijest veza, kataloga i izmjena dobavljača.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Logs\Log_Store;

defined( 'ABSPATH' ) || exit;

$cbc_type        = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
$cbc_supplier_id = isset( $_GET['supplier'] ) ? (int) $_GET['supplier'] : 0;
$cbc_search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
$cbc_paged       = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
$cbc_cleared     = isset( $_GET['cbc_cleared'] );

if ( ! in_array( $cbc_type, array( 'error', 'connection', 'catalog', 'supplier', 'import' ), true ) ) {
	$cbc_type = '';
}

$cbc_result = Log_Store::query(
	array(
		'type'        => $cbc_type,
		'supplier_id' => $cbc_supplier_id,
		's'           => $cbc_search,
		'page'        => $cbc_paged,
	)
);

$cbc_rows     = $cbc_result['rows'];
$cbc_total    = (int) $cbc_result['total'];
$cbc_page     = (int) $cbc_result['page'];
$cbc_pages    = (int) $cbc_result['pages'];
$cbc_stats    = Log_Store::counts();
$cbc_counts   = $cbc_repository->status_counts();
$cbc_list     = $cbc_repository->all();
$cbc_alive    = array();
$cbc_filtered = '' !== $cbc_type || $cbc_supplier_id > 0 || '' !== $cbc_search;

foreach ( $cbc_list as $cbc_sup ) {
	$cbc_alive[ (int) $cbc_sup['id'] ] = true;
}

$cbc_query = array( 'page' => 'connect-by-code-logs' );

if ( $cbc_supplier_id > 0 ) {
	$cbc_query['supplier'] = $cbc_supplier_id;
}

if ( '' !== $cbc_search ) {
	$cbc_query['s'] = $cbc_search;
}

$cbc_type_url = static function ( string $type ) use ( $cbc_query ): string {
	$args = $cbc_query;

	if ( '' !== $type ) {
		$args['type'] = $type;
	}

	return admin_url( 'admin.php?' . http_build_query( $args ) );
};

$cbc_page_url = static function ( int $page ) use ( $cbc_query, $cbc_type ): string {
	$args = $cbc_query;

	if ( '' !== $cbc_type ) {
		$args['type'] = $cbc_type;
	}

	if ( $page > 1 ) {
		$args['paged'] = $page;
	}

	return admin_url( 'admin.php?' . http_build_query( $args ) );
};

$cbc_filters = array(
	''           => array( __( 'Svi', 'connect-by-code' ), (int) $cbc_stats['types']['all'] ),
	'error'      => array( __( 'Greške', 'connect-by-code' ), (int) $cbc_stats['types']['error'] ),
	'connection' => array( __( 'Veza', 'connect-by-code' ), (int) $cbc_stats['types']['connection'] ),
	'catalog'    => array( __( 'Katalog', 'connect-by-code' ), (int) $cbc_stats['types']['catalog'] ),
	'supplier'   => array( __( 'Dobavljač', 'connect-by-code' ), (int) $cbc_stats['types']['supplier'] ),
	'import'     => array( __( 'Uvoz', 'connect-by-code' ), (int) ( $cbc_stats['types']['import'] ?? 0 ) ),
);

$cbc_last_catalog = (string) $cbc_stats['last_catalog'];
$cbc_errors_7d    = (int) $cbc_stats['errors_7d'];
$cbc_today        = (int) $cbc_stats['today'];
$cbc_live_errors  = (int) $cbc_counts['error'];

$cbc_head_title    = 'Logovi';
$cbc_head_subtitle = 'Povijest veza, kataloga i izmjena dobavljača.';
$cbc_head_new_url  = '';
$cbc_head_extra    = '';

if ( (int) $cbc_stats['types']['all'] > 0 ) {
	ob_start();
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-logs-clear">
		<input type="hidden" name="action" value="cbc_clear_logs">
		<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
		<button type="submit" class="cdc-btn cdc-btn--ghost"
			data-cdc-confirm-title="<?php echo esc_attr__( 'Obriši logove', 'connect-by-code' ); ?>"
			data-cdc-confirm="<?php echo esc_attr__( 'Obrisati sve zapise? Ovo se ne može poništiti.', 'connect-by-code' ); ?>"
			data-cdc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>"
			data-cdc-confirm-danger>
			<span class="dashicons dashicons-trash"></span>
			<?php echo esc_html__( 'Obriši logove', 'connect-by-code' ); ?>
		</button>
	</form>
	<?php
	$cbc_head_extra = ob_get_clean();
}
?>
<div class="wrap cdc-logs">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<?php if ( $cbc_cleared ) : ?>
	<div class="cdc-notice cdc-notice--success" role="status">
		<span class="cdc-notice__icon dashicons dashicons-yes"></span>
		<p><?php echo esc_html__( 'Logovi su obrisani.', 'connect-by-code' ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>
	<?php endif; ?>

	<div class="cdc-stats">
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-media-text"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Događaji danas', 'connect-by-code' ); ?></span>
					<strong><?php echo (int) $cbc_today; ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot <?php echo 0 === $cbc_today ? 'is-muted' : 'is-ok'; ?>">
				<?php if ( 0 === $cbc_today ) : ?>
				<span class="dashicons dashicons-clock"></span>
				<span><?php echo esc_html__( 'Još nema zapisa danas', 'connect-by-code' ); ?></span>
				<?php else : ?>
				<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
				<span><?php echo esc_html__( 'Aktivnost u tijeku', 'connect-by-code' ); ?></span>
				<?php endif; ?>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-warning"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Greške (7 dana)', 'connect-by-code' ); ?></span>
					<strong><?php echo (int) $cbc_errors_7d; ?></strong>
				</div>
			</div>
			<?php if ( $cbc_errors_7d > 0 ) : ?>
			<p class="cdc-stats__foot">
				<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
				<span><?php echo esc_html__( 'Provjeri veze i katalog', 'connect-by-code' ); ?></span>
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
					<span><?php echo esc_html__( 'Zadnji katalog', 'connect-by-code' ); ?></span>
					<strong<?php echo '' === $cbc_last_catalog ? ' class="is-empty"' : ''; ?>>
						<?php echo '' === $cbc_last_catalog ? '&mdash;' : esc_html( mysql2date( 'j.n. H:i', $cbc_last_catalog ) ); ?>
					</strong>
				</div>
			</div>
			<p class="cdc-stats__foot <?php echo '' === $cbc_last_catalog ? 'is-muted' : ''; ?>">
				<span class="dashicons dashicons-clock"></span>
				<?php if ( '' === $cbc_last_catalog ) : ?>
				<span><?php echo esc_html__( 'Katalog još nije osvježen', 'connect-by-code' ); ?></span>
				<?php else : ?>
				<span><?php echo esc_html( mysql2date( 'j.n.Y. H:i', $cbc_last_catalog ) ); ?></span>
				<?php endif; ?>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-groups"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Dobavljači s greškom', 'connect-by-code' ); ?></span>
					<strong><?php echo (int) $cbc_live_errors; ?></strong>
				</div>
			</div>
			<?php if ( $cbc_live_errors > 0 ) : ?>
			<p class="cdc-stats__foot">
				<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
				<span><?php echo esc_html__( 'Otvoreni problemi veze', 'connect-by-code' ); ?></span>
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
			<?php foreach ( $cbc_filters as $cbc_key => $cbc_filter ) : ?>
			<a class="cdc-btn cdc-btn--ghost<?php echo $cbc_type === $cbc_key ? ' active' : ''; ?>"
				href="<?php echo esc_url( $cbc_type_url( $cbc_key ) ); ?>">
				<span><?php echo esc_html( $cbc_filter[0] ); ?> <small>(<?php echo (int) $cbc_filter[1]; ?>)</small></span>
			</a>
			<?php endforeach; ?>
		</div>
		<form class="cdc-logs__tools" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="connect-by-code-logs">
			<?php if ( '' !== $cbc_type ) : ?>
			<input type="hidden" name="type" value="<?php echo esc_attr( $cbc_type ); ?>">
			<?php endif; ?>
			<?php
			$cbc_supplier_label = __( 'Svi dobavljači', 'connect-by-code' );
			foreach ( $cbc_list as $cbc_sup ) {
				if ( $cbc_supplier_id === (int) $cbc_sup['id'] ) {
					$cbc_supplier_label = (string) $cbc_sup['name'];
					break;
				}
			}
			$cbc_chevron = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
			?>
			<div class="cdc-dropdown" aria-label="<?php echo esc_attr__( 'Dobavljač', 'connect-by-code' ); ?>">
				<input type="hidden" name="supplier" value="<?php echo (int) $cbc_supplier_id; ?>">
				<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
					<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_supplier_label ); ?></span>
					<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</button>
				<ul class="cdc-dropdown__menu" role="listbox">
					<li class="cdc-dropdown__option<?php echo 0 === $cbc_supplier_id ? ' is-selected' : ''; ?>"
						role="option" data-value="0"
						aria-selected="<?php echo 0 === $cbc_supplier_id ? 'true' : 'false'; ?>">
						<?php echo esc_html__( 'Svi dobavljači', 'connect-by-code' ); ?>
					</li>
					<?php foreach ( $cbc_list as $cbc_sup ) : ?>
					<li class="cdc-dropdown__option<?php echo $cbc_supplier_id === (int) $cbc_sup['id'] ? ' is-selected' : ''; ?>"
						role="option" data-value="<?php echo (int) $cbc_sup['id']; ?>"
						aria-selected="<?php echo $cbc_supplier_id === (int) $cbc_sup['id'] ? 'true' : 'false'; ?>">
						<?php echo esc_html( (string) $cbc_sup['name'] ); ?>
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

	<div class="cdc-table<?php echo empty( $cbc_rows ) ? '' : ' has-foot'; ?>">
		<table class="cdc-data-table cdc-logs-table">
			<thead>
				<tr>
					<th class="cdc-logs-table__time"><?php echo esc_html__( 'Vrijeme', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__supplier"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__type"><?php echo esc_html__( 'Vrsta', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__message"><?php echo esc_html__( 'Poruka', 'connect-by-code' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $cbc_rows ) ) : ?>
				<tr class="cdc-data-table__empty-row">
					<td colspan="4">
						<div class="cdc-data-table__empty">
							<img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>"
								alt="<?php echo esc_attr__( 'Još nema zapisa', 'connect-by-code' ); ?>">
							<div class="cdc-data-table__empty-content">
								<?php if ( $cbc_filtered ) : ?>
								<strong><?php echo esc_html__( 'Nema zapisa za ovaj filter', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Promijenite filter, dobavljača ili pretragu da vidite ostale događaje.', 'connect-by-code' ); ?></p>
								<div class="cdc-data-table__actions">
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-logs' ) ); ?>"
										class="cdc-btn cdc-btn--primary">
										<span><?php echo esc_html__( 'Prikaži sve', 'connect-by-code' ); ?></span>
									</a>
								</div>
								<?php else : ?>
								<strong><?php echo esc_html__( 'Još nema zapisa', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Pojavit će se nakon testa veze ili osvježavanja kataloga.', 'connect-by-code' ); ?></p>
								<div class="cdc-data-table__actions">
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-suppliers' ) ); ?>"
										class="cdc-btn cdc-btn--primary">
										<span class="dashicons dashicons-groups"></span>
										<span><?php echo esc_html__( 'Dobavljači', 'connect-by-code' ); ?></span>
									</a>
									<?php if ( $cbc_repository->slot_open_for() ) : ?>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
										class="cdc-btn cdc-btn--ghost">
										<span><?php echo esc_html__( 'Novi dobavljač', 'connect-by-code' ); ?></span>
									</a>
									<?php endif; ?>
								</div>
								<div class="info-sections">
									<div class="info-section">
										<span class="dashicons dashicons-admin-plugins"></span>
										<p><?php echo esc_html__( 'Test veze i greške prijave', 'connect-by-code' ); ?></p>
									</div>
									<div class="info-section">
										<span class="dashicons dashicons-update"></span>
										<p><?php echo esc_html__( 'Osvježavanje kataloga', 'connect-by-code' ); ?></p>
									</div>
									<div class="info-section">
										<span class="dashicons dashicons-admin-generic"></span>
										<p><?php echo esc_html__( 'Pauza i brisanje dobavljača', 'connect-by-code' ); ?></p>
									</div>
								</div>
								<?php endif; ?>
							</div>
						</div>
					</td>
				</tr>
				<?php else : ?>
					<?php foreach ( $cbc_rows as $cbc_row ) : ?>
						<?php
						$cbc_sid     = (int) $cbc_row['supplier_id'];
						$cbc_name    = (string) $cbc_row['supplier_name'];
						$cbc_exists  = $cbc_sid > 0 && isset( $cbc_alive[ $cbc_sid ] );
						$cbc_detail  = $cbc_exists
							? admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_sid )
							: '';
						?>
				<tr class="<?php echo $cbc_row['is_error'] ? 'is-error' : ''; ?>">
					<td class="cdc-logs-table__time">
						<time datetime="<?php echo esc_attr( (string) $cbc_row['created_at'] ); ?>">
							<?php echo esc_html( mysql2date( 'j.n.Y. H:i', (string) $cbc_row['created_at'] ) ); ?>
						</time>
					</td>
					<td class="cdc-logs-table__supplier">
						<?php if ( $cbc_exists ) : ?>
						<a href="<?php echo esc_url( $cbc_detail ); ?>"><?php echo esc_html( $cbc_name ); ?></a>
						<?php else : ?>
						<?php echo esc_html( '' !== $cbc_name ? $cbc_name : '—' ); ?>
						<?php endif; ?>
					</td>
					<td class="cdc-logs-table__type">
						<span class="cdc-logs-badge cdc-logs-badge--<?php echo esc_attr( (string) $cbc_row['type'] ); ?><?php echo $cbc_row['is_error'] ? ' is-error' : ''; ?>">
							<?php echo esc_html( (string) $cbc_row['type_label'] ); ?>
						</span>
					</td>
					<td class="cdc-logs-table__message">
						<strong><?php echo esc_html( (string) $cbc_row['title'] ); ?></strong>
						<span><?php echo esc_html( (string) $cbc_row['message'] ); ?></span>
					</td>
				</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $cbc_rows ) ) : ?>
		<div class="cdc-logs-table__foot">
			<p>
				<?php
				printf(
					/* translators: 1: shown, 2: total */
					esc_html__( 'Prikazano %1$s od %2$s zapisa', 'connect-by-code' ),
					esc_html( (string) count( $cbc_rows ) ),
					esc_html( (string) $cbc_total )
				);
				?>
			</p>
			<?php if ( $cbc_pages > 1 ) : ?>
			<nav class="cdc-logs-table__pager" aria-label="<?php echo esc_attr__( 'Stranice logova', 'connect-by-code' ); ?>">
				<?php if ( $cbc_page > 1 ) : ?>
				<a href="<?php echo esc_url( $cbc_page_url( $cbc_page - 1 ) ); ?>">&lt;</a>
				<?php else : ?>
				<span class="is-disabled">&lt;</span>
				<?php endif; ?>
				<?php
				$cbc_from = max( 1, $cbc_page - 2 );
				$cbc_to   = min( $cbc_pages, $cbc_from + 4 );
				$cbc_from = max( 1, $cbc_to - 4 );
				for ( $cbc_i = $cbc_from; $cbc_i <= $cbc_to; $cbc_i++ ) :
					if ( $cbc_i === $cbc_page ) :
				?>
				<span class="is-current" aria-current="page"><?php echo (int) $cbc_i; ?></span>
				<?php else : ?>
				<a href="<?php echo esc_url( $cbc_page_url( $cbc_i ) ); ?>"><?php echo (int) $cbc_i; ?></a>
				<?php
					endif;
				endfor;
				?>
				<?php if ( $cbc_page < $cbc_pages ) : ?>
				<a href="<?php echo esc_url( $cbc_page_url( $cbc_page + 1 ) ); ?>">&gt;</a>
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
