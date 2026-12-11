<?php
/**
 * Step brands (when the licence includes margins per brand): the brands' tree of the sample
 * (partials/category-tree.php, kind brands; wizard.js loads it with the categories going into the
 * shop): a brand's margin, and under it the brand's in any of its categories. Optional; without a
 * mapped brand it says so and the step can be passed.
 *
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wizard__panel wizard__panel--aside" data-step="brands" data-wizard-panel>
	<div class="wizard__main">
		<div class="wizard__box">
			<div class="intro intro--tag">
				<div>
					<h2><?php echo esc_html__( 'Marže po brendu', 'connect-by-code' ); ?></h2>
					<p><?php echo esc_html__( 'Neobavezno. Marža brenda vrijedi za sve proizvode tog brenda; otvori brend za posebnu maržu u njegovoj kategoriji ili potkategoriji. Prazno polje slijedi nadređeni redak, a brend bez marže maržu kategorije.', 'connect-by-code' ); ?></p>
				</div>
			</div>

			<div class="alert" role="status" data-wizard-brands-none hidden>
				<span class="alert__icon" aria-hidden="true"></span>
				<p><?php echo esc_html__( 'Brend nije mapiran ili ga uzorak nema, pa nema brendova za prikaz. Možeš nastaviti; marže po brendu kasnije postavljaš na stranici dobavljača.', 'connect-by-code' ); ?></p>
			</div>

			<div data-wizard-brands>
				<?php
				$cbc_nodes     = null;
				$cbc_tree_kind = 'brands';
				$cbc_empty     = __( 'Uzorak nema brendova.', 'connect-by-code' );
				include CBC_PATH . 'templates/partials/category-tree.php';
				$cbc_tree_kind = '';
				?>
			</div>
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
