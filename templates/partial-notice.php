<?php
/**
 * Shared notice partial.
 *
 * Varijable koje se postavljaju prije include-a:
 * @var string $cbc_notice_type    'info' | 'error' | 'warning' | 'success'
 * @var string $cbc_notice_message Tekst obavijesti
 */

defined( 'ABSPATH' ) || exit;

$cbc_notice_type      = isset( $cbc_notice_type ) ? (string) $cbc_notice_type : 'info';
$cbc_notice_message   = isset( $cbc_notice_message ) ? (string) $cbc_notice_message : '';
$cbc_notice_url       = isset( $cbc_notice_url ) ? (string) $cbc_notice_url : '';
$cbc_notice_url_label = isset( $cbc_notice_url_label ) ? (string) $cbc_notice_url_label : '';

if ( '' === $cbc_notice_message ) {
	return;
}

$cbc_notice_link = '';

if ( '' !== $cbc_notice_url && '' !== $cbc_notice_url_label ) {
	$cbc_notice_link = ' <a href="' . esc_url( $cbc_notice_url ) . '">' . esc_html( $cbc_notice_url_label ) . '</a>';
}

if ( 'error' === $cbc_notice_type ) : ?>
<div class="cdc-notice cdc-notice--error" role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p><?php echo esc_html( $cbc_notice_message ) . $cbc_notice_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built with esc_url and esc_html. ?></p>
	<button type="button" class="cdc-notice__close" data-cbc-alert-close aria-label="Zatvori">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php elseif ( 'warning' === $cbc_notice_type ) : ?>
<div class="cdc-notice cdc-notice--warning" role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p><?php echo esc_html( $cbc_notice_message ) . $cbc_notice_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built with esc_url and esc_html. ?></p>
	<button type="button" class="cdc-notice__close" data-cbc-alert-close aria-label="Zatvori">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php elseif ( 'success' === $cbc_notice_type ) : ?>
<div class="cdc-notice cdc-notice--success" role="status">
	<span class="cdc-notice__icon dashicons dashicons-yes"></span>
	<p><?php echo esc_html( $cbc_notice_message ) . $cbc_notice_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built with esc_url and esc_html. ?></p>
	<button type="button" class="cdc-notice__close" data-cbc-alert-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
		<span class="dashicons dashicons-no-alt"></span>
	</button>
</div>
<?php else : ?>
<div class="cdc-notice" role="status">
	<span class="cdc-notice__icon dashicons dashicons-info"></span>
	<p><?php echo esc_html( $cbc_notice_message ) . $cbc_notice_link; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- link built with esc_url and esc_html. ?></p>
</div>
<?php endif; ?>
