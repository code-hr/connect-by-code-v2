<?php
/**
 * Tab Kategorije i marže: default margin, the rule for unmapped categories, the supplier's
 * categories (from staging) with a shop category and a margin, and margins per brand and article
 * when the plan allows them. supplier.js sends the category table as one JSON field (max_input_vars).
 *
 * @var string   $cbc_supplier_id
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var callable $cbc_hint
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;

defined( 'ABSPATH' ) || exit;

$cbc_pct  = static fn( $v ): string => null === $v ? '' : rtrim( rtrim( number_format( (float) $v * 100, 2, '.', '' ), '0' ), '.' );
$cbc_tree = Categories::tree( $cbc_supplier_id );
$cbc_shop = Wizard::shop_categories();
$cbc_more = array(
	'brands' => array( $cbc_rules->brand_level, __( 'Marže po brendu', 'connect-by-code' ), __( 'Brend', 'connect-by-code' ), array_map( static fn( $b ) => array( $b['name'], $b['margin'] ), $cbc_rules->data['brands'] ) ),
	'skus'   => array( $cbc_rules->article_level, __( 'Marže po artiklu', 'connect-by-code' ), __( 'Šifra artikla', 'connect-by-code' ), array_map( null, array_keys( $cbc_rules->data['skus'] ), array_values( $cbc_rules->data['skus'] ) ) ),
);
?>
<script type="application/json" data-supplier-shop-cats><?php echo wp_json_encode( array_map( null, array_keys( $cbc_shop ), array_values( $cbc_shop ) ), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ); ?></script>
<form class="supplier__split" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-supplier-categories>
	<div class="supplier__main">
		<?php $cbc_hidden( 'categories' ); ?>
		<input type="hidden" name="categories" value="[]" data-supplier-json>

		<div class="intro intro--category">
			<div>
				<h2><?php echo esc_html__( 'Kategorije i marže', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu. Promjene vrijede od sljedećeg ciklusa cijena i zaliha.', 'connect-by-code' ); ?></p>
			</div>
		</div>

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
					<select id="cbc-unmapped" name="unmapped">
						<option value="mirror" <?php selected( $cbc_rules->data['unmapped'], 'mirror' ); ?>><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
						<option value="skip" <?php selected( $cbc_rules->data['unmapped'], 'skip' ); ?>><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
					</select>
				</div>
			</div>
		</div>

		<div class="supplier__tools">
			<div class="search">
				<input type="search" placeholder="<?php echo esc_attr__( 'Pretraži kategorije…', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Pretraži kategorije', 'connect-by-code' ); ?>" autocomplete="off" data-supplier-search>
			</div>
		</div>

		<table class="table supplier__categories">
			<thead>
				<tr>
					<th><?php echo esc_html__( 'Kategorija dobavljača', 'connect-by-code' ); ?></th>
					<th><?php echo esc_html__( 'Artikala', 'connect-by-code' ); ?></th>
					<th><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></th>
					<th><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Prazno: marža nadređene kategorije ili zadana marža (siva brojka).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
				</tr>
			</thead>
			<tbody>
				<tr class="supplier__empty"<?php echo $cbc_tree ? ' hidden' : ''; ?> data-supplier-empty><td colspan="4"><?php echo esc_html( $cbc_tree ? __( 'Nijedna kategorija ne odgovara pretrazi.', 'connect-by-code' ) : __( 'Kategorije se pojave nakon prvog uvoza sadržaja kataloga.', 'connect-by-code' ) ); ?></td></tr>
				<?php
				foreach ( $cbc_tree as $cbc_key => $cbc_node ) :
					$cbc_own  = $cbc_rules->data['categories'][ $cbc_key ] ?? array();
					$cbc_term = (int) ( $cbc_own['term'] ?? 0 );
					?>
				<tr data-key="<?php echo esc_attr( $cbc_key ); ?>" data-depth="<?php echo count( $cbc_node['path'] ); ?>" data-path="<?php echo esc_attr( Rules::fold( implode( ' ', $cbc_node['path'] ) ) ); ?>">
					<td style="padding-left:<?php echo (int) ( count( $cbc_node['path'] ) * 16 - 4 ); ?>px"><?php echo esc_html( end( $cbc_node['path'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $cbc_node['count'] ) ); ?></td>
					<td>
						<select aria-label="<?php echo esc_attr__( 'Kategorija trgovine', 'connect-by-code' ); ?>" data-term>
							<option value=""><?php echo esc_html__( 'Automatski', 'connect-by-code' ); ?></option>
							<?php if ( $cbc_term ) : ?>
							<option value="<?php echo esc_attr( (string) $cbc_term ); ?>" selected><?php echo esc_html( trim( $cbc_shop[ $cbc_term ] ?? '#' . $cbc_term, '— ' ) ); ?></option>
							<?php endif; ?>
						</select>
					</td>
					<td><input type="number" min="0" max="999" step="any" aria-label="<?php echo esc_attr__( 'Marža %', 'connect-by-code' ); ?>" value="<?php echo esc_attr( $cbc_pct( $cbc_own['margin'] ?? null ) ); ?>" data-margin></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<div class="supplier__count">
			<span data-supplier-count data-total="<?php echo count( $cbc_tree ); ?>">
				<?php
				/* translators: %s: number of categories */
				echo esc_html( sprintf( __( 'Kategorija: %s', 'connect-by-code' ), number_format_i18n( count( $cbc_tree ) ) ) );
				?>
			</span>
		</div>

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
