<?php
/**
 * Jedan dobavljač: tabovi Pregled, Povezivanje, Raspored, Kategorije i marže, Ponuda, Postavke.
 * Svaki tab se crta na serveru; forme idu na cbc_supplier_save (Supplier_Page::save).
 *
 * @var string        $cbc_supplier_id
 * @var string        $cbc_supplier_tab
 * @var array[]       $cbc_rows    Supplier_List::rows() of this supplier only.
 * @var Profile|null  $cbc_profile Null when the stored profile is not valid.
 * @var Rules|null    $cbc_rules
 * @var bool          $cbc_saved
 * @var string        $cbc_error   Why the last save was refused, or ''.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

$cbc_row             = $cbc_rows[0];
$cbc_head_title      = $cbc_row['label'];
$cbc_head_subtitle   = __( 'Povezivanje, raspored, kategorije, marže i ponuda ovog dobavljača.', 'connect-by-code' );
$cbc_head_brand_logo = $cbc_row['logo'];
$cbc_post_url        = admin_url( 'admin-post.php' );
$cbc_help            = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_hidden          = static function ( string $section ) use ( $cbc_supplier_id ): void {
	echo '<input type="hidden" name="action" value="cbc_supplier_save"><input type="hidden" name="cbc_section" value="' . esc_attr( $section ) . '"><input type="hidden" name="cbc_supplier" value="' . esc_attr( $cbc_supplier_id ) . '">';
	wp_nonce_field( Admin::NONCE, 'cbc_nonce' );
};
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, after pause or resume.
$cbc_done = sanitize_key( wp_unslash( $_GET['cbc_done'] ?? '' ) );

if ( null === $cbc_profile && ! in_array( $cbc_supplier_tab, array( 'overview', 'settings' ), true ) ) {
	$cbc_supplier_tab = 'overview';
}
?>
<div class="wrap cbc" id="cbc-supplier-page" data-cbc-root data-cbc-reload>
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	$cbc_notices = array_filter(
		array(
			array( 'error', null === $cbc_profile ? $cbc_row['status']['title'] : '' ),
			array( 'error', $cbc_error ),
			array( 'success', $cbc_saved ? __( 'Spremljeno. Cijene i kategorije se preračunavaju u sljedećem ciklusu cijena i zaliha.', 'connect-by-code' ) : '' ),
			array( 'success', 'paused' === $cbc_done ? __( 'Dobavljač je pauziran: raspored je isključen.', 'connect-by-code' ) : ( 'resumed' === $cbc_done ? __( 'Dobavljač opet radi po rasporedu.', 'connect-by-code' ) : '' ) ),
		),
		static fn( $n ) => '' !== $n[1]
	);

	foreach ( $cbc_notices as [ $cbc_notice_type, $cbc_notice_message ] ) {
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<?php include CBC_PATH . 'templates/partial-supplier-nav.php'; ?>
	<?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>
	<?php include CBC_PATH . "templates/supplier/tab-{$cbc_supplier_tab}.php"; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
