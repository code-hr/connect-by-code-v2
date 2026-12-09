<?php
/**
 * Tab Mapiranje: the supplier's field mapping in the wizard's component (partials/field-map.php).
 * The feed fields come from a sample ("Osvježi uzorak", the wizard's probe; under the supplier's
 * limit it reuses the kept download); without one the rows show what is saved. A saved change makes
 * the next cycle write every product's content again. "Vrati na predložak" brings the template's
 * mapping back; "Uvezi samo artikle na zalihi" creates only products in stock.
 *
 * @var Profile  $cbc_profile
 * @var string   $cbc_supplier_id
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;

defined( 'ABSPATH' ) || exit;

[ $cbc_map, $cbc_sample, $cbc_draft ] = Supplier_Page::mapping( $cbc_profile );

$cbc_status = $cbc_draft ? $cbc_draft['probe']['status'] : '';
$cbc_text   = array(
	'loading' => __( 'Dohvaćam uzorak…', 'connect-by-code' ),
	/* translators: %s: how long ago */
	'loaded'  => __( 'Uzorak učitan prije %s. Polja iz feeda možeš mijenjati.', 'connect-by-code' ),
	'fresh'   => __( 'Uzorak je učitan. Polja iz feeda možeš mijenjati.', 'connect-by-code' ),
	'none'    => __( 'Uzorak nije učitan: vidiš spremljeno mapiranje. Za odabir drugih polja iz feeda osvježi uzorak.', 'connect-by-code' ),
);
?>
<form class="supplier__mapping" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-supplier-mapping data-supplier="<?php echo esc_attr( $cbc_supplier_id ); ?>" data-token="<?php echo esc_attr( $cbc_sample ); ?>">
	<?php $cbc_hidden( 'mapping' ); ?>
	<input type="hidden" name="mapping" value="" data-supplier-mapping-json>
	<input type="hidden" name="sample" value="<?php echo esc_attr( 'done' === $cbc_status ? $cbc_sample : '' ); ?>" data-supplier-mapping-sample>
	<script type="application/json" data-supplier-mapping-text><?php echo wp_json_encode( $cbc_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>

	<div class="intro">
		<div>
			<h2><?php echo esc_html__( 'Mapiranje polja', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Koje polje iz feeda puni koje polje proizvoda. Promjena znači da sljedeći ciklus ponovno dohvaća cijeli feed i piše sadržaj proizvoda.', 'connect-by-code' ); ?></p>
		</div>
	</div>

	<div class="supplier__sample">
		<p data-supplier-sample-status>
			<?php
			echo esc_html(
				'done' === $cbc_status
					? sprintf( $cbc_text['loaded'], human_time_diff( (int) $cbc_draft['at'] ) )
					: ( in_array( $cbc_status, array( 'queued', 'running' ), true ) ? $cbc_text['loading'] : $cbc_text['none'] . ( 'failed' === $cbc_status ? ' ' . $cbc_draft['probe']['message'] : '' ) )
			);
			?>
		</p>
		<button type="button" class="btn btn--ghost btn--update" data-supplier-sample><?php echo esc_html__( 'Osvježi uzorak', 'connect-by-code' ); ?></button>
	</div>

	<div class="alert alert--error" role="alert" data-supplier-mapping-error hidden>
		<span class="alert__icon" aria-hidden="true"></span>
		<p></p>
	</div>

	<?php include CBC_PATH . 'templates/partials/field-map.php'; ?>

	<div class="supplier__preview">
		<h3 class="supplier__subtitle"><?php echo esc_html__( 'Pregled s ovim mapiranjem', 'connect-by-code' ); ?></h3>
		<div data-supplier-preview></div>
		<button type="button" class="btn btn--ghost btn--update" data-supplier-preview-run<?php disabled( 'done' !== $cbc_status ); ?>><?php echo esc_html__( 'Osvježi pregled', 'connect-by-code' ); ?></button>
	</div>

	<h3 class="supplier__subtitle"><?php echo esc_html__( 'Uvoz', 'connect-by-code' ); ?></h3>
	<label class="toggle">
		<input type="checkbox" name="only_in_stock" value="1" <?php checked( $cbc_profile->only_in_stock ); ?>>
		<span></span>
		<?php echo esc_html__( 'Uvezi samo artikle na zalihi', 'connect-by-code' ); ?>
	</label>
	<p class="supplier__note"><?php echo esc_html__( 'Novi proizvodi se kreiraju samo dok su na zalihi. Već uvezeni proizvodi ostaju i dalje se ažuriraju.', 'connect-by-code' ); ?></p>

	<div class="supplier__foot">
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi mapiranje', 'connect-by-code' ); ?></button>
		<?php if ( Supplier_Page::template( $cbc_supplier_id ) ) : ?>
		<button type="submit" class="btn btn--ghost" name="reset" value="1"
			data-cbc-confirm-title="<?php echo esc_attr__( 'Vrati na predložak', 'connect-by-code' ); ?>"
			data-cbc-confirm="<?php echo esc_attr__( 'Mapiranje polja, format, putanja do zapisa i decimalni separator svih izvora vraćaju se na predložak. Sljedeći ciklus ponovno piše sadržaj proizvoda.', 'connect-by-code' ); ?>"
			data-cbc-confirm-ok="<?php echo esc_attr__( 'Vrati', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Vrati na predložak', 'connect-by-code' ); ?></button>
		<?php endif; ?>
	</div>
</form>
