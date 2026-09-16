<?php
/**
 * Pregled (Dashboard).
 *
 * Proizvodi, mapiranja, sinkronizacija i logovi nemaju izvor podataka do
 * sljedećih faza, pa te kartice prikazuju prazno stanje umjesto brojeva.
 *
 * @var \ConnectByCode\Suppliers\Supplier_Registry   $cbc_registry
 * @var \ConnectByCode\Suppliers\Supplier_Repository $cbc_repository
 *
 * @package ConnectByCode
 */

use ConnectByCode\Suppliers\Supplier_Repository;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Pregled';
$cbc_head_subtitle = 'Dobavljači, mapiranja i sinkronizacija.';
$cbc_head_new_url  = admin_url( 'admin.php?page=connect-by-code-suppliers' );

$cbc_counts    = $cbc_repository->status_counts();
$cbc_suppliers = $cbc_repository->all();
$cbc_activity  = $cbc_repository->recent_activity();
$cbc_tested_at = $cbc_repository->last_tested_at();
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
                    <strong><?php echo (int) $cbc_counts['total']; ?></strong>
                </div>
            </div>
            <?php if ( 0 === $cbc_counts['total'] ) : ?>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-info"></span>
                <span>Još nema povezanih dobavljača</span>
            </p>
            <?php elseif ( $cbc_counts['error'] > 0 ) : ?>
            <p class="cdc-stats__foot">
                <span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
                <span><strong><?php echo (int) $cbc_counts['error']; ?></strong> s greškom</span>
            </p>
            <?php else : ?>
            <p class="cdc-stats__foot is-ok">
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
                    <strong class="is-empty">&mdash;</strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-clock"></span>
                <span>Dostupno nakon prve sinkronizacije</span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-update"></span>
                <div class="cdc-stats__copy">
                    <span>Zadnja sinkronizacija</span>
                    <strong class="is-empty">&mdash;</strong>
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

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-warning"></span>
                <div class="cdc-stats__copy">
                    <span>Problemi</span>
                    <strong><?php echo (int) $cbc_counts['error']; ?></strong>
                </div>
            </div>
            <?php if ( $cbc_counts['error'] > 0 ) : ?>
            <p class="cdc-stats__foot">
                <span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
                <span>Provjeri postavke veze</span>
            </p>
            <?php else : ?>
            <p class="cdc-stats__foot is-ok">
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Bez problema</span>
            </p>
            <?php endif; ?>
        </section>
    </div>

    <div class="cdc-filter-bar">
        <div class="cdc-filters">
            <button class="cdc-btn cdc-btn--ghost active" data-filter="all">
                <span>Svi <small>(<?php echo (int) $cbc_counts['total']; ?>)</small></span>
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
                <span class="cdc-overview__badge is-missing">Nije aktivirana</span>
            </div>
            <p class="cdc-overview__empty">Unesite licencni ključ kako biste otključali sinkronizaciju i primali
                ažuriranja dobavljača.</p>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-license' ) ); ?>">
                <span class="dashicons dashicons-admin-network"></span>
                Aktiviraj licencu
            </a>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-license' ) ); ?>">
                    Pregled licence
                </a>
            </div>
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
                <div class="cdc-overview__progress-row">
                    <span><?php echo esc_html( $cbc_row['name'] ); ?></span>
                    <div class="cdc-overview__bar" aria-hidden="true">
                        <span class="cdc-overview__bar-fill is-empty"></span>
                    </div>
                    <span class="cdc-overview__data">&mdash;</span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-mappings' ) ); ?>">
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
                    <span class="cdc-overview__data">&mdash;</span>
                </li>
                <li>
                    <span>Puni katalog</span>
                    <span class="cdc-overview__data">&mdash;</span>
                </li>
                <li>
                    <span>Slike i opisi</span>
                    <span class="cdc-overview__data">&mdash;</span>
                </li>
            </ul>
            <p class="cdc-overview__empty">Zakazivanje poslova dolazi u sljedećoj fazi.</p>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-sync' ) ); ?>">
                    Pregled zakazanih poslova
                </a>
            </div>
        </section>

        <section class="cdc-overview__card">
            <div class="cdc-overview__head">
                <span class="cdc-overview__icon dashicons dashicons-media-text"></span>
                <h2>Zadnja aktivnost</h2>
            </div>
            <?php if ( empty( $cbc_activity ) ) : ?>
            <p class="cdc-overview__empty">Još nema zapisa. Provjere veze pojavit će se ovdje.</p>
            <?php else : ?>
            <ul class="cdc-overview__logs">
                <?php
				foreach ( $cbc_activity as $cbc_entry ) :
					$cbc_failed = Supplier_Repository::STATUS_ERROR === $cbc_entry['status'];
				?>
                <li>
                    <span
                        class="cdc-overview__log-icon <?php echo $cbc_failed ? 'is-error dashicons dashicons-warning' : 'is-ok dashicons dashicons-yes'; ?>"></span>
                    <span class="cdc-overview__log-label">
                        <span class="cdc-overview__log-title">
                            <?php echo $cbc_failed ? 'Greška pri spajanju' : 'Veza provjerena'; ?>
                        </span>
                        <span class="cdc-overview__log-sub">
                            <?php
							echo esc_html(
								$cbc_failed && '' !== $cbc_entry['message']
									? $cbc_entry['name'] . ' — ' . $cbc_entry['message']
									: $cbc_entry['name']
							);
							?>
                        </span>
                    </span>
                    <strong><?php echo esc_html( mysql2date( 'H:i', $cbc_entry['tested_at'] ) ); ?></strong>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link"
                    href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-logs' ) ); ?>">
                    Prikaži sve
                </a>
            </div>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>