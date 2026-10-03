<?php
/**
 * Footer of a tab on the supplier page: one button, always shown.
 *
 * @var string $cbc_tab_action save or connect.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_tab_connect = 'connect' === $cbc_tab_action;
?>
<div class="cdc-wizard-footer">
	<div class="cdc-wizard-footer__step is-active">
		<div class="cdc-wizard-footer__actions">
			<button type="button" class="cdc-btn cdc-btn--primary" data-wizard="<?php echo esc_attr( $cbc_tab_connect ? 'connect' : 'save' ); ?>">
				<span class="dashicons dashicons-<?php echo esc_attr( $cbc_tab_connect ? 'admin-links' : 'saved' ); ?>" aria-hidden="true"></span>
				<?php echo esc_html( $cbc_tab_connect ? __( 'Poveži', 'connect-by-code' ) : __( 'Spremi promjene', 'connect-by-code' ) ); ?>
			</button>
		</div>
	</div>
</div>
