<?php
/**
 * Pravila uvoza — cijene, matching i početni raspored za nove dobavljače.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;
?>
<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" class="cdc-plugin-settings__policy">
    <input type="hidden" name="action" value="cbc_save_plugin_settings">
    <input type="hidden" name="cbc_settings_tab" value="<?php echo esc_attr( Plugin_Settings::TAB_SYNC ); ?>">
    <?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
    <input type="hidden" name="cbc_skip_no_image" value="0">
    <input type="hidden" name="cbc_skip_no_stock" value="0">
    <input type="hidden" name="cbc_create_new" value="0">

    <div class="cdc-plugin-settings__split">
        <div class="cdc-wizard-card">
            <div class="cdc-wizard-card__head">
                <span class="dashicons dashicons-cart"></span>
                <div class="cdc-wizard-card__title">
                    <strong><?php echo esc_html__( 'Sinkronizacija u WooCommerce', 'connect-by-code' ); ?></strong>
                    <p><?php echo esc_html( \ConnectByCode\License\License_Service::allows_offer_rule()
						? __( 'Jedna politika za sve dobavljače. Pobjednik po EAN-u piše proizvod.', 'connect-by-code' )
						: __( 'Jedna politika za sve dobavljače.', 'connect-by-code' ) ); ?>
                    </p>
                </div>
            </div>
            <div class="cdc-wizard-card__body cdc-wizard-card__body--split">
                <div class="cdc-wizard-card__group">
                    <h3 class="cdc-wizard-card__group-title">
                        <?php echo esc_html__( 'Novi proizvodi', 'connect-by-code' ); ?></h3>
                    <div class="cdc-wizard-card__body-item">
                        <span
                            class="cdc-wizard-card__body-item-label"><?php echo esc_html__( 'Preskoči bez slike', 'connect-by-code' ); ?></span>
                        <label class="cdc-toggle">
                            <input type="checkbox" name="cbc_skip_no_image" value="1"
                                <?php echo $cbc_skip_no_image ? ' checked' : ''; ?>>
                            <span></span>
                        </label>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <span
                            class="cdc-wizard-card__body-item-label"><?php echo esc_html__( 'Preskoči bez zalihe', 'connect-by-code' ); ?></span>
                        <label class="cdc-toggle">
                            <input type="checkbox" name="cbc_skip_no_stock" value="1"
                                <?php echo $cbc_skip_no_stock ? ' checked' : ''; ?>>
                            <span></span>
                        </label>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <span
                            class="cdc-wizard-card__body-item-label"><?php echo esc_html__( 'Stvaraj nove proizvode', 'connect-by-code' ); ?></span>
                        <label class="cdc-toggle">
                            <input type="checkbox" name="cbc_create_new" value="1"
                                <?php echo $cbc_create_new ? ' checked' : ''; ?>>
                            <span></span>
                        </label>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label"
                            for="cbc_product_status"><?php echo esc_html__( 'Status novih', 'connect-by-code' ); ?></label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_product_status" name="cbc_product_status"
                                value="<?php echo esc_attr( $cbc_product_status ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_status_labels[ $cbc_product_status ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_status_labels as $cbc_st_key => $cbc_st_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_product_status === $cbc_st_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_st_key ); ?>"
                                    aria-selected="<?php echo $cbc_product_status === $cbc_st_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_st_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="cdc-wizard-card__group">
                    <h3 class="cdc-wizard-card__group-title">
                        <?php echo esc_html__( 'Postojeći proizvodi', 'connect-by-code' ); ?></h3>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label"
                            for="cbc_out_of_stock_action"><?php echo esc_html__( 'Kad nisu na stanju', 'connect-by-code' ); ?></label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_out_of_stock_action" name="cbc_out_of_stock_action"
                                value="<?php echo esc_attr( $cbc_oos_action ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_missing_labels[ $cbc_oos_action ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_missing_labels as $cbc_oos_key => $cbc_oos_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_oos_action === $cbc_oos_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_oos_key ); ?>"
                                    aria-selected="<?php echo $cbc_oos_action === $cbc_oos_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_oos_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label"
                            for="cbc_missing_action"><?php echo esc_html__( 'Kad nestanu iz kataloga', 'connect-by-code' ); ?></label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_missing_action" name="cbc_missing_action"
                                value="<?php echo esc_attr( $cbc_missing_action ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_missing_labels[ $cbc_missing_action ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_missing_labels as $cbc_miss_key => $cbc_miss_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_missing_action === $cbc_miss_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_miss_key ); ?>"
                                    aria-selected="<?php echo $cbc_missing_action === $cbc_miss_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_miss_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label"
                            for="cbc_removed_category_action"><?php echo esc_html__( 'Kad maknemo kategoriju', 'connect-by-code' ); ?></label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_removed_category_action" name="cbc_removed_category_action"
                                value="<?php echo esc_attr( $cbc_removed_action ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_removed_labels[ $cbc_removed_action ] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_removed_labels as $cbc_removed_key => $cbc_removed_label ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_removed_action === $cbc_removed_key ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_removed_key ); ?>"
                                    aria-selected="<?php echo $cbc_removed_action === $cbc_removed_key ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_removed_label ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="cdc-wizard-card__group cdc-wizard-card__group--full">
                    <h3 class="cdc-wizard-card__group-title"><?php echo esc_html__( 'Pobjednik', 'connect-by-code' ); ?>
                    </h3>
                    <?php if ( \ConnectByCode\License\License_Service::allows_offer_rule() ) : ?>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_match_strategy">
                            <?php echo esc_html__( 'Koji dobavljač pobjeđuje', 'connect-by-code' ); ?>
                            <button type="button" class="help dashicons dashicons-editor-help"
                                data-tooltip="<?php echo esc_attr__( 'Pobjednik je dobavljač s najnižom nabavnom cijenom koji ima zalihu (ili najvećom nabavnom / zalihom, ovisno o odabiru). Bez EAN-a proizvodi ostaju odvojeni po dobavljaču.', 'connect-by-code' ); ?>"
                                aria-label="<?php echo esc_attr__( 'Pobjednik je dobavljač s najnižom nabavnom cijenom koji ima zalihu (ili najvećom nabavnom / zalihom, ovisno o odabiru). Bez EAN-a proizvodi ostaju odvojeni po dobavljaču.', 'connect-by-code' ); ?>"></button>
                        </label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_match_strategy" name="cbc_match_strategy"
                                value="<?php echo esc_attr( $cbc_match ); ?>">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span
                                    class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_match_lbl[ $cbc_match ] ?? $cbc_match_lbl['cheapest_in_stock'] ); ?></span>
                                <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <?php foreach ( $cbc_match_lbl as $cbc_mk => $cbc_ml ) : ?>
                                <li class="cdc-dropdown__option<?php echo $cbc_match === $cbc_mk ? ' is-selected' : ''; ?>"
                                    role="option" data-value="<?php echo esc_attr( $cbc_mk ); ?>"
                                    aria-selected="<?php echo $cbc_match === $cbc_mk ? 'true' : 'false'; ?>">
                                    <?php echo esc_html( $cbc_ml ); ?>
                                </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                    <?php else : ?>
                    <div class="cdc-wizard-card__body-item">
                        <p class="cdc-wizard-card__body-item-label"><?php echo esc_html__( 'Koji dobavljač pobjeđuje', 'connect-by-code' ); ?></p>
                        <p class="cdc-settings__hint"><?php echo esc_html__( 'Odabir pobjednika je u Pro i Business planu.', 'connect-by-code' ); ?></p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="cdc-wizard-card" id="cbc-prices-card">
            <div class="cdc-wizard-card__head">
                <span class="dashicons dashicons-chart-line"></span>
                <div class="cdc-wizard-card__title">
                    <strong><?php echo esc_html__( 'Cijene', 'connect-by-code' ); ?></strong>
                    <p><?php echo esc_html__( 'Marža, PDV i zaokruživanje koje svi dobavljači koriste dok im ne upišete drugačija pravila ili maržu na kategoriji.', 'connect-by-code' ); ?>
                    </p>
                </div>
            </div>
            <div class="cdc-wizard-card__body">
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label" for="cbc_margin">
                        <?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?>
                        <button type="button" class="help dashicons dashicons-editor-help"
                            data-tooltip="<?php echo esc_attr__( 'Postotak koji se dodaje na nabavnu cijenu. Dobavljači i kategorije mogu ovo pregaziti. Prazna marža na kategoriji koristi zadanu dobavljača ili ovu; 0% na kategoriji isključuje maržu.', 'connect-by-code' ); ?>"
                            aria-label="<?php echo esc_attr__( 'Postotak koji se dodaje na nabavnu cijenu. Dobavljači i kategorije mogu ovo pregaziti.', 'connect-by-code' ); ?>"></button>
                    </label>
                    <div class="cdc-suffix-input">
                        <input type="number" id="cbc_margin" name="cbc_margin"
                            class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="0"
                            value="<?php echo esc_attr( $cbc_margin ); ?>">
                        <span class="suffix">%</span>
                    </div>
                </div>
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label"
                        for="cbc_min_profit"><?php echo esc_html__( 'Min. zarada po proizvodu', 'connect-by-code' ); ?></label>
                    <div class="cdc-suffix-input">
                        <input type="number" id="cbc_min_profit" name="cbc_min_profit"
                            class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="0"
                            value="<?php echo esc_attr( $cbc_min_profit ); ?>">
                        <span class="suffix">€</span>
                    </div>
                </div>
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label"
                        for="cbc_vat_rate"><?php echo esc_html__( 'PDV', 'connect-by-code' ); ?></label>
                    <div class="cdc-suffix-input">
                        <input type="number" id="cbc_vat_rate" name="cbc_vat_rate"
                            class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="0"
                            value="<?php echo esc_attr( $cbc_vat ); ?>">
                        <span class="suffix">%</span>
                    </div>
                </div>
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label"
                        for="cbc_rounding"><?php echo esc_html__( 'Zaokruživanje cijena', 'connect-by-code' ); ?></label>
                    <div class="cdc-dropdown">
                        <input type="hidden" id="cbc_rounding" name="cbc_rounding"
                            value="<?php echo esc_attr( $cbc_rounding ); ?>">
                        <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                            aria-expanded="false">
                            <span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_round_label ); ?></span>
                            <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        </button>
                        <ul class="cdc-dropdown__menu" role="listbox">
                            <?php foreach ( $cbc_round_labels as $cbc_round_key => $cbc_round_text ) : ?>
                            <li class="cdc-dropdown__option<?php echo $cbc_rounding === $cbc_round_key ? ' is-selected' : ''; ?>"
                                role="option" data-value="<?php echo esc_attr( $cbc_round_key ); ?>"
                                aria-selected="<?php echo $cbc_rounding === $cbc_round_key ? 'true' : 'false'; ?>">
                                <?php echo esc_html( $cbc_round_text ); ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="cdc-wizard-card">
            <div class="cdc-wizard-card__head">
                <span class="dashicons dashicons-update"></span>
                <div class="cdc-wizard-card__title">
                    <strong><?php echo esc_html__( 'Početni raspored za nove', 'connect-by-code' ); ?></strong>
                    <p><?php echo esc_html__( 'Novi dobavljač dobije ove intervale; svaki se mijenja na stranici Sinkronizacija.', 'connect-by-code' ); ?>
                    </p>
                </div>
            </div>
            <div class="cdc-wizard-card__body">
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label"
                        for="cbc_sync_catalog"><?php echo esc_html__( 'Katalog', 'connect-by-code' ); ?></label>
                    <div class="cdc-dropdown">
                        <input type="hidden" id="cbc_sync_catalog" name="cbc_sync_catalog"
                            value="<?php echo esc_attr( $cbc_sync_catalog ); ?>">
                        <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                            aria-expanded="false">
                            <span
                                class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_cat_intervals[ $cbc_sync_catalog ] ); ?></span>
                            <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        </button>
                        <ul class="cdc-dropdown__menu" role="listbox">
                            <?php foreach ( $cbc_cat_intervals as $cbc_int_key => $cbc_int_label ) : ?>
                            <li class="cdc-dropdown__option<?php echo $cbc_sync_catalog === $cbc_int_key ? ' is-selected' : ''; ?>"
                                role="option" data-value="<?php echo esc_attr( $cbc_int_key ); ?>"
                                aria-selected="<?php echo $cbc_sync_catalog === $cbc_int_key ? 'true' : 'false'; ?>">
                                <?php echo esc_html( $cbc_int_label ); ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <div class="cdc-wizard-card__body-item">
                    <label class="cdc-wizard-card__body-item-label"
                        for="cbc_sync_prices"><?php echo esc_html__( 'Cijene i zalihe', 'connect-by-code' ); ?></label>
                    <div class="cdc-dropdown">
                        <input type="hidden" id="cbc_sync_prices" name="cbc_sync_prices"
                            value="<?php echo esc_attr( $cbc_sync_prices ); ?>">
                        <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                            aria-expanded="false">
                            <span
                                class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_price_intervals[ $cbc_sync_prices ] ); ?></span>
                            <?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        </button>
                        <ul class="cdc-dropdown__menu" role="listbox">
                            <?php foreach ( $cbc_price_intervals as $cbc_int_key => $cbc_int_label ) : ?>
                            <li class="cdc-dropdown__option<?php echo $cbc_sync_prices === $cbc_int_key ? ' is-selected' : ''; ?>"
                                role="option" data-value="<?php echo esc_attr( $cbc_int_key ); ?>"
                                aria-selected="<?php echo $cbc_sync_prices === $cbc_int_key ? 'true' : 'false'; ?>">
                                <?php echo esc_html( $cbc_int_label ); ?>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
                <div class="cdc-wizard-card__body-item">
                    <div class="cdc-notice cdc-notice--info">
                        <span class="dashicons dashicons-info"></span>
                        <p><?php echo esc_html__( 'Katalog uvozi pobjednikov sadržaj. Cijene i zaliha ažuriraju offer i, ako je pobjednik, Woo cijenu, zalihu i spremljeni katalog.', 'connect-by-code' ); ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="cdc-settings__actions">
        <button type="submit" class="cdc-btn cdc-btn--primary">
            <?php echo esc_html__( 'Spremi pravila', 'connect-by-code' ); ?>
        </button>
    </div>
</form>