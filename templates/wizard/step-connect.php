<?php
/**
 * Step connect: the connection to the supplier, a background download and analysis of every source
 * in full with its progress (partials/connecting.php, in partials/sources.php), then the sources
 * (records, join, add, change, main, remove). The data is not shown: the mapping, categories and
 * brands use it.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="connect" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Povezivanje s dobavljačem', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Provjeravamo vezu i analiziramo podatke. Proizvodi se još ne uvoze.', 'connect-by-code' ); ?></p>
		</div>

		<?php
		$cbc_source_form  = 'cbc-source';
		$cbc_source_field = 'source';
		include CBC_PATH . 'templates/partials/sources.php';
		?>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary btn--next" data-wizard="next" disabled><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="tip tip--search">
			<h3><?php echo esc_html__( 'Što se provjerava', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Veza s dobavljačem, zapisi i polja svakog izvora te kako se izvori spajaju. Svaki izvor preuzima se i analizira u cijelosti, pa veliki feed može potrajati nekoliko minuta.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--shield">
			<h3><?php echo esc_html__( 'Ništa se ne uvozi', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( 'Proizvodi, kategorije i cijene u trgovini se ne mijenjaju. Uvoz kreće tek na zadnjem koraku, kad ga pokreneš.', 'connect-by-code' ); ?></p>
		</div>
	</aside>
</section>
