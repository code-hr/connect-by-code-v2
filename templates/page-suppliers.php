<?php
/**
 * Dobavljači — hardkodirana stranica.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Dobavljači';
$cbc_head_subtitle = 'Upravljanje spojenim dobavljačima.';
$cbc_head_new_url  = admin_url( 'admin.php?page=connect-by-code-add-supplier' );
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <hr class="wp-header-end">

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
            <button class="cdc-btn cdc-btn--ghost active">
                <span>Svi <small>(10)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost">
                <span>Aktivni <small>(5)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost">
                <span>Neaktivni <small>(3)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost">
                <span>Sa problemima <small>(2)</small></span>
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


    <div class="cdc-table">
        <table class="cdc-data-table">
            <thead>
                <tr>
                    <th class="cdc-data-table__checkbox"><input type="checkbox"></th>
                    <th class="cdc-data-table__name">Dobavljač</th>
                    <th class="cdc-data-table__type">Tip povezivanja</th>
                    <th class="cdc-data-table__products">Proizvodi</th>
                    <th class="cdc-data-table__mapping">Mapiranje <span
                            class="dashicons dashicons-editor-help"></span></th>
                    <th class="cdc-data-table__last-sync">Zadnji sync</th>
                    <th class="cdc-data-table__next-sync">Sljedeći sync</th>
                    <th class="cdc-data-table__status">Status</th>
                    <th class="cdc-data-table__actions"></th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                    <td class="cdc-data-table__name">
                        <img src="<?php echo CBC_URL; ?>assets/img/suppliers/also.svg" alt="ALSO">
                        ALSO
                    </td>
                    <td class="cdc-data-table__type">XML / JSON feed</td>
                    <td class="cdc-data-table__products">3.307</td>
                    <td class="cdc-data-table__mapping">
                        <div class="cdc-data-table__mapping-progress-container">
                            <span class="cdc-data-table__mapping-progress-count">295 / 307</span>
                            <div class="cdc-data-table__mapping-progress-wrap">
                                <div class="cdc-data-table__mapping-progress">
                                    <div class="cdc-data-table__mapping-progress-bar" style="width: 96%;"></div>
                                </div>
                                <span class="cdc-data-table__mapping-progress-percentage">96%</span>
                            </div>
                        </div>
                    </td>
                    <td class="cdc-data-table__last-sync">
                        <div class="cdc-data-table__last-sync-wrap">
                            <span class="cdc-data-table__last-sync-time">Danas u 10:33</span>
                            <span class="cdc-data-table__last-sync-ago">(prije 2h)</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__next-sync">
                        <div class="cdc-data-table__next-sync-wrap">
                            <span class="cdc-data-table__next-sync-time">Danas u 19:50</span>
                            <span class="cdc-data-table__next-sync-text">cijene i zaliha</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__status is-active">
                        <span>Aktivan</span>
                    </td>
                    <td class="cdc-data-table__actions">
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-edit"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-ellipsis"></span>
                        </button>
                    </td>
                </tr>
                <tr>
                    <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                    <td class="cdc-data-table__name">
                        <img src="<?php echo CBC_URL; ?>assets/img/suppliers/msan.png" alt="MSAN">
                        MSAN
                    </td>
                    <td class="cdc-data-table__type">PEM certifikat</td>
                    <td class="cdc-data-table__products">208</td>
                    <td class="cdc-data-table__mapping">
                        <div class="cdc-data-table__mapping-progress-container">
                            <span class="cdc-data-table__mapping-progress-count">187 / 208</span>
                            <div class="cdc-data-table__mapping-progress-wrap">
                                <div class="cdc-data-table__mapping-progress">
                                    <div class="cdc-data-table__mapping-progress-bar" style="width: 90%;"></div>
                                </div>
                                <span class="cdc-data-table__mapping-progress-percentage">90%</span>
                            </div>
                        </div>
                    </td>
                    <td class="cdc-data-table__last-sync">
                        <div class="cdc-data-table__last-sync-wrap">
                            <span class="cdc-data-table__last-sync-time">Danas u 10:12</span>
                            <span class="cdc-data-table__last-sync-ago">(prije 2h)</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__next-sync">
                        <div class="cdc-data-table__next-sync-wrap">
                            <span class="cdc-data-table__next-sync-time">Danas u 19:50</span>
                            <span class="cdc-data-table__next-sync-text">cijene i zaliha</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__status is-error">
                        <span>Greška</span>
                    </td>
                    <td class="cdc-data-table__actions">
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-edit"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-ellipsis"></span>
                        </button>
                    </td>
                </tr>
                <tr>
                    <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                    <td class="cdc-data-table__name">
                        <img src="<?php echo CBC_URL; ?>assets/img/suppliers/asbis.svg" alt="ASBIS">
                        ASBIS
                    </td>
                    <td class="cdc-data-table__type">XML / JSON feed</td>
                    <td class="cdc-data-table__products">204</td>
                    <td class="cdc-data-table__mapping">
                        <div class="cdc-data-table__mapping-progress-container">
                            <span class="cdc-data-table__mapping-progress-count">190 / 204</span>
                            <div class="cdc-data-table__mapping-progress-wrap">
                                <div class="cdc-data-table__mapping-progress">
                                    <div class="cdc-data-table__mapping-progress-bar" style="width: 93%;"></div>
                                </div>
                                <span class="cdc-data-table__mapping-progress-percentage">93%</span>
                            </div>
                        </div>
                    </td>
                    <td class="cdc-data-table__last-sync">
                        <div class="cdc-data-table__last-sync-wrap">
                            <span class="cdc-data-table__last-sync-time">Danas u 07:52</span>
                            <span class="cdc-data-table__last-sync-ago">(prije 5h)</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__next-sync">
                        <div class="cdc-data-table__next-sync-wrap">
                            <span class="cdc-data-table__next-sync-time">Danas u 19:50</span>
                            <span class="cdc-data-table__next-sync-text">cijene i zaliha</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__status is-inactive">
                        <span>Neaktivan</span>
                    </td>
                    <td class="cdc-data-table__actions">
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-edit"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-ellipsis"></span>
                        </button>
                    </td>
                </tr>
                <tr>
                    <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                    <td class="cdc-data-table__name">
                        <img src="<?php echo CBC_URL; ?>assets/img/suppliers/microline.svg" alt="Microline">
                        Microline
                    </td>
                    <td class="cdc-data-table__type">SOAP / WSDL</td>
                    <td class="cdc-data-table__products">83</td>
                    <td class="cdc-data-table__mapping">
                        <div class="cdc-data-table__mapping-progress-container">
                            <span class="cdc-data-table__mapping-progress-count">72 / 83</span>
                            <div class="cdc-data-table__mapping-progress-wrap">
                                <div class="cdc-data-table__mapping-progress">
                                    <div class="cdc-data-table__mapping-progress-bar is-warning"
                                        style="width: 87%;"></div>
                                </div>
                                <span class="cdc-data-table__mapping-progress-percentage">87%</span>
                            </div>
                        </div>
                    </td>
                    <td class="cdc-data-table__last-sync">
                        <div class="cdc-data-table__last-sync-wrap">
                            <span class="cdc-data-table__last-sync-time">Danas u 07:52</span>
                            <span class="cdc-data-table__last-sync-ago">(prije 5h)</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__next-sync">
                        <div class="cdc-data-table__next-sync-wrap">
                            <span class="cdc-data-table__next-sync-time">Danas u 19:50</span>
                            <span class="cdc-data-table__next-sync-text">cijene i zaliha</span>
                        </div>
                    </td>
                    <td class="cdc-data-table__status is-warning">
                        <span>U procesu</span>
                    </td>
                    <td class="cdc-data-table__actions">
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-edit"></span>
                        </button>
                        <button class="cdc-btn cdc-btn--ghost">
                            <span class="dashicons dashicons-ellipsis"></span>
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <!-- Ovdje dolazi tvoj HTML za Dobavljači stranicu -->

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>