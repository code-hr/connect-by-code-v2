<?php
/**
 * Dobavljači.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Dobavljači';
$cbc_head_subtitle = 'Upravljanje spojenim dobavljačima.';
$cbc_head_new_url  = admin_url( 'admin.php?page=connect-by-code-add-supplier' );
$cbc_saved         = isset( $_GET['cbc_saved'] ) ? sanitize_key( wp_unslash( $_GET['cbc_saved'] ) ) : '';
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <hr class="wp-header-end">

    <?php if ( '' !== $cbc_saved ) : ?>
        <div class="cdc-notice cdc-notice--success" role="status">
            <span class="cdc-notice__icon dashicons dashicons-yes"></span>
            <p>
                <?php
				printf(
					/* translators: %s: supplier name */
					esc_html__( 'Dobavljač %s je spremljen i veza je provjerena.', 'connect-by-code' ),
					esc_html( $cbc_registry->label( $cbc_saved ) )
				);
				?>
            </p>
            <button type="button" class="cdc-notice__close" aria-label="Zatvori">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>
    <?php endif; ?>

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
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>" class="cdc-btn cdc-btn--primary">
                    <span class="dashicons dashicons-plus-alt2"></span>
                    <span>Dodaj dobavljača</span>
                </a>
                <button class="cdc-btn cdc-btn--link">
                    Pogledaj podržane dobavljače
                </button>
            </div>

        </div>
        <div class="cdc-new-suppliers__item">
            <div class="cdc-new-suppliers__item-wrap">
                <span class="cbc-icon cbc-icon-book"></span>
                <div class="cdc-new-suppliers__item-content">
                    <h3>Dokumentacija</h3>
                    <p>Detaljne upute za povezivanje i konfiguraciju dobavljača.</p>
                </div>
            </div>

            <div class="cdc-new-suppliers__item-actions">
                <button class="cdc-btn cdc-btn--ghost">
                    <span class="dashicons dashicons-media-document"></span>
                    <span>Pogledaj dokumentaciju</span>
                </button>
                <button class="cdc-btn cdc-btn--link">
                    Otvori centar za podršku
                </button>
            </div>

        </div>
    </div>


    <div class="cdc-filter-bar">
        <div class="cdc-filters">
            <?php
			$cbc_all      = $cbc_repository->all();
			$cbc_counts   = array( 'connected' => 0, 'inactive' => 0, 'error' => 0 );

			foreach ( $cbc_all as $cbc_item ) {
				if ( isset( $cbc_counts[ $cbc_item['status'] ] ) ) {
					++$cbc_counts[ $cbc_item['status'] ];
				}
			}
			?>
            <button class="cdc-btn cdc-btn--ghost active" data-filter="all">
                <span>Svi <small>(<?php echo (int) count( $cbc_all ); ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="connected">
                <span>Aktivni <small>(<?php echo (int) $cbc_counts['connected']; ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="inactive">
                <span>Neaktivni <small>(<?php echo (int) $cbc_counts['inactive']; ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="error">
                <span>Sa problemima <small>(<?php echo (int) $cbc_counts['error']; ?>)</small></span>
            </button>
        </div>
        <div class="cdc-search">
            <input type="text" placeholder="Pretraži dobavljače...">
            <button class="cdc-button">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <g id="SVGRepo_bgCarrier" stroke-width="0"></g>
                    <g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g>
                    <g id="SVGRepo_iconCarrier">
                        <path
                            d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                            stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </g>
                </svg>
            </button>
        </div>
    </div>


    <?php include CBC_PATH . 'templates/partial-suppliers-table.php'; ?>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>