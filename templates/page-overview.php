<?php
/**
 * Pregled (Dashboard).
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\License\License_Service;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Sync\Product_Writer;
use ConnectByCode\Sync\Runner;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Pregled';
$cbc_head_subtitle = 'Dobavljači, mapiranja i sinkronizacija.';
$cbc_head_new_url  = $cbc_repository->slot_open_for()
	? admin_url( 'admin.php?page=connect-by-code-add-supplier' )
	: '';

$cbc_counts    = $cbc_repository->status_counts();
$cbc_suppliers = array_values(
	array_filter(
		$cbc_repository->all(),
		static function ( array $row ): bool {
			return ! Wizard_Controller::is_wizard_incomplete( $row );
		}
	)
);
$cbc_activity  = Log_Store::card_items( 0, 4 );
$cbc_tested_at = $cbc_repository->last_tested_at();
$cbc_woo_total = 0;
$cbc_last_sync = '';

foreach ( $cbc_suppliers as $cbc_row ) {
	$cbc_woo_total += Product_Writer::count_for_supplier( (int) ( $cbc_row['id'] ?? 0 ) );
	$cbc_st = Runner::state( $cbc_row, 'catalog' );
	$cbc_when = (string) ( $cbc_st['last_run'] ?? '' );

	if ( '' !== $cbc_when && ( '' === $cbc_last_sync || $cbc_when > $cbc_last_sync ) ) {
		$cbc_last_sync = $cbc_when;
	}
}
$cbc_license      = License_Service::view();
$cbc_license_url  = (string) $cbc_license['license_url'];
$cbc_license_new  = (string) $cbc_license['new_key_url'];
$cbc_logs_url     = admin_url( 'admin.php?page=connect-by-code-logs' );
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	if ( empty( $cbc_license['is_active'] ) ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = ! empty( $cbc_license['is_expired'] )
			? __( 'Licenca je istekla. Dok je ne obnoviš, dobavljači i sinkronizacija su zaključani.', 'connect-by-code' )
			: __( 'Upiši licencni ključ. Dok licenca nije aktivna, dobavljači i sinkronizacija su zaključani.', 'connect-by-code' );
		$cbc_notice_url       = License_Service::page_url();
		$cbc_notice_url_label = __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

    <hr class="wp-header-end">

    <div class="cdc-stats">
        <section class="cdc-stats__card" data-cbc-stat-suppliers>
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-groups"></span>
                <div class="cdc-stats__copy">
                    <span>Povezani dobavljači</span>
                    <strong data-cbc-stat-suppliers-total><?php echo (int) $cbc_counts['total']; ?></strong>
                </div>
            </div>
            <?php if ( 0 === $cbc_counts['total'] ) : ?>
            <p class="cdc-stats__foot is-muted" data-cbc-stat-suppliers-foot>
                <span class="dashicons dashicons-info"></span>
                <span>Još nema povezanih dobavljača</span>
            </p>
            <?php elseif ( $cbc_counts['error'] > 0 ) : ?>
            <p class="cdc-stats__foot" data-cbc-stat-suppliers-foot>
                <span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
                <span><strong><?php echo (int) $cbc_counts['error']; ?></strong> s greškom</span>
            </p>
            <?php else : ?>
            <p class="cdc-stats__foot is-ok" data-cbc-stat-suppliers-foot>
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Svi dobavljači su aktivni</span>
            </p>
            <?php endif; ?>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-products"></span>
                <div class="cdc-stats__copy">
                    <span>Sinkronizirani proizvodi</span>
                    <strong data-cbc-woo-total<?php echo $cbc_woo_total > 0 ? '' : ' class="is-empty"'; ?>>
                        <?php echo $cbc_woo_total > 0 ? (int) $cbc_woo_total : '&mdash;'; ?></strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-clock"></span>
                <span data-cbc-last-catalog><?php echo '' !== $cbc_last_sync ? esc_html( Runner::format_when( $cbc_last_sync ) ) : 'Dostupno nakon prve sinkronizacije'; ?></span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-update"></span>
                <div class="cdc-stats__copy">
                    <span>Zadnja sinkronizacija</span>
                    <strong data-cbc-last-sync-any<?php echo '' !== $cbc_last_sync ? '' : ' class="is-empty"'; ?>>
                        <?php echo '' !== $cbc_last_sync ? esc_html( Runner::format_when( $cbc_last_sync ) ) : '&mdash;'; ?>
                        </strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-clock"></span>
                <?php if ( '' !== $cbc_tested_at ) : ?>
                <span>Zadnja provjera veze:
                    <?php echo esc_html( mysql2date( 'j.n.Y. H:i', $cbc_tested_at ) ); ?></span>
                <?php else : ?>
                <span>Sinkronizacija još nije postavljena</span>
                <?php endif; ?>
            </p>
        </section>

        <section class="cdc-stats__card" data-cbc-stat-problems>
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-warning"></span>
                <div class="cdc-stats__copy">
                    <span>Problemi</span>
                    <strong data-cbc-stat-problems-total><?php echo (int) $cbc_counts['error']; ?></strong>
                </div>
            </div>
            <?php if ( $cbc_counts['error'] > 0 ) : ?>
            <p class="cdc-stats__foot" data-cbc-stat-problems-foot>
                <span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
                <span>Provjeri postavke veze</span>
            </p>
            <?php else : ?>
            <p class="cdc-stats__foot is-ok" data-cbc-stat-problems-foot>
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Bez problema</span>
            </p>
            <?php endif; ?>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-sync-progress.php'; ?>

    <div class="cdc-filter-bar">
        <div class="cdc-filters">
            <button type="button" class="cdc-btn cdc-btn--ghost active" data-filter="all" aria-pressed="true">
                <span>Svi <small>(<?php echo (int) $cbc_counts['total']; ?>)</small></span>
            </button>
            <button type="button" class="cdc-btn cdc-btn--ghost" data-filter="connected" aria-pressed="false">
                <span>Aktivni <small>(<?php echo (int) $cbc_counts['connected']; ?>)</small></span>
            </button>
            <button type="button" class="cdc-btn cdc-btn--ghost" data-filter="inactive" aria-pressed="false">
                <span>Neaktivni <small>(<?php echo (int) $cbc_counts['inactive']; ?>)</small></span>
            </button>
            <button type="button" class="cdc-btn cdc-btn--ghost" data-filter="error" aria-pressed="false">
                <span>Sa problemima <small>(<?php echo (int) $cbc_counts['error']; ?>)</small></span>
            </button>
        </div>
        <div class="cdc-search">
            <input type="search" placeholder="Pretraži dobavljače..." aria-label="Pretraži dobavljače">
            <button type="button" class="cdc-button" tabindex="-1" aria-hidden="true">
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
                <?php if ( ! empty( $cbc_license['is_active'] ) ) : ?>
                <span class="cdc-overview__badge is-active">Aktivna</span>
                <?php elseif ( ! empty( $cbc_license['is_expired'] ) ) : ?>
                <span class="cdc-overview__badge is-expired">Istekla</span>
                <?php else : ?>
                <span class="cdc-overview__badge is-missing">Nije aktivirana</span>
                <?php endif; ?>
            </div>
            <?php if ( ! empty( $cbc_license['is_active'] ) ) : ?>
            <p class="cdc-overview__empty">
                <?php
				echo esc_html(
					sprintf(
						/* translators: 1: plan name, 2: expiry date */
						__( '%1$s · Ističe %2$s', 'connect-by-code' ),
						(string) $cbc_license['plan'],
						(string) $cbc_license['expires_label']
					)
				);
				?>
            </p>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo esc_url( $cbc_license_url ); ?>">
                <span class="dashicons dashicons-admin-network"></span>
                Pregled licence
            </a>
            <?php elseif ( ! empty( $cbc_license['is_expired'] ) ) : ?>
            <p class="cdc-overview__empty">Licenca je istekla. Obnovite ključ kako biste nastavili sinkronizaciju.</p>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo esc_url( (string) ( $cbc_license['renew_url'] ?? $cbc_license_url ) ); ?>" target="_blank" rel="noopener noreferrer">
                <span class="dashicons dashicons-admin-network"></span>
                Obnovi licencu
            </a>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_license_url ); ?>">
                    Pregled licence
                </a>
            </div>
            <?php else : ?>
            <p class="cdc-overview__empty">Unesite licencni ključ kako biste otključali sinkronizaciju i primali
                ažuriranja dobavljača.</p>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo esc_url( $cbc_license_url ); ?>">
                <span class="dashicons dashicons-admin-network"></span>
                Aktiviraj licencu
            </a>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_license_url ); ?>">
                    Pregled licence
                </a>
            </div>
            <?php endif; ?>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-list-view"></span>
                <h2>Mapiranja</h2>
            </div>
            <?php if ( empty( $cbc_suppliers ) ) : ?>
            <p class="cdc-overview__empty">Mapiranja će biti dostupna nakon što dodate prvog dobavljača.</p>
            <?php else : ?>
            <div class="cdc-overview__progress">
                <?php foreach ( $cbc_suppliers as $cbc_row ) : ?>
                <?php $cbc_map_prog = Plugin_Settings::mapping_progress( $cbc_row ); ?>
                <div class="cdc-overview__progress-row">
                    <span><?php echo esc_html( $cbc_row['name'] ); ?></span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill<?php echo $cbc_map_prog['pct'] < 1 ? ' is-empty' : ''; ?>"
                            style="width:<?php echo (int) $cbc_map_prog['pct']; ?>%"></span>
                    </div>
                    <span
                        class="cdc-overview__data"><?php echo '' !== $cbc_map_prog['label'] ? esc_html( $cbc_map_prog['label'] ) : '&mdash;'; ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-suppliers' ) ); ?>">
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
                    <span>Katalog</span>
                    <span
                        class="cdc-overview__data" data-cbc-last-catalog><?php echo '' !== $cbc_last_sync ? esc_html( Runner::format_when( $cbc_last_sync ) ) : '&mdash;'; ?></span>
                </li>
                <li>
                    <span>Proizvodi u Woo</span>
                    <span
                        class="cdc-overview__data" data-cbc-woo-total-card><?php echo $cbc_woo_total > 0 ? (int) $cbc_woo_total : '&mdash;'; ?></span>
                </li>
            </ul>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-sync' ) ); ?>">
                    Sinkronizacija
                </a>
            </div>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-media-text"></span>
                <h2>Zadnja aktivnost</h2>
            </div>
            <div data-cbc-overview-activity data-cbc-empty="Još nema zapisa. Provjere veze pojavit će se ovdje.">
            <?php if ( empty( $cbc_activity ) ) : ?>
            <p class="cdc-overview__empty">Još nema zapisa. Provjere veze pojavit će se ovdje.</p>
            <?php else : ?>
            <ul class="cdc-overview__logs">
                <?php foreach ( $cbc_activity as $cbc_entry ) : ?>
                <li>
                    <span
                        class="cdc-overview__log-icon <?php echo ! empty( $cbc_entry['is_error'] ) ? 'is-error dashicons dashicons-warning' : 'is-ok dashicons dashicons-yes'; ?>"></span>
                    <span class="cdc-overview__log-label">
                        <span class="cdc-overview__log-title">
                            <?php echo esc_html( (string) $cbc_entry['title'] ); ?>
                        </span>
                        <span class="cdc-overview__log-sub">
                            <?php echo esc_html( (string) $cbc_entry['subtitle'] ); ?>
                        </span>
                    </span>
                    <strong><?php echo esc_html( (string) $cbc_entry['time'] ); ?></strong>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            </div>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_logs_url ); ?>">
                    Prikaži sve
                </a>
            </div>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>