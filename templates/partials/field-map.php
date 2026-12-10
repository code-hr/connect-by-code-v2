<?php
/**
 * Field mapping of a profile's sources (čarobnjak, korak 3; the supplier page's tab Mapiranje): the
 * tables come from partials/field-map-sources.php, here or later through cbc_wizard_poll;
 * field-map.js keeps them in step and reads them.
 *
 * @var array[] $cbc_map Field_Map::view() of each source; empty while the wizard waits for its probe.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_map ??= array();
// For field-map.js: the field each choice fills, the choices more than one key may take, fields that may not go together.
$cbc_map_choices = Field_Map::choices();
$cbc_map_data    = array(
	'choices'  => array_map( static fn( $t ) => $t['field'], $cbc_map_choices ),
	'multi'    => array_keys( array_filter( $cbc_map_choices, static fn( $t ) => $t['multi'] ) ),
	'required' => Field_Map::required(),
	'parts'    => Field_Map::parts(),
	'clash'    => Field_Map::conflicts(),
	'labels'   => array_map( static fn( $t ) => $t['label'], array_intersect_key( Profile::targets(), Field_Map::conflicts() ) ),
);
?>
<div class="fieldmap" data-fieldmap>
	<script type="application/json" data-fieldmap-data><?php echo wp_json_encode( $cbc_map_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<?php include CBC_PATH . 'templates/partials/field-map-sources.php'; ?>
</div>
