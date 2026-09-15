<?php
/**
 * Wizard — Korak 4: Mapiranje atributa
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;
?>
<!-- ===================================================================
     KORAK 4 — Mapiranje atributa
     =================================================================== -->
<div class="cdc-wizard-panel step-4" data-step="4">

    <div class="cdc-wizard-main">

        <!-- Naslov + filter bar -->
        <div class="cdc-wizard__head">
            <h2>Mapiranje atributa</h2>
            <p>Povežite atribute iz Microline kataloga s atributima u vašem WooCommerce webshopu.</p>
        </div>

        <div class="cdc-attr-filterbar">
            <div class="cdc-search">
                <input type="text" placeholder="Pretraži atribute...">
                <button class="cdc-button">
                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <g id="SVGRepo_iconCarrier">
                            <path
                                d="M15.7955 15.8111L21 21M18 10.5C18 14.6421 14.6421 18 10.5 18C6.35786 18 3 14.6421 3 10.5C3 6.35786 6.35786 3 10.5 3C14.6421 3 18 6.35786 18 10.5Z"
                                stroke="#000000" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                        </g>
                    </svg>
                </button>
            </div>

            <!-- Svi statusi -->
            <div class="cdc-dropdown">
                <input type="hidden" name="cbc_attr_status_filter" value="">
                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
                    <span class="cdc-dropdown__trigger-text">Svi statusi</span>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="6 9 12 15 18 9"></polyline>
                    </svg>
                </button>
                <ul class="cdc-dropdown__menu" role="listbox">
                    <li class="cdc-dropdown__option is-selected" role="option" data-value="" aria-selected="true">Svi
                        statusi</li>
                    <li class="cdc-dropdown__option" role="option" data-value="mapped" aria-selected="false">Mapirano
                    </li>
                    <li class="cdc-dropdown__option" role="option" data-value="unmapped" aria-selected="false">Nije
                        mapirano</li>
                </ul>
            </div>

            <!-- Svi tipovi -->
            <div class="cdc-dropdown">
                <input type="hidden" name="cbc_attr_type_filter" value="">
                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
                    <span class="cdc-dropdown__trigger-text">Svi tipovi</span>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="6 9 12 15 18 9"></polyline>
                    </svg>
                </button>
                <ul class="cdc-dropdown__menu" role="listbox">
                    <li class="cdc-dropdown__option is-selected" role="option" data-value="" aria-selected="true">Svi
                        tipovi</li>
                    <li class="cdc-dropdown__option" role="option" data-value="text" aria-selected="false">Tekst</li>
                    <li class="cdc-dropdown__option" role="option" data-value="variation" aria-selected="false">
                        Varijacija</li>
                </ul>
            </div>

            <!-- Sve grupe -->
            <div class="cdc-dropdown">
                <input type="hidden" name="cbc_attr_group_filter" value="">
                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
                    <span class="cdc-dropdown__trigger-text">Sve grupe</span>
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                        stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="6 9 12 15 18 9"></polyline>
                    </svg>
                </button>
                <ul class="cdc-dropdown__menu" role="listbox">
                    <li class="cdc-dropdown__option is-selected" role="option" data-value="" aria-selected="true">Sve
                        grupe</li>
                    <li class="cdc-dropdown__option" role="option" data-value="product" aria-selected="false">Osnovni
                        podaci</li>
                    <li class="cdc-dropdown__option" role="option" data-value="attributes" aria-selected="false">
                        Atributi</li>
                    <li class="cdc-dropdown__option" role="option" data-value="pricing" aria-selected="false">Cijene
                    </li>
                </ul>
            </div>

            <button type="button" class="cdc-btn cdc-btn--ghost cdc-btn--sm">
                <span class="dashicons dashicons-update"></span>
                Osvježi atribute
            </button>
        </div>

        <!-- Tablica atributa -->
        <div class="cdc-table">
            <table class="cdc-data-table cdc-attr-table">
                <thead>
                    <tr>
                        <th class="cdc-data-table__checkbox"><input type="checkbox"></th>
                        <th class="cdc-attr-table__source">Microline atribut</th>
                        <th class="cdc-attr-table__woo">WooCommerce atribut</th>
                        <th class="cdc-attr-table__maptype">Tip mapiranja</th>
                        <th class="cdc-attr-table__values">Vrijednosti</th>
                    </tr>
                </thead>
                <tbody>

                    <!-- Proizvođač — Mapirano / Tekst -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Proizvođač</span>
                            <span class="cdc-attr-table__source-path">/product/manufacturer</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="manufacturer">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Proizvođač</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="manufacturer"
                                        aria-selected="true">Proizvođač</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="brand">Brend</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">247</td>
                    </tr>

                    <!-- Model — Mapirano / Tekst -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Model</span>
                            <span class="cdc-attr-table__source-path">/product/model</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="model">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Model</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="model"
                                        aria-selected="true">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">8.421</td>
                    </tr>

                    <!-- Boja — Mapirano / Varijacija -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Boja</span>
                            <span class="cdc-attr-table__source-path">/product/color</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="color">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Boja</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="color"
                                        aria-selected="true">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="variation">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Atribut za varijacije</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="variation"
                                        aria-selected="true">Atribut za varijacije</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="text"
                                        aria-selected="false">Tekst atribut</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">56</td>
                    </tr>

                    <!-- Dijagonala — Mapirano / Varijacija -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Dijagonala</span>
                            <span class="cdc-attr-table__source-path">/product/screen_size</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="screen_size">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Dijagonala ekrana</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="screen_size"
                                        aria-selected="true">Dijagonala ekrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="variation">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Atribut za varijacije</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="variation"
                                        aria-selected="true">Atribut za varijacije</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="text"
                                        aria-selected="false">Tekst atribut</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">28</td>
                    </tr>

                    <!-- Memorija — Mapirano / Varijacija -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Memorija</span>
                            <span class="cdc-attr-table__source-path">/product/memory</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="memory">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Memorija</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="memory"
                                        aria-selected="true">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="variation">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Atribut za varijacije</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="variation"
                                        aria-selected="true">Atribut za varijacije</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="text"
                                        aria-selected="false">Tekst atribut</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">18</td>
                    </tr>

                    <!-- Pohrana — Mapirano / Varijacija -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Pohrana</span>
                            <span class="cdc-attr-table__source-path">/product/storage</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="storage">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Pohrana (SSD)</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="storage"
                                        aria-selected="true">Pohrana (SSD)</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="variation">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Atribut za varijacije</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="variation"
                                        aria-selected="true">Atribut za varijacije</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="text"
                                        aria-selected="false">Tekst atribut</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">32</td>
                    </tr>

                    <!-- Procesor — Mapirano / Tekst -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Procesor</span>
                            <span class="cdc-attr-table__source-path">/product/cpu</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="cpu">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Procesor</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="cpu"
                                        aria-selected="true">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">126</td>
                    </tr>

                    <!-- Grafička kartica — Mapirano / Tekst -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Grafička kartica</span>
                            <span class="cdc-attr-table__source-path">/product/gpu</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="gpu">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Grafička kartica</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="color">Boja</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="gpu"
                                        aria-selected="true">Grafička kartica</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">98</td>
                    </tr>

                    <!-- Operativni sustav — Mapirano / Tekst -->
                    <tr class="is-selected">
                        <td class="cdc-data-table__checkbox"><input type="checkbox" checked></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Operativni sustav</span>
                            <span class="cdc-attr-table__source-path">/product/os</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="os">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Operativni sustav</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option" role="option" data-value="">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="os"
                                        aria-selected="true">Operativni sustav</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="memory">Memorija</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="storage">Pohrana</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="cpu">Procesor</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="gpu">Grafička kartica
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">12</td>
                    </tr>

                    <!-- Jamstvo — Nije mapirano / Tekst -->
                    <tr>
                        <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Jamstvo</span>
                            <span class="cdc-attr-table__source-path">/product/warranty</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="">
                                <button type="button" class="cdc-dropdown__trigger is-empty" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">— Nije mapirano —</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value=""
                                        aria-selected="true">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="warranty">Jamstvo</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="model">Model</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">6</td>
                    </tr>

                    <!-- EAN kod — Nije mapirano / Tekst -->
                    <tr>
                        <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">EAN kod</span>
                            <span class="cdc-attr-table__source-path">/product/ean</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="">
                                <button type="button" class="cdc-dropdown__trigger is-empty" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">— Nije mapirano —</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value=""
                                        aria-selected="true">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="ean">EAN</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="sku">SKU</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">—</td>
                    </tr>

                    <!-- Težina — Nije mapirano / Tekst -->
                    <tr>
                        <td class="cdc-data-table__checkbox"><input type="checkbox"></td>
                        <td class="cdc-attr-table__source">
                            <span class="cdc-attr-table__source-name">Težina</span>
                            <span class="cdc-attr-table__source-path">/product/weight</span>
                        </td>
                        <td class="cdc-attr-table__woo">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_map[]" value="">
                                <button type="button" class="cdc-dropdown__trigger is-empty" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">— Nije mapirano —</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value=""
                                        aria-selected="true">— Nije mapirano —</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="weight">Težina</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="dimensions">Dimenzije
                                    </li>
                                    <li class="cdc-dropdown__option" role="option" data-value="manufacturer">Proizvođač
                                    </li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__maptype">
                            <div class="cdc-dropdown">
                                <input type="hidden" name="cbc_attr_type[]" value="text">
                                <button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox"
                                    aria-expanded="false">
                                    <span class="cdc-dropdown__trigger-text">Tekst atribut</span>
                                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
                                        stroke="currentColor" stroke-width="2.5" stroke-linecap="round"
                                        stroke-linejoin="round">
                                        <polyline points="6 9 12 15 18 9"></polyline>
                                    </svg>
                                </button>
                                <ul class="cdc-dropdown__menu" role="listbox">
                                    <li class="cdc-dropdown__option is-selected" role="option" data-value="text"
                                        aria-selected="true">Tekst atribut</li>
                                    <li class="cdc-dropdown__option" role="option" data-value="variation"
                                        aria-selected="false">Atribut za varijacije</li>
                                </ul>
                            </div>
                        </td>
                        <td class="cdc-attr-table__values">—</td>
                    </tr>

                </tbody>
            </table>
        </div><!-- /cdc-table -->

        <div class="cdc-wizard-footer">
            <div class="cdc-wizard-footer__step" data-footer-step="4">
                <button type="button" class="cdc-btn cdc-btn--ghost" data-wizard="prev">
                    <span class="dashicons dashicons-arrow-left-alt"></span>
                    Natrag
                </button>
                <button type="button" class="cdc-btn cdc-btn--primary">
                    <span class="dashicons dashicons-yes"></span>
                    Spremi dobavljača
                </button>
            </div>
        </div>

    </div><!-- /cdc-wizard-main -->

    <!-- ================================================================
         Sidebar — Pregled izvornog XML-a
         ================================================================ -->
    <aside class="cdc-wizard-sidebar">

        <div class="cdc-xml-viewer">
            <div class="cdc-xml-viewer__head">
                <div class="cdc-xml-viewer__tabs">
                    <button type="button" class="cdc-xml-viewer__tab is-active" data-xml-tab="xml">XML</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="json">JSON</button>
                    <button type="button" class="cdc-xml-viewer__tab" data-xml-tab="example">Primjer proizvoda</button>
                </div>
                <button type="button" class="cdc-xml-viewer__copy" data-xml-copy title="Kopiraj u međuspremnik">
                    <span class="dashicons dashicons-clipboard"></span>
                    Kopiraj
                </button>
            </div>

            <!-- XML tab -->
            <div class="cdc-xml-viewer__body is-active" data-xml-panel="xml">
                <div class="cdc-xml-tree">
                    <details open>
                        <summary><span class="cdc-xml-tag">&lt;products&gt;</span></summary>
                        <details open>
                            <summary><span class="cdc-xml-tag">&lt;product&gt;</span></summary>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;id&gt;</span><span
                                    class="cdc-xml-value">123456</span><span class="cdc-xml-tag">&lt;/id&gt;</span>
                            </div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;sku&gt;</span><span
                                    class="cdc-xml-value">ML-123456</span><span class="cdc-xml-tag">&lt;/sku&gt;</span>
                            </div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                    class="cdc-xml-value">Lenovo ThinkPad E16 Gen 2</span><span
                                    class="cdc-xml-tag">&lt;/name&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;manufacturer&gt;</span><span
                                    class="cdc-xml-value">Lenovo</span><span
                                    class="cdc-xml-tag">&lt;/manufacturer&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;model&gt;</span><span
                                    class="cdc-xml-value">21MA00085SC</span><span
                                    class="cdc-xml-tag">&lt;/model&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;ean&gt;</span><span
                                    class="cdc-xml-value">198153672345</span><span
                                    class="cdc-xml-tag">&lt;/ean&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;description&gt;</span><span
                                    class="cdc-xml-value">...</span><span
                                    class="cdc-xml-tag">&lt;/description&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;category_id&gt;</span><span
                                    class="cdc-xml-value">110</span><span
                                    class="cdc-xml-tag">&lt;/category_id&gt;</span></div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;price&gt;</span><span
                                    class="cdc-xml-value">890.00</span><span class="cdc-xml-tag">&lt;/price&gt;</span>
                            </div>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;stock&gt;</span><span
                                    class="cdc-xml-value">5</span><span class="cdc-xml-tag">&lt;/stock&gt;</span></div>
                            <details>
                                <summary><span class="cdc-xml-tag">&lt;attributes&gt;</span></summary>
                                <details open>
                                    <summary><span class="cdc-xml-tag">&lt;attribute&gt;</span></summary>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                            class="cdc-xml-value">Boja</span><span
                                            class="cdc-xml-tag">&lt;/name&gt;</span></div>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;value&gt;</span><span
                                            class="cdc-xml-value">Crna</span><span
                                            class="cdc-xml-tag">&lt;/value&gt;</span></div>
                                    <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attribute&gt;</span></div>
                                </details>
                                <details open>
                                    <summary><span class="cdc-xml-tag">&lt;attribute&gt;</span></summary>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                            class="cdc-xml-value">Dijagonala</span><span
                                            class="cdc-xml-tag">&lt;/name&gt;</span></div>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;value&gt;</span><span
                                            class="cdc-xml-value">16&quot;</span><span
                                            class="cdc-xml-tag">&lt;/value&gt;</span></div>
                                    <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attribute&gt;</span></div>
                                </details>
                                <details open>
                                    <summary><span class="cdc-xml-tag">&lt;attribute&gt;</span></summary>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                            class="cdc-xml-value">Memorija</span><span
                                            class="cdc-xml-tag">&lt;/name&gt;</span></div>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;value&gt;</span><span
                                            class="cdc-xml-value">16 GB</span><span
                                            class="cdc-xml-tag">&lt;/value&gt;</span></div>
                                    <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attribute&gt;</span></div>
                                </details>
                                <details open>
                                    <summary><span class="cdc-xml-tag">&lt;attribute&gt;</span></summary>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                            class="cdc-xml-value">Pohrana</span><span
                                            class="cdc-xml-tag">&lt;/name&gt;</span></div>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;value&gt;</span><span
                                            class="cdc-xml-value">512 GB SSD</span><span
                                            class="cdc-xml-tag">&lt;/value&gt;</span></div>
                                    <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attribute&gt;</span></div>
                                </details>
                                <details open>
                                    <summary><span class="cdc-xml-tag">&lt;attribute&gt;</span></summary>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;name&gt;</span><span
                                            class="cdc-xml-value">Procesor</span><span
                                            class="cdc-xml-tag">&lt;/name&gt;</span></div>
                                    <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;value&gt;</span><span
                                            class="cdc-xml-value">Intel Core i5-1335U</span><span
                                            class="cdc-xml-tag">&lt;/value&gt;</span></div>
                                    <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attribute&gt;</span></div>
                                </details>
                                <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/attributes&gt;</span></div>
                            </details>
                            <div class="cdc-xml-leaf"><span class="cdc-xml-tag">&lt;images&gt;</span><span
                                    class="cdc-xml-value">...</span><span class="cdc-xml-tag">&lt;/images&gt;</span>
                            </div>
                            <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/product&gt;</span></div>
                        </details>
                        <div class="cdc-xml-close"><span class="cdc-xml-tag">&lt;/products&gt;</span></div>
                    </details>
                </div>
            </div><!-- /xml tab -->

            <!-- JSON tab -->
            <div class="cdc-xml-viewer__body" data-xml-panel="json">
                <pre class="cdc-xml-json">{
  "products": {
    "product": {
      "id": "123456",
      "sku": "ML-123456",
      "name": "Lenovo ThinkPad E16 Gen 2",
      "manufacturer": "Lenovo",
      "model": "21MA00085SC",
      "ean": "198153672345",
      "description": "...",
      "category_id": "110",
      "price": "890.00",
      "stock": "5",
      "attributes": {
        "attribute": [
          { "name": "Boja",      "value": "Crna"          },
          { "name": "Dijagonala","value": "16\""           },
          { "name": "Memorija",  "value": "16 GB"          },
          { "name": "Pohrana",   "value": "512 GB SSD"     },
          { "name": "Procesor",  "value": "Intel Core i5-1335U" }
        ]
      },
      "images": "..."
    }
  }
}</pre>
            </div><!-- /json tab -->

            <!-- Primjer proizvoda tab -->
            <div class="cdc-xml-viewer__body" data-xml-panel="example">
                <div class="cdc-xml-example">
                    <p class="cdc-xml-example__intro">Primjer kako će proizvod biti uvezen u WooCommerce na temelju
                        trenutnih postavki mapiranja:</p>
                    <dl class="cdc-xml-example__list">
                        <dt>Naziv</dt>
                        <dd>Lenovo ThinkPad E16 Gen 2</dd>
                        <dt>SKU</dt>
                        <dd>ML-123456</dd>
                        <dt>Cijena</dt>
                        <dd>1.068,10 € <small>(890,00 + 20% marža, zaokruženo na .99)</small></dd>
                        <dt>Kategorija</dt>
                        <dd>Laptopi</dd>
                        <dt>Atributi</dt>
                        <dd>Boja: Crna · Dijagonala: 16" · Memorija: 16 GB · Pohrana: 512 GB SSD</dd>
                        <dt>Varijacije</dt>
                        <dd>3 varijacije (Boja × Dijagonala × Memorija)</dd>
                        <dt>Zaliha</dt>
                        <dd>5 kom</dd>
                    </dl>
                </div>
            </div><!-- /example tab -->

        </div><!-- /cdc-xml-viewer -->

    </aside>

</div><!-- /cdc-wizard-panel.step-4 -->