<?php
/**
 * Step categories: what the categories come from (partials/category-setup.php; "Postavke" opens
 * "Postavke kategorija", the same modal as on the tab Kategorije i marže: partials/category-settings.php,
 * which cbc_wizard_poll sends into data-wizard-catset), the default margin, the rule for unmapped
 * categories and the category tree (which go into the shop, shop category, margin), open for a
 * template too.
 *
 * The default margin starts from Postavke → Cijene (empty when none is set there).
 *
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_start_margin = Settings::all()['margin'];
?>
<section class="wizard__panel wizard__panel--aside" data-step="categories" data-wizard-panel>
	<div class="wizard__main">
		<div class="wizard__box">
			<?php
			$cbc_cat_setup = array();
			include CBC_PATH . 'templates/partials/category-setup.php';
			?>
			<div class="panel panel--chart">
				<div class="panel__head">
					<div>
						<strong><?php echo esc_html__( 'Cijene i kategorije', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu.', 'connect-by-code' ); ?></p>
					</div>
				</div>
				<div class="panel__body">
					<div class="panel__row">
						<label for="cbc-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?> <span>*</span>
							<?php echo $cbc_hint( __( 'Vrijedi za sve kategorije bez vlastite marže. 0 znači cijenu bez marže.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?>
						</label>
						<div class="suffix">
							<input type="number" id="cbc-margin" name="margin" min="0" max="999" step="any" value="<?php echo esc_attr( null === $cbc_start_margin ? '' : rtrim( rtrim( number_format( $cbc_start_margin * 100, 2, '.', '' ), '0' ), '.' ) ); ?>" required data-wizard-margin>
							<span>%</span>
						</div>
					</div>
					<?php // Only when the prices are in another currency than the shop's (wizard.js: the profile's, the mapped one's). ?>
					<template data-wizard-rate-row>
						<div class="panel__row" data-wizard-rate-box>
							<label data-wizard-rate-label></label>
							<div class="suffix">
								<input type="text" inputmode="decimal" required data-wizard-rate>
								<span data-wizard-rate-shop></span>
							</div>
							<p><?php echo esc_html__( 'Vrijednost 1 jedinice valute dobavljača u valuti trgovine, kako je odrediš (plugin tečaj nikad ne pretpostavlja ni dohvaća). Mijenja se na kartici Ponuda.', 'connect-by-code' ); ?></p>
						</div>
					</template>
					<div data-wizard-rates data-label="<?php /* translators: %s: currency code */ echo esc_attr__( 'Tečaj %s', 'connect-by-code' ); ?>" data-missing="<?php echo esc_attr__( 'Upiši tečaj valute dobavljača: broj veći od 0. Bez tečaja cijene tog dobavljača se ne upisuju.', 'connect-by-code' ); ?>"></div>
					<div class="panel__row">
						<label for="cbc-unmapped"><?php echo esc_html__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?></label>
						<select id="cbc-unmapped" name="unmapped" aria-label="<?php echo esc_attr__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?>" data-wizard-unmapped data-cbc-dropdown>
							<option value="mirror"><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
							<option value="skip"><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
						</select>
					</div>
				</div>
			</div>

			<?php
			$cbc_nodes = null;
			$cbc_empty = __( 'Uzorak nema kategorija; svi proizvodi idu prema pravilu za nepreslikane kategorije.', 'connect-by-code' );
			include CBC_PATH . 'templates/partials/category-tree.php';
			?>

			<div data-wizard-catset></div>
		</div>

		<div class="wizard__footer">
			<button type="button" class="btn btn--ghost btn--back" data-wizard="back"><?php echo esc_html__( 'Nazad', 'connect-by-code' ); ?></button>
			<button type="button" class="btn btn--primary btn--next" data-wizard="next"><?php echo esc_html__( 'Nastavi', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="wizard__aside">
		<div class="tip tip--chart">
			<?php include CBC_PATH . 'templates/partials/margin-order.php'; ?>
		</div>
	</aside>
</section>
