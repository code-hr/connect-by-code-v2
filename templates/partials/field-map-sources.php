<?php
/**
 * The sources of the field mapping (partials/field-map.php): per source one table of its keys, the
 * mapped ones first, each with an example (a long one cut, whole in its tooltip) and "Uvozi kao".
 * Another source than the main one says by which key it is joined, or asks for it and says why
 * (Probe::join_text()). Over 15 keys a search filters the table. A saved mapping (supplier page)
 * warns when a mapped key is emptied: products keep the old value.
 * The settings of a choice wait in the row after the key's (data-fieldmap-extra), opened by the gear
 * beside the select; field-map.js shows the gear only for a choice with settings and marks it when
 * one is set. Each setting (data-fieldmap-setting: the choices it is for) sends data-fieldmap-opt
 * (Field_Map::OPTS) while its choice is taken, opened or not: separators, what means in stock, the
 * cost's VAT and its rate, the unit of a weight or a size (the shop's by default, said in the option),
 * and the engine's rules (fallback key, value map, template, URL prefix, what means out of stock,
 * stock levels, unknown values). A row shows the key's name (no "@") and sends its path
 * (data-fieldmap-path); a unit is not a row of its own but part of its element's. The wizard gets
 * it from cbc_wizard_poll (Field_Map::html()).
 *
 * @var array[] $cbc_map Field_Map::view() of each source.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Pricing;

defined( 'ABSPATH' ) || exit;

$cbc_map_groups = array();

// The menu "Uvozi kao": the registry's choices (Profile::targets()), one optgroup per group.
foreach ( Field_Map::choices() as $cbc_choice => $cbc_target ) {
	$cbc_map_groups[ $cbc_target['group'] ][ $cbc_choice ] = $cbc_target['label'];
}

// The shop's targets the licence does not include: in their group, disabled, with the reason.
$cbc_locked = Field_Map::locked();
foreach ( $cbc_locked as $cbc_choice => $cbc_target ) {
	$cbc_map_groups[ $cbc_target['group'] ][ $cbc_choice ] = $cbc_target['label'] . ' · ' . __( 'viši paket licence', 'connect-by-code' );
}

// Units a size can come in: the shop's first, then the fixed ones, a key beside it, or the value itself.
$cbc_units = array(
	'weight'              => array( (string) get_option( 'woocommerce_weight_unit', 'kg' ), array_keys( Normalizer::UNITS['weight'] ) ),
	'length width height' => array( (string) get_option( 'woocommerce_dimension_unit', 'cm' ), array_keys( Normalizer::UNITS['dimension'] ) ),
);
$cbc_opt   = static fn( array $key, string $name ) => (string) ( $key['opts'][ $name ] ?? '' );
$cbc_for   = static fn( string $name ) => implode( ' ', Field_Map::opt_for( $name ) );
// Lists of the shop (global attributes, taxonomies) take a separator like tags.
$cbc_lists = implode( ' ', array_diff( Field_Map::opt_for( 'split' ), array( 'cat1', 'cat2', 'cat3', 'tag' ) ) );
// The taxonomies the brand may go to, by name: WooCommerce's brands, then the shop's (Targets).
$cbc_brand = taxonomy_exists( 'product_brand' ) ? array( 'product_brand' => __( 'WooCommerce brendovi', 'connect-by-code' ) ) : array();
foreach ( Field_Map::choices() + $cbc_locked as $cbc_choice => $cbc_target ) {
	if ( str_starts_with( $cbc_choice, 'tax:' ) ) {
		$cbc_brand[ substr( $cbc_choice, 4 ) ] = $cbc_target['label'];
	}
}
$cbc_hide  = static fn( string $as, string $name ) => in_array( $as, Field_Map::opt_for( $name ), true ) ? '' : ' hidden';
$cbc_more  = array(
	'fallback' => array( __( 'Ako je prazno, uzmi ključ', 'connect-by-code' ), '' ),
	'map'      => array( __( 'Pretvorba vrijednosti (po retku: vrijednost = rezultat; * su ostale)', 'connect-by-code' ), __( 'npr. Da = 1', 'connect-by-code' ) ),
	'template' => array( __( 'Oblik vrijednosti ({value} je ova vrijednost, {ključ} vrijednost drugog ključa)', 'connect-by-code' ), __( 'npr. {value} {boja}', 'connect-by-code' ) ),
	'prefix'   => array( __( 'Početak adrese (tekst, ili ključ koji počinje s / ili @)', 'connect-by-code' ), __( 'npr. https://cdn.example.com/', 'connect-by-code' ) ),
	'out'      => array( __( 'Nema na zalihi kad je', 'connect-by-code' ), __( 'npr. Po narudžbi*', 'connect-by-code' ) ),
	'levels'   => array( __( 'Razine u količine (po retku: vrijednost = količina; prazno je nepoznato)', 'connect-by-code' ), __( 'npr. 4 = 50', 'connect-by-code' ) ),
	'unknown'  => array( __( 'Vrijednosti bez podatka o zalihi', 'connect-by-code' ), __( 'npr. -, n/a', 'connect-by-code' ) ),
);

// A taxonomy the brand's setting and its own mapping both write, in any source: shown, left to the user.
$cbc_brand_clash = Field_Map::brand_clash( array_column( $cbc_map, 'fields' ) );
if ( '' !== $cbc_brand_clash ) :
	?>
<div class="alert alert--warning" role="alert" data-fieldmap-brand-clash>
	<span class="alert__icon" aria-hidden="true"></span>
	<p><?php echo esc_html( $cbc_brand_clash ); ?></p>
</div>
	<?php
endif;

foreach ( $cbc_map as $cbc_src ) :
	// Mapped keys first; each keeps its index, which is what the form sends.
	$cbc_order = array_keys( $cbc_src['keys'] );
	usort( $cbc_order, static fn( $a, $b ) => array( '' === $cbc_src['keys'][ $a ]['as'], $a ) <=> array( '' === $cbc_src['keys'][ $b ]['as'], $b ) );
	$cbc_join = $cbc_src['join'];
	?>
<section class="fieldmap__source" data-fieldmap-source="<?php echo esc_attr( $cbc_src['id'] ); ?>"<?php echo $cbc_src['main'] ? ' data-fieldmap-main' : ''; ?>>
	<h3>
		<?php echo esc_html( ( '' !== $cbc_src['name'] ? $cbc_src['name'] : __( 'Izvor', 'connect-by-code' ) . ' ' . $cbc_src['id'] . ' · ' . $cbc_src['label'] ) . ( $cbc_src['main'] && count( $cbc_map ) > 1 ? ' · ' . __( 'glavni', 'connect-by-code' ) : '' ) ); ?>
		<?php if ( '' !== $cbc_src['format'] ) : ?>
		<span class="fieldmap__tag"><?php echo esc_html( strtoupper( $cbc_src['format'] ) ); ?></span>
		<?php endif; ?>
		<?php if ( $cbc_src['records'] ) : ?>
		<span class="fieldmap__count">
			<?php
			/* translators: %s: number of records */
			$cbc_count = sprintf( _n( '%s zapis', '%s zapisa', $cbc_src['records'], 'connect-by-code' ), number_format_i18n( $cbc_src['records'] ) );
			/* translators: %s: number of records */
			echo esc_html( $cbc_src['cut'] ? sprintf( __( 'najmanje %s', 'connect-by-code' ), $cbc_count ) : $cbc_count );
			?>
		</span>
		<?php endif; ?>
	</h3>

	<?php if ( ! $cbc_src['main'] ) : ?>
	<div class="fieldmap__join" data-fieldmap-join>
		<p class="fieldmap__joined" data-fieldmap-joined<?php echo null === $cbc_join ? ' hidden' : ''; ?>>
			<?php echo esc_html__( 'Spojeno s glavnim izvorom preko ključa', 'connect-by-code' ); ?>
			<strong data-fieldmap-join-name><?php echo esc_html( 'keep' === $cbc_join ? sprintf( $cbc_src['from'], $cbc_src['keep'] ) : ( null === $cbc_join ? '' : $cbc_src['keys'][ $cbc_join ]['name'] ?? '' ) ); ?></strong>
			<span aria-hidden="true">·</span>
			<button type="button" class="btn btn--link" data-fieldmap-join-change><?php echo esc_html__( 'Promijeni', 'connect-by-code' ); ?></button>
		</p>
		<div class="alert alert--warning" role="alert" data-fieldmap-join-ask<?php echo null === $cbc_join ? '' : ' hidden'; ?>>
			<span class="alert__icon" aria-hidden="true"></span>
			<p data-fieldmap-join-note><?php echo esc_html( '' !== $cbc_src['note'] ? $cbc_src['note'] : __( 'Nisam pronašao ključ po kojem se ovaj izvor spaja s glavnim. Odaberi ključ koji je šifra proizvoda u ovom izvoru.', 'connect-by-code' ) ); ?></p>
		</div>
		<label class="fieldmap__pick" data-fieldmap-join-pick<?php echo null === $cbc_join ? '' : ' hidden'; ?>>
			<span><?php echo esc_html__( 'Odaberi ključ koji je šifra proizvoda u ovom izvoru', 'connect-by-code' ); ?></span>
			<select data-fieldmap-join-select>
				<option value=""><?php echo esc_html__( '— odaberi —', 'connect-by-code' ); ?></option>
				<?php if ( 'keep' === $cbc_join ) : ?>
				<option value="keep" selected><?php echo esc_html( sprintf( $cbc_src['from'], $cbc_src['keep'] ) ); ?></option>
				<?php endif; ?>
				<?php foreach ( $cbc_src['keys'] as $cbc_i => $cbc_key ) : ?>
					<?php if ( ! $cbc_key['pairs'] && ! $cbc_key['unit'] ) : ?>
				<option value="<?php echo (int) $cbc_i; ?>"<?php selected( $cbc_join, $cbc_i ); ?>><?php echo esc_html( $cbc_key['name'] ); ?></option>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
		</label>
	</div>
	<?php endif; ?>

	<?php if ( '' !== $cbc_src['clash'] ) : ?>
	<div class="alert alert--warning" role="alert" data-fieldmap-clash>
		<span class="alert__icon" aria-hidden="true"></span>
		<p><?php echo esc_html( $cbc_src['clash'] ); ?></p>
	</div>
	<?php endif; ?>

	<?php if ( count( $cbc_src['keys'] ) > 15 ) : ?>
	<div class="search">
		<input type="search" placeholder="<?php echo esc_attr__( 'Traži ključ ili vrijednost…', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Traži ključ', 'connect-by-code' ); ?>" data-fieldmap-search>
	</div>
	<?php endif; ?>

	<datalist id="cbc-fieldmap-keys-<?php echo esc_attr( $cbc_src['id'] ); ?>">
		<?php foreach ( $cbc_src['keys'] as $cbc_key ) : ?>
			<?php if ( ! $cbc_key['pairs'] ) : ?>
		<option value="<?php echo esc_attr( $cbc_key['label'] ); ?>"></option>
			<?php endif; ?>
		<?php endforeach; ?>
	</datalist>

	<table class="table fieldmap__table">
		<thead>
			<tr>
				<th><?php echo esc_html__( 'Ključ u feedu', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Primjer vrijednosti', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Uvozi kao', 'connect-by-code' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php
			foreach ( $cbc_order as $cbc_i ) :
				$cbc_key = $cbc_src['keys'][ $cbc_i ];
				$cbc_as  = $cbc_key['as'];
				?>
			<tr data-fieldmap-key="<?php echo (int) $cbc_i; ?>" data-fieldmap-path="<?php echo esc_attr( $cbc_key['label'] ); ?>">
				<th><?php echo esc_html( $cbc_key['name'] ); ?></th>
				<td class="fieldmap__example">
					<?php if ( mb_strlen( $cbc_key['example'] ) > 30 ) : ?>
					<span class="fieldmap__value" tabindex="0" data-tooltip="<?php echo esc_attr( $cbc_key['example'] ); ?>"><span><?php echo esc_html( $cbc_key['example'] ); ?></span></span>
					<?php else : ?>
					<span class="fieldmap__value"><span><?php echo esc_html( '' !== $cbc_key['example'] ? $cbc_key['example'] : '—' ); ?></span></span>
					<?php endif; ?>
				</td>
				<td>
					<div class="fieldmap__choice">
						<select data-fieldmap-as aria-label="<?php echo esc_attr( sprintf( /* translators: %s: feed key */ __( 'Uvozi %s kao', 'connect-by-code' ), $cbc_key['name'] ) ); ?>">
							<option value=""><?php echo esc_html__( 'Ne uvozi', 'connect-by-code' ); ?></option>
							<?php if ( '' !== $cbc_key['keep'] ) : ?>
							<option value="<?php echo esc_attr( $cbc_as ); ?>" selected><?php echo esc_html( sprintf( $cbc_src['from'], $cbc_key['keep'] ) ); ?></option>
							<?php endif; ?>
							<?php
							foreach ( $cbc_map_groups as $cbc_group => $cbc_labels ) :
								// A pairs field is only an attribute; the sku only in the main source.
								$cbc_labels = array_filter( $cbc_labels, static fn( $c ) => ( 'sku' !== $c || $cbc_src['main'] ) && ( ! $cbc_key['pairs'] || 'attribute' === $c ), ARRAY_FILTER_USE_KEY );

								if ( ! $cbc_labels ) {
									continue;
								}
								?>
							<optgroup label="<?php echo esc_attr( $cbc_group ); ?>">
								<?php foreach ( $cbc_labels as $cbc_choice => $cbc_label ) : ?>
								<option value="<?php echo esc_attr( $cbc_choice ); ?>"<?php selected( $cbc_as, $cbc_choice ); ?><?php echo isset( $cbc_locked[ $cbc_choice ] ) ? ' disabled data-fieldmap-locked' : ''; ?>><?php echo esc_html( $cbc_label ); ?></option>
								<?php endforeach; ?>
							</optgroup>
							<?php endforeach; ?>
						</select>
						<?php /* translators: %s: feed key */ ?>
						<button type="button" class="fieldmap__gear" data-tooltip="<?php echo esc_attr__( 'Postavke polja', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Postavke polja %s', 'connect-by-code' ), $cbc_key['name'] ) ); ?>" aria-expanded="false" aria-controls="cbc-fieldmap-<?php echo esc_attr( $cbc_src['id'] . '-' . $cbc_i ); ?>" data-fieldmap-gear hidden></button>
					</div>
					<?php if ( $cbc_src['saved'] && '' !== $cbc_as ) : ?>
					<p class="fieldmap__dropped" data-fieldmap-dropped hidden><?php echo esc_html__( 'Postojeći proizvodi zadržavaju staru vrijednost; polje se više ne ažurira.', 'connect-by-code' ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<tr class="fieldmap__extra" id="cbc-fieldmap-<?php echo esc_attr( $cbc_src['id'] . '-' . $cbc_i ); ?>" data-fieldmap-extra hidden>
				<td colspan="3">
					<div class="fieldmap__settings">
						<label data-fieldmap-setting="cat1 cat2 cat3"<?php echo str_starts_with( $cbc_as, 'cat' ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Razine razdvaja znak', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, 'split' ) ); ?>" placeholder="<?php echo esc_attr__( 'npr. > ili -', 'connect-by-code' ); ?>" data-fieldmap-opt="split"></label>
						<label data-fieldmap-setting="tag"<?php echo 'tag' === $cbc_as ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Više oznaka razdvaja znak', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, 'split' ) ); ?>" placeholder="<?php echo esc_attr__( 'prazno: cijela vrijednost je jedna oznaka', 'connect-by-code' ); ?>" data-fieldmap-opt="split"></label>
						<?php if ( '' !== $cbc_lists ) : ?>
						<label data-fieldmap-setting="<?php echo esc_attr( $cbc_lists ); ?>"<?php echo in_array( $cbc_as, explode( ' ', $cbc_lists ), true ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Više vrijednosti razdvaja znak', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, 'split' ) ); ?>" placeholder="<?php echo esc_attr__( 'prazno: cijela vrijednost je jedna vrijednost', 'connect-by-code' ); ?>" data-fieldmap-opt="split"></label>
						<?php endif; ?>
						<?php
						// Saved, or the default (WooCommerce's brands); "," is none at all.
						$cbc_taxes = '' === $cbc_opt( $cbc_key, 'taxonomies' ) ? Field_Map::brand_taxonomies() : array_values( array_filter( explode( ',', $cbc_opt( $cbc_key, 'taxonomies' ) ) ) );
						?>
						<?php if ( $cbc_brand || $cbc_taxes ) : ?>
						<div class="fieldmap__taxonomies" data-fieldmap-setting="brand"<?php echo 'brand' === $cbc_as ? '' : ' hidden'; ?>>
							<span><?php echo esc_html__( 'Brend upiši u (marže po brendu vrijede uvijek)', 'connect-by-code' ); ?></span>
							<input type="hidden" value="<?php echo esc_attr( implode( ',', $cbc_taxes ) ?: ( Field_Map::brand_taxonomies() ? ',' : '' ) ); ?>" data-fieldmap-default="<?php echo esc_attr( implode( ',', Field_Map::brand_taxonomies() ) ); ?>" data-fieldmap-opt="taxonomies">
							<?php // A saved taxonomy the shop no longer has stays, so it can be switched off. ?>
							<?php foreach ( $cbc_brand + array_fill_keys( array_diff( $cbc_taxes, array_keys( $cbc_brand ) ), '' ) as $cbc_tax => $cbc_tax_label ) : ?>
							<label class="toggle">
								<?php
								// The licence's: one not included is disabled with the reason; a saved one stays to switch off.
								$cbc_on   = in_array( (string) $cbc_tax, $cbc_taxes, true );
								$cbc_lock = isset( $cbc_locked[ 'tax:' . $cbc_tax ] );
								?>
								<input type="checkbox" value="<?php echo esc_attr( $cbc_tax ); ?>" data-fieldmap-taxonomy<?php checked( $cbc_on ); ?><?php echo $cbc_lock ? ' data-fieldmap-locked' . ( $cbc_on ? '' : ' disabled' ) : ''; ?>>
								<span></span>
								<?php /* translators: %s: taxonomy name */ ?>
								<?php echo esc_html( '' === $cbc_tax_label ? sprintf( __( '%s (trenutačno nije dostupno)', 'connect-by-code' ), $cbc_tax ) : ( $cbc_lock ? $cbc_tax_label . ' · ' . ( $cbc_on ? __( 'nije uključeno u licencu; ne upisuje se', 'connect-by-code' ) : __( 'viši paket licence', 'connect-by-code' ) ) : $cbc_tax_label ) ); ?>
							</label>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
						<label data-fieldmap-setting="stock"<?php echo 'stock' === $cbc_as ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Na zalihi kad je', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, 'stock' ) ); ?>" placeholder="<?php echo esc_attr__( 'prazno: broj komada', 'connect-by-code' ); ?>" data-fieldmap-opt="stock"></label>
						<label data-fieldmap-setting="cost"<?php echo 'cost' === $cbc_as ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'PDV', 'connect-by-code' ); ?></span>
							<select data-fieldmap-opt="vat">
								<option value=""><?php echo esc_html__( 'cijena je bez PDV-a', 'connect-by-code' ); ?></option>
								<option value="1"<?php selected( $cbc_opt( $cbc_key, 'vat' ), '1' ); ?>><?php echo esc_html__( 'cijena uključuje PDV (uklanja se)', 'connect-by-code' ); ?></option>
							</select>
						</label>
						<label data-fieldmap-setting="cost" data-fieldmap-if="vat"<?php echo 'cost' === $cbc_as && '1' === $cbc_opt( $cbc_key, 'vat' ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Stopa PDV-a (%) ili ključ sa stopom', 'connect-by-code' ); ?></span><input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, 'rate' ) ); ?>" placeholder="<?php /* translators: %s: the shop's VAT rate */ echo esc_attr( sprintf( __( 'stopa trgovine: %s', 'connect-by-code' ), wc_format_localized_decimal( Pricing::vat() ) ) ); ?>" list="cbc-fieldmap-keys-<?php echo esc_attr( $cbc_src['id'] ); ?>" data-fieldmap-opt="rate"></label>
						<?php foreach ( $cbc_units as $cbc_sizes => [ $cbc_shop, $cbc_list ] ) : ?>
							<?php
							// A key with a unit beside it reads that unit, unless the size says otherwise.
							$cbc_unit = (string) ( $cbc_key['opts']['unit'] ?? ( '' === $cbc_key['measure'] ? '' : 'key' ) );
							?>
						<label data-fieldmap-setting="<?php echo esc_attr( $cbc_sizes ); ?>"<?php echo in_array( $cbc_as, explode( ' ', $cbc_sizes ), true ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Jedinica u feedu', 'connect-by-code' ); ?></span>
							<select data-fieldmap-opt="unit" data-fieldmap-default="<?php echo esc_attr( '' === $cbc_key['measure'] ? '' : 'key' ); ?>">
								<?php /* translators: %s: the shop's unit */ ?>
								<option value=""><?php echo esc_html( sprintf( __( 'kao u trgovini (%s)', 'connect-by-code' ), $cbc_shop ) ); ?></option>
								<?php if ( '' !== $cbc_key['measure'] ) : ?>
								<?php /* translators: %s: feed key */ ?>
								<option value="key"<?php selected( $cbc_unit, 'key' ); ?>><?php echo esc_html( sprintf( __( 'iz ključa %s', 'connect-by-code' ), $cbc_key['measure'] ) ); ?></option>
								<?php endif; ?>
								<?php foreach ( $cbc_list as $cbc_code ) : ?>
								<option value="<?php echo esc_attr( $cbc_code ); ?>"<?php selected( $cbc_unit, $cbc_code ); ?>><?php echo esc_html( $cbc_code ); ?></option>
								<?php endforeach; ?>
								<option value="value"<?php selected( $cbc_unit, 'value' ); ?>><?php echo esc_html__( 'u samoj vrijednosti (npr. 9100 g)', 'connect-by-code' ); ?></option>
							</select>
						</label>
						<?php endforeach; ?>
						<?php if ( '' !== $cbc_key['levels'] ) : ?>
						<?php /* translators: %s: feed values and the quantities they stand for */ ?>
						<p data-fieldmap-setting="keep:stock"><?php echo esc_html( sprintf( __( 'Razine u količine: %s', 'connect-by-code' ), $cbc_key['levels'] ) ); ?></p>
						<?php endif; ?>
						<label data-fieldmap-setting="msrp"<?php echo in_array( $cbc_as, array( 'msrp', 'keep:msrp' ), true ) ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'PDV', 'connect-by-code' ); ?></span>
							<select data-fieldmap-vat data-fieldmap-default="1">
								<option value="1"<?php selected( $cbc_src['vat'] ); ?>><?php echo esc_html__( 'cijena uključuje PDV', 'connect-by-code' ); ?></option>
								<option value="0"<?php selected( ! $cbc_src['vat'] ); ?>><?php echo esc_html__( 'cijena je bez PDV-a', 'connect-by-code' ); ?></option>
							</select>
						</label>
						<?php foreach ( $cbc_more as $cbc_name => [ $cbc_label, $cbc_hint ] ) : ?>
						<label data-fieldmap-setting="<?php echo esc_attr( $cbc_for( $cbc_name ) ); ?>"<?php echo $cbc_hide( $cbc_as, $cbc_name ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute. ?>><span><?php echo esc_html( $cbc_label ); ?></span>
							<?php if ( 'fallback' === $cbc_name ) : ?>
							<select data-fieldmap-opt="fallback">
								<option value=""><?php echo esc_html__( '— nijedan —', 'connect-by-code' ); ?></option>
								<?php
								// A fallback the keys no longer have stays chosen, as it was saved.
								$cbc_was   = $cbc_opt( $cbc_key, 'fallback' );
								$cbc_fall  = array_column( array_filter( $cbc_src['keys'], static fn( $k ) => ! $k['pairs'] ), 'name', 'label' );
								$cbc_fall += '' === $cbc_was ? array() : array( $cbc_was => $cbc_was );
								foreach ( $cbc_fall as $cbc_path => $cbc_shown ) :
									?>
								<option value="<?php echo esc_attr( $cbc_path ); ?>"<?php selected( $cbc_was, (string) $cbc_path ); ?>><?php echo esc_html( $cbc_shown ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php elseif ( in_array( $cbc_name, array( 'map', 'levels' ), true ) ) : ?>
							<textarea rows="3" placeholder="<?php echo esc_attr( $cbc_hint ); ?>" data-fieldmap-opt="<?php echo esc_attr( $cbc_name ); ?>"><?php echo esc_textarea( $cbc_opt( $cbc_key, $cbc_name ) ); ?></textarea>
							<?php else : ?>
							<input type="text" value="<?php echo esc_attr( $cbc_opt( $cbc_key, $cbc_name ) ); ?>" placeholder="<?php echo esc_attr( $cbc_hint ); ?>" data-fieldmap-opt="<?php echo esc_attr( $cbc_name ); ?>">
							<?php endif; ?>
						</label>
						<?php endforeach; ?>
					</div>
				</td>
			</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
</section>
<?php endforeach; ?>
