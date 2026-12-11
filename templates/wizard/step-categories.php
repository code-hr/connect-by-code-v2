<?php
/**
 * Step categories: the default margin, the rule for unmapped categories and the category tree (which go into
 * the shop, shop category, margin), open for a template too. Under it, closed, the one source the
 * categories come from and its keys (detected or the template's): wizard.js fills the source's select
 * and a select per level (any depth); "Primijeni" reads the kept samples again and keeps everything
 * as it was when that fails.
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

			<details class="wizard__catsource" data-wizard-catsource>
				<summary><?php echo esc_html__( 'Izvor kategorija (neobavezno)', 'connect-by-code' ); ?></summary>
				<p><?php echo esc_html__( 'Kategorije su prepoznate automatski i uvoze se iz jednog izvora. Ovdje ih možeš ispraviti: odaberi izvor, zatim ključeve iz feeda po razinama, od najviše prema najnižoj, ili jedan ključ s cijelom putanjom i znak koji razdvaja razine. Odabir drugog izvora zamjenjuje dosadašnji.', 'connect-by-code' ); ?></p>
				<p class="wizard__catsource-now" data-wizard-catsource-now></p>
				<div class="wizard__catsource-source">
					<label for="cbc-catsource"><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></label>
					<select id="cbc-catsource" aria-label="<?php echo esc_attr__( 'Izvor kategorija', 'connect-by-code' ); ?>" data-wizard-catsource-source></select>
				</div>
				<p class="wizard__catsource-rule" data-wizard-catsource-rule hidden></p>
				<div class="wizard__catsource-levels" data-levels></div>
				<div class="wizard__catsource-more">
					<button type="button" class="btn btn--ghost btn--plus" data-level-add><?php echo esc_html__( 'Dodaj razinu', 'connect-by-code' ); ?></button>
					<label><span><?php echo esc_html__( 'Razine u jednoj vrijednosti razdvaja znak', 'connect-by-code' ); ?></span><input type="text" placeholder="<?php echo esc_attr__( 'npr. > ili /', 'connect-by-code' ); ?>" data-split></label>
				</div>
				<div class="wizard__catsource-actions">
					<button type="button" class="btn btn--ghost" data-wizard-catsource-apply><?php echo esc_html__( 'Primijeni', 'connect-by-code' ); ?></button>
				</div>
			</details>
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
