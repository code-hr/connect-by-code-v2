<?php
/**
 * Shared notice partial.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var string $cbc_notice_type    'info' | 'error' | 'warning' | 'success'
 * @var string $cbc_notice_message Tekst obavijesti
 */

defined( 'ABSPATH' ) || exit;

$cbc_notice_type    = isset( $cbc_notice_type )    ? (string) $cbc_notice_type    : 'info';
$cbc_notice_message = isset( $cbc_notice_message ) ? (string) $cbc_notice_message : '';

if ( '' === $cbc_notice_message ) {
	return;
}

if ( 'error' === $cbc_notice_type ) : ?>
<div class="cdc-notice cdc-notice--error" role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p><?php echo esc_html( $cbc_notice_message ); ?></p>
	<button type="button" class="cdc-notice__close" aria-label="Zatvori">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php elseif ( 'warning' === $cbc_notice_type ) : ?>
<div class="cdc-notice cdc-notice--warning" role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p><?php echo esc_html( $cbc_notice_message ); ?></p>
	<button type="button" class="cdc-notice__close" aria-label="Zatvori">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php else : ?>
<div class="cdc-notice" role="status">
	<span class="cdc-notice__icon dashicons dashicons-info"></span>
	<p><?php echo esc_html( $cbc_notice_message ); ?></p>
</div>
<?php endif; ?>
