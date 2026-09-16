<?php
/**
 * Tablica spremljenih dobavljača — dijele je Pregled i Dobavljači.
 *
 * Kolone za proizvode, mapiranja i sinkronizaciju ostaju prazne dok
 * sinkronizacija ne postoji.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

use ConnectByCode\Suppliers\Supplier_Repository;

defined( 'ABSPATH' ) || exit;

$cbc_rows = $cbc_repository->all();

$cbc_statuses = array(
	Supplier_Repository::STATUS_CONNECTED => array( 'is-active', 'Aktivan' ),
	Supplier_Repository::STATUS_ERROR     => array( 'is-error', 'Greška' ),
	Supplier_Repository::STATUS_INACTIVE  => array( 'is-inactive', 'Neaktivan' ),
);
?>
<div class="cdc-table">
    <table class="cdc-data-table">
        <thead>
            <tr>
                <th class="cdc-data-table__checkbox"><input type="checkbox"></th>
                <th class="cdc-data-table__name">Dobavljač</th>
                <th class="cdc-data-table__type">Tip povezivanja</th>
                <th class="cdc-data-table__products">Proizvodi</th>
                <th class="cdc-data-table__mapping">Mapiranje <span class="dashicons dashicons-editor-help"></span></th>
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
                                <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span class="dashicons dashicons-plus-alt2"></span>
                                    <span>Dodaj dobavljača</span>
                                </a>
                                <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
                                    class="cdc-btn cdc-btn--ghost">
                                    <span>Pokreni čarobnjak</span>
                                </a>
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
				$cbc_supplier = $cbc_registry->get( $cbc_row['slug'] );
				$cbc_status   = $cbc_statuses[ $cbc_row['status'] ] ?? $cbc_statuses[ Supplier_Repository::STATUS_INACTIVE ];
				$cbc_tested     = $cbc_row['last_tested_at'] ? mysql2date( 'j.n.Y. H:i', (string) $cbc_row['last_tested_at'] ) : '';
				$cbc_detail_url = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . (int) $cbc_row['id'] );
			?>
            <tr data-supplier-id="<?php echo esc_attr( (string) $cbc_row['id'] ); ?>">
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
                <td class="cdc-data-table__products">—</td>
                <td class="cdc-data-table__mapping">—</td>
                <td class="cdc-data-table__last-sync">—</td>
                <td class="cdc-data-table__next-sync">—</td>
                <td class="cdc-data-table__status <?php echo esc_attr( $cbc_status[0] ); ?>"
                    <?php echo '' !== $cbc_row['last_error'] ? 'title="' . esc_attr( $cbc_row['last_error'] ) . '"' : ''; ?>>
                    <span><?php echo esc_html( $cbc_status[1] ); ?></span>
                    <?php if ( '' !== $cbc_tested ) : ?>
                    <small class="cdc-data-table__status-tested">Provjereno
                        <?php echo esc_html( $cbc_tested ); ?></small>
                    <?php endif; ?>
                </td>
                <td class="cdc-data-table__actions">
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier&cbc_supplier=' . $cbc_row['slug'] ) ); ?>"
                        class="cdc-btn cdc-btn--ghost" aria-label="Uredi">
                        <span class="dashicons dashicons-edit"></span>
                    </a>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>