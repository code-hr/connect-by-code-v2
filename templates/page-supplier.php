<?php
/**
 * Jedan dobavljač: tabovi za sve što je čarobnjak postavio kod dodavanja.
 *
 * Pregled se crta na serveru; ostali tabovi su koraci čarobnjaka koje wizard.js puni iz kataloga
 * i sprema bez napuštanja stranice.
 *
 * @var string                     $cbc_supplier_id
 * @var string                     $cbc_supplier_tab
 * @var array<string, mixed>       $cbc_source       Sources::get().
 * @var array<string, mixed>|null  $cbc_hub_supplier Suppliers::ready(), null while the server is away.
 * @var list<array<string, mixed>> $cbc_suppliers    Only this supplier, for Povezivanje.
 * @var list<array<string, mixed>> $cbc_rows         This supplier's Imports row, with schedule.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Connections;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

$cbc_head_title      = (string) $cbc_source['label'];
$cbc_head_subtitle   = 'Veza, odabir, polja, cijene i sinkronizacija ovog dobavljača.';
$cbc_head_new_url    = '';
$cbc_head_brand_logo = '';
$cbc_tabs            = true;
$cbc_editable        = License::is_active() && null !== $cbc_hub_supplier;
$cbc_screen          = $cbc_editable ? Connections::screen( $cbc_supplier_id ) : array( 'fields' => array(), 'saved' => array() );
$cbc_form            = $cbc_screen['fields'];
$cbc_saved_secrets   = $cbc_screen['saved'];

if ( ! $cbc_editable ) {
	$cbc_supplier_tab = 'overview';
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after saving the schedule.
$cbc_saved  = isset( $_GET['cbc_saved'] );
$cbc_failed = isset( $_GET['cbc_failed'] ) ? sanitize_text_field( wp_unslash( $_GET['cbc_failed'] ) ) : '';
// phpcs:enable
?>
<div class="wrap" id="cbc-supplier-page">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( ! License::is_active() ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = License::is_expired()
			? __( 'Licenca je istekla. Obnovi je pa uredi dobavljača.', 'connect-by-code' )
			: __( 'Aktiviraj licencu pa uredi dobavljača.', 'connect-by-code' );
		$cbc_notice_url       = License::page_url();
		$cbc_notice_url_label = __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( null === $cbc_hub_supplier ) {
		$cbc_notice_type    = 'error';
		$cbc_notice_message = __( 'Server trenutno ne šalje podatke ovog dobavljača. Pregled je dostupan, a ostali tabovi se otvaraju kad se server javi.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( Slots::MANUAL === Slots::state( $cbc_supplier_id ) ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = __( 'Dobavljač je pauziran. Odabir i cijene spremaš kad opet radi.', 'connect-by-code' );
		$cbc_notice_url       = Supplier_Page::url( $cbc_supplier_id, 'settings' );
		$cbc_notice_url_label = __( 'Nastavi rad', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_notice_url = '';

	if ( '' !== $cbc_failed ) {
		$cbc_notice_type    = 'error';
		/* translators: %s: supplier name */
		$cbc_notice_message = sprintf( __( 'Server trenutno ne prima raspored za: %s. Pokušaj ponovo za minutu.', 'connect-by-code' ), $cbc_failed );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( $cbc_saved ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Raspored je spremljen. Server ga primjenjuje od sljedećeg osvježavanja.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<?php
	if ( $cbc_editable ) {
		include CBC_PATH . 'templates/partial-supplier-nav.php';
	}
	?>

	<div class="cdc-notice cdc-notice--success" id="cbc-save-success" role="status" style="display:none;">
		<span class="cdc-notice__icon dashicons dashicons-yes"></span>
		<p data-cbc-success-text></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<div class="cdc-notice cdc-notice--error" id="cbc-save-error" role="alert" style="display:none;">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p data-cbc-error-text></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

	<?php include CBC_PATH . 'templates/supplier/tab-overview.php'; ?>

	<?php if ( $cbc_editable ) : ?>
	<form method="post" enctype="multipart/form-data" id="cbc-wizard-form" class="cdc-supplier-tabs" novalidate>
		<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>
		<?php include CBC_PATH . 'templates/wizard/step-3.php'; ?>
		<?php include CBC_PATH . 'templates/wizard/step-4.php'; ?>
		<?php
		if ( License::allows_article_margin() ) {
			include CBC_PATH . 'templates/supplier/tab-articles.php';
		}
		?>
		<?php include CBC_PATH . 'templates/wizard/step-5.php'; ?>
		<?php include CBC_PATH . 'templates/supplier/tab-pricing.php'; ?>
	</form>
	<?php endif; ?>

	<?php include CBC_PATH . 'templates/supplier/tab-settings.php'; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
