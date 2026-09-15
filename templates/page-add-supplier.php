<?php
/**
 * Page: Add Supplier (Wizard)
 *
 * Koraci 3 i 4 (kategorije, mapiranje atributa) dolaze u sljedećoj fazi —
 * datoteke postoje u templates/wizard/ ali se još ne uključuju.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry $cbc_registry
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;

defined( 'ABSPATH' ) || exit;

$cbc_head_title     = 'Novi dobavljač';
$cbc_head_subtitle  = 'Dodajte novog dobavljača...';
$cbc_head_new_url   = '';
$cbc_wizard_step    = 1;
$cbc_wizard_steps   = 2;
$cbc_selected_slug  = isset( $_GET['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_GET['cbc_supplier'] ) ) : '';
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>
    <hr class="wp-header-end">
    <?php include CBC_PATH . 'templates/partial-wizard-steps.php'; ?>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
        enctype="multipart/form-data" id="cbc-wizard-form"
        data-selected-supplier="<?php echo esc_attr( $cbc_selected_slug ); ?>">

        <input type="hidden" name="action" value="cbc_save_supplier">
        <?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>

        <?php include CBC_PATH . 'templates/wizard/step-1.php'; ?>
        <?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>

    </form>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
