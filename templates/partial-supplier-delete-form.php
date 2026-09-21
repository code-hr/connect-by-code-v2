<?php
/**
 * Standalone delete form when the actions cell sits inside another form.
 *
 * @var array<string, mixed> $cbc_row
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;

defined( 'ABSPATH' ) || exit;

$cbc_delete_id = (int) ( $cbc_row['id'] ?? 0 );
?>
<form id="cbc-delete-supplier-<?php echo esc_attr( (string) $cbc_delete_id ); ?>" method="post"
	action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
	<input type="hidden" name="action" value="cbc_delete_supplier">
	<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
	<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_delete_id ); ?>">
</form>
