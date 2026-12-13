<?php
/**
 * Novi dobavljač: the wizard's steps (Wizard::steps(), five or six), numbered in their order.
 * wizard.js moves between them in the same order and calls cbc_wizard_*.
 *
 * @var string                $cbc_blocked   Why a supplier cannot be added now, or ''.
 * @var array<string, array>  $cbc_templates Wizard::templates().
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Novi dobavljač', 'connect-by-code' );
$cbc_head_subtitle = __( 'Odaberi izvor, poveži polja i kategorije, zatim pokreni uvoz.', 'connect-by-code' );
$cbc_list_url      = Admin::url();
$cbc_hint          = static fn ( string $text ): string => '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_steps         = Wizard::steps();
$cbc_wizard_data   = array(
	'steps'    => array_keys( $cbc_steps ),
	'text'     => array(
		'records'       => __( 'Zapisa', 'connect-by-code' ),
		'margin'        => __( 'Upiši zadanu maržu (0 ili više).', 'connect-by-code' ),
		'skip'          => __( 'preskoči', 'connect-by-code' ),
		'mirror'        => __( 'stvori kategoriju istog imena', 'connect-by-code' ),
		'mapped'        => __( 'preslikano', 'connect-by-code' ),
		'pick'          => __( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ),
		'pickTemplate'  => __( 'Odaberi jedan od predložaka.', 'connect-by-code' ),
		'needName'      => __( 'Upiši naziv dobavljača.', 'connect-by-code' ),
		'needUrl'       => __( 'Upiši valjan URL izvora (http:// ili https://).', 'connect-by-code' ),
		'needHost'      => __( 'Upiši adresu poslužitelja (npr. ftp.dobavljac.hr) i, ako treba, port.', 'connect-by-code' ),
		'needPath'      => __( 'Poveži se i odaberi datoteke ili upiši putanju datoteke.', 'connect-by-code' ),
		'needKey'       => __( 'Odaberi datoteku privatnog ključa.', 'connect-by-code' ),
		'needCert'      => __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ),
		'certRead'      => __( 'Datoteka certifikata ili ključa se ne može pročitati.', 'connect-by-code' ),
		'supplier'      => __( 'Dobavljač', 'connect-by-code' ),
		'defaultMargin' => __( 'Zadana marža', 'connect-by-code' ),
		'categories'    => __( 'Kategorije s vlastitim postavkama', 'connect-by-code' ),
		'unmapped'      => __( 'Ostale kategorije', 'connect-by-code' ),
		'excluded'      => __( 'Kategorije izvan uvoza', 'connect-by-code' ),
		'brands'        => __( 'Marže po brendu', 'connect-by-code' ),
		/* translators: %d: level of a category, from 1 */
		'level'         => __( 'Razina %d', 'connect-by-code' ),
		'none'          => __( '— nijedan —', 'connect-by-code' ),
		/* translators: %s: what the template's rule does */
		'rule'          => __( 'Prema predlošku: %s', 'connect-by-code' ),
		'noCategory'    => __( 'Kategorije se ne uvoze iz ovog izvora.', 'connect-by-code' ),
		/* translators: %s: name of the source */
		'catFrom'       => __( 'Kategorije se sada uvoze iz izvora: %s.', 'connect-by-code' ),
		'catNone'       => __( 'Kategorije se sada ne uvoze ni iz jednog izvora.', 'connect-by-code' ),
		'needLevel'     => __( 'Odaberi barem jedan ključ kategorije za odabrani izvor.', 'connect-by-code' ),
		'catChange'     => __( 'Promjena izvora ili razina kategorija daje druge kategorije. Odabrane kategorije trgovine, marže kategorija, isključene kategorije i marže brenda po kategoriji postavljaju se ponovno; ne prenose se na kategorije sličnog naziva. Nastaviti?', 'connect-by-code' ),
		'catChangeOk'   => __( 'Primijeni', 'connect-by-code' ),
		'catTitle'      => __( 'Izvor kategorija', 'connect-by-code' ),
		'removeLevel'   => __( 'Ukloni razinu', 'connect-by-code' ),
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
					<?php foreach ( array_keys( $cbc_steps ) as $cbc_num => $cbc_step ) : ?>
					<li class="wizard__step<?php echo 0 === $cbc_num ? ' is-active' : ''; ?>" data-step="<?php echo esc_attr( $cbc_step ); ?>" data-wizard-step>
						<span class="wizard__step-num"><?php echo (int) $cbc_num + 1; ?></span>
						<strong><?php echo esc_html( $cbc_steps[ $cbc_step ] ); ?></strong>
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
					foreach ( array_keys( $cbc_steps ) as $cbc_step ) {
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
