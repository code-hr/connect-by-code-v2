<?php
/**
 * Shop-wide sinkronizacija — raspored na serveru i ručno pokretanje po dobavljaču.
 *
 * @var list<array<string, mixed>> $cbc_rows Imports::rows() sa schedule iz Schedule::get().
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_logs_url = admin_url( 'admin.php?page=connect-by-code-logs' );

$cbc_head_title    = 'Sinkronizacija';
$cbc_head_subtitle = 'Interval i ručno pokretanje po dobavljaču.';
$cbc_head_new_url  = '';
$cbc_head_extra    = '<a class="cdc-btn cdc-btn--ghost" href="' . esc_url( $cbc_logs_url ) . '">'
	. '<span class="dashicons dashicons-media-text"></span> Logovi</a>';

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after saving.
$cbc_saved  = isset( $_GET['cbc_saved'] );
$cbc_failed = isset( $_GET['cbc_failed'] ) ? sanitize_text_field( wp_unslash( $_GET['cbc_failed'] ) ) : '';
// phpcs:enable
?>
<div class="wrap" id="cbc-sync-page">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( '' !== $cbc_failed ) {
		$cbc_notice_type    = 'error';
		/* translators: %s: supplier names */
		$cbc_notice_message = sprintf( __( 'Server trenutno ne prima raspored za: %s. Pokušajte ponovo za minutu.', 'connect-by-code' ), $cbc_failed );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( $cbc_saved ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Raspored je spremljen. Server ga primjenjuje od sljedećeg osvježavanja.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

	<div class="cdc-page-sync">
		<?php include CBC_PATH . 'templates/sync/tab-schedule.php'; ?>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
