<?php
/**
 * Wizard — Korak 3: Mapiranje kategorija
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cdc-wizard-panel step-3" data-step="3">

    <div class="cdc-wizard-main">

        <div class="cdc-wizard-categories">
            <div class="cdc-wizard-categories__head">
                <div>
                    <h2>Odaberite kategorije proizvoda</h2>
                    <p data-cbc-cat-intro>Odaberite kategorije iz kataloga dobavljača koje želite uvesti u svoj webshop.</p>
                </div>
                <div class="cdc-search">
                    <input type="search" id="cbc-cat-search" placeholder="Pretraži kategorije...">
                    <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path
                                d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="cdc-table">
                <table class="cdc-data-table cdc-category-table">
                    <thead>
                        <tr>
                            <th class="cdc-data-table__checkbox"><input type="checkbox" id="cbc-cat-check-all"></th>
                            <th class="cdc-data-table__name" data-cbc-cat-col>Kategorija</th>
                            <th class="cdc-data-table__products">Proizvoda</th>
                            <th class="cdc-data-table__type">WooCommerce kategorija</th>
                            <th class="cdc-data-table__mapping">Marža</th>
                            <th class="cdc-data-table__status">Status</th>
                        </tr>
                    </thead>
                    <tbody id="cbc-category-rows">
                    </tbody>
                </table>
            </div>

            <div class="cdc-wizard-cat-table__foot">
                <span class="cdc-wizard-cat-count" id="cbc-cat-count">Odabrano 0 od 0 kategorija</span>
            </div>
        </div>

        <div class="cdc-wizard-bottom-grid">

            <div class="cdc-wizard-card">
                <div class="cdc-wizard-card__head">
                    <span class="dashicons dashicons-tag"></span>
                    <div class="cdc-wizard-card__title">
                        <strong>Osnovne postavke cijena</strong>
                        <p>Postavite osnovnu maržu i pravila za izračun cijena.</p>
                    </div>
                </div>

                <div class="cdc-wizard-card__body">
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_margin">
                            Zadana marža <button type="button" class="help dashicons dashicons-editor-help"
                                title="Postotak koji se dodaje na nabavnu cijenu"></button>
                        </label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_margin" name="cbc_margin"
                                class="cdc-wizard-card__body-item-input-field" value="15">
                            <span class="suffix">%</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_min_profit">Min. zarada po
                            proizvodu</label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_min_profit" name="cbc_min_profit"
                                class="cdc-wizard-card__body-item-input-field" value="5">
                            <span class="suffix">€</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_rounding">Zaokruživanje cijena</label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_rounding" name="cbc_rounding" value="099">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span class="cdc-dropdown__trigger-text">Na .99 (npr. 999,99 €)</span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                    stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <li class="cdc-dropdown__option" role="option" data-value="none" aria-selected="false">
                                    Bez zaokruživanja</li>
                                <li class="cdc-dropdown__option is-selected" role="option" data-value="099"
                                    aria-selected="true">Na .99 (npr. 999,99 €)</li>
                                <li class="cdc-dropdown__option" role="option" data-value="round" aria-selected="false">
                                    Na pune eure</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="cdc-wizard-card">
                <div class="cdc-wizard-card__head">
                    <span class="dashicons dashicons-update"></span>
                    <div class="cdc-wizard-card__title">
                        <strong>Raspored sinkronizacije</strong>
                        <p>Odredite koliko često se podaci trebaju automatski osvježavati.</p>
                    </div>
                </div>

                <div class="cdc-wizard-card__body">
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_sync_catalog">
                            Katalog (proizvodi, opisi, slike)
                        </label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_sync_catalog" name="cbc_sync_catalog" value="1d">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span class="cdc-dropdown__trigger-text">1× dnevno</span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                    stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <li class="cdc-dropdown__option is-selected" role="option" data-value="1d"
                                    aria-selected="true">1× dnevno</li>
                                <li class="cdc-dropdown__option" role="option" data-value="2d" aria-selected="false">2×
                                    dnevno</li>
                                <li class="cdc-dropdown__option" role="option" data-value="week" aria-selected="false">
                                    Tjedno</li>
                            </ul>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_sync_prices">
                            Cijene i zaliha
                        </label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_sync_prices" name="cbc_sync_prices" value="2h">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span class="cdc-dropdown__trigger-text">svaka 2 sata</span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                    stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <li class="cdc-dropdown__option is-selected" role="option" data-value="2h"
                                    aria-selected="true">svaka 2 sata</li>
                                <li class="cdc-dropdown__option" role="option" data-value="1h" aria-selected="false">
                                    svaki sat</li>
                                <li class="cdc-dropdown__option" role="option" data-value="4d" aria-selected="false">4×
                                    dnevno</li>
                            </ul>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <div class="cdc-notice cdc-notice--info">
                            <span class="dashicons dashicons-info"></span>
                            <p>Raspored sinkronizacije možete kasnije promijeniti u postavkama dobavljača.</p>
                        </div>
                    </div>
                </div>
            </div>

        </div>

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="3">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Natrag
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary" data-wizard="next">
                    Nastavi
                    <span class="dashicons dashicons-arrow-right-alt"></span>
                </button>
            </div>
        </div>
    </div>

    <aside class="cdc-wizard-sidebar">

        <div class="cdc-summary-card">
            <div class="cdc-summary-card__head">
                <span class="dashicons dashicons-media-document"></span>
                <strong>Sažetak</strong>
            </div>
            <p class="cdc-summary-card__sub">Provjerite odabrane postavke prije spremanja.</p>
            <dl class="cdc-summary-card__list">
                <dt>Dobavljač</dt>
                <dd data-cbc-summary="label">—</dd>
                <dt>Tip povezivanja</dt>
                <dd data-cbc-summary="connection">—</dd>
                <dt>Odabrane kategorije</dt>
                <dd data-cbc-summary="cats">0 od 0</dd>
                <dt>Zadana marža</dt>
                <dd data-cbc-summary="margin">15%</dd>
                <dt>Sinkronizacija kataloga</dt>
                <dd data-cbc-summary="sync-catalog">1× dnevno</dd>
                <dt>Sinkronizacija cijena/zaliha</dt>
                <dd data-cbc-summary="sync-prices">svaka 2 sata</dd>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>Što dalje?</strong>
            </div>
            <p>Nakon spremanja možete dodatno urediti mapiranje polja, pravila cijena i ostale napredne
                postavke.</p>
        </div>

    </aside>

</div>
