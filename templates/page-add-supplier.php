<?php
/**
 * Novi dobavljač: čarobnjak u pet koraka. wizard.js vodi korake i zove cbc_wizard_*.
 *
 * @var string                $cbc_blocked   Why a supplier cannot be added now, or ''.
 * @var array<string, array>  $cbc_templates Wizard::templates().
 * @var array<int, string>    $cbc_shop_cats Shop categories, indented.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Novi dobavljač', 'connect-by-code' );
$cbc_head_subtitle = __( 'Odaberi izvor, provjeri uzorak, poveži polja i kategorije.', 'connect-by-code' );
$cbc_list_url      = Admin::url();
$cbc_help          = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_wizard_data   = array(
	'shopCats' => array( array( '', __( 'Automatski (prema pravilu ispod)', 'connect-by-code' ) ) ),
	'targets'  => array(
		''              => __( '— ne preuzimaj —', 'connect-by-code' ),
		'sku'           => __( 'Šifra (SKU)', 'connect-by-code' ),
		'ean'           => __( 'EAN / barkod', 'connect-by-code' ),
		'name'          => __( 'Naziv', 'connect-by-code' ),
		'description'   => __( 'Opis', 'connect-by-code' ),
		'brand'         => __( 'Brend', 'connect-by-code' ),
		'category_path' => __( 'Kategorija', 'connect-by-code' ),
		'cost'          => __( 'Nabavna cijena', 'connect-by-code' ),
		'msrp'          => __( 'Preporučena MPC', 'connect-by-code' ),
		'stock'         => __( 'Zaliha (komada)', 'connect-by-code' ),
		'in_stock'      => __( 'Dostupnost (da/ne)', 'connect-by-code' ),
		'images'        => __( 'Slike', 'connect-by-code' ),
		'attributes'    => __( 'Svojstva', 'connect-by-code' ),
	),
	'text'     => array(
		'queued'   => __( 'Probni dohvat čeka na pokretanje…', 'connect-by-code' ),
		'running'  => __( 'Dohvaćam uzorak i tražim zapise…', 'connect-by-code' ),
		'slow'     => __( 'Zadatak još nije krenuo. Pozadinski zadaci (WP-Cron / Action Scheduler) na ovom hostingu možda ne rade.', 'connect-by-code' ),
		'records'  => __( 'Zapisa', 'connect-by-code' ),
		'atLeast'  => __( 'najmanje', 'connect-by-code' ),
		'source'   => __( 'Izvor', 'connect-by-code' ),
		'none'     => __( 'U uzorku nema zapisa sa šifrom. Provjeri mapiranje polja.', 'connect-by-code' ),
		'noCats'   => __( 'Uzorak nema kategorija; svi proizvodi idu prema pravilu za nepreslikane kategorije.', 'connect-by-code' ),
		'required' => __( 'Poveži barem šifru, naziv, nabavnu cijenu i zalihu (ili dostupnost).', 'connect-by-code' ),
		'margin'   => __( 'Upiši zadanu maržu (0 ili više).', 'connect-by-code' ),
		'yes'      => __( 'da', 'connect-by-code' ),
		'no'       => __( 'ne', 'connect-by-code' ),
		'skip'     => __( 'preskoči', 'connect-by-code' ),
		'mirror'   => __( 'stvori kategoriju istog imena', 'connect-by-code' ),
		'mapped'   => __( 'preslikano', 'connect-by-code' ),
		'pick'          => __( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ),
		'pickTemplate'  => __( 'Odaberi jedan od predložaka.', 'connect-by-code' ),
		'needUrl'       => __( 'Upiši naziv dobavljača i valjanu adresu feeda (http:// ili https://).', 'connect-by-code' ),
		'sku'           => __( 'Šifra', 'connect-by-code' ),
		'name'          => __( 'Naziv', 'connect-by-code' ),
		'cost'          => __( 'Nabavna cijena', 'connect-by-code' ),
		'stock'         => __( 'Zaliha', 'connect-by-code' ),
		'category'      => __( 'Kategorija', 'connect-by-code' ),
		'supplier'      => __( 'Dobavljač', 'connect-by-code' ),
		'defaultMargin' => __( 'Zadana marža', 'connect-by-code' ),
		'categories'    => __( 'Kategorije s vlastitim postavkama', 'connect-by-code' ),
		'unmapped'      => __( 'Ostale kategorije', 'connect-by-code' ),
	),
);

foreach ( $cbc_shop_cats as $cbc_cat_id => $cbc_cat_name ) {
	$cbc_wizard_data['shopCats'][] = array( (string) $cbc_cat_id, $cbc_cat_name );
}
?>
<div class="wrap cbc" data-cbc-root>
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( '' !== $cbc_blocked ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = $cbc_blocked;
		$cbc_notice_url       = License::is_active() ? $cbc_list_url : License::page_url();
		$cbc_notice_url_label = License::is_active() ? __( 'Dobavljači', 'connect-by-code' ) : __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<?php if ( '' === $cbc_blocked ) : ?>
	<script type="application/json" id="cbc-wizard-data"><?php echo wp_json_encode( $cbc_wizard_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>

	<?php include CBC_PATH . 'templates/partial-wizard-steps.php'; ?>

	<div class="cdc-notice cdc-notice--error" id="cbc-wizard-error" role="alert" hidden>
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p data-cbc-error-text></p>
		<button type="button" class="cdc-notice__close" data-cbc-alert-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<form id="cbc-wizard-form" novalidate autocomplete="off">
		<?php
		foreach ( array( 1, 2, 3, 4, 5 ) as $cbc_step ) {
			include CBC_PATH . "templates/wizard/step-{$cbc_step}.php";
		}
		?>
	</form>
	<?php endif; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
