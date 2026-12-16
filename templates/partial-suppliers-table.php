<?php
/**
 * Tablica spremljenih dobavljača — dijele je Pregled i Dobavljači.
 *
 * @var list<array<string, mixed>> $cbc_rows Imports::rows().
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Imports;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\Import\Import;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

$cbc_can_import = License::is_active();
$cbc_full       = Imports::buttons()[ Import::FULL ];
?>
<div class="cdc-table">
    <table class="cdc-data-table">
        <thead>
            <tr>
                <th class="cdc-data-table__checkbox"><input type="checkbox" data-supplier-check-all aria-label="<?php echo esc_attr__( 'Označi sve', 'connect-by-code' ); ?>"></th>
                <th class="cdc-data-table__name">Dobavljač</th>
                <th class="cdc-data-table__type">Tip povezivanja</th>
                <th class="cdc-data-table__products">Proizvodi</th>
                <th class="cdc-data-table__mapping">Mapiranje <button type="button" class="help dashicons dashicons-editor-help" data-tooltip="Odabrane kategorije za uvoz u odnosu na ukupni broj u katalogu." aria-label="Odabrane kategorije za uvoz u odnosu na ukupni broj u katalogu."></button></th>
                <th class="cdc-data-table__last-sync">Zadnji uvoz</th>
                <th class="cdc-data-table__next-sync">Zadnje ažuriranje</th>
                <th class="cdc-data-table__rhythm">Raspored</th>
                <th class="cdc-data-table__status">Status</th>
                <th class="cdc-data-table__actions"></th>
            </tr>
        </thead>
        <tbody>
            <?php
			foreach ( $cbc_rows as $cbc_row ) :
				$cbc_row_busy = is_array( $cbc_row['import'] ) && $cbc_row['import']['busy'];
				$cbc_row_tip  = $cbc_row_busy ? Imports::running_tip( (string) $cbc_row['import']['label'] ) : $cbc_full['tip'];
				?>
            <tr class="is-clickable" data-href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>"
                data-supplier-id="<?php echo esc_attr( $cbc_row['id'] ); ?>"
                data-status="<?php echo esc_attr( $cbc_row['status']['key'] ); ?>"
                data-name="<?php echo esc_attr( $cbc_row['label'] ); ?>">
                <td class="cdc-data-table__checkbox"><input type="checkbox" data-supplier-check value="<?php echo esc_attr( $cbc_row['id'] ); ?>" aria-label="<?php echo esc_attr( $cbc_row['label'] ); ?>"></td>
                <td class="cdc-data-table__name">
                    <a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" class="cdc-data-table__name-link">
                        <?php if ( '' !== $cbc_row['logo'] ) : ?>
                        <img src="<?php echo esc_url( Sources::logo_url( (string) $cbc_row['logo'] ) ); ?>"
                            alt="<?php echo esc_attr( $cbc_row['label'] ); ?>">
                        <?php endif; ?>
                        <?php echo esc_html( $cbc_row['label'] ); ?>
                    </a>
                </td>
                <td class="cdc-data-table__type"><?php echo esc_html( '' !== $cbc_row['connection'] ? $cbc_row['connection'] : '—' ); ?></td>
                <td class="cdc-data-table__products" data-cbc-row-products><?php echo esc_html( $cbc_row['products'] > 0 ? number_format_i18n( $cbc_row['products'] ) : '—' ); ?></td>
                <td class="cdc-data-table__mapping">
                    <?php if ( '—' === $cbc_row['mapping']['label'] ) : ?>
                    —
                    <?php else : ?>
                    <div class="cdc-data-table__mapping-progress-container">
                        <div class="cdc-data-table__mapping-progress-wrap">
                            <div class="cdc-data-table__mapping-progress">
                                <div class="cdc-data-table__mapping-progress-bar<?php echo $cbc_row['mapping']['selected'] < 1 ? ' is-empty' : ''; ?>"
                                    style="width:<?php echo esc_attr( (string) $cbc_row['mapping']['pct'] ); ?>%"></div>
                            </div>
                            <span class="cdc-data-table__mapping-progress-percentage"><?php echo esc_html( $cbc_row['mapping']['label'] ); ?></span>
                        </div>
                    </div>
                    <?php endif; ?>
                </td>
                <td class="cdc-data-table__last-sync" data-cbc-row-imported>
                    <div class="cdc-data-table__last-sync-wrap">
                        <span class="cdc-data-table__last-sync-time"><?php echo esc_html( $cbc_row['imported_lines'][0] ); ?></span>
                        <span class="cdc-data-table__last-sync-ago"<?php echo '' === $cbc_row['imported_lines'][1] ? ' hidden' : ''; ?>><?php echo esc_html( $cbc_row['imported_lines'][1] ); ?></span>
                    </div>
                </td>
                <td class="cdc-data-table__next-sync" data-cbc-row-updated>
                    <div class="cdc-data-table__next-sync-wrap">
                        <span class="cdc-data-table__next-sync-time"><?php echo esc_html( $cbc_row['updated_lines'][0] ); ?></span>
                        <span class="cdc-data-table__next-sync-text"<?php echo '' === $cbc_row['updated_lines'][1] ? ' hidden' : ''; ?>><?php echo esc_html( $cbc_row['updated_lines'][1] ); ?></span>
                    </div>
                </td>
                <td class="cdc-data-table__rhythm" data-cbc-row-rhythm>
                    <div class="cdc-data-table__rhythm-wrap">
                        <span class="cdc-data-table__rhythm-line"><?php echo esc_html( $cbc_row['rhythm_lines'][0] ); ?></span>
                        <span class="cdc-data-table__rhythm-line"><?php echo esc_html( $cbc_row['rhythm_lines'][1] ); ?></span>
                    </div>
                </td>
                <td class="cdc-data-table__status <?php echo esc_attr( $cbc_row['status']['class'] ); ?>" data-cbc-row-status
                    <?php echo '' !== $cbc_row['status']['title'] ? 'title="' . esc_attr( $cbc_row['status']['title'] ) . '"' : ''; ?>>
                    <span><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
                </td>
                <td class="cdc-data-table__actions">
                    <div class="cdc-table-actions">
                        <span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr__( 'Uredi odabir', 'connect-by-code' ); ?>">
                            <a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" class="cdc-btn cdc-btn--ghost cdc-table-actions__btn"
                                aria-label="<?php echo esc_attr__( 'Uredi odabir', 'connect-by-code' ); ?>">
                                <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                            </a>
                        </span>
                        <?php if ( $cbc_can_import && '' === $cbc_row['paused'] ) : ?>
                        <span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr( $cbc_row_tip ); ?>" data-cbc-import-tip>
                            <button type="button" class="cdc-btn cdc-btn--ghost cdc-table-actions__btn<?php echo $cbc_row_busy ? ' is-running' : ''; ?>"
                                data-cbc-import-start="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-cbc-import-kind="<?php echo esc_attr( Import::FULL ); ?>"
                                data-cbc-import-label="<?php echo esc_attr( $cbc_full['label'] ); ?>" data-cbc-import-hint="<?php echo esc_attr( $cbc_full['tip'] ); ?>"
                                aria-label="<?php echo esc_attr( $cbc_full['label'] ); ?>" <?php disabled( $cbc_row_busy ); ?>>
                                <span class="dashicons dashicons-<?php echo esc_attr( $cbc_full['icon'] ); ?>" aria-hidden="true"></span>
                            </button>
                        </span>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if ( array() !== $cbc_rows ) : ?>
            <tr class="cdc-data-table__filter-empty" hidden>
                <td colspan="10"><?php echo esc_html__( 'Nema dobavljača koji odgovaraju ovom filteru.', 'connect-by-code' ); ?></td>
            </tr>
            <?php else : ?>
            <tr class="cdc-data-table__empty-row">
                <td colspan="10">
                    <div class="cdc-data-table__empty">
                        <img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>"
                            alt="Još nema povezanih dobavljača">

                        <div class="cdc-data-table__empty-content">
                            <strong>Još nema povezanih dobavljača</strong>
                            <p>Dodajte svog prvog dobavljača kako bi Connect by CODE. mogao sinkronizirati katalog,
                                cijene i zalihe s Vašom WooCommerce trgovinom.</p>
                            <div class="cdc-data-table__actions">
                                <?php if ( License::is_active() ) : ?>
                                <a href="<?php echo esc_url( Wizard::url() ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span class="dashicons dashicons-plus-alt2"></span>
                                    <span>Dodaj dobavljača</span>
                                </a>
                                <?php else : ?>
                                <a href="<?php echo esc_url( License::page_url() ); ?>"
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
        </tbody>
    </table>
</div>
