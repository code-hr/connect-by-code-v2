<?php
/**
 * Field mapping of a profile's sources (čarobnjak, korak 3; the supplier page's tab Mapiranje): the
 * tables come from partials/field-map-sources.php, here or later through cbc_wizard_poll;
 * field-map.js reads them and draws the preview of the sample.
 *
 * @var array[] $cbc_map Field_Map::view() of each source; empty while the wizard waits for its probe.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;

defined( 'ABSPATH' ) || exit;

$cbc_map ??= array();
// For map.scans(): the records of each source and the first products.
$cbc_map_text = array(
	'source'   => __( 'Izvor', 'connect-by-code' ),
	'records'  => __( 'Zapisa', 'connect-by-code' ),
	'atLeast'  => __( 'najmanje', 'connect-by-code' ),
	/* translators: 1: how old the sample is, 2: time until a new call is allowed */
	'kept'     => __( 'Koristim uzorak od prije %1$s (novi dohvat moguć za %2$s)', 'connect-by-code' ),
	'keptTip'  => __( 'Dobavljač ograničava broj poziva, pa se koristi zadnje preuzimanje (vrijedi 24 sata). Prvi uvoz ga koristi bez novog poziva.', 'connect-by-code' ),
	'none'     => __( 'U uzorku nema zapisa sa šifrom. Provjeri mapiranje polja.', 'connect-by-code' ),
	'products' => __( 'Prvi proizvodi iz svih izvora, kako će se uvesti', 'connect-by-code' ),
	'yes'      => __( 'da', 'connect-by-code' ),
	'no'       => __( 'ne', 'connect-by-code' ),
	'sku'      => __( 'Šifra', 'connect-by-code' ),
	'ean'      => __( 'EAN', 'connect-by-code' ),
	'name'     => __( 'Naziv', 'connect-by-code' ),
	'brand'    => __( 'Brend', 'connect-by-code' ),
	'cost'     => __( 'Nabavna cijena', 'connect-by-code' ),
	'msrp'     => __( 'MPC', 'connect-by-code' ),
	'stock'    => __( 'Zaliha', 'connect-by-code' ),
	'category' => __( 'Kategorija', 'connect-by-code' ),
	'images'   => __( 'Slika', 'connect-by-code' ),
);
?>
<div class="fieldmap" data-fieldmap>
	<script type="application/json" data-fieldmap-data><?php echo wp_json_encode( array( 'required' => Field_Map::REQUIRED, 'error' => Field_Map::required(), 'text' => $cbc_map_text ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<?php include CBC_PATH . 'templates/partials/field-map-sources.php'; ?>
</div>
