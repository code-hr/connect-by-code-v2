<?php
/**
 * Tablica spremljenih dobavljača — dijele je Pregled i Dobavljači.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Sync\Product_Writer;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

$cbc_rows = $cbc_repository->all();
?>
<div class="cdc-table">
    <div class="cdc-notice cdc-notice--error" data-cbc-table-notice hidden role="alert">
        <span class="cdc-notice__icon dashicons dashicons-warning"></span>
        <p data-cbc-table-notice-text></p>
        <button type="button" class="cdc-notice__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
            <span class="dashicons dashicons-no-alt"></span>
        </button>
    </div>
    <table class="cdc-data-table">
        <thead>
            <tr>
                <th class="cdc-data-table__checkbox"><input type="checkbox"></th>
                <th class="cdc-data-table__name">Dobavljač</th>
                <th class="cdc-data-table__type">Tip povezivanja</th>
                <th class="cdc-data-table__products">Proizvodi</th>
                <th class="cdc-data-table__mapping">Mapiranje <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="Odabrane kategorije za uvoz u odnosu na ukupni broj u katalogu." aria-label="Odabrane kategorije za uvoz u odnosu na ukupni broj u katalogu."></button></th>
                <th class="cdc-data-table__last-sync">Zadnji sync</th>
                <th class="cdc-data-table__next-sync">Sljedeći sync</th>
                <th class="cdc-data-table__status">Status</th>
                <th class="cdc-data-table__actions"></th>
            </tr>
        </thead>
        <tbody>
            <?php if ( empty( $cbc_rows ) ) : ?>
            <tr class="cdc-data-table__empty-row">
                <td colspan="9">
                    <div class="cdc-data-table__empty">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>"
                            alt="Još nema povezanih dobavljača">

                        <div class="cdc-data-table__empty-content">
                            <strong>Još nema povezanih dobavljača</strong>
                            <p>Dodajte svog prvog dobavljača kako bi Connect by CODE. mogao sinkronizirati katalog,
                                cijene i zalihe s Vašom WooCommerce trgovinom.</p>
                            <div class="cdc-data-table__actions">
                                <?php if ( \ConnectByCode\License\License_Service::is_active() && $cbc_repository->slot_open_for() ) : ?>
                                <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span class="dashicons dashicons-plus-alt2"></span>
                                    <span>Dodaj dobavljača</span>
                                </a>
                                <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
                                    class="cdc-btn cdc-btn--ghost">
                                    <span>Pokreni čarobnjak</span>
                                </a>
                                <?php elseif ( ! \ConnectByCode\License\License_Service::is_active() ) : ?>
                                <a href="<?php echo esc_url( \ConnectByCode\License\License_Service::page_url() ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span>Licenca</span>
                                </a>
                                <?php endif; ?>
                            </div>

                            <div class="info-sections">
                                <div class="info-section">
                                    <span class="dashicons dashicons-editor-code"></span>
                                    <p>Poveži XML, mTLS, FTP ili druge izvore</p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-networking"></span>
                                    <p>Mapiraj polja i kategorije na WooCommerce</p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-update" aria-hidden="true"></span>
                                    <p>Sinkroniziraj katalog, cijene i zalihe</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </td>
            </tr>
            <?php endif; ?>

            <?php
            foreach ( $cbc_rows as $cbc_row ) :
				if ( Wizard_Controller::is_wizard_incomplete( $cbc_row ) ) {
					continue;
				}

				$cbc_supplier = $cbc_registry->get( $cbc_row['slug'] );
				$cbc_status     = Wizard_Controller::display_status_view( $cbc_row );
				$cbc_row_status = (string) $cbc_status['key'];
				$cbc_detail_url = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . (int) $cbc_row['id'] );
				$cbc_prod_count = Product_Writer::count_for_supplier( (int) $cbc_row['id'] );
				$cbc_cat_state  = Runner::public_state( $cbc_row, 'catalog' );
				$cbc_last       = Runner::format_when( (string) ( $cbc_cat_state['last_run'] ?? '' ) );
				$cbc_next       = Runner::format_when( (string) ( $cbc_cat_state['next_run'] ?? '' ) );
				$cbc_map_prog   = Plugin_Settings::mapping_progress( $cbc_row );
			?>
            <tr class="is-clickable" data-href="<?php echo esc_url( $cbc_detail_url ); ?>" data-supplier-id="<?php echo esc_attr( (string) $cbc_row['id'] ); ?>" data-status="<?php echo esc_attr( $cbc_row_status ); ?>" data-name="<?php echo esc_attr( (string) $cbc_row['name'] ); ?>">
                <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                <td class="cdc-data-table__name">
                    <a href="<?php echo esc_url( $cbc_detail_url ); ?>" class="cdc-data-table__name-link">
                        <?php if ( $cbc_supplier ) : ?>
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo() ); ?>"
                            alt="<?php echo esc_attr( $cbc_row['name'] ); ?>">
                        <?php endif; ?>
                        <?php echo esc_html( $cbc_row['name'] ); ?>
                    </a>
                </td>
                <td class="cdc-data-table__type">
                    <?php echo esc_html( $cbc_supplier ? $cbc_supplier->connection_type() : '—' ); ?>
                </td>
                <td class="cdc-data-table__products" data-cbc-products><?php echo $cbc_prod_count > 0 ? (int) $cbc_prod_count : '—'; ?></td>
                <td class="cdc-data-table__mapping">
                    <?php if ( $cbc_map_prog['total'] < 1 ) : ?>
                    —
                    <?php else : ?>
                    <div class="cdc-data-table__mapping-progress-container">
                        <div class="cdc-data-table__mapping-progress-wrap">
                            <div class="cdc-data-table__mapping-progress">
                                <div class="cdc-data-table__mapping-progress-bar<?php echo $cbc_map_prog['selected'] < 1 ? ' is-empty' : ''; ?>"
                                    style="width:<?php echo (int) $cbc_map_prog['pct']; ?>%"></div>
                            </div>
                            <span class="cdc-data-table__mapping-progress-percentage"><?php echo esc_html( $cbc_map_prog['label'] ); ?></span>
                        </div>
                    </div>
                    <?php endif; ?>
                </td>
                <td class="cdc-data-table__last-sync" data-cbc-last-sync="catalog"><?php echo esc_html( '' !== $cbc_last ? $cbc_last : '—' ); ?></td>
                <td class="cdc-data-table__next-sync" data-cbc-next-sync><?php echo esc_html( '' !== $cbc_next ? $cbc_next : '—' ); ?></td>
                <td class="cdc-data-table__status <?php echo esc_attr( (string) $cbc_status['class'] ); ?>"
                    data-cbc-row-status
                    <?php echo '' !== $cbc_row['last_error'] ? 'title="' . esc_attr( $cbc_row['last_error'] ) . '"' : ''; ?>>
                    <span><?php echo esc_html( (string) $cbc_status['label'] ); ?></span>
                </td>
                <td class="cdc-data-table__actions">
                    <?php
					$cbc_actions_nested  = false;
					$cbc_actions_on_sync = false;
					include CBC_PATH . 'templates/partial-supplier-actions.php';
					?>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if ( ! empty( $cbc_rows ) ) : ?>
            <tr class="cdc-data-table__filter-empty" hidden>
                <td colspan="9"><?php echo esc_html__( 'Nema dobavljača koji odgovaraju ovom filteru.', 'connect-by-code' ); ?></td>
            </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>