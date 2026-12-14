<?php
/**
 * Alert: a message with an icon; every kind but info can be closed.
 *
 * Set before the include:
 * @var string $cbc_alert_type    'info' | 'success' | 'warning' | 'error'.
 * @var string $cbc_alert_message Text; nothing is shown when it is empty.
 * @var string $cbc_alert_title   Bold first sentence (optional).
 * @var string $cbc_alert_url     Link after the text (optional).
 * @var string $cbc_alert_label   Text of that link (optional).
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_alert_type    = (string) ( $cbc_alert_type ?? 'info' );
$cbc_alert_message = (string) ( $cbc_alert_message ?? '' );
$cbc_alert_title   = (string) ( $cbc_alert_title ?? '' );
$cbc_alert_url     = (string) ( $cbc_alert_url ?? '' );
$cbc_alert_label   = (string) ( $cbc_alert_label ?? '' );

if ( '' === $cbc_alert_message ) {
	return;
}

$cbc_alert_closable = 'info' !== $cbc_alert_type;
?>
<div class="alert<?php echo $cbc_alert_closable ? ' alert--' . esc_attr( $cbc_alert_type ) : ''; ?>" role="<?php echo in_array( $cbc_alert_type, array( 'error', 'warning' ), true ) ? 'alert' : 'status'; ?>">
	<span class="alert__icon" aria-hidden="true"></span>
	<p>
		<?php if ( '' !== $cbc_alert_title ) : ?>
		<strong><?php echo esc_html( $cbc_alert_title ); ?></strong>
		<?php endif; ?>
		<?php echo esc_html( $cbc_alert_message ); ?>
		<?php if ( '' !== $cbc_alert_url && '' !== $cbc_alert_label ) : ?>
		<a href="<?php echo esc_url( $cbc_alert_url ); ?>"><?php echo esc_html( $cbc_alert_label ); ?></a>
		<?php endif; ?>
	</p>
	<?php if ( $cbc_alert_closable ) : ?>
	<button type="button" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-cbc-alert-close></button>
	<?php endif; ?>
</div>
