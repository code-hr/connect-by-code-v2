<?php
/**
 * Novi dobavljač: the five-step wizard. wizard.js moves between the steps and calls cbc_wizard_*.
 *
 * @var string                $cbc_blocked   Why a supplier cannot be added now, or ''.
 * @var array<string, array>  $cbc_templates Wizard::templates().
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Novi dobavljač', 'connect-by-code' );
$cbc_head_subtitle = __( 'Odaberi izvor, provjeri uzorak, poveži polja i kategorije.', 'connect-by-code' );
$cbc_list_url      = Admin::url();
$cbc_hint          = static fn ( string $text ): string => '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_steps         = array(
	1 => __( 'Izvor', 'connect-by-code' ),
	2 => __( 'Test i uzorak', 'connect-by-code' ),
	3 => __( 'Mapiranje polja', 'connect-by-code' ),
	4 => __( 'Kategorije i marže', 'connect-by-code' ),
	5 => __( 'Sažetak i uvoz', 'connect-by-code' ),
);
$cbc_wizard_data   = array(
	'text'     => array(
		'probe'         => __( 'Probni dohvat', 'connect-by-code' ),
		'slow'          => __( 'Dohvat još traje. Veliki feed može potrajati nekoliko minuta.', 'connect-by-code' ),
		'records'       => __( 'Zapisa', 'connect-by-code' ),
		'atLeast'       => __( 'najmanje', 'connect-by-code' ),
		'margin'        => __( 'Upiši zadanu maržu (0 ili više).', 'connect-by-code' ),
		'skip'          => __( 'preskoči', 'connect-by-code' ),
		'mirror'        => __( 'stvori kategoriju istog imena', 'connect-by-code' ),
		'mapped'        => __( 'preslikano', 'connect-by-code' ),
		'pick'          => __( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ),
		'pickTemplate'  => __( 'Odaberi jedan od predložaka.', 'connect-by-code' ),
		'needUrl'       => __( 'Upiši naziv dobavljača i valjanu adresu izvora za odabranu vrstu.', 'connect-by-code' ),
		'needCert'      => __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ),
		'certRead'      => __( 'Datoteka certifikata se ne može pročitati.', 'connect-by-code' ),
		'supplier'      => __( 'Dobavljač', 'connect-by-code' ),
		'defaultMargin' => __( 'Zadana marža', 'connect-by-code' ),
		'categories'    => __( 'Kategorije s vlastitim postavkama', 'connect-by-code' ),
		'unmapped'      => __( 'Ostale kategorije', 'connect-by-code' ),
		'excluded'      => __( 'Kategorije izvan uvoza', 'connect-by-code' ),
		// Step 2: records of each source and the first products.
		'source'        => __( 'Izvor', 'connect-by-code' ),
		/* translators: 1: how old the sample is, 2: time until a new call is allowed */
		'kept'          => __( 'Koristim uzorak od prije %1$s (novi dohvat moguć za %2$s)', 'connect-by-code' ),
		'keptTip'       => __( 'Dobavljač ograničava broj poziva, pa se koristi zadnje preuzimanje (vrijedi 24 sata). Prvi uvoz ga koristi bez novog poziva.', 'connect-by-code' ),
		'none'          => __( 'U uzorku nema zapisa sa šifrom. Provjeri mapiranje polja.', 'connect-by-code' ),
		'products'      => __( 'Prvi proizvodi iz svih izvora, kako će se uvesti', 'connect-by-code' ),
		'yes'           => __( 'da', 'connect-by-code' ),
		'no'            => __( 'ne', 'connect-by-code' ),
		'col'           => array(
			'sku'      => __( 'Šifra', 'connect-by-code' ),
			'ean'      => __( 'EAN', 'connect-by-code' ),
			'name'     => __( 'Naziv', 'connect-by-code' ),
			'brand'    => __( 'Brend', 'connect-by-code' ),
			'cost'     => __( 'Nabavna cijena', 'connect-by-code' ),
			'msrp'     => __( 'MPC', 'connect-by-code' ),
			'stock'    => __( 'Zaliha', 'connect-by-code' ),
			'category' => __( 'Kategorija', 'connect-by-code' ),
			'images'   => __( 'Slika', 'connect-by-code' ),
		),
	),
);
?>
<div class="wrap cbc" data-cbc-root>
	<div class="wizard">
		<div class="container">
			<div class="wizard__inner">
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<?php
				if ( '' !== $cbc_blocked ) {
					$cbc_alert_type    = 'warning';
					$cbc_alert_message = $cbc_blocked;
					$cbc_alert_url     = License::is_active() ? $cbc_list_url : License::page_url();
					$cbc_alert_label   = License::is_active() ? __( 'Dobavljači', 'connect-by-code' ) : __( 'Licenca', 'connect-by-code' );
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>

				<hr class="wp-header-end">

				<?php if ( '' === $cbc_blocked ) : ?>
				<script type="application/json" data-wizard-data><?php echo wp_json_encode( $cbc_wizard_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>

				<ol class="wizard__steps">
					<?php foreach ( $cbc_steps as $cbc_num => $cbc_title ) : ?>
					<li class="wizard__step<?php echo 1 === $cbc_num ? ' is-active' : ''; ?>" data-step="<?php echo (int) $cbc_num; ?>" data-wizard-step>
						<span class="wizard__step-num"><?php echo (int) $cbc_num; ?></span>
						<strong><?php echo esc_html( $cbc_title ); ?></strong>
					</li>
					<?php endforeach; ?>
				</ol>

				<div class="alert alert--error" role="alert" data-wizard-error hidden>
					<span class="alert__icon" aria-hidden="true"></span>
					<p></p>
					<button type="button" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-cbc-alert-close></button>
				</div>

				<form novalidate autocomplete="off" data-wizard-form>
					<?php
					foreach ( array( 1, 2, 3, 4, 5 ) as $cbc_step ) {
						include CBC_PATH . "templates/wizard/step-{$cbc_step}.php";
					}
					?>
				</form>
				<?php endif; ?>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>
