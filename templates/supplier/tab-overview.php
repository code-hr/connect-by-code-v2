<?php
/**
 * Tab Pregled — sažetak veze, mapiranja i sinkronizacije jednog dobavljača.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Suppliers\Supplier_Repository;
use ConnectByCode\Sync\Product_Writer;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_label       = $cbc_supplier->label();
$cbc_raw         = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_settings    = Plugin_Settings::supplier_settings( $cbc_raw );
$cbc_catalog     = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_fields      = is_array( $cbc_catalog['sample_fields'] ?? null ) ? $cbc_catalog['sample_fields'] : array();
$cbc_map         = is_array( $cbc_settings['field_map'] ?? null ) ? $cbc_settings['field_map'] : array();
$cbc_sample      = Calculator::sample_cost( $cbc_map, $cbc_fields );

$cbc_items      = is_array( $cbc_catalog['categories'] ?? null ) ? $cbc_catalog['categories'] : array();
$cbc_selections = is_array( $cbc_catalog['selections'] ?? null ) ? $cbc_catalog['selections'] : array();
$cbc_has_map    = array() !== $cbc_selections;
$cbc_cat_total  = count( $cbc_items );
$cbc_selected   = 0;
$cbc_woo_terms  = 0;

foreach ( $cbc_items as $cbc_item ) {
	$cbc_cat_id = (string) ( $cbc_item['id'] ?? $cbc_item['code'] ?? $cbc_item['label'] ?? '' );
	$cbc_sel    = is_array( $cbc_selections[ $cbc_cat_id ] ?? null ) ? $cbc_selections[ $cbc_cat_id ] : array();
	$cbc_on     = $cbc_has_map ? ! empty( $cbc_sel['enabled'] ) : false;
	$cbc_picked = $cbc_has_map
		? ( array_key_exists( 'selected', $cbc_sel ) ? ! empty( $cbc_sel['selected'] ) : $cbc_on )
		: false;

	if ( $cbc_picked ) {
		++$cbc_selected;

		if ( (int) ( $cbc_sel['term_id'] ?? 0 ) > 0 ) {
			++$cbc_woo_terms;
		}
	}
}

$cbc_field_total  = 0;
$cbc_field_mapped = 0;

foreach ( $cbc_fields as $cbc_field ) {
	$cbc_key = (string) ( $cbc_field['key'] ?? '' );

	if ( '' === $cbc_key ) {
		continue;
	}

	++$cbc_field_total;

	$cbc_row = is_array( $cbc_map[ $cbc_key ] ?? null ) ? $cbc_map[ $cbc_key ] : array();

	if ( ! empty( $cbc_row['enabled'] ) && '' !== (string) ( $cbc_row['woo'] ?? '' ) ) {
		++$cbc_field_mapped;
	}
}

$cbc_status     = Wizard_Controller::display_status( $cbc_supplier_row );
$cbc_paused     = ! Wizard_Controller::is_enabled( $cbc_settings );
$cbc_connected  = $cbc_paused
	? ( '' === (string) ( $cbc_supplier_row['last_error'] ?? '' ) && '' !== (string) ( $cbc_supplier_row['last_tested_at'] ?? '' ) )
	: Supplier_Repository::STATUS_CONNECTED === $cbc_status;
$cbc_has_error  = Supplier_Repository::STATUS_ERROR === $cbc_status;
$cbc_last_error = (string) ( $cbc_supplier_row['last_error'] ?? '' );
$cbc_tested_raw = (string) ( $cbc_supplier_row['last_tested_at'] ?? '' );
$cbc_tested_at  = '' !== $cbc_tested_raw ? mysql2date( 'j.n.Y. H:i', $cbc_tested_raw ) : '';
$cbc_mapped     = '' !== $cbc_sample['key'];
$cbc_has_cache  = $cbc_cat_total > 0;

if ( $cbc_paused ) {
	$cbc_state_label = __( 'Pauziran', 'connect-by-code' );
	$cbc_state_foot  = __( 'Automatski sync se preskače', 'connect-by-code' );
	$cbc_state_mod   = 'is-muted';
} elseif ( $cbc_has_error || '' !== $cbc_last_error ) {
	$cbc_state_label = __( 'Greška', 'connect-by-code' );
	$cbc_state_foot  = __( 'Provjerite vezu', 'connect-by-code' );
	$cbc_state_mod   = 'is-error';
} elseif ( $cbc_connected ) {
	$cbc_state_label = __( 'Aktivan', 'connect-by-code' );
	$cbc_state_foot  = __( 'Veza je u redu', 'connect-by-code' );
	$cbc_state_mod   = 'is-ok';
} else {
	$cbc_state_label = __( 'Nije potvrđeno', 'connect-by-code' );
	$cbc_state_foot  = __( 'Testirajte vezu', 'connect-by-code' );
	$cbc_state_mod   = 'is-muted';
}

$cbc_margin = isset( $cbc_settings['margin'] ) && is_numeric( $cbc_settings['margin'] )
	? (string) (float) $cbc_settings['margin']
	: '';
$cbc_min_profit = isset( $cbc_settings['min_profit'] ) && is_numeric( $cbc_settings['min_profit'] )
	? (string) (float) $cbc_settings['min_profit']
	: '';
$cbc_vat = isset( $cbc_settings['vat_rate'] ) && is_numeric( $cbc_settings['vat_rate'] )
	? (string) (float) $cbc_settings['vat_rate']
	: '';
$cbc_rounding    = Calculator::sanitize_rounding( (string) ( $cbc_settings['rounding'] ?? Calculator::ROUND_NONE ) );
$cbc_round_label = Calculator::rounding_label( $cbc_rounding );
$cbc_dash        = '—';
$cbc_from_plugin = __( 'postavke dodatka', 'connect-by-code' );
$cbc_margin_note = Plugin_Settings::supplier_pricing_overridden( $cbc_raw, 'margin' ) ? '' : ' (' . $cbc_from_plugin . ')';
$cbc_min_note    = Plugin_Settings::supplier_pricing_overridden( $cbc_raw, 'min_profit' ) ? '' : ' (' . $cbc_from_plugin . ')';
$cbc_vat_note    = Plugin_Settings::supplier_pricing_overridden( $cbc_raw, 'vat_rate' ) ? '' : ' (' . $cbc_from_plugin . ')';
$cbc_round_note  = Plugin_Settings::supplier_pricing_overridden( $cbc_raw, 'rounding' ) ? '' : ' (' . $cbc_from_plugin . ')';

$cbc_sync_catalog    = Wizard_Controller::sanitize_sync_interval( (string) ( $cbc_settings['sync_catalog'] ?? '1d' ), 'catalog' );
$cbc_sync_prices     = Wizard_Controller::sanitize_sync_interval( (string) ( $cbc_settings['sync_prices'] ?? '2h' ), 'prices' );
$cbc_cat_intervals   = Wizard_Controller::catalog_sync_intervals();
$cbc_price_intervals = Wizard_Controller::price_sync_intervals();
$cbc_cat_state       = Runner::public_state( $cbc_supplier_row, 'catalog' );
$cbc_price_state     = Runner::public_state( $cbc_supplier_row, 'prices' );
$cbc_cat_last        = Runner::format_when( (string) $cbc_cat_state['last_run'] );
$cbc_price_last      = Runner::format_when( (string) $cbc_price_state['last_run'] );
$cbc_woo_count       = Product_Writer::count_for_supplier( $cbc_supplier_id );

$cbc_cat_pct   = $cbc_cat_total > 0 ? (int) round( ( $cbc_selected / $cbc_cat_total ) * 100 ) : 0;
$cbc_field_pct = $cbc_field_total > 0 ? (int) round( ( $cbc_field_mapped / $cbc_field_total ) * 100 ) : 0;
$cbc_ready     = ! $cbc_paused && $cbc_connected && $cbc_selected > 0 && $cbc_mapped;

$cbc_base_url   = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_supplier_id );
$cbc_conn_url   = $cbc_base_url . '&tab=connection';
$cbc_cats_url   = $cbc_base_url . '&tab=categories';
$cbc_fields_url = $cbc_base_url . '&tab=fields';
$cbc_price_url  = $cbc_base_url . '&tab=pricing';
$cbc_sync_url   = admin_url( 'admin.php?page=connect-by-code-sync' );
$cbc_set_url    = $cbc_base_url . '&tab=settings';
$cbc_logs_url   = admin_url( 'admin.php?page=connect-by-code-logs&supplier=' . $cbc_supplier_id );
$cbc_log_entries = Log_Store::recent( $cbc_supplier_id, 5 );
?>
<div class="cdc-supplier-overview">

		<?php if ( '' !== $cbc_last_error ) : ?>
		<div class="cdc-notice cdc-notice--error" role="alert">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p>
				<?php echo esc_html( $cbc_last_error ); ?>
				<a href="<?php echo esc_url( $cbc_conn_url ); ?>">Povezivanje</a>
			</p>
		</div>
		<?php endif; ?>

		<?php if ( $cbc_paused ) : ?>
		<div class="cdc-notice cdc-notice--warning" role="status">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p>
				<?php echo esc_html__( 'Dobavljač je pauziran. Ručno osvježavanje kataloga i dalje smije; budući automatski sync se preskače.', 'connect-by-code' ); ?>
				<a href="<?php echo esc_url( $cbc_set_url ); ?>">Postavke</a>
			</p>
		</div>
		<?php endif; ?>

		<?php if ( ! $cbc_paused && ! Runner::prices_ready( $cbc_supplier_row ) ) : ?>
		<div class="cdc-notice cdc-notice--info" role="status">
			<span class="cdc-notice__icon dashicons dashicons-info"></span>
			<p>
				<?php echo esc_html__( 'Cijene i zalihe ostaju zaključane dok nema uvezenih proizvoda. Prvo pokreni sinkronizaciju kataloga.', 'connect-by-code' ); ?>
				<a href="<?php echo esc_url( $cbc_sync_url ); ?>"><?php echo esc_html__( 'Sinkronizacija', 'connect-by-code' ); ?></a>
			</p>
		</div>
		<?php endif; ?>

		<div class="cdc-stats">
			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-yes-alt"></span>
					<div class="cdc-stats__copy">
						<span>Stanje</span>
						<strong><?php echo esc_html( $cbc_state_label ); ?></strong>
					</div>
				</div>
				<p class="cdc-stats__foot <?php echo esc_attr( $cbc_state_mod ); ?>">
					<span class="cdc-stats__mark <?php echo 'is-ok' === $cbc_state_mod ? 'is-ok' : ( 'is-error' === $cbc_state_mod ? 'is-error' : '' ); ?> dashicons <?php echo 'is-ok' === $cbc_state_mod ? 'dashicons-yes' : ( 'is-error' === $cbc_state_mod ? 'dashicons-warning' : 'dashicons-info' ); ?>"></span>
					<span><?php echo esc_html( $cbc_state_foot ); ?></span>
				</p>
			</section>

			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-category"></span>
					<div class="cdc-stats__copy">
						<span>Kategorije</span>
						<strong><?php echo esc_html( (string) $cbc_selected ); ?> odabrane</strong>
					</div>
				</div>
				<p class="cdc-stats__foot <?php echo $cbc_has_cache ? '' : 'is-muted'; ?>">
					<span class="dashicons dashicons-<?php echo $cbc_has_cache ? 'portfolio' : 'info'; ?>"></span>
					<span>
						<?php
						echo $cbc_has_cache
							? esc_html( sprintf( 'od %d u katalogu', $cbc_cat_total ) )
							: 'katalog još nije učitan';
						?>
					</span>
				</p>
			</section>

			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-tag"></span>
					<div class="cdc-stats__copy">
						<span>Polja</span>
						<strong><?php echo esc_html( (string) $cbc_field_mapped ); ?> mapirano</strong>
					</div>
				</div>
				<p class="cdc-stats__foot <?php echo $cbc_field_total > 0 ? '' : 'is-muted'; ?>">
					<span class="dashicons dashicons-<?php echo $cbc_field_total > 0 ? 'editor-ul' : 'info'; ?>"></span>
					<span>
						<?php
						echo $cbc_field_total > 0
							? esc_html( sprintf( 'od %d u uzorku', $cbc_field_total ) )
							: 'nema uzorka — osvježite katalog';
						?>
					</span>
				</p>
			</section>

			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-update"></span>
					<div class="cdc-stats__copy">
						<span>Katalog</span>
						<strong<?php echo '' === $cbc_cat_last ? ' class="is-empty"' : ''; ?>>
							<?php echo esc_html( '' !== $cbc_cat_last ? $cbc_cat_last : $cbc_dash ); ?>
						</strong>
					</div>
				</div>
				<p class="cdc-stats__foot is-muted">
					<span class="dashicons dashicons-database"></span>
					<span><?php echo $cbc_has_cache ? 'Katalog je učitan' : 'Katalog još nije učitan'; ?></span>
				</p>
			</section>
		</div>

		<?php
		$cbc_recent_per_page = 8;
		$cbc_recent_pages    = max( 1, (int) ceil( $cbc_woo_count / $cbc_recent_per_page ) );
		$cbc_recent_page     = isset( $_GET['cbc_pp'] ) ? max( 1, (int) $_GET['cbc_pp'] ) : 1;
		if ( $cbc_recent_page > $cbc_recent_pages ) {
			$cbc_recent_page = $cbc_recent_pages;
		}
		$cbc_recent_products = Product_Writer::recent( $cbc_supplier_id, $cbc_recent_per_page, $cbc_recent_page );
		$cbc_recent_total    = $cbc_woo_count;
		$cbc_recent_offset   = ( $cbc_recent_page - 1 ) * $cbc_recent_per_page;
		$cbc_products_page_url = static function ( int $page ) use ( $cbc_supplier_id ): string {
			$args = array(
				'page' => 'connect-by-code-supplier',
				'id'   => $cbc_supplier_id,
			);

			if ( $page > 1 ) {
				$args['cbc_pp'] = $page;
			}

			return admin_url( 'admin.php?' . http_build_query( $args ) ) . '#cbc-recent-products';
		};
		include CBC_PATH . 'templates/supplier/partial-recent-products.php';
		?>

		<div class="cdc-overview">
			<section class="cdc-overview__card">
				<div class="cdc-overview__head">
					<span class="cdc-overview__icon dashicons dashicons-list-view"></span>
					<h2>Mapiranja</h2>
					<span class="cdc-overview__badge <?php echo $cbc_ready ? 'is-active' : 'is-missing'; ?>">
						<?php echo $cbc_ready ? 'Spremno' : 'Nedostaje'; ?>
					</span>
				</div>
				<div class="cdc-overview__progress">
					<div class="cdc-overview__progress-row">
						<span>Kategorije</span>
						<div class="cdc-overview__bar" aria-hidden="true">
							<span class="cdc-overview__bar-fill<?php echo 0 === $cbc_cat_pct ? ' is-empty' : ''; ?>"
								style="width:<?php echo esc_attr( (string) $cbc_cat_pct ); ?>%"></span>
						</div>
						<span class="cdc-overview__data"><?php echo esc_html( $cbc_selected . ' / ' . $cbc_cat_total ); ?></span>
					</div>
					<div class="cdc-overview__progress-row">
						<span>Polja</span>
						<div class="cdc-overview__bar" aria-hidden="true">
							<span class="cdc-overview__bar-fill<?php echo 0 === $cbc_field_pct ? ' is-empty' : ''; ?>"
								style="width:<?php echo esc_attr( (string) $cbc_field_pct ); ?>%"></span>
						</div>
						<span class="cdc-overview__data"><?php echo esc_html( $cbc_field_mapped . ' / ' . $cbc_field_total ); ?></span>
					</div>
				</div>
				<p class="cdc-overview__sub">
					<?php
					echo $cbc_selected > 0
						? esc_html( sprintf( '%d od %d odabranih ima Woo kategoriju.', $cbc_woo_terms, $cbc_selected ) )
						: 'Nema odabranih kategorija.';
					?>
				</p>
				<div class="cdc-overview__links">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_cats_url ); ?>">Kategorije</a>
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_fields_url ); ?>">Polja</a>
				</div>
			</section>

			<section class="cdc-overview__card">
				<div class="cdc-overview__head">
					<span class="cdc-overview__icon dashicons dashicons-update"></span>
					<h2>Sinkronizacija</h2>
				</div>
				<ul class="cdc-overview__jobs">
					<li>
						<span>
							Katalog
							<small><?php echo esc_html( $cbc_cat_intervals[ $cbc_sync_catalog ] ); ?></small>
						</span>
						<span class="cdc-overview__data"><?php echo esc_html( '' !== $cbc_cat_last ? $cbc_cat_last : __( 'Još nije pokrenuto', 'connect-by-code' ) ); ?></span>
					</li>
					<li>
						<span>
							Cijene i zaliha
							<small><?php echo esc_html( $cbc_price_intervals[ $cbc_sync_prices ] ); ?></small>
						</span>
						<span class="cdc-overview__data"><?php echo esc_html( '' !== $cbc_price_last ? $cbc_price_last : __( 'Još nije pokrenuto', 'connect-by-code' ) ); ?></span>
					</li>
				</ul>
				<div class="cdc-overview__links">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_sync_url ); ?>">Sinkronizacija</a>
				</div>
			</section>

			<section class="cdc-overview__card">
				<div class="cdc-overview__head">
					<span class="cdc-overview__icon dashicons dashicons-money-alt"></span>
					<h2>Cijene</h2>
				</div>
				<dl class="cdc-overview__dl">
					<dt>Zadana marža</dt>
					<dd><?php echo '' !== $cbc_margin ? esc_html( $cbc_margin . ' %' . $cbc_margin_note ) : esc_html( $cbc_dash ); ?></dd>
					<dt>Min. zarada</dt>
					<dd><?php echo '' !== $cbc_min_profit ? esc_html( $cbc_min_profit . ' €' . $cbc_min_note ) : esc_html( $cbc_dash ); ?></dd>
					<dt>PDV</dt>
					<dd><?php echo '' !== $cbc_vat ? esc_html( $cbc_vat . ' %' . $cbc_vat_note ) : esc_html( $cbc_dash ); ?></dd>
					<dt>Zaokruživanje</dt>
					<dd><?php echo esc_html( $cbc_round_label . $cbc_round_note ); ?></dd>
				</dl>
				<div class="cdc-overview__links">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_price_url ); ?>">Cijene i pravila</a>
				</div>
			</section>

			<section class="cdc-overview__card" aria-labelledby="cbc-overview-log-title">
				<div class="cdc-overview__head">
					<span class="cdc-overview__icon dashicons dashicons-media-text"></span>
					<h2 id="cbc-overview-log-title">Zadnji događaji</h2>
				</div>
				<?php if ( empty( $cbc_log_entries ) ) : ?>
				<p class="cdc-overview__empty">Još nema događaja za ovog dobavljača.</p>
				<?php else : ?>
				<ul class="cdc-overview__logs">
					<?php foreach ( $cbc_log_entries as $cbc_entry ) : ?>
					<li>
						<span class="cdc-overview__log-icon <?php echo $cbc_entry['is_error'] ? 'is-error dashicons dashicons-warning' : 'is-ok dashicons dashicons-yes'; ?>"></span>
						<span class="cdc-overview__log-label">
							<span class="cdc-overview__log-title"><?php echo esc_html( (string) $cbc_entry['title'] ); ?></span>
							<span class="cdc-overview__log-sub"><?php echo esc_html( (string) $cbc_entry['message'] ); ?></span>
						</span>
						<strong><?php echo esc_html( mysql2date( 'H:i', (string) $cbc_entry['created_at'] ) ); ?></strong>
					</li>
					<?php endforeach; ?>
				</ul>
				<?php endif; ?>
				<div class="cdc-overview__links">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_logs_url ); ?>">Prikaži sve</a>
				</div>
			</section>
		</div>
</div>
