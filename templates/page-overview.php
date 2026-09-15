<?php
/**
 * Pregled (Dashboard) — hardkodirana stranica.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Pregled';
$cbc_head_subtitle = 'Dobavljači, mapiranja i sinkronizacija.';
$cbc_head_new_url  = admin_url( 'admin.php?page=connect-by-code-suppliers' );
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	$cbc_notice_type    = 'info';
	$cbc_notice_message = 'Ovo je staging okruženje. Ne troši site slot licence.';
	include CBC_PATH . 'templates/partial-notice.php';
	?>

    <hr class="wp-header-end">

    <div class="cdc-stats">
        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-groups"></span>
                <div class="cdc-stats__copy">
                    <span>Povezani dobavljači</span>
                    <strong>3</strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-ok">
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Svi dobavljači su aktivni</span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-products"></span>
                <div class="cdc-stats__copy">
                    <span>Sinkronizirani proizvodi</span>
                    <strong>12.483</strong>
                </div>
            </div>
            <p class="cdc-stats__foot">
                <span class="cdc-stats__arrow is-up" aria-hidden="true">
                    <svg fill="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                        <path
                            d="M21.92,6.62a1,1,0,0,0-.54-.54A1,1,0,0,0,21,6H16a1,1,0,0,0,0,2h2.59L13,13.59l-3.29-3.3a1,1,0,0,0-1.42,0l-6,6a1,1,0,0,0,0,1.42,1,1,0,0,0,1.42,0L9,12.41l3.29,3.3a1,1,0,0,0,1.42,0L20,9.41V12a1,1,0,0,0,2,0V7A1,1,0,0,0,21.92,6.62Z" />
                    </svg>
                </span>
                <span>
                    <strong>+207</strong> od jučer
                </span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-update"></span>
                <div class="cdc-stats__copy">
                    <span>Zadnja sinkronizacija</span>
                    <strong>Danas, 07:30</strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-clock"></span>
                <span>Automatska, svaka 6 sati</span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-warning"></span>
                <div class="cdc-stats__copy">
                    <span>Problemi</span>
                    <strong>0</strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-ok">
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Bez problema</span>
            </p>
        </section>
    </div>

    <div class="cdc-filter-bar">
        <div class="cdc-filters">
            <?php
			$cbc_all      = $cbc_repository->all();
			$cbc_counts   = array( 'connected' => 0, 'inactive' => 0, 'error' => 0 );

			foreach ( $cbc_all as $cbc_item ) {
				if ( isset( $cbc_counts[ $cbc_item['status'] ] ) ) {
					++$cbc_counts[ $cbc_item['status'] ];
				}
			}
			?>
            <button class="cdc-btn cdc-btn--ghost active" data-filter="all">
                <span>Svi <small>(<?php echo (int) count( $cbc_all ); ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="connected">
                <span>Aktivni <small>(<?php echo (int) $cbc_counts['connected']; ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="inactive">
                <span>Neaktivni <small>(<?php echo (int) $cbc_counts['inactive']; ?>)</small></span>
            </button>
            <button class="cdc-btn cdc-btn--ghost" data-filter="error">
                <span>Sa problemima <small>(<?php echo (int) $cbc_counts['error']; ?>)</small></span>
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

    <?php include CBC_PATH . 'templates/partial-suppliers-table.php'; ?>

    <div class="cdc-overview">
        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-shield"></span>
                <h2>Licenca</h2>
                <span class="cdc-overview__badge is-active">Aktivna</span>
            </div>
            <ul class="cdc-overview__facts">
                <li>Aktivirana: 1. siječnja 2025.</li>
                <li>Tip licence: Pro</li>
                <li>Webshopovi: 1 / 1</li>
            </ul>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo admin_url( 'admin.php?page=connect-by-code-license' ); ?>">
                <span class="dashicons dashicons-calendar-alt"></span>
                Obnovi licencu
            </a>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo admin_url( 'admin.php?page=connect-by-code-license' ); ?>">
                    Pregled licence
                </a>
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo admin_url( 'admin.php?page=connect-by-code-license' ); ?>">
                    Deaktiviraj licencu
                </a>
            </div>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-list-view"></span>
                <h2>Mapiranja</h2>
            </div>
            <div class="cdc-overview__progress">
                <div class="cdc-overview__progress-row">
                    <span>ALSO</span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" style="width: 96%"></span>
                    </div>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-mappings' ); ?>">
                        295 / 307
                    </a>
                </div>
                <div class="cdc-overview__progress-row">
                    <span>MSAN</span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" style="width: 90%"></span>
                    </div>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-mappings' ); ?>">
                        187 / 208
                    </a>
                </div>
                <div class="cdc-overview__progress-row">
                    <span>ASBIS</span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" style="width: 93%"></span>
                    </div>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-mappings' ); ?>">
                        190 / 204
                    </a>
                </div>
                <div class="cdc-overview__progress-row">
                    <span>Microline</span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill" style="width: 87%"></span>
                    </div>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-mappings' ); ?>">
                        72 / 83
                    </a>
                </div>
            </div>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo admin_url( 'admin.php?page=connect-by-code-mappings' ); ?>">
                    Upravljaj mapiranjima
                </a>
            </div>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-update"></span>
                <h2>Sinkronizacija</h2>
            </div>
            <ul class="cdc-overview__jobs">
                <li>
                    <span>Cijene i zaliha</span>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-sync' ); ?>">
                        Danas u 19:50
                    </a>
                </li>
                <li>
                    <span>Puni katalog</span>
                    <a class="cdc-overview__data"
                        href="<?php echo admin_url( 'admin.php?page=connect-by-code-sync' ); ?>">
                        Sutra u 03:00
                    </a>
                </li>
                <li>
                    <span>Slike i opisi</span>
                    <span class="cdc-overview__data">—</span>
                </li>
            </ul>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo admin_url( 'admin.php?page=connect-by-code-sync' ); ?>">
                    Pregled zakazanih poslova
                </a>
            </div>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-media-text"></span>
                <h2>Zadnji logovi</h2>
            </div>
            <ul class="cdc-overview__logs">
                <li>
                    <span class="cdc-overview__log-icon is-ok dashicons dashicons-yes"></span>
                    <span class="cdc-overview__log-label">
                        <a class="cdc-overview__log-title"
                            href="<?php echo admin_url( 'admin.php?page=connect-by-code-logs' ); ?>">Sinkronizacija
                            završena</a>
                        <span class="cdc-overview__log-sub">ALSO — cijene i zaliha</span>
                    </span>
                    <strong>10:33</strong>
                </li>
                <li>
                    <span class="cdc-overview__log-icon is-error dashicons dashicons-warning"></span>
                    <span class="cdc-overview__log-label">
                        <a class="cdc-overview__log-title"
                            href="<?php echo admin_url( 'admin.php?page=connect-by-code-logs' ); ?>">
                            Greška pri spajanju
                        </a>
                        <span class="cdc-overview__log-sub">MSAN — timeout</span>
                    </span>
                    <strong>09:12</strong>
                </li>
                <li>
                    <span class="cdc-overview__log-icon is-ok dashicons dashicons-yes"></span>
                    <span class="cdc-overview__log-label">
                        <a class="cdc-overview__log-title"
                            href="<?php echo admin_url( 'admin.php?page=connect-by-code-logs' ); ?>">Sinkronizacija
                            završena</a>
                        <span class="cdc-overview__log-sub">ASBIS — puni katalog</span>
                    </span>
                    <strong>07:52</strong>
                </li>
                <li>
                    <span class="cdc-overview__log-icon is-ok dashicons dashicons-yes"></span>
                    <span class="cdc-overview__log-label">
                        <a class="cdc-overview__log-title"
                            href="<?php echo admin_url( 'admin.php?page=connect-by-code-logs' ); ?>">Sinkronizacija
                            završena</a>
                        <span class="cdc-overview__log-sub">Microline — cijene i zaliha</span>
                    </span>
                    <strong>07:30</strong>
                </li>
            </ul>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo admin_url( 'admin.php?page=connect-by-code-logs' ); ?>">
                    Prikaži sve
                </a>
            </div>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>