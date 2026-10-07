<?php
/**
 * Dobavljači.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Imports;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Suppliers;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Dobavljači';
$cbc_head_subtitle = 'Upravljanje spojenim dobavljačima.';
$cbc_head_new_url  = License::is_active() ? Wizard::url() : '';
$cbc_rows          = Imports::rows();

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after the wizard saved.
$cbc_saved          = isset( $_GET['cbc_saved'] ) ? sanitize_key( wp_unslash( $_GET['cbc_saved'] ) ) : '';
$cbc_saved_products = isset( $_GET['cbc_products'] ) ? absint( $_GET['cbc_products'] ) : 0;
$cbc_held           = isset( $_GET['cbc_held'] ) && '1' === sanitize_key( wp_unslash( $_GET['cbc_held'] ) );
// phpcs:enable
$cbc_saved_supplier = '' !== $cbc_saved ? Suppliers::ready( $cbc_saved ) : null;
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	if ( null !== $cbc_saved_supplier ) {
		$cbc_notice_type      = 'success';
		$cbc_notice_message   = $cbc_held
			? sprintf(
				/* translators: 1: supplier name, 2: number of products */
				__( 'Dobavljač %1$s je spremljen. Uvoz nije pokrenut i krene sam po rasporedu cijena i zaliha. Artikala u odabiru: %2$s.', 'connect-by-code' ),
				$cbc_saved_supplier['label'],
				number_format_i18n( $cbc_saved_products )
			)
			: sprintf(
				/* translators: 1: supplier name, 2: number of products */
				__( 'Dobavljač %1$s je spremljen i uvoz je pokrenut. Artikala u odabiru: %2$s.', 'connect-by-code' ),
				$cbc_saved_supplier['label'],
				number_format_i18n( $cbc_saved_products )
			);
		$cbc_notice_url       = Supplier_Page::url( $cbc_saved );
		$cbc_notice_url_label = __( 'Otvori dobavljača', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

    <hr class="wp-header-end">

    <?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

    <div class="cdc-new-suppliers">
        <div class="cdc-new-suppliers__item">
            <div class="cdc-new-suppliers__item-wrap">
                <span class="dashicons dashicons-plus-alt2"></span>
                <div class="cdc-new-suppliers__item-content">
                    <h3>Dodaj novog dobavljača</h3>
                    <p>Povežite se s novim dobavljačem i proširite svoju ponudu proizvoda.</p>
                </div>
            </div>

            <div class="cdc-new-suppliers__item-actions">
                <?php if ( License::is_active() ) : ?>
                <a href="<?php echo esc_url( Wizard::url() ); ?>" class="cdc-btn cdc-btn--primary">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <span>Dodaj dobavljača</span>
                </a>
                <?php else : ?>
                <a href="<?php echo esc_url( License::page_url() ); ?>" class="cdc-btn cdc-btn--primary">
                    <span>Licenca</span>
                </a>
                <?php endif; ?>
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Links::SUPPLIERS ); ?>" target="_blank" rel="noopener noreferrer">
                    Pogledaj podržane dobavljače
                </a>
            </div>

        </div>
        <div class="cdc-new-suppliers__item">
            <div class="cdc-new-suppliers__item-wrap">
                <span class="cbc-icon cbc-icon-book"></span>
                <div class="cdc-new-suppliers__item-content">
                    <h3>Vodič</h3>
                    <p>Detaljne upute za povezivanje i konfiguraciju dobavljača.</p>
                </div>
            </div>

            <div class="cdc-new-suppliers__item-actions">
                <a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Links::GUIDE ); ?>" target="_blank" rel="noopener noreferrer">
                    <span class="dashicons dashicons-media-document"></span>
                    <span>Pogledaj vodič</span>
                </a>
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer">
                    Otvori centar za podršku
                </a>
            </div>

        </div>
    </div>


    <?php include CBC_PATH . 'templates/partial-suppliers-filter.php'; ?>


    <?php include CBC_PATH . 'templates/partial-suppliers-table.php'; ?>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
