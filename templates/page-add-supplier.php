<?php
/**
 * Page: Add Supplier (Wizard)
 *
 * Koraci 3 i 4 (kategorije, mapiranje polja) dolaze nakon uspješnog testa veze.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry $cbc_registry
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

$cbc_head_title     = 'Novi dobavljač';
$cbc_head_subtitle  = 'Dodajte novog dobavljača...';
$cbc_head_new_url   = '';
$cbc_wizard_step    = 1;
$cbc_wizard_steps   = 5;
$cbc_selected_slug  = isset( $_GET['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_GET['cbc_supplier'] ) ) : '';
$cbc_plugin         = Plugin_Settings::get();
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>
    <hr class="wp-header-end">
    <?php include CBC_PATH . 'templates/partial-wizard-steps.php'; ?>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
        enctype="multipart/form-data" id="cbc-wizard-form"
        data-selected-supplier="<?php echo esc_attr( $cbc_selected_slug ); ?>"
        data-plugin-margin="<?php echo esc_attr( (string) (float) $cbc_plugin['margin'] ); ?>"
        data-plugin-min-profit="<?php echo esc_attr( (string) (float) $cbc_plugin['min_profit'] ); ?>"
        data-plugin-vat="<?php echo esc_attr( (string) (float) $cbc_plugin['vat_rate'] ); ?>"
        data-plugin-rounding="<?php echo esc_attr( Calculator::sanitize_rounding( (string) $cbc_plugin['rounding'] ) ); ?>">

        <input type="hidden" name="action" value="cbc_save_supplier">
        <?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
        <input type="hidden" name="cbc_supplier_id" id="cbc_supplier_id" value="">

        <?php include CBC_PATH . 'templates/wizard/step-1.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-3.php'; ?>
        <?php if ( \ConnectByCode\License\License_Service::allows_brand_margin() ) : ?>
        <?php include CBC_PATH . 'templates/wizard/step-brands.php'; ?>
        <?php endif; ?>
        <?php include CBC_PATH . 'templates/wizard/step-4.php'; ?>

    </form>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
