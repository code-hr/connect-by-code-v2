<?php
/**
 * Universal connection: the main catalog, then further sources on an existing or new profile.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-sources" data-cbc-sources>
	<div class="cdc-sources__head">
		<h3>Izvori podataka</h3>
		<p>Postojeća ili nova prijava. Svi izvori ovog dobavljača zauzimaju jedno mjesto licence.</p>
	</div>
	<div class="cdc-sources__list" data-cbc-source-list></div>
	<button type="button" class="cdc-btn cdc-btn--ghost cdc-sources__add" data-cbc-source-add>
		<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>
		Dodaj izvor podataka
	</button>
</div>
