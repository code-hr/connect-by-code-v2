<?php
/**
 * Logovi: događaji svih dobavljača iz cbc_log, filtar po razini i dobavljaču, pretraga poruka,
 * 50 zapisa po stranici. Samo čitanje; poruke su maskirane već pri upisu (Log::mask).
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

$cbc_per   = 50;
$cbc_names = array( '' => __( 'Svi dobavljači', 'connect-by-code' ) );

foreach ( Profiles::all() as $cbc_id => $cbc_data ) {
	$cbc_names[ (string) $cbc_id ] = (string) ( $cbc_data['name'] ?? $cbc_id );
}

$cbc_levels = array(
	''        => __( 'Svi', 'connect-by-code' ),
	'error'   => __( 'Greške', 'connect-by-code' ),
	'warning' => __( 'Upozorenja', 'connect-by-code' ),
	'info'    => __( 'Info', 'connect-by-code' ),
);

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters of a read-only page.
$cbc_args = array(
	'supplier' => sanitize_key( wp_unslash( $_GET['supplier'] ?? '' ) ),
	'level'    => sanitize_key( wp_unslash( $_GET['level'] ?? '' ) ),
	'search'   => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
);
$cbc_paged = max( 1, absint( $_GET['paged'] ?? 1 ) );
// phpcs:enable

$cbc_args['supplier'] = isset( $cbc_names[ $cbc_args['supplier'] ] ) ? $cbc_args['supplier'] : '';
$cbc_args['level']    = isset( $cbc_levels[ $cbc_args['level'] ] ) ? $cbc_args['level'] : '';
$cbc_total            = Log::count( $cbc_args );
$cbc_pages            = max( 1, (int) ceil( $cbc_total / $cbc_per ) );
$cbc_paged            = min( $cbc_paged, $cbc_pages );
$cbc_rows             = Log::query( $cbc_args + array( 'limit' => $cbc_per, 'offset' => ( $cbc_paged - 1 ) * $cbc_per ) );
$cbc_url              = static fn( array $changes ): string => Admin::url( Admin::LOGS_PAGE, array_filter( $changes + array( 'supplier' => $cbc_args['supplier'], 'level' => $cbc_args['level'], 's' => $cbc_args['search'] ) ) );

$cbc_head_title    = __( 'Logovi', 'connect-by-code' );
$cbc_head_subtitle = __( 'Dohvati, uvozi, promjene postavki i greške svih dobavljača. Čuvaju se 30 dana.', 'connect-by-code' );
?>
<div class="wrap cdc-logs">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>
	<hr class="wp-header-end">

	<div class="cdc-filter-bar">
		<div class="cdc-filters">
			<?php foreach ( $cbc_levels as $cbc_key => $cbc_label ) : ?>
			<a class="cdc-btn cdc-btn--ghost<?php echo $cbc_args['level'] === $cbc_key ? ' active' : ''; ?>" href="<?php echo esc_url( $cbc_url( array( 'level' => $cbc_key ) ) ); ?>">
				<span><?php echo esc_html( $cbc_label ); ?> <small>(<?php echo esc_html( number_format_i18n( Log::count( array( 'level' => $cbc_key ) + $cbc_args ) ) ); ?>)</small></span>
			</a>
			<?php endforeach; ?>
		</div>
		<form class="cdc-logs__tools" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" data-cbc-autosubmit>
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin::LOGS_PAGE ); ?>">
			<input type="hidden" name="level" value="<?php echo esc_attr( $cbc_args['level'] ); ?>">
			<div class="cdc-dropdown" aria-label="<?php echo esc_attr__( 'Dobavljač', 'connect-by-code' ); ?>">
				<input type="hidden" name="supplier" value="<?php echo esc_attr( $cbc_args['supplier'] ); ?>">
				<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
					<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_names[ $cbc_args['supplier'] ] ); ?></span>
					<span class="dashicons dashicons-arrow-down-alt2"></span>
				</button>
				<ul class="cdc-dropdown__menu" role="listbox">
					<?php foreach ( $cbc_names as $cbc_key => $cbc_label ) : ?>
					<li class="cdc-dropdown__option<?php echo $cbc_args['supplier'] === (string) $cbc_key ? ' is-selected' : ''; ?>" role="option" data-value="<?php echo esc_attr( (string) $cbc_key ); ?>" aria-selected="<?php echo $cbc_args['supplier'] === (string) $cbc_key ? 'true' : 'false'; ?>"><?php echo esc_html( $cbc_label ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div class="cdc-search">
				<input type="search" name="s" value="<?php echo esc_attr( $cbc_args['search'] ); ?>" placeholder="<?php echo esc_attr__( 'Pretraži poruke…', 'connect-by-code' ); ?>">
				<button type="submit" class="cdc-button" aria-label="<?php echo esc_attr__( 'Pretraži', 'connect-by-code' ); ?>">
					<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path></svg>
				</button>
			</div>
		</form>
	</div>

	<div class="cdc-table has-foot">
		<table class="cdc-data-table cdc-logs-table">
			<thead>
				<tr>
					<th class="cdc-logs-table__time"><?php echo esc_html__( 'Vrijeme', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__supplier"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__type"><?php echo esc_html__( 'Razina', 'connect-by-code' ); ?></th>
					<th class="cdc-logs-table__message"><?php echo esc_html__( 'Poruka', 'connect-by-code' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $cbc_rows ) : ?>
				<tr class="cdc-categories__empty-row"><td colspan="4"><?php echo esc_html( $cbc_total || array_filter( $cbc_args ) ? __( 'Nema zapisa za ovaj filter.', 'connect-by-code' ) : __( 'Još nema zapisa. Pojavit će se nakon prvog dohvata ili promjene postavki.', 'connect-by-code' ) ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $cbc_rows as $cbc_entry ) : ?>
				<tr class="<?php echo 'error' === $cbc_entry['level'] ? 'is-error' : ''; ?>">
					<td class="cdc-logs-table__time"><?php echo esc_html( mysql2date( 'j.n.Y. H:i:s', $cbc_entry['created'] ) ); ?></td>
					<td class="cdc-logs-table__supplier">
						<?php if ( isset( $cbc_names[ $cbc_entry['supplier'] ] ) && '' !== $cbc_entry['supplier'] ) : ?>
						<a href="<?php echo esc_url( Supplier_Page::url( $cbc_entry['supplier'] ) ); ?>"><?php echo esc_html( $cbc_names[ $cbc_entry['supplier'] ] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( '' !== $cbc_entry['supplier'] ? $cbc_entry['supplier'] : '—' ); ?>
						<?php endif; ?>
					</td>
					<td class="cdc-logs-table__type"><span class="cdc-logs-badge<?php echo 'error' === $cbc_entry['level'] ? ' is-error' : ''; ?>"><?php echo esc_html( $cbc_levels[ $cbc_entry['level'] ] ?? $cbc_entry['level'] ); ?></span></td>
					<td class="cdc-logs-table__message"><strong><?php echo esc_html( $cbc_entry['message'] ); ?></strong><span><code><?php echo esc_html( $cbc_entry['event'] ); ?></code></span></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div class="cdc-logs-table__foot">
			<p><?php echo esc_html( sprintf( /* translators: 1: rows on this page, 2: all matching rows */ __( 'Prikazano %1$s od %2$s zapisa', 'connect-by-code' ), number_format_i18n( count( $cbc_rows ) ), number_format_i18n( $cbc_total ) ) ); ?></p>
			<?php if ( $cbc_pages > 1 ) : ?>
			<nav class="cdc-logs-table__pager" aria-label="<?php echo esc_attr__( 'Stranice logova', 'connect-by-code' ); ?>">
				<?php for ( $cbc_i = max( 1, $cbc_paged - 2 ); $cbc_i <= min( $cbc_pages, $cbc_paged + 2 ); $cbc_i++ ) : ?>
					<?php if ( $cbc_i === $cbc_paged ) : ?>
				<span class="is-current" aria-current="page"><?php echo esc_html( (string) $cbc_i ); ?></span>
					<?php else : ?>
				<a href="<?php echo esc_url( $cbc_url( array( 'paged' => $cbc_i ) ) ); ?>"><?php echo esc_html( (string) $cbc_i ); ?></a>
					<?php endif; ?>
				<?php endfor; ?>
			</nav>
			<?php endif; ?>
		</div>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
