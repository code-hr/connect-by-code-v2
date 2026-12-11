<?php
/**
 * The supplier's categories as a tree (čarobnjak, korak 4, and the tab Kategorije i marže): a tick
 * per row (only ticked categories go into the shop), the number of products and how many are in
 * stock, a shop category and a margin. category-tree.js draws the rows from JSON: top level first,
 * children when a parent is opened.
 *
 * The same tree shows the brands (Marže po brendu, $cbc_tree_kind 'brands'): a brand per top row,
 * its categories under it, a margin on any row; no tick and no shop category.
 *
 * @var array|null $cbc_nodes     Nodes (key, path, count, available, term, margin, off); null: the
 *                                wizard gives them from its sample.
 * @var string     $cbc_empty     Text when there are no categories.
 * @var string     $cbc_tree_kind 'brands' for the brands' tree; unset: categories.
 * @var callable   $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard;

defined( 'ABSPATH' ) || exit;

$cbc_brands    = 'brands' === ( $cbc_tree_kind ?? '' );
$cbc_tree_data = array(
	'kind'  => $cbc_brands ? 'brands' : 'categories',
	'shop'  => $cbc_brands ? array() : Wizard::shop_categories(),
	'nodes' => $cbc_nodes,
	'text'  => array(
		/* translators: %s: number of products in stock */
		'available' => __( '%s dostupno', 'connect-by-code' ),
		'auto'      => __( 'Automatski', 'connect-by-code' ),
		/* translators: %s: shop category of the parent */
		'under'     => __( 'kao nadređena: %s', 'connect-by-code' ),
		'mirror'    => __( 'isto ime kao kod dobavljača', 'connect-by-code' ),
		'none'      => __( 'bez kategorije', 'connect-by-code' ),
		/* translators: 1: categories shown, 2: categories ticked for import */
		'count'     => $cbc_brands ? __( 'Brendova: %1$s', 'connect-by-code' ) : __( 'Kategorija: %1$s · za uvoz: %2$s', 'connect-by-code' ),
		'noMatch'   => __( 'Nijedna kategorija ne odgovara pretrazi.', 'connect-by-code' ),
		'empty'     => $cbc_empty,
		/* translators: %s: supplier category */
		'tick'      => __( 'Uvezi kategoriju %s', 'connect-by-code' ),
		/* translators: %s: supplier category */
		'open'      => __( 'Otvori ili zatvori %s', 'connect-by-code' ),
	),
);
?>
<div class="cattree" data-cattree>
	<script type="application/json" data-cattree-data><?php echo wp_json_encode( $cbc_tree_data, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ); ?></script>
	<div class="cattree__tools">
		<div class="search">
			<input type="search" placeholder="<?php echo esc_attr( $cbc_brands ? __( 'Pretraži brendove i kategorije…', 'connect-by-code' ) : __( 'Pretraži kategorije…', 'connect-by-code' ) ); ?>" aria-label="<?php echo esc_attr( $cbc_brands ? __( 'Pretraži brendove i kategorije', 'connect-by-code' ) : __( 'Pretraži kategorije', 'connect-by-code' ) ); ?>" autocomplete="off" data-cattree-search>
		</div>
		<?php if ( ! $cbc_brands ) : ?>
		<label class="toggle">
			<input type="checkbox" data-cattree-empty>
			<span></span>
			<?php echo esc_html__( 'Prikaži prazne kategorije', 'connect-by-code' ); ?>
		</label>
		<?php endif; ?>
	</div>

	<table class="table cattree__table">
		<thead>
			<tr>
				<?php if ( $cbc_brands ) : ?>
				<th><?php echo esc_html__( 'Brend i kategorija dobavljača', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Artikala', 'connect-by-code' ); ?></th>
				<th class="cattree__margin"><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Prazno: marža brenda u nadređenoj kategoriji, zatim marža cijelog brenda; brend bez marže slijedi maržu kategorije ili zadanu (blijeda brojka). 0 je marža.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
				<?php else : ?>
				<th class="cattree__check"><input type="checkbox" checked aria-label="<?php echo esc_attr__( 'Uvezi sve kategorije', 'connect-by-code' ); ?>" data-cattree-all></th>
				<th><?php echo esc_html__( 'Kategorija dobavljača', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'Artikala', 'connect-by-code' ); ?></th>
				<th><?php echo esc_html__( 'WooCommerce kategorija', 'connect-by-code' ); ?></th>
				<th class="cattree__margin"><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Prazno: marža nadređene kategorije ili zadana marža (blijeda brojka).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
				<?php endif; ?>
			</tr>
		</thead>
		<tbody data-cattree-body></tbody>
	</table>
	<p class="cattree__count" data-cattree-count></p>

	<?php if ( ! $cbc_brands ) : ?>
	<div class="dropdown__menu cattree__picker" data-cattree-picker>
		<div class="search">
			<input type="search" placeholder="<?php echo esc_attr__( 'Pretraži kategorije trgovine…', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Pretraži kategorije trgovine', 'connect-by-code' ); ?>" autocomplete="off" data-cattree-find>
		</div>
		<ul role="listbox" data-cattree-options></ul>
	</div>
	<?php endif; ?>
</div>
