<?php
/**
 * Novi dobavljač (wizard).
 *
 * @var list<array<string, mixed>>|\WP_Error $cbc_suppliers
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Slots;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Novi dobavljač';
$cbc_head_subtitle = 'Poveži dobavljača, pa odaberi polja, kategorije i cijene.';
$cbc_head_new_url  = '';
$cbc_wizard_step   = 1;
$cbc_tabs          = false;
$cbc_supplier_tab  = '';
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	if ( ! License::is_active() ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = License::is_expired()
			? __( 'Licenca je istekla. Obnovi je pa poveži dobavljača.', 'connect-by-code' )
			: __( 'Aktiviraj licencu pa poveži dobavljača.', 'connect-by-code' );
		$cbc_notice_url       = License::page_url();
		$cbc_notice_url_label = __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( is_wp_error( $cbc_suppliers ) ) {
		$cbc_notice_type    = 'error';
		$cbc_notice_message = sprintf(
			/* translators: %s: error detail */
			__( 'Popis dobavljača se ne može učitati. %s', 'connect-by-code' ),
			$cbc_suppliers->get_error_message()
		);
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( ! Slots::free() && ! Slots::over() ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = sprintf(
			/* translators: 1: plan name, 2: supplier slots */
			__( 'Plan %1$s dopušta %2$s dobavljača i sva mjesta su zauzeta. Za novog pauziraj ili obriši jednog od postojećih, ili prijeđi na veći plan.', 'connect-by-code' ),
			ucfirst( License::plan() ),
			number_format_i18n( Slots::limit() )
		);
		$cbc_notice_url       = admin_url( 'admin.php?page=connect-by-code-suppliers' );
		$cbc_notice_url_label = __( 'Dobavljači', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

    <hr class="wp-header-end">

    <?php if ( License::is_active() && ! is_wp_error( $cbc_suppliers ) ) : ?>
    <?php include CBC_PATH . 'templates/partial-wizard-steps.php'; ?>

    <form method="post" enctype="multipart/form-data" id="cbc-wizard-form" novalidate>
        <?php include CBC_PATH . 'templates/wizard/step-1.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-5.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-3.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-prices.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-finish.php'; ?>
    </form>
    <?php endif; ?>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
