<?php
/**
 * Filter, search and bulk actions above the supplier table.
 *
 * @var list<array<string, mixed>> $cbc_rows Supplier_List::rows().
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;

defined( 'ABSPATH' ) || exit;

$cbc_filter_counts = array_count_values( array_map( static fn ( array $row ): string => $row['status']['key'], $cbc_rows ) );
$cbc_filters       = array(
	'all'       => array( __( 'Svi', 'connect-by-code' ), count( $cbc_rows ) ),
	'connected' => array( __( 'Aktivni', 'connect-by-code' ), $cbc_filter_counts['connected'] ?? 0 ),
	'inactive'  => array( __( 'Pauzirani', 'connect-by-code' ), $cbc_filter_counts['inactive'] ?? 0 ),
	'error'     => array( __( 'S problemima', 'connect-by-code' ), $cbc_filter_counts['error'] ?? 0 ),
);
$cbc_filter_label  = static function ( string $name, int $count ): string {
	return $name . ' (' . number_format_i18n( $count ) . ')';
};
$cbc_post_url      = admin_url( 'admin-post.php' );
$cbc_pause_note    = __( 'Raspored se isključuje: cijene, zalihe i katalog odabranih dobavljača više se ne osvježavaju sami. Proizvodi ostaju kakvi jesu; uvoz možeš pokrenuti ručno.', 'connect-by-code' );
?>
<div class="cdc-filter-bar" data-supplier-tools>
	<div class="cdc-search">
		<input type="search" placeholder="<?php echo esc_attr__( 'Pretraži dobavljače...', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Pretraži dobavljače', 'connect-by-code' ); ?>">
		<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
			<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
				<path d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
			</svg>
		</button>
	</div>

	<div class="cdc-bulk" data-supplier-bulk hidden>
		<button type="button" class="cdc-btn cdc-btn--ghost" data-supplier-dialog="cbc-bulk-pause">
			<span class="dashicons dashicons-controls-pause" aria-hidden="true"></span>
			<?php echo esc_html__( 'Pauziraj', 'connect-by-code' ); ?>
		</button>
		<button type="button" class="cdc-btn cdc-btn--ghost" data-supplier-dialog="cbc-bulk-resume">
			<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
			<?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?>
		</button>
		<button type="button" class="cdc-btn cdc-btn--danger" data-supplier-dialog="cbc-bulk-delete">
			<span class="dashicons dashicons-trash" aria-hidden="true"></span>
			<?php echo esc_html__( 'Obriši', 'connect-by-code' ); ?>
		</button>
	</div>

	<div class="cdc-dropdown" data-supplier-filter>
		<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
			<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_filter_label( $cbc_filters['all'][0], $cbc_filters['all'][1] ) ); ?></span>
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>
		</button>
		<ul class="cdc-dropdown__menu" role="listbox">
			<?php foreach ( $cbc_filters as $cbc_filter => $cbc_filter_view ) : ?>
				<?php $cbc_filter_on = 'all' === $cbc_filter; ?>
			<li class="cdc-dropdown__option<?php echo $cbc_filter_on ? ' is-selected' : ''; ?>" role="option"
				data-value="<?php echo esc_attr( $cbc_filter ); ?>" data-filter="<?php echo esc_attr( $cbc_filter ); ?>"
				aria-selected="<?php echo $cbc_filter_on ? 'true' : 'false'; ?>">
				<?php echo esc_html( $cbc_filter_label( $cbc_filter_view[0], $cbc_filter_view[1] ) ); ?>
			</li>
			<?php endforeach; ?>
		</ul>
	</div>
</div>

<dialog class="cdc-confirm" id="cbc-bulk-pause" aria-labelledby="cbc-bulk-pause-title">
	<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-confirm-box">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_paused" value="1">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div data-supplier-fields></div>
		<button class="cdc-confirm-close" type="button" data-supplier-dialog-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
		<div class="cdc-confirm-head">
			<span class="cdc-confirm-icon dashicons dashicons-info" aria-hidden="true"></span>
			<h1 id="cbc-bulk-pause-title" class="cdc-confirm-title"><?php echo esc_html__( 'Pauzirati odabrane dobavljače?', 'connect-by-code' ); ?></h1>
		</div>
		<p class="cdc-confirm-text"><?php echo esc_html( $cbc_pause_note ); ?></p>
		<p class="cdc-confirm-text" data-supplier-names></p>
		<div class="cdc-confirm-actions">
			<button class="cdc-btn cdc-btn--ghost" type="button" data-supplier-dialog-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button class="cdc-btn cdc-btn--primary" type="submit"><?php echo esc_html__( 'Pauziraj', 'connect-by-code' ); ?></button>
		</div>
	</form>
</dialog>

<dialog class="cdc-confirm" id="cbc-bulk-resume" aria-labelledby="cbc-bulk-resume-title">
	<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-confirm-box">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_paused" value="0">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div data-supplier-fields></div>
		<button class="cdc-confirm-close" type="button" data-supplier-dialog-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
		<div class="cdc-confirm-head">
			<span class="cdc-confirm-icon dashicons dashicons-controls-play" aria-hidden="true"></span>
			<h1 id="cbc-bulk-resume-title" class="cdc-confirm-title"><?php echo esc_html__( 'Nastaviti rad odabranih dobavljača?', 'connect-by-code' ); ?></h1>
		</div>
		<p class="cdc-confirm-text"><?php echo esc_html__( 'Raspored se uključuje, a pauza nakon uzastopnih grešaka se poništava. Sljedeći ciklusi kreću po rasporedu.', 'connect-by-code' ); ?></p>
		<p class="cdc-confirm-text" data-supplier-names></p>
		<div class="cdc-confirm-actions">
			<button class="cdc-btn cdc-btn--ghost" type="button" data-supplier-dialog-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button class="cdc-btn cdc-btn--primary" type="submit"><?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
		</div>
	</form>
</dialog>

<dialog class="cdc-confirm is-danger" id="cbc-bulk-delete" aria-labelledby="cbc-bulk-delete-title">
	<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" class="cdc-confirm-box">
		<input type="hidden" name="action" value="cbc_suppliers_delete">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div data-supplier-fields></div>
		<button class="cdc-confirm-close" type="button" data-supplier-dialog-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
		<div class="cdc-confirm-head">
			<span class="cdc-confirm-icon dashicons dashicons-warning" aria-hidden="true"></span>
			<h1 id="cbc-bulk-delete-title" class="cdc-confirm-title"><?php echo esc_html__( 'Obrisati odabrane dobavljače?', 'connect-by-code' ); ?></h1>
		</div>
		<p class="cdc-confirm-text"><?php echo esc_html__( 'Profil, pristupni podaci, kategorije, marže i raspored brišu se trajno. Proizvodi ostaju u trgovini i obrađuju se u pozadini; zapisi u logu ostaju.', 'connect-by-code' ); ?></p>
		<p class="cdc-confirm-text" data-supplier-names></p>
		<fieldset class="cdc-pick">
			<legend><?php echo esc_html__( 'Proizvodi odabranih dobavljača', 'connect-by-code' ); ?></legend>
			<label class="cdc-pick__option">
				<input type="radio" name="cbc_products" value="stock" checked>
				<span>
					<strong><?php echo esc_html__( 'Označi proizvode koje nitko drugi ne nudi kao "nema na zalihi"', 'connect-by-code' ); ?></strong>
					<small><?php echo esc_html__( 'Kao kad proizvod nestane iz feeda. Proizvod koji nudi i drugi dobavljač prelazi na njega.', 'connect-by-code' ); ?></small>
				</span>
			</label>
			<label class="cdc-pick__option">
				<input type="radio" name="cbc_products" value="keep">
				<span>
					<strong><?php echo esc_html__( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ); ?></strong>
					<small><?php echo esc_html__( 'Cijena i zaliha ostaju zadnje upisane. Proizvod koji nudi i drugi dobavljač prelazi na njega.', 'connect-by-code' ); ?></small>
				</span>
			</label>
		</fieldset>
		<div class="cdc-confirm-actions">
			<button class="cdc-btn cdc-btn--ghost" type="button" data-supplier-dialog-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
			<button class="cdc-btn cdc-btn--danger" type="submit"><?php echo esc_html__( 'Obriši', 'connect-by-code' ); ?></button>
		</div>
	</form>
</dialog>
