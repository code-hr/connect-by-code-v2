<?php
/**
 * Wizard — Korak 3: Postavljanje
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- ===================================================================
     KORAK 3 — Postavljanje
     =================================================================== -->
<div class="cdc-wizard-panel step-3" data-step="3">

    <div class="cdc-wizard-main">

        <div class="cdc-wizard-categories">
            <div class="cdc-wizard-categories__head">
                <div>
                    <h2>Odaberite kategorije proizvoda</h2>
                    <p>Odaberite kategorije iz Microline kataloga koje želite uvesti u svoj webshop.</p>
                </div>
                <div class="cdc-search">
                    <input type="text" placeholder="Pretraži kategorije...">
                    <button class="cdc-button">
                        <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <g id="SVGRepo_bgCarrier" stroke-width="0"></g>
                            <g id="SVGRepo_tracerCarrier" stroke-linecap="round" stroke-linejoin="round"></g>
                            <g id="SVGRepo_iconCarrier">
                                <path
                                    d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                    stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                </path>
                            </g>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="cdc-table">
                <table class="cdc-data-table cdc-category-table">
                    <thead>
                        <tr>
                            <th class="cdc-data-table__checkbox"><input type="checkbox"></th>
                            <th class="cdc-data-table__name">Kategorija (Microline)</th>
                            <th class="cdc-data-table__products">Proizvoda</th>
                            <th class="cdc-data-table__type">WooCommerce kategorija</th>
                            <th class="cdc-data-table__mapping">Marža</th>
                            <th class="cdc-data-table__status">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="is-selected">
                            <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                            <td class="cdc-data-table__name">Notebook računala</td>
                            <td class="cdc-data-table__products">842</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button>
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option class="is-parent">Elektronika</option>
                                        <option selected>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="12">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox"
                                        checked><span></span> Uvoziti</label></td>
                        </tr>
                        <tr class="is-selected">
                            <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                            <td class="cdc-data-table__name">Gaming oprema</td>
                            <td class="cdc-data-table__products">214</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button>
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option selected>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="15">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox"
                                        checked><span></span> Uvoziti</label></td>
                        </tr>
                        <tr class="is-selected">
                            <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                            <td class="cdc-data-table__name">Monitori</td>
                            <td class="cdc-data-table__products">1.231</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button>
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option selected>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="15">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox"
                                        checked><span></span> Uvoziti</label></td>
                        </tr>
                        <tr>
                            <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                            <td class="cdc-data-table__name">Printeri</td>
                            <td class="cdc-data-table__products">97</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button class="cdc-form-select-button is-empty">
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option value="">— Odaberite kategoriju —</option>
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="0">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input
                                        type="checkbox"><span></span> Ne uvoziti</label></td>
                        </tr>
                        <tr>
                            <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                            <td class="cdc-data-table__name">Mrežna oprema</td>
                            <td class="cdc-data-table__products">431</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button class="cdc-form-select-button is-empty">
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option value="">— Odaberite kategoriju —</option>
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="0">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input
                                        type="checkbox"><span></span> Ne uvoziti</label></td>
                        </tr>
                        <tr class="is-selected">
                            <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                            <td class="cdc-data-table__name">Komponente</td>
                            <td class="cdc-data-table__products">3.428</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button>
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option selected>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="18">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input type="checkbox"
                                        checked><span></span> Uvoziti</label></td>
                        </tr>
                        <tr>
                            <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                            <td class="cdc-data-table__name">Potrošni materijal</td>
                            <td class="cdc-data-table__products">612</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button class="cdc-form-select-button is-empty">
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option value="">— Odaberite kategoriju —</option>
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="0">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input
                                        type="checkbox"><span></span> Ne uvoziti</label></td>
                        </tr>
                        <tr>
                            <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                            <td class="cdc-data-table__name">Ostalo</td>
                            <td class="cdc-data-table__products">156</td>
                            <td class="cdc-data-table__type">
                                <select class="cdc-form-select">
                                    <button class="cdc-form-select-button is-empty">
                                        <selectedcontent></selectedcontent>
                                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                            stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                            stroke-linejoin="round">
                                            <polyline points="6 9 12 15 18 9"></polyline>
                                        </svg>
                                    </button>
                                    <div class="scrollable">
                                        <option value="">— Odaberite kategoriju —</option>
                                        <option class="is-parent">Elektronika</option>
                                        <option>— Laptopi</option>
                                        <option>— Monitori</option>
                                        <option>— Tableti</option>
                                        <option>— Mobiteli</option>
                                        <option class="is-parent">Računala</option>
                                        <option>— Desktop računala</option>
                                        <option>— Računalne komponente</option>
                                        <option>— Serveri</option>
                                        <option class="is-parent">Gaming</option>
                                        <option>— Gaming oprema</option>
                                        <option>— Gaming periferna oprema</option>
                                        <option class="is-parent">Mreža i telekomunikacije</option>
                                        <option>— Mrežna oprema</option>
                                        <option>— Routeri i switchevi</option>
                                        <option class="is-parent">Uredska oprema</option>
                                        <option>— Printeri i skeneri</option>
                                        <option>— Potrošni materijal</option>
                                    </div>
                                </select>
                            </td>
                            <td class="cdc-data-table__mapping">
                                <div class="cdc-form-input-group">
                                    <input type="number" class="cdc-form-input is-small" value="0">
                                    <span class="cdc-form-input-suffix">%</span>
                                </div>
                            </td>
                            <td class="cdc-data-table__status"><label class="cdc-toggle"><input
                                        type="checkbox"><span></span> Ne uvoziti</label></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="cdc-wizard-cat-table__foot">
                <span class="cdc-wizard-cat-count">Odabrano 4 od 8 kategorija</span>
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
                            <input type="number" id="cbc_margin" class="cdc-wizard-card__body-item-input-field"
                                value="15">
                            <span class="suffix">%</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_min_profit">Min. zarada po
                            proizvodu</label>
                        <div class="cdc-suffix-input">
                            <input type="number" id="cbc_min_profit" class="cdc-wizard-card__body-item-input-field"
                                value="5">
                            <span class="suffix">€</span>
                        </div>
                    </div>
                    <div class="cdc-wizard-card__body-item">
                        <label class="cdc-wizard-card__body-item-label" for="cbc_rounding">Zaokruživanje cijena</label>
                        <div class="cdc-dropdown">
                            <input type="hidden" id="cbc_rounding" name="cbc_rounding" value="099">
                            <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                aria-expanded="false">
                                <span class="cdc-dropdown__trigger-text">Bez zaokruživanja</span>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                    stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                    stroke-linejoin="round">
                                    <polyline points="6 9 12 15 18 9"></polyline>
                                </svg>
                            </button>
                            <ul class="cdc-dropdown__menu" role="listbox">
                                <li class="cdc-dropdown__option is-selected" role="option" data-value="none"
                                    aria-selected="false">
                                    Bez zaokruživanja</li>
                                <li class="cdc-dropdown__option" role="option" data-value="099" aria-selected="true">Na
                                    .99 (npr. 999,99 €)</li>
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
                            <button type="button" class="help dashicons dashicons-editor-help"
                                title="Odaberi koliko često će se sinkronizirati katalog"></button>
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
                            <button type="button" class="help dashicons dashicons-editor-help"
                                title="Odaberi koliko često će se sinkronizirati cijene i zaliha"></button>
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
                <dd><img src="<?php echo esc_url( CBC_URL . 'assets/img/suppliers/microline.svg' ); ?>" alt=""
                        height="16"></dd>
                <dt>Tip povezivanja</dt>
                <dd>SOAP / WSDL</dd>
                <dt>Korisničko ime</dt>
                <dd>prosat_web</dd>
                <dt>WSDL endpoint</dt>
                <dd class="is-truncate">https://b2b.microline.hr/soap/service?wsdl</dd>
                <dt>P12 certifikat</dt>
                <dd>microline_prosat.p12</dd>
                <dt>Odabrane kategorije</dt>
                <dd>4 od 8</dd>
                <dt>Zadana marža</dt>
                <dd>15%</dd>
                <dt>Sinkronizacija kataloga</dt>
                <dd>1× dnevno</dd>
                <dt>Sinkronizacija cijena/zaliha</dt>
                <dd>svaka 2 sata</dd>
            </dl>
        </div>

        <div class="cdc-help-box">
            <div class="cdc-help-box__head">
                <span class="dashicons dashicons-lightbulb"></span>
                <strong>Što dalje?</strong>
            </div>
            <p>Nakon spremanja možete dodatno urediti mapiranje polja, atribute, pravila cijena i ostale napredne
                postavke.</p>
        </div>

    </aside>

</div>