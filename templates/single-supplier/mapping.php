<?php
/**
 * Tab Mapiranje: the supplier's field mapping in the wizard's component (partials/field-map.php).
 * The feed keys come from a sample ("Osvježi uzorak", the wizard's probe in the shared connecting
 * progress, the last valid sample kept until a new one is done; under the supplier's
 * limit it reuses the kept download); without one the tables show only the keys that are saved. A saved change makes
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
use ConnectByCode\Admin\Wizard;

defined( 'ABSPATH' ) || exit;

[ $cbc_map, $cbc_sample, $cbc_draft ] = Supplier_Page::mapping( $cbc_profile );
$cbc_examples                        = Wizard::example( $cbc_draft );
$cbc_map_sources                     = Supplier_Page::url( $cbc_supplier_id, 'connection' );

$cbc_status = $cbc_draft ? $cbc_draft['probe']['status'] : '';
$cbc_text   = array(
	'start'   => __( 'Preuzimamo i analiziramo podatke dobavljača…', 'connect-by-code' ),
	'ready'   => __( 'Uzorak podataka je spreman', 'connect-by-code' ),
	/* translators: %s: how long ago */
	'loaded'  => __( 'Posljednje osvježavanje prije %s', 'connect-by-code' ),
	'fresh'   => __( 'Uzorak uspješno osvježen', 'connect-by-code' ),
	/* translators: %s: number of sources */
	'now'     => sprintf( _n( '%s izvor analiziran', '%s izvora analizirana', count( $cbc_map ), 'connect-by-code' ), number_format_i18n( count( $cbc_map ) ) ) . ' · ' . __( 'Upravo sada', 'connect-by-code' ),
	'failed'  => __( 'Osvježavanje uzorka nije uspjelo', 'connect-by-code' ),
	'kept'    => __( 'Mapiranje i posljednji valjani uzorak su sačuvani.', 'connect-by-code' ),
	'idle'    => __( 'Uzorak nije učitan', 'connect-by-code' ),
	'none'    => __( 'Vidiš samo spremljene ključeve. Za sve ključeve iz feeda osvježi uzorak.', 'connect-by-code' ),
);
$cbc_state  = 'done' === $cbc_status ? 'is-done' : 'is-none';
?>
<form class="supplier__mapping" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-supplier-mapping data-supplier="<?php echo esc_attr( $cbc_supplier_id ); ?>" data-token="<?php echo esc_attr( $cbc_sample ); ?>">
	<?php $cbc_hidden( 'mapping' ); ?>
	<input type="hidden" name="mapping" value="" data-supplier-mapping-json>
	<input type="hidden" name="sample" value="<?php echo esc_attr( 'done' === $cbc_status ? $cbc_sample : '' ); ?>" data-supplier-mapping-sample>
	<script type="application/json" data-supplier-mapping-text><?php echo wp_json_encode( $cbc_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>

	<div class="intro">
		<div>
			<h2><?php echo esc_html__( 'Mapiranje polja', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Kako se uvozi koji ključ iz feeda. Promjena vrijedi za sve proizvode pri sljedećem uvozu sadržaja (po rasporedu ili gumbom na Pregledu).', 'connect-by-code' ); ?></p>
		</div>
	</div>

	<div class="supplier__sample <?php echo esc_attr( $cbc_state ); ?>" data-supplier-sample-box>
		<span class="supplier__sample-icon" aria-hidden="true"></span>
		<strong data-supplier-sample-title><?php echo esc_html( 'done' === $cbc_status ? $cbc_text['ready'] : $cbc_text['idle'] ); ?></strong>
		<span class="supplier__sample-meta" data-supplier-sample-status>
			<?php echo esc_html( 'done' === $cbc_status ? sprintf( $cbc_text['loaded'], human_time_diff( (int) $cbc_draft['at'] ) ) : $cbc_text['none'] ); ?>
		</span>
		<button type="button" class="btn btn--ghost btn--update" data-supplier-sample><?php echo esc_html__( 'Osvježi uzorak', 'connect-by-code' ); ?></button>
	</div>
	<?php
	$cbc_connecting_title = __( 'Osvježavanje uzorka', 'connect-by-code' );
	include CBC_PATH . 'templates/partials/connecting.php';
	unset( $cbc_connecting_title );
	?>

	<div class="alert alert--error" role="alert" data-supplier-mapping-error hidden>
		<span class="alert__icon" aria-hidden="true"></span>
		<p></p>
	</div>

	<?php include CBC_PATH . 'templates/partials/field-map.php'; ?>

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
