<?php
/**
 * Page: Add Supplier (Wizard)
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Novi dobavljač';
$cbc_head_subtitle = 'Dodajte novog dobavljača...';
$cbc_head_new_url  = '';
$cbc_wizard_step   = 1;
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>
    <hr class="wp-header-end">
    <?php include CBC_PATH . 'templates/partial-wizard-steps.php'; ?>

    <?php include CBC_PATH . 'templates/wizard/step-1.php'; ?>
    <?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>
    <?php include CBC_PATH . 'templates/wizard/step-3.php'; ?>
    <?php include CBC_PATH . 'templates/wizard/step-4.php'; ?>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
