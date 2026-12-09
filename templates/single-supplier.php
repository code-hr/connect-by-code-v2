<?php
/**
 * Dobavljač: the shell (header, alerts, tabs, progress) around one tab from single-supplier/.
 * Every tab is drawn on the server; its forms post to cbc_supplier_save (Supplier_Page::save).
 * Without a valid profile only Pregled and Postavke open.
 *
 * @var string        $cbc_supplier_id
 * @var string        $cbc_supplier_tab
 * @var array[]       $cbc_rows    Supplier_List::rows() of this supplier only.
 * @var Profile|null  $cbc_profile Null when the stored profile is not valid.
 * @var Rules|null    $cbc_rules
 * @var string        $cbc_saved   After a save: saved, rewrite (the content is written again), or ''.
 * @var string        $cbc_error   Why the last save was refused, or ''.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Source\Ftp;

defined( 'ABSPATH' ) || exit;

$cbc_row             = $cbc_rows[0];
$cbc_head_title      = $cbc_row['label'];
$cbc_head_subtitle   = __( 'Povezivanje, raspored, kategorije, marže i ponuda ovog dobavljača.', 'connect-by-code' );
$cbc_head_brand_logo = $cbc_row['logo'];
$cbc_post_url        = admin_url( 'admin-post.php' );
$cbc_hint            = static fn ( string $text ): string => '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_hidden          = static function ( string $section ) use ( $cbc_supplier_id ): void {
	echo '<input type="hidden" name="action" value="cbc_supplier_save"><input type="hidden" name="cbc_section" value="' . esc_attr( $section ) . '"><input type="hidden" name="cbc_supplier" value="' . esc_attr( $cbc_supplier_id ) . '">';
	wp_nonce_field( Admin::NONCE, 'cbc_nonce' );
};
$cbc_open            = static fn ( string $tab ): bool => null !== $cbc_profile || in_array( $tab, array( 'summary', 'settings' ), true );
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, after pause or resume.
$cbc_done = sanitize_key( wp_unslash( $_GET['cbc_done'] ?? '' ) );

if ( ! $cbc_open( $cbc_supplier_tab ) ) {
	$cbc_supplier_tab = 'summary';
}

$cbc_alerts = array(
	array( 'error', null === $cbc_profile ? $cbc_row['status']['title'] : '' ),
	array( 'error', $cbc_error ),
	Supplier_List::result_alert( $cbc_supplier_id ) ?? array( 'success', '' ),
	array( 'error', $cbc_profile && in_array( 'sftp', array_column( $cbc_profile->sources, 'transport' ), true ) && ! Ftp::sftp_supported() ? Ftp::no_sftp() : '' ),
	array( 'success', 'rewrite' === $cbc_saved ? __( 'Spremljeno. Sljedeći ciklus ponovno dohvaća cijeli feed i ponovno piše sadržaj proizvoda.', 'connect-by-code' ) : ( '' !== $cbc_saved ? __( 'Spremljeno. Cijene i kategorije se preračunavaju u sljedećem ciklusu cijena i zaliha.', 'connect-by-code' ) : '' ) ),
	array( 'success', 'paused' === $cbc_done ? __( 'Dobavljač je pauziran: raspored je isključen.', 'connect-by-code' ) : ( 'resumed' === $cbc_done ? __( 'Dobavljač opet radi po rasporedu.', 'connect-by-code' ) : '' ) ),
);
?>
<div class="wrap cbc" data-cbc-root data-cbc-reload>
	<div class="supplier">
		<div class="container">
			<div class="supplier__inner">
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<?php
				foreach ( $cbc_alerts as [ $cbc_alert_type, $cbc_alert_message ] ) {
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>

				<hr class="wp-header-end">

				<ul class="supplier__tabs">
					<?php foreach ( Supplier_Page::tabs() as $cbc_tab => $cbc_label ) : ?>
					<li<?php echo $cbc_supplier_tab === $cbc_tab ? ' class="is-active"' : ''; ?>>
						<?php if ( $cbc_open( $cbc_tab ) ) : ?>
						<a class="supplier__tab supplier__tab--<?php echo esc_attr( $cbc_tab ); ?>" href="<?php echo esc_url( Supplier_Page::url( $cbc_supplier_id, $cbc_tab ) ); ?>" data-supplier-tab="<?php echo esc_attr( $cbc_tab ); ?>"<?php echo $cbc_supplier_tab === $cbc_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $cbc_label ); ?></a>
						<?php else : ?>
						<span class="supplier__tab supplier__tab--<?php echo esc_attr( $cbc_tab ); ?> is-disabled" data-supplier-tab="<?php echo esc_attr( $cbc_tab ); ?>"><?php echo esc_html( $cbc_label ); ?></span>
						<?php endif; ?>
					</li>
					<?php endforeach; ?>
				</ul>

				<?php include CBC_PATH . 'templates/partials/progress.php'; ?>
				<?php include CBC_PATH . "templates/single-supplier/{$cbc_supplier_tab}.php"; ?>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>
