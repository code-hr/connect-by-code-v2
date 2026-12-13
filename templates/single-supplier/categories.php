<?php
/**
 * Tab Kategorije i marže: what the categories come from (partials/category-setup.php, "Postavke"
 * opens "Postavke kategorija": partials/category-settings.php), default margin, the rule for unmapped categories, the supplier's
 * categories (from staging) as a tree (partials/category-tree.php: which go into the shop, shop
 * category, margin), and margins per article when the plan allows them (brands have their own tab,
 * brands.php). supplier.js sends the tree as two JSON fields (max_input_vars).
 *
 * @var string   $cbc_supplier_id
 * @var Profile  $cbc_profile
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var callable $cbc_hint
 * @var callable $cbc_pct
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Field_Map;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;

defined( 'ABSPATH' ) || exit;

$cbc_nodes = array();

foreach ( Categories::tree( $cbc_supplier_id ) as $cbc_key => $cbc_node ) {
	$cbc_own     = $cbc_rules->data['categories'][ $cbc_key ] ?? array();
	$cbc_nodes[] = array(
		'key'       => $cbc_key,
		'path'      => $cbc_node['path'],
		'label'     => $cbc_node['label'] ?? null,
		'count'     => $cbc_node['count'],
		'available' => $cbc_node['available'],
		'term'      => (int) ( $cbc_own['term'] ?? 0 ),
		'margin'    => $cbc_pct( $cbc_own['margin'] ?? null ),
		'off'       => isset( $cbc_rules->data['excluded'][ $cbc_key ] ),
	);
}
$cbc_more = array(
	'skus' => array( $cbc_rules->article_level, __( 'Marže po artiklu', 'connect-by-code' ), __( 'Šifra artikla', 'connect-by-code' ), array_map( null, array_keys( $cbc_rules->data['skus'] ), array_values( $cbc_rules->data['skus'] ) ) ),
);
?>
<form class="supplier__split" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-supplier-categories>
	<div class="supplier__main">
		<?php $cbc_hidden( 'categories' ); ?>
		<input type="hidden" name="categories" value="[]" data-supplier-json>
		<input type="hidden" name="excluded" value="[]" data-supplier-excluded disabled>

		<div class="intro intro--category">
			<div>
				<h2><?php echo esc_html__( 'Kategorije i marže', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu. Promjene vrijede od sljedećeg ciklusa cijena i zaliha.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<?php
		$cbc_cat_setup = Field_Map::category_setup( (array) ( Profiles::all()[ $cbc_supplier_id ]['sources'] ?? array() ) );
		include CBC_PATH . 'templates/partials/category-setup.php';
		?>

		<div class="panel">
			<div class="panel__body">
				<div class="panel__row">
					<label for="cbc-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?>
						<?php echo $cbc_hint( __( 'Vrijedi za sve kategorije bez vlastite marže. Prazno: marža iz profila dobavljača, ako je ima.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?>
					</label>
					<div class="suffix">
						<input type="number" id="cbc-margin" name="margin" min="0" max="999" step="any" value="<?php echo esc_attr( $cbc_pct( $cbc_rules->data['default_margin'] ) ); ?>" placeholder="<?php echo esc_attr( $cbc_pct( $cbc_rules->default_margin() ) ); ?>" data-supplier-default>
						<span>%</span>
					</div>
				</div>
				<div class="panel__row">
					<label for="cbc-unmapped"><?php echo esc_html__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?></label>
					<select id="cbc-unmapped" name="unmapped" aria-label="<?php echo esc_attr__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?>" data-cbc-dropdown>
						<option value="mirror" <?php selected( $cbc_rules->data['unmapped'], 'mirror' ); ?>><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
						<option value="skip" <?php selected( $cbc_rules->data['unmapped'], 'skip' ); ?>><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
					</select>
				</div>
			</div>
		</div>

		<?php
		$cbc_empty = __( 'Kategorije se pojave nakon prvog uvoza sadržaja kataloga.', 'connect-by-code' );
		include CBC_PATH . 'templates/partials/category-tree.php';
		?>

		<?php foreach ( $cbc_more as $cbc_field => [ $cbc_allowed, $cbc_title, $cbc_label, $cbc_items ] ) : ?>
		<h3 class="supplier__subtitle"><?php echo esc_html( $cbc_title ); ?></h3>
			<?php if ( ! $cbc_allowed ) : ?>
		<p class="supplier__note"><span class="supplier__soon"><?php echo esc_html__( 'Viši paket', 'connect-by-code' ); ?></span> <?php echo esc_html__( 'Dostupno u višem paketu licence.', 'connect-by-code' ); ?></p>
			<?php else : ?>
		<table class="table">
			<thead><tr><th><?php echo esc_html( $cbc_label ); ?></th><th><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( array_merge( $cbc_items, array_fill( 0, 3, array( '', null ) ) ) as [ $cbc_name, $cbc_margin ] ) : ?>
				<tr>
					<td><input type="text" name="<?php echo esc_attr( $cbc_field ); ?>[name][]" aria-label="<?php echo esc_attr( $cbc_label ); ?>" value="<?php echo esc_attr( (string) $cbc_name ); ?>"></td>
					<td><input type="number" min="0" max="999" step="any" name="<?php echo esc_attr( $cbc_field ); ?>[margin][]" aria-label="<?php echo esc_attr__( 'Marža %', 'connect-by-code' ); ?>" value="<?php echo esc_attr( $cbc_pct( $cbc_margin ) ); ?>"></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
			<?php endif; ?>
		<?php endforeach; ?>

		<div class="supplier__foot">
			<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi kategorije i marže', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="supplier__aside">
		<div class="tip">
			<h3><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></h3>
			<p><?php echo esc_html__( '„Automatski” slijedi pravilo za kategorije bez odabrane kategorije trgovine. Odaberi postojeću kategoriju kad je već imaš; podkategorije dobavljača tada idu ispod nje.', 'connect-by-code' ); ?></p>
		</div>
		<div class="tip tip--chart">
			<?php include CBC_PATH . 'templates/partials/margin-order.php'; ?>
		</div>
	</aside>
</form>
<?php
// "Postavke kategorija" (outside the form: it saves itself, supplier.js): the sample's keys when it is done.
[ $cbc_cat_views, $cbc_cat_token, $cbc_cat_draft ] = Supplier_Page::mapping( $cbc_profile );
$cbc_cat_done = $cbc_cat_draft && 'done' === $cbc_cat_draft['probe']['status'];
?>
<div data-supplier-catset data-supplier="<?php echo esc_attr( $cbc_supplier_id ); ?>" data-token="<?php echo esc_attr( $cbc_cat_done ? $cbc_cat_token : '' ); ?>">
	<?php echo Field_Map::category_html( $cbc_cat_views, (array) Profiles::all()[ $cbc_supplier_id ]['sources'], $cbc_cat_done ? (array) $cbc_cat_draft['probe']['sources'] : array(), $cbc_cat_done ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template. ?>
</div>
