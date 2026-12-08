<?php
/**
 * Tablica dobavljača na ekranu Dobavljači.
 *
 * @var list<array<string, mixed>> $cbc_rows     Supplier_List::rows().
 * @var string                     $cbc_can_add  Why a supplier cannot be added now, or ''.
 * @var string                     $cbc_wizard_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

$cbc_help    = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_run_tip = __( 'Pokreni puni uvoz sada: katalog, zatim cijene i zalihe', 'connect-by-code' );
$cbc_busy    = __( 'Uvoz je u tijeku', 'connect-by-code' );
?>
<div class="cdc-table">
    <table class="cdc-data-table">
        <thead>
            <tr>
                <th class="cdc-data-table__checkbox"><input type="checkbox" data-supplier-check-all aria-label="<?php echo esc_attr__( 'Označi sve', 'connect-by-code' ); ?>"></th>
                <th class="cdc-data-table__name"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__type"><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__products"><?php echo esc_html__( 'Proizvodi', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__mapping"><?php echo esc_html__( 'Upozorenja', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__last-sync"><?php echo esc_html__( 'Cijene i zalihe', 'connect-by-code' ); ?> <?php echo $cbc_help( __( 'Zadnji uspješan ciklus cijena i zaliha i kad kreće sljedeći.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?></th>
                <th class="cdc-data-table__next-sync"><?php echo esc_html__( 'Sadržaj', 'connect-by-code' ); ?> <?php echo $cbc_help( __( 'Zadnji uspješan ciklus sadržaja kataloga (nazivi, opisi, kategorije) i kad kreće sljedeći.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?></th>
                <th class="cdc-data-table__rhythm"><?php echo esc_html__( 'Raspored', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__status"><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></th>
                <th class="cdc-data-table__actions"></th>
            </tr>
        </thead>
        <tbody>
            <?php
			foreach ( $cbc_rows as $cbc_row ) :
				$cbc_cycles = $cbc_row['cycles'];
				$cbc_busy_r = $cbc_row['progress']['running'];
				?>
            <tr class="is-clickable" data-href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>"
                data-supplier-id="<?php echo esc_attr( $cbc_row['id'] ); ?>"
                data-status="<?php echo esc_attr( $cbc_row['status']['key'] ); ?>"
                data-name="<?php echo esc_attr( $cbc_row['label'] ); ?>">
                <td class="cdc-data-table__checkbox"><input type="checkbox" data-supplier-check value="<?php echo esc_attr( $cbc_row['id'] ); ?>" aria-label="<?php echo esc_attr( $cbc_row['label'] ); ?>"></td>
                <td class="cdc-data-table__name">
                    <a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" class="cdc-data-table__name-link">
                        <?php if ( '' !== $cbc_row['logo'] ) : ?>
                        <img src="<?php echo esc_url( $cbc_row['logo'] ); ?>" alt="">
                        <?php endif; ?>
                        <?php echo esc_html( $cbc_row['label'] ); ?>
                    </a>
                </td>
                <td class="cdc-data-table__type"><?php echo esc_html( '' !== $cbc_row['source'] ? $cbc_row['source'] : '—' ); ?></td>
                <td class="cdc-data-table__products"><?php echo esc_html( $cbc_row['products'] > 0 ? number_format_i18n( $cbc_row['products'] ) : '—' ); ?></td>
                <td class="cdc-data-table__mapping"<?php echo $cbc_row['warnings'] ? ' title="' . esc_attr( implode( "\n", $cbc_row['warnings'] ) ) . '"' : ''; ?>>
                    <?php echo esc_html( $cbc_row['warnings'] ? number_format_i18n( count( $cbc_row['warnings'] ) ) : '—' ); ?>
                </td>
                <?php foreach ( array( 'offer' => 'last-sync', 'content' => 'next-sync' ) as $cbc_kind => $cbc_col ) : ?>
                <td class="cdc-data-table__<?php echo esc_attr( $cbc_col ); ?>">
                    <div class="cdc-data-table__<?php echo esc_attr( $cbc_col ); ?>-wrap">
                        <span class="cdc-data-table__<?php echo esc_attr( $cbc_col ); ?>-time"><?php echo esc_html( $cbc_cycles[ $cbc_kind ]['last'] ?? '—' ); ?></span>
                        <?php if ( '' !== ( $cbc_cycles[ $cbc_kind ]['next'] ?? '' ) ) : ?>
                        <span class="cdc-data-table__<?php echo esc_attr( 'last-sync' === $cbc_col ? 'last-sync-ago' : 'next-sync-text' ); ?>"><?php echo esc_html( $cbc_cycles[ $cbc_kind ]['next'] ); ?></span>
                        <?php endif; ?>
                    </div>
                </td>
                <?php endforeach; ?>
                <td class="cdc-data-table__rhythm">
                    <div class="cdc-data-table__rhythm-wrap">
                        <?php if ( $cbc_row['enabled'] ) : ?>
                        <?php /* translators: %s: interval */ ?>
                        <span class="cdc-data-table__rhythm-line"><?php echo esc_html( sprintf( __( 'Cijene %s', 'connect-by-code' ), $cbc_cycles['offer']['every'] ) ); ?></span>
                        <?php /* translators: %s: interval */ ?>
                        <span class="cdc-data-table__rhythm-line"><?php echo esc_html( sprintf( __( 'Sadržaj %s', 'connect-by-code' ), $cbc_cycles['content']['every'] ) ); ?></span>
                        <?php else : ?>
                        <span class="cdc-data-table__rhythm-line"><?php echo esc_html__( 'Isključen', 'connect-by-code' ); ?></span>
                        <?php endif; ?>
                    </div>
                </td>
                <td class="cdc-data-table__status <?php echo esc_attr( $cbc_row['status']['class'] ); ?>"
                    <?php echo '' !== $cbc_row['status']['title'] ? 'title="' . esc_attr( $cbc_row['status']['title'] ) . '"' : ''; ?>>
                    <span><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
                </td>
                <td class="cdc-data-table__actions">
                    <div class="cdc-table-actions">
                        <span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr__( 'Otvori dobavljača', 'connect-by-code' ); ?>">
                            <a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" class="cdc-btn cdc-btn--ghost cdc-table-actions__btn"
                                aria-label="<?php echo esc_attr__( 'Otvori dobavljača', 'connect-by-code' ); ?>">
                                <span class="dashicons dashicons-edit" aria-hidden="true"></span>
                            </a>
                        </span>
                        <?php if ( ! empty( $cbc_cycles ) ) : ?>
                        <span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr( $cbc_busy_r ? $cbc_busy : $cbc_run_tip ); ?>">
                            <button type="button" class="cdc-btn cdc-btn--ghost cdc-table-actions__btn<?php echo $cbc_busy_r ? ' is-running' : ''; ?>"
                                data-cbc-run="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-cbc-run-kind="full"
                                aria-label="<?php echo esc_attr( $cbc_run_tip ); ?>" <?php disabled( $cbc_busy_r ); ?>>
                                <span class="dashicons dashicons-update" aria-hidden="true"></span>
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
                            alt="">

                        <div class="cdc-data-table__empty-content">
                            <strong><?php echo esc_html__( 'Još nema povezanih dobavljača', 'connect-by-code' ); ?></strong>
                            <p><?php echo esc_html__( 'Dodaj prvog dobavljača i Connect by CODE. će u tvojoj trgovini održavati njegov katalog, cijene i zalihe.', 'connect-by-code' ); ?></p>
                            <div class="cdc-data-table__actions">
                                <?php if ( '' === $cbc_can_add ) : ?>
                                <a href="<?php echo esc_url( $cbc_wizard_url ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span class="dashicons dashicons-plus-alt2"></span>
                                    <span><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></span>
                                </a>
                                <?php else : ?>
                                <a href="<?php echo esc_url( License::page_url() ); ?>"
                                    class="cdc-btn cdc-btn--primary">
                                    <span><?php echo esc_html__( 'Licenca', 'connect-by-code' ); ?></span>
                                </a>
                                <?php endif; ?>
                            </div>

                            <div class="info-sections">
                                <div class="info-section">
                                    <span class="dashicons dashicons-editor-code"></span>
                                    <p><?php echo esc_html__( 'Poveži XML, CSV ili JSON feed dobavljača', 'connect-by-code' ); ?></p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-networking"></span>
                                    <p><?php echo esc_html__( 'Poveži polja i kategorije s WooCommerceom', 'connect-by-code' ); ?></p>
                                </div>
                                <div class="info-section">
                                    <span class="dashicons dashicons-update" aria-hidden="true"></span>
                                    <p><?php echo esc_html__( 'Katalog, cijene i zalihe osvježavaju se po rasporedu', 'connect-by-code' ); ?></p>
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
