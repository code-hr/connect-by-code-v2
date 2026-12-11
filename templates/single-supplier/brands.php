<?php
/**
 * Tab Marže po brendu (when the licence includes brand margins): the brands' tree
 * (partials/category-tree.php, kind brands) of the staged products and the saved margins: a
 * brand's margin, and under it the brand's in any of its categories. supplier.js sends the rows as
 * JSON. Without a mapped brand it says so; the margins wait for it.
 *
 * @var Profile  $cbc_profile
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var callable $cbc_pct
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_nodes = array();

foreach ( Categories::brands( $cbc_profile->id, $cbc_rules ) as $cbc_key => $cbc_node ) {
	$cbc_own     = $cbc_rules->data['brands'][ Rules::fold( $cbc_node['path'][0] ) ] ?? array();
	$cbc_nodes[] = array(
		'key'    => $cbc_key,
		'path'   => $cbc_node['path'],
		'count'  => $cbc_node['count'],
		'margin' => $cbc_pct( 1 === count( $cbc_node['path'] ) ? ( $cbc_own['margin'] ?? null ) : ( $cbc_own['categories'][ $cbc_node['category'] ]['margin'] ?? null ) ),
	);
}

$cbc_has_brand = (bool) array_filter( $cbc_profile->sources, static fn( $s ) => isset( $s['fields']['brand'] ) );
$cbc_tree_kind = 'brands';
$cbc_empty     = __( 'Brendovi se pojave nakon prvog uvoza sadržaja kataloga.', 'connect-by-code' );
?>
<form class="supplier__split" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-supplier-brands>
	<div class="supplier__main">
		<?php $cbc_hidden( 'brands' ); ?>
		<input type="hidden" name="brands" value="[]" data-supplier-json>
		<input type="hidden" value="<?php echo esc_attr( $cbc_pct( $cbc_rules->default_margin() ) ); ?>" data-supplier-default>

		<div class="intro intro--category">
			<div>
				<h2><?php echo esc_html__( 'Marže po brendu', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Marža brenda vrijedi za sve proizvode tog brenda. Otvori brend za posebnu maržu u njegovoj kategoriji ili potkategoriji. Prazno polje slijedi nadređeni redak.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<?php if ( ! $cbc_has_brand ) : ?>
		<div class="alert" role="status">
			<span class="alert__icon" aria-hidden="true"></span>
			<p><?php echo esc_html__( 'Brend nije mapiran ni u jednom izvoru, pa se marže po brendu ne primjenjuju. Brend povezuješ na kartici Mapiranje.', 'connect-by-code' ); ?></p>
		</div>
		<?php endif; ?>

		<?php include CBC_PATH . 'templates/partials/category-tree.php'; ?>

		<div class="supplier__foot">
			<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi marže po brendu', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="supplier__aside">
		<div class="tip tip--chart">
			<?php include CBC_PATH . 'templates/partials/margin-order.php'; ?>
		</div>
	</aside>
</form>
