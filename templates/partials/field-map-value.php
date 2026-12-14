<?php
/**
 * Obrada vrijednosti in the mapping's settings (the dialog of field-map-sources.php): only the parts
 * the row's field takes are shown (field-map.js, data.shaped from Field_Map::shapes()); a hidden
 * part is disabled. Spaces (toggle), text before and after, the decimal separator, the unit (the key
 * of the unit beside the value, the unit of values without one: weight or dimension by
 * data.measure), how the source gives photo addresses (full, a base typed in, a base from a key of
 * the record or of the whole feed; the keys come from the source's, the feed's from the preview) and
 * replacements, whether a price includes VAT (and its rate: the shop's standard one, a number or a
 * key); a warning when an identifier's processing changes; then the example product's value
 * before and after, read from the download as the import reads it (options.value,
 * Probe::value_preview(); nothing is saved). "Primijeni postavke" keeps them in the row
 * (data-fieldmap-value); saving the mapping writes them.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Normalizer;

defined( 'ABSPATH' ) || exit;

$cbc_unit_names = array(
	'g'   => __( 'Gram (g)', 'connect-by-code' ),
	'dag' => __( 'Dekagram (dag)', 'connect-by-code' ),
	'kg'  => __( 'Kilogram (kg)', 'connect-by-code' ),
	'lb'  => __( 'Funta (lb)', 'connect-by-code' ),
	'oz'  => __( 'Unca (oz)', 'connect-by-code' ),
	'mm'  => __( 'Milimetar (mm)', 'connect-by-code' ),
	'cm'  => __( 'Centimetar (cm)', 'connect-by-code' ),
	'dm'  => __( 'Decimetar (dm)', 'connect-by-code' ),
	'm'   => __( 'Metar (m)', 'connect-by-code' ),
	'in'  => __( 'Inč (in)', 'connect-by-code' ),
	'yd'  => __( 'Jard (yd)', 'connect-by-code' ),
);
$cbc_shop_units = array(
	'weight'    => (string) get_option( 'woocommerce_weight_unit', 'kg' ),
	'dimension' => (string) get_option( 'woocommerce_dimension_unit', 'cm' ),
);
?>
<div class="fieldmap__value" data-value-box hidden>
	<h5><?php echo esc_html__( 'Obrada vrijednosti', 'connect-by-code' ); ?></h5>
	<div data-value-identity hidden>
		<?php
		$cbc_alert_type    = 'warning';
		$cbc_alert_title   = __( 'Promjena obrade šifre mijenja identitet proizvoda.', 'connect-by-code' );
		$cbc_alert_message = __( 'Proizvodi se povezuju po obrađenoj šifri: proizvod čija se šifra promijeni uvozi se kao novi, a postojeći se smatra nestalim iz feeda. Postojeće šifre i veze proizvoda ne mijenjaju se automatski.', 'connect-by-code' );
		include __DIR__ . '/alert.php';
		unset( $cbc_alert_type, $cbc_alert_title, $cbc_alert_message );
		?>
	</div>
	<div class="fieldmap__value-grid">
		<?php $cbc_brand_taxonomies = \ConnectByCode\Admin\Field_Map::brand_taxonomies(); ?>
		<?php if ( count( $cbc_brand_taxonomies ) > 1 ) : ?>
		<div class="fieldmap__value-field fieldmap__value-wide" data-value-part="taxonomies">
			<span><?php echo esc_html__( 'Upiši brend u', 'connect-by-code' ); ?></span>
			<div class="fieldmap__value-checks">
				<?php foreach ( $cbc_brand_taxonomies as $cbc_tax => $cbc_tax_label ) : ?>
				<label class="toggle"><input type="checkbox" value="<?php echo esc_attr( $cbc_tax ); ?>" data-value-taxonomy><span></span><?php echo esc_html( $cbc_tax_label ); ?></label>
				<?php endforeach; ?>
			</div>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Taksonomije brenda koje trgovina ima (WooCommerce i drugi pluginovi). Zadano: brendovi WooCommercea.', 'connect-by-code' ); ?></p>
		</div>
		<?php endif; ?>
		<?php
		$cbc_globals = array_filter( \ConnectByCode\Profile\Profile::targets( true ), static fn( $t, $id ) => str_starts_with( (string) $id, 'attr:' ) && \ConnectByCode\Profile\Targets::allowed( $t ), ARRAY_FILTER_USE_BOTH );
		?>
		<label class="fieldmap__value-field" data-value-part="specs">
			<span><?php echo esc_html__( 'Uvezi svojstva kao', 'connect-by-code' ); ?></span>
			<select data-value-to>
				<option value="attributes"><?php echo esc_html__( 'Atribute proizvoda', 'connect-by-code' ); ?></option>
				<option value="description"><?php echo esc_html__( 'Tablicu u opisu proizvoda', 'connect-by-code' ); ?></option>
				<option value="both"><?php echo esc_html__( 'Atribute i tablicu u opisu', 'connect-by-code' ); ?></option>
			</select>
		</label>
		<label class="fieldmap__value-field" data-value-part="specs">
			<span><?php echo esc_html__( 'Ne uvozi svojstva', 'connect-by-code' ); ?></span>
			<textarea rows="3" placeholder="<?php echo esc_attr__( 'Jedan naziv po retku', 'connect-by-code' ); ?>" data-value-skip></textarea>
		</label>
		<p class="fieldmap__meta fieldmap__value-wide" data-value-part="specs"><?php echo esc_html__( 'Tablica se dodaje na kraj opisa i pri svakoj sinkronizaciji zamjenjuje, pa se ne ponavlja; mapirani opis ostaje. Isti naziv i više vrijednosti spajaju se u jedno svojstvo. Ručno dodani atributi trgovine ostaju.', 'connect-by-code' ); ?></p>
		<?php if ( $cbc_globals ) : ?>
		<div class="fieldmap__value-field fieldmap__value-wide" data-value-part="specs">
			<span><?php echo esc_html__( 'Svojstva u globalne atribute', 'connect-by-code' ); ?></span>
			<div class="fieldmap__value-pairs" data-value-globals></div>
			<button type="button" class="btn btn--ghost btn--plus" data-value-global-add><?php echo esc_html__( 'Dodaj globalni atribut', 'connect-by-code' ); ?></button>
			<template data-value-global-options>
				<option value=""><?php echo esc_html__( 'Odaberi globalni atribut', 'connect-by-code' ); ?></option>
				<?php foreach ( $cbc_globals as $cbc_id => $cbc_global ) : ?>
				<option value="<?php echo esc_attr( $cbc_id ); ?>"><?php echo esc_html( (string) $cbc_global['label'] ); ?></option>
				<?php endforeach; ?>
			</template>
			<p class="fieldmap__meta"><?php echo esc_html__( 'Samo postojeći globalni atributi (Proizvodi → Atributi); plugin ih ne stvara. Vrijednosti postaju pojmovi atributa.', 'connect-by-code' ); ?></p>
		</div>
		<?php endif; ?>
		<label class="fieldmap__value-field" data-value-part="split">
			<span><?php echo esc_html__( 'Razdvajač oznaka', 'connect-by-code' ); ?></span>
			<input type="text" maxlength="10" placeholder="<?php echo esc_attr__( 'Npr. , ili ;', 'connect-by-code' ); ?>" data-value-split>
		</label>
		<p class="fieldmap__meta" data-value-part="split"><?php echo esc_html__( 'Kad jedna vrijednost sadrži više oznaka (npr. „gaming, RGB, bežično”). Prazno: cijela vrijednost je jedna oznaka.', 'connect-by-code' ); ?></p>
		<div class="fieldmap__value-check" data-value-part="spaces">
			<label class="toggle"><input type="checkbox" data-value-spaces><span></span><?php echo esc_html__( 'Ukloni sve razmake iz vrijednosti', 'connect-by-code' ); ?></label>
		</div>
		<label class="fieldmap__value-field" data-value-part="affix">
			<span><?php echo esc_html__( 'Tekst prije vrijednosti', 'connect-by-code' ); ?></span>
			<input type="text" maxlength="200" data-value-before>
		</label>
		<label class="fieldmap__value-field" data-value-part="affix">
			<span><?php echo esc_html__( 'Tekst poslije vrijednosti', 'connect-by-code' ); ?></span>
			<input type="text" maxlength="200" data-value-after>
		</label>
		<label class="fieldmap__value-field" data-value-part="decimal">
			<span><?php echo esc_html__( 'Decimalni separator', 'connect-by-code' ); ?></span>
			<select data-value-decimal>
				<option value="auto"><?php echo esc_html__( 'Automatski (prema izvoru)', 'connect-by-code' ); ?></option>
				<option value="comma"><?php echo esc_html__( 'Zarez (1.234,56)', 'connect-by-code' ); ?></option>
				<option value="dot"><?php echo esc_html__( 'Točka (1,234.56)', 'connect-by-code' ); ?></option>
			</select>
		</label>
		<label class="fieldmap__value-field" data-value-part="tax">
			<span><?php echo esc_html__( 'PDV u cijeni izvora', 'connect-by-code' ); ?></span>
			<select data-value-tax>
				<option value=""><?php echo esc_html__( 'Nije navedeno', 'connect-by-code' ); ?></option>
				<option value="net"><?php echo esc_html__( 'Cijena je bez PDV-a', 'connect-by-code' ); ?></option>
				<option value="gross"><?php echo esc_html__( 'Cijena uključuje PDV', 'connect-by-code' ); ?></option>
			</select>
		</label>
		<label class="fieldmap__value-field" data-value-part="tax" data-value-tax-for="gross">
			<span><?php echo esc_html__( 'Stopa PDV-a (%)', 'connect-by-code' ); ?></span>
			<input type="text" inputmode="decimal" maxlength="60" placeholder="<?php echo esc_attr__( 'Npr. 25 ili ključ sa stopom', 'connect-by-code' ); ?>" data-value-vat-rate>
		</label>
		<p class="fieldmap__meta fieldmap__value-wide" data-value-part="tax"><?php echo esc_html__( 'PDV dobavljača nije porez trgovine: plugin ga skida prema stopi koju upišeš (ili ključu izvora sa stopom) i sprema cijene bez PDV-a; porez prodajne cijene dodaje se jednom, prema poreznim postavkama trgovine. Nabavna cijena bez odabira je bez PDV-a; preporučena cijena se bez odabira ne sprema.', 'connect-by-code' ); ?></p>
		<label class="fieldmap__value-field" data-value-part="unit">
			<span><?php echo esc_html__( 'Ključ mjerne jedinice', 'connect-by-code' ); ?></span>
			<select data-value-unit-key data-value-keys>
				<option value=""><?php echo esc_html__( 'Bez zasebnog ključa', 'connect-by-code' ); ?></option>
			</select>
		</label>
		<?php foreach ( $cbc_shop_units as $cbc_kind => $cbc_shop ) : ?>
		<label class="fieldmap__value-field" data-value-part="unit" data-value-kind="<?php echo esc_attr( $cbc_kind ); ?>">
			<span><?php echo esc_html__( 'Jedinica vrijednosti bez oznake', 'connect-by-code' ); ?></span>
			<select data-value-unit>
				<?php /* translators: %s: the shop's unit */ ?>
				<option value=""><?php echo esc_html( sprintf( __( 'Jedinica trgovine (%s)', 'connect-by-code' ), $cbc_shop ) ); ?></option>
				<option value="value"><?php echo esc_html__( 'Vrijednost mora navesti jedinicu', 'connect-by-code' ); ?></option>
				<?php foreach ( array_intersect_key( $cbc_unit_names, Normalizer::UNITS[ $cbc_kind ] ) as $cbc_unit => $cbc_name ) : ?>
				<option value="<?php echo esc_attr( $cbc_unit ); ?>"><?php echo esc_html( $cbc_name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php /* translators: %s: the shop's unit */ ?>
		<p class="fieldmap__meta fieldmap__value-wide" data-value-part="unit" data-value-kind="<?php echo esc_attr( $cbc_kind ); ?>"><?php echo esc_html( sprintf( __( 'Jedinica navedena u vrijednosti (npr. „450 g”) ima prednost, zatim jedinica iz ključa. Sve se pretvara u WooCommerce jedinicu: %s.', 'connect-by-code' ), $cbc_shop ) ); ?></p>
		<?php endforeach; ?>
		<label class="fieldmap__value-field" data-value-part="base">
			<span><?php echo esc_html__( 'Adrese fotografija u izvoru', 'connect-by-code' ); ?></span>
			<select data-value-base-mode>
				<option value="full"><?php echo esc_html__( 'Pune adrese (http:// ili https://)', 'connect-by-code' ); ?></option>
				<option value="manual"><?php echo esc_html__( 'Relativne, osnovna adresa koju upišem', 'connect-by-code' ); ?></option>
				<option value="key"><?php echo esc_html__( 'Relativne, osnovna adresa iz ključa feeda', 'connect-by-code' ); ?></option>
			</select>
		</label>
		<label class="fieldmap__value-field" data-value-part="base" data-value-base-for="manual">
			<span><?php echo esc_html__( 'Osnovna adresa', 'connect-by-code' ); ?></span>
			<input type="url" placeholder="https://" data-value-base>
		</label>
		<label class="fieldmap__value-field" data-value-part="base" data-value-base-for="key">
			<span><?php echo esc_html__( 'Ključ s osnovnom adresom', 'connect-by-code' ); ?></span>
			<select data-value-base-key data-value-keys></select>
		</label>
		<p class="fieldmap__meta fieldmap__value-wide" data-value-part="base"><?php echo esc_html__( 'Relativne putanje i nazivi datoteka (npr. slike/123.jpg) dobivaju osnovnu adresu; pune adrese ostaju kakve jesu.', 'connect-by-code' ); ?></p>
		<div class="fieldmap__value-field fieldmap__value-wide" data-value-part="replace">
			<span><?php echo esc_html__( 'Zamjena dijela vrijednosti', 'connect-by-code' ); ?></span>
			<div class="fieldmap__value-pairs" data-value-pairs></div>
			<button type="button" class="btn btn--ghost btn--plus" data-value-pair-add><?php echo esc_html__( 'Dodaj zamjenu', 'connect-by-code' ); ?></button>
		</div>
	</div>
	<div class="fieldmap__value-result" aria-live="polite">
		<div>
			<span><?php echo esc_html__( 'Izvorna vrijednost', 'connect-by-code' ); ?></span>
			<strong data-value-raw></strong>
		</div>
		<div>
			<span><?php echo esc_html__( 'Konačna vrijednost', 'connect-by-code' ); ?></span>
			<strong data-value-final></strong>
		</div>
		<ul class="fieldmap__value-lines" data-value-note hidden></ul>
	</div>
</div>
