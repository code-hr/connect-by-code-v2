<?php
/**
 * Field mapping of a profile's sources (čarobnjak, korak Mapiranje; the supplier page's tab Mapiranje): the
 * table and the sources come from partials/field-map-sources.php, here or later through cbc_wizard_poll
 * (data-fieldmap-body); field-map.js keeps them in step and reads them.
 *
 * @var array[] $cbc_map      Field_Map::view() of each source; empty while the wizard waits for its probe.
 * @var array[] $cbc_examples The example products of the sample (Wizard::example()), or none.
 * @var string  $cbc_map_sources The supplier's tab Povezivanje, or '' in the wizard.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_map      ??= array();
$cbc_examples ??= array();
// For field-map.js: the field each choice fills, the choices more than one key of a source may take, the fields' names.
$cbc_map_choices = Field_Map::choices();
$cbc_map_data    = array(
	'choices'  => array_map( static fn( $t ) => $t['field'], $cbc_map_choices ),
	'multi'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => $t['multi'] ) ),
	'required' => Field_Map::required(),
	'parts'    => Field_Map::parts(),
	'labels'   => array_map( static fn( $t ) => $t['label'], Profile::targets( true ) ),
	'texts'    => array(
		'ready'   => __( 'Mapiranje je spremno', 'connect-by-code' ),
		'done'    => __( 'Sva obavezna polja su mapirana.', 'connect-by-code' ),
		'missing' => __( 'Nedostaju obavezna polja', 'connect-by-code' ),
		'pick'    => __( 'Odaberi ključ za:', 'connect-by-code' ),
		/* translators: 1: mapped keys, 2: all keys */
		'count'   => __( '%1$s od %2$s ključeva mapirano', 'connect-by-code' ),
		'none'    => __( 'Još nema mapiranih polja. Odaberi polje uz ključ (filtar Svi) ili klikni obavezno polje iznad.', 'connect-by-code' ),
		'empty' => __( 'Nijedan ključ ne odgovara pretrazi ili filtru.', 'connect-by-code' ),
		/* translators: %s: a field of the product */
		'add'   => __( 'Mapiraj: %s', 'connect-by-code' ),
	),
	// Fields more sources may fill (lists).
	'gather'   => array_keys( array_filter( Profile::targets( true ), static fn( $t ) => ! empty( $t['gather'] ) ) ),
	// Choices a pairs key may take whole (Field_Map::takes_pairs()): its row offers only these.
	'pairs'    => array_values( array_filter( array_merge( array_keys( $cbc_map_choices ), array_keys( Field_Map::locked() ) ), array( Field_Map::class, 'takes_pairs' ) ) ),
	// Choices whose mapping takes rules (Record_Rules), those of a list (unique), and the rules' texts.
	'ruled'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => ! in_array( $t['field'], Record_Rules::NOT, true ) ) ),
	'lists'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => Record_Rules::multi( Profile::targets( true )[ $t['field'] ] ?? array() ) ) ),
	// Choices whose value may be processed (Field_Map::shapes(): the parts by the field's type), the kind of a size, and the texts.
	'shaped'   => Field_Map::shapes(),
	'measure'  => array_map( static fn( $t ) => Profile::targets( true )[ $t['field'] ]['type'], array_filter( $cbc_map_choices, static fn( $t ) => in_array( Profile::targets( true )[ $t['field'] ]['type'] ?? '', array( 'weight', 'dimension' ), true ) ) ),
	// Choices whose field takes values in its place (Profile::FIXED: never the identity, prices, stock or categories), and the texts.
	'chained'  => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => ! in_array( $t['field'], array_merge( Profile::FIXED, array( 'attributes' ) ), true ) ) ),
	'chain'    => array(
		'self'    => __( 'Ovaj ključ', 'connect-by-code' ),
		'source'  => __( 'Izvor', 'connect-by-code' ),
		'key'     => __( 'Ključ', 'connect-by-code' ),
		'pick'    => __( 'Odaberi ključ', 'connect-by-code' ),
		'up'      => __( 'Pomakni gore', 'connect-by-code' ),
		'down'    => __( 'Pomakni dolje', 'connect-by-code' ),
		'remove'  => __( 'Ukloni zamjensku vrijednost', 'connect-by-code' ),
		/* translators: %s: source id */
		'off'     => __( 'Izvor %s (cjelina je isključena: preskače se dok je ne uključiš)', 'connect-by-code' ),
		'settings' => __( 'Postavke zamjenske vrijednosti', 'connect-by-code' ),
		/* translators: 1: key, 2: source, 3: the row's key */
		'what'     => __( 'Zamjenska vrijednost: ključ %1$s (izvor %2$s), umjesto ključa %3$s.', 'connect-by-code' ),
		'apply'    => __( 'Primijeni na zamjensku vrijednost', 'connect-by-code' ),
		'applyRow' => __( 'Primijeni postavke', 'connect-by-code' ),
		'won'     => __( 'Koristi se', 'connect-by-code' ),
		'none'    => __( 'Nijedna vrijednost nije valjana: proizvod zadržava postojeću vrijednost.', 'connect-by-code' ),
		'empty'   => __( 'nema vrijednosti', 'connect-by-code' ),
		'missing' => __( 'Zamjenska vrijednost treba ključ.', 'connect-by-code' ),
		/* translators: %s: how many values in its place */
		'summary' => __( 'Zamjenske vrijednosti: %s, redom dok jedna ne bude valjana.', 'connect-by-code' ),
	),
	'value'    => array(
		'from'    => __( 'Zamijeni', 'connect-by-code' ),
		'to'      => __( 'Sa', 'connect-by-code' ),
		'remove'  => __( 'Ukloni zamjenu', 'connect-by-code' ),
		'base'    => __( 'Osnovna adresa mora početi s http:// ili https:// i ne smije imati razmake.', 'connect-by-code' ),
		'empty'   => __( 'Prazno: polje se ne upisuje iz ove vrijednosti.', 'connect-by-code' ),
		'loading' => __( 'Računam…', 'connect-by-code' ),
		'title'       => __( 'Obrađena vrijednost', 'connect-by-code' ),
		'set'         => __( 'Postavke mapiranja (obrada vrijednosti)', 'connect-by-code' ),
		// The processing in words (Način obrade).
		'spaces'      => __( 'Uklanjaju se svi razmaci.', 'connect-by-code' ),
		/* translators: %s: the separator */
		'split'       => __( 'Oznake se razdvajaju znakom „%s”.', 'connect-by-code' ),
		/* translators: %s: taxonomy names */
		'taxonomies'  => __( 'Brend se upisuje u: %s.', 'connect-by-code' ),
		/* translators: %s: where the properties go */
		'specs_to'    => __( 'Svojstva se uvoze kao: %s.', 'connect-by-code' ),
		/* translators: %s: property names */
		'specs_skip'  => __( 'Ne uvoze se: %s.', 'connect-by-code' ),
		/* translators: %s: property → global attribute */
		'specs_global' => __( 'U globalne atribute: %s.', 'connect-by-code' ),
		'property'    => __( 'Naziv svojstva', 'connect-by-code' ),
		/* translators: %s: the replacements */
		'replaced'    => __( 'Zamjena: %s.', 'connect-by-code' ),
		'nothing'     => __( '(prazno)', 'connect-by-code' ),
		/* translators: %s: text */
		'before'      => __( 'Tekst prije vrijednosti: „%s”.', 'connect-by-code' ),
		/* translators: %s: text */
		'after'       => __( 'Tekst poslije vrijednosti: „%s”.', 'connect-by-code' ),
		/* translators: %s: the separator */
		'decimal'     => __( 'Decimalni separator: %s.', 'connect-by-code' ),
		/* translators: %s: a unit */
		'unit'        => __( 'Vrijednost bez oznake jedinice: %s.', 'connect-by-code' ),
		/* translators: %s: the shop's unit */
		'shop'        => __( 'Pretvara se u WooCommerce jedinicu: %s.', 'connect-by-code' ),
		'shops'       => array(
			'weight'    => (string) get_option( 'woocommerce_weight_unit', 'kg' ),
			'dimension' => (string) get_option( 'woocommerce_dimension_unit', 'cm' ),
		),
		/* translators: %s: an address */
		'base_manual' => __( 'Osnovna adresa: %s.', 'connect-by-code' ),
		/* translators: %s: a key */
		'base_key'    => __( 'Osnovna adresa iz ključa: %s.', 'connect-by-code' ),
		'gross'       => __( 'Cijena u izvoru uključuje PDV: sprema se bez PDV-a, PDV dodaje trgovina jednom.', 'connect-by-code' ),
		'net'         => __( 'Cijena u izvoru je bez PDV-a.', 'connect-by-code' ),
		/* translators: %s: a rate or a key */
		'rate'        => __( 'Stopa PDV-a: %s.', 'connect-by-code' ),
	),
	'rules'    => array(
		'open'    => __( 'Postavke mapiranja', 'connect-by-code' ),
		'set'     => __( 'Postavke mapiranja (napredna obrada zapisa)', 'connect-by-code' ),
		/* translators: 1: feed key, 2: field of the product */
		'what'    => __( '%1$s → %2$s', 'connect-by-code' ),
		'plain'   => __( 'Koristi izvornu vrijednost', 'connect-by-code' ),
		'normal'  => __( 'Standardni uvoz izvorne vrijednosti, bez dodatnih pravila.', 'connect-by-code' ),
		'custom'  => __( 'Napredna obrada zapisa', 'connect-by-code' ),
		/* translators: %s: the conditions */
		'filter'  => __( 'Koriste se zapisi u kojima je %s.', 'connect-by-code' ),
		'and'     => __( ' i ', 'connect-by-code' ),
		'or'      => __( ' ili ', 'connect-by-code' ),
		/* translators: %s: keys */
		'grouped' => __( 'Zapisi se grupiraju po: %s.', 'connect-by-code' ),
		/* translators: %s: sort criteria */
		'sorted'  => __( 'Sortiranje: %s.', 'connect-by-code' ),
		/* translators: %s: which records */
		'pick'    => __( 'Odabir: %s.', 'connect-by-code' ),
		'unique'  => __( 'Identične vrijednosti se uklanjaju.', 'connect-by-code' ),
		'repeat'  => __( 'Identične vrijednosti ostaju.', 'connect-by-code' ),
		'gathers' => __( 'Popis: skupljaju se vrijednosti svih zapisa proizvoda.', 'connect-by-code' ),
		'single'  => __( 'Jedna vrijednost: kad zapisi proizvoda daju različite vrijednosti, polje se ne upisuje.', 'connect-by-code' ),
		/* translators: %s: the unit's key */
		'unit'    => __( 'Jedinica iz ključa: %s.', 'connect-by-code' ),
		'list'    => __( 'vrijednosti odvojene zarezom', 'connect-by-code' ),
		'sort'    => __( 'Odabir prvog, posljednjeg ili prvih N zapisa treba barem jedan kriterij sortiranja.', 'connect-by-code' ),
		'group'   => __( 'Odabir iz svake grupe treba barem jedan ključ grupiranja.', 'connect-by-code' ),
		'value'   => __( 'Uvjet filtriranja treba vrijednost.', 'connect-by-code' ),
		'number'  => __( 'Brojčani uvjet treba broj (npr. 200 ili 4,5).', 'connect-by-code' ),
		'n'       => __( 'N mora biti cijeli broj od 1 do 1000.', 'connect-by-code' ),
		'values'  => __( 'Konačne vrijednosti primjera:', 'connect-by-code' ),
		'loading' => __( 'Čitam lokalnu kopiju izvora…', 'connect-by-code' ),
	),
	// A taken option: a tag in the dropdown (badge) and who took it, in its tooltip.
	'why'      => array(
		'badge' => __( 'Zauzeto', 'connect-by-code' ),
		/* translators: %s: the feed key (and source) the field comes from */
		'taken' => __( 'Već mapirano: %s', 'connect-by-code' ),
	),
);
?>
<div class="fieldmap" data-fieldmap>
	<script type="application/json" data-fieldmap-data><?php echo wp_json_encode( $cbc_map_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<div class="fieldmap__body" data-fieldmap-body><?php include CBC_PATH . 'templates/partials/field-map-sources.php'; ?></div>
</div>
