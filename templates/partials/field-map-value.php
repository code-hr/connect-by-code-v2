<?php
/**
 * Obrada vrijednosti in the mapping's settings (the dialog of field-map-sources.php): only the parts
 * the row's field takes are shown (field-map.js, data.shaped from Field_Map::shapes()); a hidden
 * part is disabled. Spaces (toggle), text before and after, the decimal separator, the unit (the key
 * of the unit beside the value, the unit of values without one: weight or dimension by
 * data.measure), how the source gives photo addresses (full, a base typed in, a base from a key of
 * the record or of the whole feed; the keys come from the source's, the feed's from the preview) and
 * replacements; a warning when an identifier's processing changes; then the example product's value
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
