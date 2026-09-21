<?php
/**
 * Tab Kategorije — mapiranje kataloga na WooCommerce kategorije.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Pricing\Calculator;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );

$cbc_catalog    = is_array( $cbc_supplier_row['catalog_meta'] ?? null ) ? $cbc_supplier_row['catalog_meta'] : array();
$cbc_items      = is_array( $cbc_catalog['categories'] ?? null ) ? $cbc_catalog['categories'] : array();
$cbc_items      = Indexer::tree_order( $cbc_items );
$cbc_selections = is_array( $cbc_catalog['selections'] ?? null ) ? $cbc_catalog['selections'] : array();
$cbc_has_map    = array() !== $cbc_selections;
$cbc_wc_cats    = Wizard_Controller::wc_categories();
$cbc_wc_labels  = array( 0 => '— Odaberite kategoriju —' );
$cbc_wc_parents = array();

foreach ( $cbc_wc_cats as $cbc_term ) {
	$cbc_depth_pad = $cbc_term['depth'] ? str_repeat( '— ', (int) $cbc_term['depth'] ) : '';
	$cbc_wc_labels[ (int) $cbc_term['id'] ] = $cbc_depth_pad . $cbc_term['name'];

	if ( (int) $cbc_term['parent'] > 0 ) {
		$cbc_wc_parents[ (int) $cbc_term['parent'] ] = true;
	}
}

$cbc_label      = $cbc_supplier->label();
$cbc_connect    = $cbc_supplier->connection_type();
$cbc_cache      = (string) ( $cbc_catalog['cache_file'] ?? '' );
$cbc_feed_problem = Indexer::feed_problem( $cbc_cache );
$cbc_total      = count( $cbc_items );
$cbc_selected   = 0;
$cbc_conn_url   = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_supplier_id . '&tab=connection' );
$cbc_has_kids   = array();

foreach ( $cbc_items as $cbc_item ) {
	$cbc_parent_id = (string) ( $cbc_item['parent'] ?? '' );

	if ( '' !== $cbc_parent_id ) {
		$cbc_has_kids[ $cbc_parent_id ] = true;
	}
}

$cbc_tree_chevron = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

$cbc_by_id              = array();
$cbc_has_selected_child = array();

foreach ( $cbc_items as $cbc_item ) {
	$cbc_map_id = (string) ( $cbc_item['id'] ?? $cbc_item['code'] ?? $cbc_item['label'] ?? '' );

	if ( '' !== $cbc_map_id ) {
		$cbc_by_id[ $cbc_map_id ] = $cbc_item;
	}
}

foreach ( $cbc_items as $cbc_item ) {
	$cbc_cat_id = (string) ( $cbc_item['id'] ?? $cbc_item['code'] ?? $cbc_item['label'] ?? '' );
	$cbc_sel    = is_array( $cbc_selections[ $cbc_cat_id ] ?? null ) ? $cbc_selections[ $cbc_cat_id ] : array();
	$cbc_on     = $cbc_has_map ? ! empty( $cbc_sel['enabled'] ) : false;
	$cbc_picked = $cbc_has_map
		? ( array_key_exists( 'selected', $cbc_sel ) ? ! empty( $cbc_sel['selected'] ) : $cbc_on )
		: false;

	if ( ! $cbc_picked ) {
		continue;
	}

	++$cbc_selected;

	$cbc_walk_parent = (string) ( $cbc_item['parent'] ?? '' );

	while ( '' !== $cbc_walk_parent && isset( $cbc_by_id[ $cbc_walk_parent ] ) ) {
		$cbc_has_selected_child[ $cbc_walk_parent ] = true;
		$cbc_walk_parent = (string) ( $cbc_by_id[ $cbc_walk_parent ]['parent'] ?? '' );
	}
}
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	id="cbc-categories-form" class="cdc-categories">

	<input type="hidden" name="action" value="cbc_save_categories">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">

	<div class="cdc-categories__main">

		<div class="cdc-categories__busy" id="cbc-categories-busy" hidden>
			<div class="cdc-categories__busy-card">
				<span class="cdc-categories__spinner" aria-hidden="true"></span>
				<p class="cdc-categories__busy-status" id="cbc-categories-busy-status" aria-live="polite">Spajanje…</p>
				<div class="cdc-categories__progress">
					<div class="cdc-overview__bar" aria-hidden="true">
						<span class="cdc-overview__bar-fill" id="cbc-categories-busy-fill" style="width:0%"></span>
					</div>
					<span class="cdc-categories__pct" id="cbc-categories-busy-pct">0%</span>
				</div>
			</div>
		</div>

		<div class="cdc-notice cdc-notice--error" id="cbc-categories-error" role="alert"
			style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-notice cdc-notice--success" id="cbc-categories-success" role="status"
			style="<?php echo $cbc_saved ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-yes"></span>
			<p data-cbc-success-text><?php echo $cbc_saved ? esc_html__( 'Mapiranje kategorija je spremljeno.', 'connect-by-code' ) : ''; ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-notice cdc-notice--warning" id="cbc-categories-feed-problem" role="status"
			style="<?php echo '' !== $cbc_feed_problem ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p><?php echo '' !== $cbc_feed_problem
				? esc_html( $cbc_feed_problem )
				: esc_html__( 'Problem s feedom dobavljača. Katalog nije moguće pročitati.', 'connect-by-code' ); ?></p>
			<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm cdc-notice__action" data-cbc-feed-refresh>
				<span class="dashicons dashicons-update"></span>
				Osvježi kategorije
			</button>
		</div>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-category cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Odaberite kategorije proizvoda</h2>
				<p>Odaberite kategorije iz <?php echo esc_html( $cbc_label ); ?> kataloga koje želite uvesti u svoj webshop.</p>
			</div>
		</div>

		<div class="cdc-categories__tools">
			<div class="cdc-search">
				<input type="search" id="cbc-cat-search" placeholder="Pretraži kategorije...">
				<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
					<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
						<path
							d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
							stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
					</svg>
				</button>
			</div>
			<button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm" id="cbc-cat-refresh">
				<span class="dashicons dashicons-update"></span>
				Osvježi kategorije
			</button>
		</div>

		<div class="cdc-table">
			<table class="cdc-data-table cdc-category-table">
				<thead>
					<tr>
						<th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-cat-check-all"<?php echo $cbc_total > 0 && $cbc_selected === $cbc_total ? ' checked' : ''; ?>></th>
						<th class="cdc-data-table__name">Kategorija (<?php echo esc_html( $cbc_label ); ?>)</th>
						<th class="cdc-data-table__products">Proizvoda</th>
						<th class="cdc-data-table__type">WooCommerce kategorija</th>
						<th class="cdc-data-table__mapping">Marža <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="Prazno: zadana marža dobavljača, ili iz postavki dodatka. 0: cijena bez marže." aria-label="Prazno: zadana marža dobavljača, ili iz postavki dodatka. 0: cijena bez marže."></button></th>
						<th class="cdc-data-table__status">Status</th>
					</tr>
				</thead>
				<tbody id="cbc-category-rows">
					<?php if ( empty( $cbc_items ) ) : ?>
					<tr class="cdc-categories__empty-row">
						<td colspan="6">
							Nema kataloga za mapiranje.
							<?php if ( $cbc_has_map ) : ?>
								Mapiranja su sačuvana — pritisnite <strong>Osveži kategorije</strong> da se tablica vrati.
							<?php else : ?>
								<a href="<?php echo esc_url( $cbc_conn_url ); ?>">Testirajte vezu</a>
								na tabu Povezivanje da biste pripremili kategorije.
							<?php endif; ?>
						</td>
					</tr>
					<?php else : ?>
						<?php
						foreach ( $cbc_items as $cbc_item ) :
							$cbc_cat_id = (string) ( $cbc_item['id'] ?? $cbc_item['code'] ?? $cbc_item['label'] ?? '' );

							if ( '' === $cbc_cat_id ) {
								continue;
							}

							$cbc_sel      = $cbc_selections[ $cbc_cat_id ] ?? array();
							$cbc_enabled  = $cbc_has_map ? ! empty( $cbc_sel['enabled'] ) : false;
							$cbc_picked   = $cbc_has_map
								? ( array_key_exists( 'selected', $cbc_sel ) ? ! empty( $cbc_sel['selected'] ) : $cbc_enabled )
								: false;
							$cbc_term_id  = (int) ( $cbc_sel['term_id'] ?? 0 );
							$cbc_row_m    = Calculator::margin_input_value( is_array( $cbc_sel ) ? $cbc_sel : array() );
							$cbc_name     = (string) ( $cbc_item['label'] ?? $cbc_item['code'] ?? $cbc_cat_id );
							$cbc_count    = isset( $cbc_item['count'] ) && is_numeric( $cbc_item['count'] ) ? (string) (int) $cbc_item['count'] : '—';
							$cbc_parent   = (string) ( $cbc_item['parent'] ?? '' );
							$cbc_depth    = isset( $cbc_item['depth'] ) && is_numeric( $cbc_item['depth'] )
								? (int) $cbc_item['depth']
								: ( '' !== $cbc_parent ? 1 : 0 );
							$cbc_branch   = ! empty( $cbc_has_kids[ $cbc_cat_id ] );
							$cbc_row_cls  = $cbc_picked ? 'is-selected' : '';
							$cbc_row_cls .= $cbc_branch ? ' is-tree-branch' : ' is-tree-leaf';

							if ( ! empty( $cbc_has_selected_child[ $cbc_cat_id ] ) ) {
								$cbc_row_cls .= ' has-selected-child';
							}
							?>
		<tr data-cat-id="<?php echo esc_attr( $cbc_cat_id ); ?>"
			data-depth="<?php echo esc_attr( (string) $cbc_depth ); ?>"
			data-parent="<?php echo esc_attr( $cbc_parent ); ?>"
			<?php echo $cbc_branch ? ' data-has-children="1"' : ''; ?>
			<?php echo $cbc_depth > 0 ? ' hidden' : ''; ?>
			class="<?php echo esc_attr( trim( $cbc_row_cls ) ); ?>">
						<td class="cdc-data-table__checkbox">
							<input type="checkbox" name="cbc_cat[<?php echo esc_attr( $cbc_cat_id ); ?>][selected]"
								value="1"<?php checked( $cbc_picked ); ?>>
						</td>
						<td class="cdc-data-table__name">
							<div class="cdc-tree-cell" style="--cdc-depth: <?php echo (int) $cbc_depth; ?>">
								<?php if ( $cbc_branch ) : ?>
								<button type="button" class="cdc-tree-toggle" aria-expanded="false"
									aria-label="<?php echo esc_attr__( 'Otvori podkategorije', 'connect-by-code' ); ?>">
									<?php echo $cbc_tree_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</button>
								<?php else : ?>
								<span class="cdc-tree-toggle is-leaf" aria-hidden="true"></span>
								<?php endif; ?>
								<span class="cdc-tree-label"><?php echo esc_html( $cbc_name ); ?></span>
							</div>
							<input type="hidden" name="cbc_cat[<?php echo esc_attr( $cbc_cat_id ); ?>][label]"
								value="<?php echo esc_attr( $cbc_name ); ?>">
						</td>
						<td class="cdc-data-table__products"><?php echo esc_html( $cbc_count ); ?></td>
						<td class="cdc-data-table__type">
							<?php $cbc_term_label = $cbc_wc_labels[ $cbc_term_id ] ?? $cbc_wc_labels[0]; ?>
							<div class="cdc-dropdown">
								<input type="hidden" name="cbc_cat[<?php echo esc_attr( $cbc_cat_id ); ?>][term_id]"
									value="<?php echo esc_attr( (string) $cbc_term_id ); ?>">
								<button type="button" class="cdc-dropdown__trigger<?php echo 0 === $cbc_term_id ? ' is-empty' : ''; ?>"
									aria-haspopup="listbox" aria-expanded="false">
									<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_term_label ); ?></span>
									<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
										stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
										stroke-linejoin="round">
										<polyline points="6 9 12 15 18 9"></polyline>
									</svg>
								</button>
								<ul class="cdc-dropdown__menu" role="listbox">
									<li class="cdc-dropdown__option<?php echo 0 === $cbc_term_id ? ' is-selected' : ''; ?>"
										role="option" data-value="0"
										aria-selected="<?php echo 0 === $cbc_term_id ? 'true' : 'false'; ?>">
										— Odaberite kategoriju —
									</li>
									<?php foreach ( $cbc_wc_cats as $cbc_term ) : ?>
										<?php
										$cbc_opt_id = (int) $cbc_term['id'];
										$cbc_opt_on = $cbc_term_id === $cbc_opt_id;
										$cbc_opt_lbl = $cbc_wc_labels[ $cbc_opt_id ] ?? $cbc_term['name'];
										$cbc_opt_cls = 'cdc-dropdown__option';

										if ( $cbc_opt_on ) {
											$cbc_opt_cls .= ' is-selected';
										}

										if ( ! empty( $cbc_wc_parents[ $cbc_opt_id ] ) ) {
											$cbc_opt_cls .= ' is-parent';
										}

										if ( (int) $cbc_term['depth'] > 0 ) {
											$cbc_opt_cls .= ' is-child';
										}
										?>
									<li class="<?php echo esc_attr( $cbc_opt_cls ); ?>"
										role="option" data-value="<?php echo esc_attr( (string) $cbc_opt_id ); ?>"
										aria-selected="<?php echo $cbc_opt_on ? 'true' : 'false'; ?>">
										<?php echo esc_html( (string) $cbc_opt_lbl ); ?>
									</li>
									<?php endforeach; ?>
								</ul>
							</div>
						</td>
						<td class="cdc-data-table__mapping">
							<div class="cdc-form-input-group">
								<input type="number" class="cdc-form-input is-small"
									name="cbc_cat[<?php echo esc_attr( $cbc_cat_id ); ?>][margin]"
									value="<?php echo esc_attr( $cbc_row_m ); ?>" placeholder="0">
								<span class="cdc-form-input-suffix">%</span>
							</div>
						</td>
						<td class="cdc-data-table__status">
							<label class="cdc-toggle">
								<input type="checkbox" name="cbc_cat[<?php echo esc_attr( $cbc_cat_id ); ?>][enabled]"
									value="1"<?php checked( $cbc_enabled ); ?>>
								<span></span> Uvoziti
							</label>
						</td>
					</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>

		<div class="cdc-categories__foot">
			<span class="cdc-categories__count" id="cbc-cat-count">Odabrano <?php echo (int) $cbc_selected; ?> od <?php echo (int) $cbc_total; ?> kategorija</span>
		</div>

		<div class="cdc-categories__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary"<?php disabled( empty( $cbc_items ) ); ?>>
				Spremi mapiranje
			</button>
		</div>
	</div>

	<aside class="cdc-categories__aside">
		<div class="cdc-summary-card">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-media-document"></span>
				<strong>Sažetak</strong>
			</div>
			<p class="cdc-summary-card__sub">Provjerite odabrane kategorije prije spremanja.</p>
			<dl class="cdc-summary-card__list">
				<dt>Dobavljač</dt>
				<dd><?php echo esc_html( $cbc_label ); ?></dd>
				<dt>Tip povezivanja</dt>
				<dd><?php echo esc_html( $cbc_connect ); ?></dd>
				<dt>Odabrane kategorije</dt>
				<dd data-cbc-summary="cats"><?php echo (int) $cbc_selected; ?> od <?php echo (int) $cbc_total; ?></dd>
			</dl>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-lightbulb"></span>
				<strong>Što dalje?</strong>
			</div>
			<p>Odaberite kategorije koje želite uvesti i povežite ih s WooCommerce kategorijama. Maržu možete
				naknadno uskladiti u pravilima cijena.</p>
		</div>
	</aside>
</form>
