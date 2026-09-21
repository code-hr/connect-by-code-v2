<?php
/**
 * Shop-wide sinkronizacija — raspored i ručno pokretanje po dobavljaču.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

$cbc_cat_intervals   = Wizard_Controller::catalog_sync_intervals();
$cbc_price_intervals = Wizard_Controller::price_sync_intervals();
$cbc_rows            = array_values(
	array_filter(
		$cbc_repository->all(),
		static function ( array $row ): bool {
			return ! Wizard_Controller::is_wizard_incomplete( $row );
		}
	)
);
$cbc_post            = admin_url( 'admin-post.php' );
$cbc_logs_url        = admin_url( 'admin.php?page=connect-by-code-logs' );
$cbc_never           = __( 'Još nije pokrenuto', 'connect-by-code' );
$cbc_unscheduled     = __( 'Nije zakazano', 'connect-by-code' );

$cbc_error     = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_schedules = isset( $_GET['cbc_schedules'] );
$cbc_ran       = isset( $_GET['cbc_ran'] ) ? sanitize_key( wp_unslash( $_GET['cbc_ran'] ) ) : '';
$cbc_ran_id    = isset( $_GET['supplier'] ) ? (int) $_GET['supplier'] : 0;
$cbc_success   = '';

if ( $cbc_schedules ) {
	$cbc_success = __( 'Raspored sinkronizacije je spremljen.', 'connect-by-code' );
} elseif ( 'catalog' === $cbc_ran ) {
	$cbc_success = __( 'Uvoz kataloga je u redu čekanja.', 'connect-by-code' );
} elseif ( 'prices' === $cbc_ran ) {
	$cbc_success = __( 'Uvoz cijena je u redu čekanja.', 'connect-by-code' );
}

$cbc_head_title    = 'Sinkronizacija';
$cbc_head_subtitle = 'Interval i ručno pokretanje po dobavljaču.';
$cbc_head_new_url  = '';
$cbc_head_extra    = '<a class="cdc-btn cdc-btn--ghost" href="' . esc_url( $cbc_logs_url ) . '">'
	. '<span class="dashicons dashicons-media-text"></span> Logovi</a>';

$cbc_need_first = false;

foreach ( $cbc_rows as $cbc_need_row ) {
	if ( Wizard_Controller::is_enabled( is_array( $cbc_need_row['settings'] ?? null ) ? $cbc_need_row['settings'] : array() ) && ! Runner::catalog_completed( $cbc_need_row ) ) {
		$cbc_need_first = true;
		break;
	}
}

$cbc_chevron = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
?>
<div class="wrap" id="cbc-sync-page">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<div class="cdc-notice cdc-notice--error" id="cbc-sync-error" role="alert"
		style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<div class="cdc-notice cdc-notice--success" id="cbc-sync-success" role="status"
		style="<?php echo '' !== $cbc_success ? 'display:flex;' : 'display:none;'; ?>">
		<span class="cdc-notice__icon dashicons dashicons-yes"></span>
		<p data-cbc-success-text><?php echo esc_html( $cbc_success ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<?php if ( $cbc_need_first ) : ?>
	<div class="cdc-notice cdc-notice--info" id="cbc-catalog-first-notice" role="status">
		<span class="cdc-notice__icon dashicons dashicons-info"></span>
		<p><?php echo esc_html__( 'Novi dobavljač: prvo katalog, zatim cijene i zalihe. Gumb cijena je zaključan dok katalog ne završi.', 'connect-by-code' ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>
	<?php endif; ?>

	<div class="cdc-page-sync">
		<?php include CBC_PATH . 'templates/sync/tab-schedule.php'; ?>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
