<?php
/**
 * Field mapping of a profile's sources (čarobnjak, korak 3; later the tab Mapiranje): the tables come
 * from partials/field-map-sources.php, here or later through cbc_wizard_poll; field-map.js reads them.
 *
 * @var array[] $cbc_map Field_Map::view() of each source; empty while the wizard waits for its probe.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;

defined( 'ABSPATH' ) || exit;

$cbc_map ??= array();
?>
<div class="fieldmap" data-fieldmap>
	<script type="application/json" data-fieldmap-data><?php echo wp_json_encode( array( 'required' => Field_Map::REQUIRED, 'error' => Field_Map::required() ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<?php include CBC_PATH . 'templates/partials/field-map-sources.php'; ?>
</div>
