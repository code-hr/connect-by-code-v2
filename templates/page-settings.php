<?php
/**
 * Postavke — obavijesti, pravila uvoza, logovi i tko smije u plugin.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Postavke';
$cbc_head_subtitle = 'Obavijesti, uvoz, logovi i tko smije u plugin.';
$cbc_head_new_url  = '';
?>
<div class="wrap">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<?php include CBC_PATH . 'templates/settings/tab-general.php'; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
