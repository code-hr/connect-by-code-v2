<?php
/**
 * Part of Povezivanje: the background download and analysis of every source in full with its real
 * progress (partials/connecting.php, in partials/sources.php); done, the wizard goes on to the
 * mapping by itself. The sources (records, join, add, change, main, remove, the SFTP server key, the
 * file of a ZIP) show here when the probe needs a choice or failed, and when the user opens
 * "Izvori podataka" from the mapping.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel" data-step="connect" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Izvori podataka', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Svaki izvor preuzima se i analizira u cijelosti. Dodaj izvor, uredi ga ili ispravi ono što treba; proizvodi se još ne uvoze.', 'connect-by-code' ); ?></p>
		</div>

		<?php
		$cbc_source_form  = 'cbc-source';
		$cbc_source_field = 'source';
		include CBC_PATH . 'templates/partials/sources.php';
		?>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary btn--next" data-wizard="next" disabled><?php echo esc_html__( 'Nastavi na mapiranje', 'connect-by-code' ); ?></button>
		</div>
	</div>
</section>
