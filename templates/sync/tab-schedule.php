<?php
/**
 * Tab Raspored — intervali i ručno pokretanje po dobavljaču.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;
?>
<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" id="cbc-sync-schedules-form"
    class="cdc-page-sync__jobs">
    <input type="hidden" name="action" value="cbc_save_sync_schedules">
    <?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>

    <div class="cdc-tab-head">
        <span class="dashicons dashicons-update cdc-tab-head__icon" aria-hidden="true"></span>
        <div>
            <h2><?php echo esc_html__( 'Dobavljači', 'connect-by-code' ); ?></h2>
            <p><?php echo esc_html__( 'Interval i ručno pokretanje po feedu. Kvota preuzimanja ostaje u kodu (ALSO, MSAN, Microline).', 'connect-by-code' ); ?>
            </p>
        </div>
    </div>

    <div class="cdc-table">
        <table class="cdc-data-table cdc-sync-table">
            <thead>
                <tr>
                    <th class="cdc-data-table__name"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
                    <th><?php echo esc_html__( 'Katalog', 'connect-by-code' ); ?></th>
                    <th><?php echo esc_html__( 'Cijene i zaliha', 'connect-by-code' ); ?></th>
                    <th><?php echo esc_html__( 'Zadnji / sljedeći', 'connect-by-code' ); ?></th>
                    <th><?php echo esc_html__( 'Spremnost', 'connect-by-code' ); ?></th>
                    <th class="cdc-data-table__actions"><?php echo esc_html__( 'Pokreni uvoz', 'connect-by-code' ); ?>
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php if ( array() === $cbc_rows ) : ?>
                <tr class="cdc-data-table__empty-row">
                    <td colspan="6">
                        <div class="cdc-data-table__empty">
                            <strong><?php echo esc_html__( 'Još nema dobavljača', 'connect-by-code' ); ?></strong>
                            <p><?php echo esc_html__( 'Dodajte dobavljača pa ovdje podesite raspored i pokrenite uvoz.', 'connect-by-code' ); ?>
                            </p>
                            <?php if ( $cbc_repository->slot_open_for() ) : ?>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-add-supplier' ) ); ?>"
                                class="cdc-btn cdc-btn--primary">
                                <?php echo esc_html__( 'Novi dobavljač', 'connect-by-code' ); ?>
                            </a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php else : ?>
                <?php foreach ( $cbc_rows as $cbc_row ) : ?>
                <?php
								$cbc_id       = (int) ( $cbc_row['id'] ?? 0 );
								$cbc_slug     = sanitize_key( (string) ( $cbc_row['slug'] ?? '' ) );
								$cbc_supplier = $cbc_registry->get( $cbc_slug );
								$cbc_name     = (string) ( $cbc_row['name'] ?? ( $cbc_supplier ? $cbc_supplier->label() : $cbc_slug ) );
								$cbc_settings = Plugin_Settings::supplier_settings( is_array( $cbc_row['settings'] ?? null ) ? $cbc_row['settings'] : array() );
								$cbc_cat_key  = Wizard_Controller::sanitize_sync_interval( (string) ( $cbc_settings['sync_catalog'] ?? '1d' ), 'catalog' );
								$cbc_price_key = Wizard_Controller::sanitize_sync_interval( (string) ( $cbc_settings['sync_prices'] ?? '2h' ), 'prices' );
								$cbc_ready    = Wizard_Controller::sync_readiness( $cbc_row );
								$cbc_cat_st   = Runner::public_state( $cbc_row, 'catalog' );
								$cbc_price_st = Runner::public_state( $cbc_row, 'prices' );
								$cbc_cat_last = Runner::format_when( (string) $cbc_cat_st['last_run'] );
								$cbc_cat_next = Runner::format_when( (string) $cbc_cat_st['next_run'] );
								$cbc_pr_last  = Runner::format_when( (string) $cbc_price_st['last_run'] );
								$cbc_pr_next  = Runner::format_when( (string) $cbc_price_st['next_run'] );
								$cbc_logo      = $cbc_supplier ? CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo() : '';
								$cbc_edit      = admin_url( 'admin.php?page=connect-by-code-supplier&id=' . $cbc_id );
								$cbc_highlight = $cbc_ran_id === $cbc_id ? ' is-ran' : '';
								$cbc_dash      = '—';
								$cbc_cat_count = (int) $cbc_ready['selected'];
								if ( 1 === $cbc_cat_count ) {
									$cbc_cat_ready = __( '1 kategorija', 'connect-by-code' );
								} elseif ( $cbc_cat_count > 1 ) {
									$cbc_cat_ready = sprintf(
										/* translators: %d: selected categories */
										__( '%d kategorije', 'connect-by-code' ),
										$cbc_cat_count
									);
								} else {
									$cbc_cat_ready = __( 'Nema odabranih kategorija', 'connect-by-code' );
								}
								?>
                <tr class="cdc-sync-table__row<?php echo esc_attr( $cbc_highlight ); ?>"
                    data-supplier-id="<?php echo esc_attr( (string) $cbc_id ); ?>">
                    <td class="cdc-data-table__name">
                        <div class="cdc-sync-table__who">
                            <?php if ( '' !== $cbc_logo ) : ?>
                            <img src="<?php echo esc_url( $cbc_logo ); ?>" alt="" width="28" height="28">
                            <?php endif; ?>
                            <div>
                                <a href="<?php echo esc_url( $cbc_edit ); ?>"><?php echo esc_html( $cbc_name ); ?></a>
                                <?php if ( $cbc_ready['paused'] ) : ?>
                                <span
                                    class="cdc-sync-table__paused"><?php echo esc_html__( 'Pauziran', 'connect-by-code' ); ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div class="cdc-dropdown">
                            <input type="hidden"
                                name="cbc_interval[<?php echo esc_attr( (string) $cbc_id ); ?>][catalog]"
                                value="<?php echo esc_attr( $cbc_cat_key ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_cat_intervals[ $cbc_cat_key ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_cat_intervals as $cbc_int_key => $cbc_int_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_cat_key === $cbc_int_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_int_key ); ?>"
                                    aria-selected="<?php echo $cbc_cat_key === $cbc_int_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_int_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </td>
                    <td>
                        <div class="cdc-dropdown">
                            <input type="hidden"
                                name="cbc_interval[<?php echo esc_attr( (string) $cbc_id ); ?>][prices]"
                                value="<?php echo esc_attr( $cbc_price_key ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_price_intervals[ $cbc_price_key ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_price_intervals as $cbc_int_key => $cbc_int_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_price_key === $cbc_int_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_int_key ); ?>"
                                    aria-selected="<?php echo $cbc_price_key === $cbc_int_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_int_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </td>
                    <td class="cdc-sync-table__when">
                        <div>
                            <span class="dashicons dashicons-category" tabindex="0"
                                data-tooltip="<?php echo esc_attr__( 'Katalog', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr__( 'Katalog', 'connect-by-code' ); ?>"></span>
                            <strong tabindex="0" data-cbc-last-sync="catalog"
                                data-tooltip="<?php echo esc_attr__( 'Zadnji uvoz', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr( sprintf( /* translators: %s: last run time */ __( 'Zadnji uvoz: %s', 'connect-by-code' ), '' !== $cbc_cat_last ? $cbc_cat_last : $cbc_never ) ); ?>">
                                <?php echo esc_html( '' !== $cbc_cat_last ? $cbc_cat_last : $cbc_dash ); ?>
                            </strong>
                            <span class="cdc-sync-table__when-sep" aria-hidden="true">→</span>
                            <small tabindex="0"
                                data-tooltip="<?php echo esc_attr__( 'Sljedeći uvoz', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr( sprintf( /* translators: %s: next run time */ __( 'Sljedeći uvoz: %s', 'connect-by-code' ), '' !== $cbc_cat_next ? $cbc_cat_next : $cbc_unscheduled ) ); ?>">
                                <?php echo esc_html( '' !== $cbc_cat_next ? $cbc_cat_next : $cbc_dash ); ?>
                            </small>
                        </div>
                        <div>
                            <span class="dashicons dashicons-tag" tabindex="0"
                                data-tooltip="<?php echo esc_attr__( 'Cijene i zaliha', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr__( 'Cijene i zaliha', 'connect-by-code' ); ?>"></span>
                            <strong tabindex="0" data-cbc-last-sync="prices"
                                data-tooltip="<?php echo esc_attr__( 'Zadnji uvoz', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr( sprintf( /* translators: %s: last run time */ __( 'Zadnji uvoz: %s', 'connect-by-code' ), '' !== $cbc_pr_last ? $cbc_pr_last : $cbc_never ) ); ?>">
                                <?php echo esc_html( '' !== $cbc_pr_last ? $cbc_pr_last : $cbc_dash ); ?>
                            </strong>
                            <span class="cdc-sync-table__when-sep" aria-hidden="true">→</span>
                            <small tabindex="0"
                                data-tooltip="<?php echo esc_attr__( 'Sljedeći uvoz', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr( sprintf( /* translators: %s: next run time */ __( 'Sljedeći uvoz: %s', 'connect-by-code' ), '' !== $cbc_pr_next ? $cbc_pr_next : $cbc_unscheduled ) ); ?>">
                                <?php echo esc_html( '' !== $cbc_pr_next ? $cbc_pr_next : $cbc_dash ); ?>
                            </small>
                        </div>
                    </td>
                    <td>
                        <ul class="cdc-sync-table__ready">
                            <li class="<?php echo $cbc_ready['connected'] ? 'is-ok' : 'is-missing'; ?>">
                                <span
                                    class="dashicons dashicons-<?php echo $cbc_ready['connected'] ? 'yes' : 'warning'; ?>"
                                    tabindex="0"
                                    data-tooltip="<?php echo esc_attr( $cbc_ready['connected'] ? __( 'Veza u redu', 'connect-by-code' ) : __( 'Veza nije spremna', 'connect-by-code' ) ); ?>"
                                    aria-label="<?php echo esc_attr( $cbc_ready['connected'] ? __( 'Veza u redu', 'connect-by-code' ) : __( 'Veza nije spremna', 'connect-by-code' ) ); ?>"></span>
                            </li>
                            <li class="<?php echo $cbc_cat_count > 0 ? 'is-ok' : 'is-missing'; ?>">
                                <span class="dashicons dashicons-<?php echo $cbc_cat_count > 0 ? 'yes' : 'warning'; ?>"
                                    tabindex="0" data-tooltip="<?php echo esc_attr( $cbc_cat_ready ); ?>"
                                    aria-label="<?php echo esc_attr( $cbc_cat_ready ); ?>"></span>
                            </li>
                            <li class="<?php echo $cbc_ready['mapped'] ? 'is-ok' : 'is-missing'; ?>">
                                <span
                                    class="dashicons dashicons-<?php echo $cbc_ready['mapped'] ? 'yes' : 'warning'; ?>"
                                    tabindex="0"
                                    data-tooltip="<?php echo esc_attr( $cbc_ready['mapped'] ? __( 'Cijena mapirana', 'connect-by-code' ) : __( 'Cijena nije mapirana', 'connect-by-code' ) ); ?>"
                                    aria-label="<?php echo esc_attr( $cbc_ready['mapped'] ? __( 'Cijena mapirana', 'connect-by-code' ) : __( 'Cijena nije mapirana', 'connect-by-code' ) ); ?>"></span>
                            </li>
                        </ul>
                    </td>
                    <td class="cdc-data-table__actions">
                        <?php
						$cbc_actions_nested  = true;
						$cbc_actions_on_sync = true;
						include CBC_PATH . 'templates/partial-supplier-actions.php';
						?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ( array() !== $cbc_rows ) : ?>
    <div class="cdc-settings__actions">
        <button type="submit" class="cdc-btn cdc-btn--primary">
            <?php echo esc_html__( 'Spremi raspored', 'connect-by-code' ); ?>
        </button>
    </div>
    <?php endif; ?>
</form>
<?php
if ( array() !== $cbc_rows ) :
	foreach ( $cbc_rows as $cbc_row ) {
		include CBC_PATH . 'templates/partial-supplier-delete-form.php';
	}
endif;
?>