<?php
/**
 * Field mapping of a profile's sources (čarobnjak, korak Mapiranje; the supplier page's tab Mapiranje): the
 * tables come from partials/field-map-sources.php, here or later through cbc_wizard_poll;
 * field-map.js keeps them in step and reads them.
 *
 * @var array[] $cbc_map      Field_Map::view() of each source; empty while the wizard waits for its probe.
 * @var array[] $cbc_examples The example products of the sample (Wizard::example()), or none.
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
	// Fields more sources may fill (lists).
	'gather'   => array_keys( array_filter( Profile::targets( true ), static fn( $t ) => ! empty( $t['gather'] ) ) ),
	// Choices whose mapping takes rules (Record_Rules), those of a list (unique), and the rules' texts.
	'ruled'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => ! in_array( $t['field'], Record_Rules::NOT, true ) ) ),
	'lists'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => Record_Rules::multi( Profile::targets( true )[ $t['field'] ] ?? array() ) ) ),
	'rules'    => array(
		'open'    => __( 'Pravila obrade', 'connect-by-code' ),
		'set'     => __( 'Pravila obrade (postavljena)', 'connect-by-code' ),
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
	<?php include CBC_PATH . 'templates/partials/field-map-sources.php'; ?>
</div>
