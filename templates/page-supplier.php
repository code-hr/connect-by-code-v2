<?php
/**
 * Pojedinačni dobavljač — zaglavlje, tabovi, sadržaj aktivnog taba.
 *
 * @var array<string, mixed>                       $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Registry $cbc_registry
 * @var string                                     $cbc_supplier_tab
 * @var array<string, mixed>                       $cbc_credentials
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title      = (string) ( $cbc_supplier_row['name'] ?? '' );
$cbc_head_subtitle   = 'Pregled veze, mapiranja i sinkronizacije.';
$cbc_head_new_url    = '';
$cbc_supplier        = $cbc_registry->get( (string) ( $cbc_supplier_row['slug'] ?? '' ) );
$cbc_head_brand_logo = $cbc_supplier ? CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo() : '';
$cbc_head_brand_alt  = $cbc_head_title;
$cbc_supplier_tab    = isset( $cbc_supplier_tab ) ? (string) $cbc_supplier_tab : 'overview';
?>
<div class="wrap">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<?php include CBC_PATH . 'templates/partial-supplier-nav.php'; ?>

	<?php include CBC_PATH . 'templates/supplier/tab-' . $cbc_supplier_tab . '.php'; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
