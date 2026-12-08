<?php
/**
 * Tab Kategorije i marže: zadana marža, pravilo za nepreslikane kategorije, kategorije dobavljača
 * (iz staginga) s kategorijom trgovine i maržom, te marže po brendu i artiklu kad ih plan dopušta.
 * supplier.js tablicu kategorija šalje kao jedno JSON polje (max_input_vars).
 *
 * @var string   $cbc_supplier_id
 * @var Rules    $cbc_rules
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var callable $cbc_help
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
<script type="application/json" id="cbc-shop-cats"><?php echo wp_json_encode( array_map( null, array_keys( $cbc_shop ), array_values( $cbc_shop ) ), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ); ?></script>
<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" id="cbc-categories-form" class="cdc-categories">
	<div class="cdc-categories__main">
		<?php $cbc_hidden( 'categories' ); ?>
		<input type="hidden" name="categories" value="[]">

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-category cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2><?php echo esc_html__( 'Kategorije i marže', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Cijena u trgovini je nabavna cijena uvećana za maržu. Promjene vrijede od sljedećeg ciklusa cijena i zaliha.', 'connect-by-code' ); ?></p>
			</div>
		</div>

		<div class="cdc-wizard-card">
			<div class="cdc-wizard-card__body">
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?>
						<?php echo $cbc_help( __( 'Vrijedi za sve kategorije bez vlastite marže. Prazno: marža iz profila dobavljača, ako je ima.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
					</label>
					<div class="cdc-suffix-input">
						<input type="number" id="cbc-margin" name="margin" class="cdc-wizard-card__body-item-input-field" min="0" max="999" step="any" value="<?php echo esc_attr( $cbc_pct( $cbc_rules->data['default_margin'] ) ); ?>" placeholder="<?php echo esc_attr( $cbc_pct( $cbc_rules->default_margin() ) ); ?>">
						<span class="suffix">%</span>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc-unmapped"><?php echo esc_html__( 'Kategorije bez odabrane kategorije trgovine', 'connect-by-code' ); ?></label>
					<select class="cdc-form-select cdc-form-input" id="cbc-unmapped" name="unmapped">
						<option value="mirror" <?php selected( $cbc_rules->data['unmapped'], 'mirror' ); ?>><?php echo esc_html__( 'Stvori kategoriju istog imena u trgovini', 'connect-by-code' ); ?></option>
						<option value="skip" <?php selected( $cbc_rules->data['unmapped'], 'skip' ); ?>><?php echo esc_html__( 'Proizvod bez kategorije plugina', 'connect-by-code' ); ?></option>
					</select>
				</div>
			</div>
		</div>

		<div class="cdc-categories__tools">
			<div class="cdc-search">
				<input type="search" id="cbc-cat-search" placeholder="<?php echo esc_attr__( 'Pretraži kategorije…', 'connect-by-code' ); ?>" autocomplete="off">
				<button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
					<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z" stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path></svg>
				</button>
			</div>
		</div>

		<div class="cdc-table has-foot">
			<table class="cdc-data-table cdc-category-table">
				<thead>
					<tr>
						<th class="cdc-data-table__name"><?php echo esc_html__( 'Kategorija dobavljača', 'connect-by-code' ); ?></th>
						<th class="cdc-data-table__products"><?php echo esc_html__( 'Artikala', 'connect-by-code' ); ?></th>
						<th class="cdc-data-table__type"><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></th>
						<th class="cdc-data-table__mapping"><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?> <?php echo $cbc_help( __( 'Prazno: marža nadređene kategorije ili zadana marža (siva brojka).', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?></th>
					</tr>
				</thead>
				<tbody id="cbc-category-rows">
					<tr class="cdc-categories__empty-row"<?php echo $cbc_tree ? ' hidden' : ''; ?>><td colspan="4"><?php echo esc_html( $cbc_tree ? __( 'Nijedna kategorija ne odgovara pretrazi.', 'connect-by-code' ) : __( 'Kategorije se pojave nakon prvog uvoza sadržaja kataloga.', 'connect-by-code' ) ); ?></td></tr>
					<?php
					foreach ( $cbc_tree as $cbc_key => $cbc_node ) :
						$cbc_own  = $cbc_rules->data['categories'][ $cbc_key ] ?? array();
						$cbc_term = (int) ( $cbc_own['term'] ?? 0 );
						?>
					<tr data-key="<?php echo esc_attr( $cbc_key ); ?>" data-depth="<?php echo count( $cbc_node['path'] ); ?>" data-path="<?php echo esc_attr( Rules::fold( implode( ' ', $cbc_node['path'] ) ) ); ?>">
						<td class="cdc-data-table__name" style="padding-left:<?php echo (int) ( count( $cbc_node['path'] ) * 16 - 4 ); ?>px"><?php echo esc_html( end( $cbc_node['path'] ) ); ?></td>
						<td class="cdc-data-table__products"><?php echo esc_html( number_format_i18n( $cbc_node['count'] ) ); ?></td>
						<td class="cdc-data-table__type">
							<select class="cdc-form-select" data-term>
								<option value=""><?php echo esc_html__( 'Automatski', 'connect-by-code' ); ?></option>
								<?php if ( $cbc_term ) : ?>
								<option value="<?php echo esc_attr( (string) $cbc_term ); ?>" selected><?php echo esc_html( trim( $cbc_shop[ $cbc_term ] ?? '#' . $cbc_term, '— ' ) ); ?></option>
								<?php endif; ?>
							</select>
						</td>
						<td class="cdc-data-table__mapping"><input type="number" min="0" max="999" step="any" class="cdc-form-input" data-margin value="<?php echo esc_attr( $cbc_pct( $cbc_own['margin'] ?? null ) ); ?>"></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="cdc-categories__foot">
			<span class="cdc-categories__count" id="cbc-cat-count" data-total="<?php echo count( $cbc_tree ); ?>">
				<?php
				/* translators: %s: number of categories */
				echo esc_html( sprintf( __( 'Kategorija: %s', 'connect-by-code' ), number_format_i18n( count( $cbc_tree ) ) ) );
				?>
			</span>
		</div>

		<?php foreach ( $cbc_more as $cbc_field => [ $cbc_allowed, $cbc_title, $cbc_label, $cbc_items ] ) : ?>
		<h3 class="cdc-wizard-section-title"><?php echo esc_html( $cbc_title ); ?></h3>
			<?php if ( ! $cbc_allowed ) : ?>
		<p class="cdc-form-hint"><span class="cdc-soon-badge"><?php echo esc_html__( 'Viši paket', 'connect-by-code' ); ?></span> <?php echo esc_html__( 'Dostupno u višem paketu licence.', 'connect-by-code' ); ?></p>
			<?php else : ?>
		<div class="cdc-table">
			<table class="cdc-data-table">
				<thead><tr><th><?php echo esc_html( $cbc_label ); ?></th><th><?php echo esc_html__( 'Marža %', 'connect-by-code' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( array_merge( $cbc_items, array_fill( 0, 3, array( '', null ) ) ) as [ $cbc_name, $cbc_margin ] ) : ?>
					<tr>
						<td><input type="text" class="cdc-form-input" name="<?php echo esc_attr( $cbc_field ); ?>[name][]" value="<?php echo esc_attr( (string) $cbc_name ); ?>"></td>
						<td><input type="number" min="0" max="999" step="any" class="cdc-form-input" name="<?php echo esc_attr( $cbc_field ); ?>[margin][]" value="<?php echo esc_attr( $cbc_pct( $cbc_margin ) ); ?>"></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
			<?php endif; ?>
		<?php endforeach; ?>

		<div class="cdc-categories__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary"><span class="dashicons dashicons-saved"></span> <?php echo esc_html__( 'Spremi kategorije i marže', 'connect-by-code' ); ?></button>
		</div>
	</div>

	<aside class="cdc-categories__aside">
		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-lightbulb"></span>
				<strong><?php echo esc_html__( 'Kategorija trgovine', 'connect-by-code' ); ?></strong>
			</div>
			<p><?php echo esc_html__( '„Automatski” slijedi pravilo za kategorije bez odabrane kategorije trgovine. Odaberi postojeću kategoriju kad je već imaš; podkategorije dobavljača tada idu ispod nje.', 'connect-by-code' ); ?></p>
		</div>
		<?php include CBC_PATH . 'templates/wizard/partial-margin-order.php'; ?>
	</aside>
</form>
