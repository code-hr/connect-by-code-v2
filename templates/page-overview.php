<?php
/**
 * Pregled (Dashboard).
 *
 * @var array{ok: bool, version: string, worker: bool, error: string} $cbc_hub
 * @var array<string, mixed>                                           $cbc_license
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Logs\Log;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Pregled';
$cbc_head_subtitle = 'Dobavljači, mapiranja i sinkronizacija.';
$cbc_head_new_url  = ! empty( $cbc_license['is_active'] ) ? Wizard::url() : '';
$cbc_logs_url      = admin_url( 'admin.php?page=connect-by-code-logs' );
$cbc_license_url   = (string) $cbc_license['license_url'];
$cbc_rows          = Imports::rows();
$cbc_rows_products = array_sum( array_column( $cbc_rows, 'products' ) );
$cbc_last_import   = array( 'at' => 0, 'count' => 0, 'label' => '' );
$cbc_last_update   = array( 'at' => 0, 'count' => 0, 'label' => '' );
$cbc_rhythms       = array();

foreach ( $cbc_rows as $cbc_row ) {
	if ( (int) $cbc_row['imported_at'] > $cbc_last_import['at'] ) {
		$cbc_last_import = array(
			'at'    => (int) $cbc_row['imported_at'],
			'count' => (int) $cbc_row['imported'],
			'label' => (string) $cbc_row['label'],
		);
	}

	if ( (int) $cbc_row['updated_at'] > $cbc_last_update['at'] ) {
		$cbc_last_update = array(
			'at'    => (int) $cbc_row['updated_at'],
			'count' => (int) $cbc_row['updated'],
			'label' => (string) $cbc_row['label'],
		);
	}

	$cbc_rhythms[ implode( "\n", $cbc_row['rhythm_lines'] ) ] = $cbc_row['rhythm_lines'];
}

$cbc_rhythm_lines = 1 === count( $cbc_rhythms ) ? array_values( $cbc_rhythms )[0] : null;
$cbc_problems = Alerts::problems();
$cbc_activity  = Log::recent( 4 );
$cbc_paused    = Slots::paused();
?>
<div class="wrap">
    <?php include CBC_PATH . 'templates/partial-header.php'; ?>

    <?php
	if ( empty( $cbc_license['is_active'] ) ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = ! empty( $cbc_license['is_expired'] )
			? __( 'Licenca je istekla. Dok je ne obnoviš, dobavljači i sinkronizacija su zaključani.', 'connect-by-code' )
			: __( 'Upiši licencni ključ. Dok licenca nije aktivna, dobavljači i sinkronizacija su zaključani.', 'connect-by-code' );
		$cbc_notice_url       = License::page_url();
		$cbc_notice_url_label = __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_notice_url       = '';
	$cbc_notice_url_label = '';

	if ( ! $cbc_hub['ok'] ) {
		$cbc_notice_type    = 'warning';
		$cbc_notice_message = sprintf(
			/* translators: %s: error detail */
			__( 'Server za sinkronizaciju je nedostupan. %s', 'connect-by-code' ),
			$cbc_hub['error']
		);
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( ! $cbc_hub['worker'] ) {
		$cbc_notice_type    = 'warning';
		$cbc_notice_message = __( 'Pozadinski zadaci trgovine kasne. Poslovi čekaju dok se ne pokrenu.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

    <hr class="wp-header-end">

    <?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

    <div class="cdc-stats">
        <section class="cdc-stats__card" data-cbc-stat-suppliers>
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-groups"></span>
                <div class="cdc-stats__copy">
                    <span>Povezani dobavljači</span>
                    <strong data-cbc-stat-suppliers-total><?php echo esc_html( number_format_i18n( count( $cbc_rows ) ) ); ?></strong>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted" data-cbc-stat-suppliers-foot>
                <span class="dashicons dashicons-info"></span>
                <span>
                    <?php
					if ( array() !== $cbc_paused ) {
						/* translators: 1: working suppliers, 2: paused suppliers */
						echo esc_html( sprintf( __( 'Rade: %1$s · Pauzirani: %2$s', 'connect-by-code' ), number_format_i18n( count( $cbc_rows ) - count( $cbc_paused ) ), number_format_i18n( count( $cbc_paused ) ) ) );
					} else {
						echo esc_html( array() !== $cbc_rows ? __( 'Dobavljači sa spremljenim odabirom', 'connect-by-code' ) : __( 'Još nema povezanih dobavljača', 'connect-by-code' ) );
					}
					?>
                </span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-products"></span>
                <div class="cdc-stats__copy">
                    <span>Sinkronizirani proizvodi</span>
                    <?php if ( $cbc_rows_products > 0 ) : ?>
                    <strong data-cbc-woo-total><?php echo esc_html( number_format_i18n( $cbc_rows_products ) ); ?></strong>
                    <?php else : ?>
                    <strong data-cbc-woo-total class="is-empty">&mdash;</strong>
                    <?php endif; ?>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-clock"></span>
                <span><?php echo esc_html( $cbc_rows_products > 0 ? __( 'Povezani s dobavljačima u trgovini', 'connect-by-code' ) : __( 'Dostupno nakon prvog uvoza', 'connect-by-code' ) ); ?></span>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-update"></span>
                <div class="cdc-stats__copy">
                    <span>Zadnji uvoz</span>
                    <?php if ( $cbc_last_import['at'] > 0 ) : ?>
                    <strong><?php echo esc_html( Format::when( $cbc_last_import['at'] ) ); ?></strong>
                    <?php else : ?>
                    <strong class="is-empty">&mdash;</strong>
                    <?php endif; ?>
                </div>
            </div>
            <p class="cdc-stats__foot is-muted">
                <span class="dashicons dashicons-products"></span>
                <?php if ( $cbc_last_import['at'] > 0 ) : ?>
                <span>
                    <?php
					echo esc_html(
						sprintf(
							/* translators: 1: new products, 2: supplier name */
							__( '%1$s novih · %2$s', 'connect-by-code' ),
							number_format_i18n( $cbc_last_import['count'] ),
							$cbc_last_import['label']
						)
					);
					?>
                </span>
                <?php else : ?>
                <span>Novi proizvodi još nisu uvezeni</span>
                <?php endif; ?>
            </p>
        </section>

        <section class="cdc-stats__card">
            <div class="cdc-stats__top">
                <span class="cdc-stats__icon dashicons dashicons-warning"></span>
                <div class="cdc-stats__copy">
                    <span>Problemi</span>
                    <strong><?php echo esc_html( number_format_i18n( count( $cbc_problems ) ) ); ?></strong>
                </div>
            </div>
            <?php if ( array() !== $cbc_problems ) : ?>
            <p class="cdc-stats__foot">
                <span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
                <span><a href="<?php echo esc_url( add_query_arg( 'type', 'error', $cbc_logs_url ) ); ?>"><?php echo esc_html( ( '' !== $cbc_problems[0]['label'] ? $cbc_problems[0]['label'] . ': ' : '' ) . $cbc_problems[0]['title'] ); ?></a></span>
            </p>
            <?php else : ?>
            <p class="cdc-stats__foot is-ok">
                <span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
                <span>Bez problema</span>
            </p>
            <?php endif; ?>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-suppliers-filter.php'; ?>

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
            <ul class="cdc-overview__facts">
                <li>
                    <?php echo esc_html__( 'Tip licence:', 'connect-by-code' ); ?>
                    <?php echo esc_html( (string) $cbc_license['plan'] ); ?>
                </li>
                <li>
                    <?php echo esc_html__( 'Aktivirana:', 'connect-by-code' ); ?>
                    <?php echo esc_html( (string) $cbc_license['activated_label'] ); ?>
                </li>
                <li>
                    <?php echo esc_html__( 'Ističe:', 'connect-by-code' ); ?>
                    <?php echo esc_html( (string) $cbc_license['expires_label'] ); ?>
                </li>
            </ul>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_license_url ); ?>">
                    <?php echo esc_html__( 'Pregled licence', 'connect-by-code' ); ?>
                </a>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="cbc_license_deactivate">
                    <?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
                    <button class="cdc-btn cdc-btn--link" type="submit"
                        data-cdc-confirm-danger
                        data-cdc-confirm-title="<?php echo esc_attr__( 'Deaktiviraj licencu', 'connect-by-code' ); ?>"
                        data-cdc-confirm="<?php echo esc_attr__( 'Licenca će se ukloniti s ovog shopa. Sinkronizacija se gasi dok ponovno ne uneseš ključ.', 'connect-by-code' ); ?>"
                        data-cdc-confirm-ok="<?php echo esc_attr__( 'Deaktiviraj', 'connect-by-code' ); ?>">
                        <?php echo esc_html__( 'Deaktiviraj licencu', 'connect-by-code' ); ?>
                    </button>
                </form>
            </div>
            <?php elseif ( ! empty( $cbc_license['is_expired'] ) ) : ?>
            <p class="cdc-overview__empty">Licenca je istekla. Obnovite ključ kako biste nastavili sinkronizaciju.</p>
            <a class="cdc-btn cdc-btn--ghost cdc-btn--block cdc-overview__renew"
                href="<?php echo esc_url( (string) $cbc_license['renew_url'] ); ?>" target="_blank" rel="noopener noreferrer">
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
            <?php if ( array() !== $cbc_rows ) : ?>
            <ul class="cdc-overview__jobs">
                <?php foreach ( $cbc_rows as $cbc_row ) : ?>
                <li>
                    <span><?php echo esc_html( $cbc_row['label'] ); ?></span>
                    <span class="cdc-overview__data">
                        <?php
						echo esc_html(
							sprintf(
								/* translators: %s: selected / total categories */
								__( 'Kategorije: %s', 'connect-by-code' ),
								$cbc_row['mapping']['label']
							)
						);
						?>
                    </span>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else : ?>
            <p class="cdc-overview__empty">Mapiranja će biti dostupna nakon što dodate prvog dobavljača.</p>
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
                <?php if ( $cbc_hub['ok'] ) : ?>
                <span class="cdc-overview__badge is-active">Sinkronizacija radi</span>
                <?php else : ?>
                <span class="cdc-overview__badge is-missing">Server nedostupan</span>
                <?php endif; ?>
            </div>
            <ul class="cdc-overview__jobs">
                <li>
                    <span>Zadnje ažuriranje</span>
                    <span class="cdc-overview__data"><?php echo esc_html( $cbc_last_update['at'] > 0 ? Format::when( $cbc_last_update['at'] ) : '—' ); ?></span>
                </li>
                <li>
                    <span>Ažurirano</span>
                    <span class="cdc-overview__data">
                        <?php
						echo esc_html(
							$cbc_last_update['at'] > 0
								? sprintf(
									/* translators: 1: updated products, 2: supplier name */
									__( '%1$s · %2$s', 'connect-by-code' ),
									number_format_i18n( $cbc_last_update['count'] ),
									$cbc_last_update['label']
								)
								: '—'
						);
						?>
                    </span>
                </li>
                <li class="<?php echo is_array( $cbc_rhythm_lines ) ? 'is-rhythm' : ''; ?>">
                    <span>Raspored</span>
                    <?php if ( array() === $cbc_rows ) : ?>
                    <span class="cdc-overview__data">—</span>
                    <?php elseif ( is_array( $cbc_rhythm_lines ) ) : ?>
                    <span class="cdc-overview__data cdc-overview__rhythm">
                        <span><?php echo esc_html( $cbc_rhythm_lines[0] ); ?></span>
                        <span><?php echo esc_html( $cbc_rhythm_lines[1] ); ?></span>
                    </span>
                    <?php else : ?>
                    <span class="cdc-overview__data"><?php esc_html_e( 'Po dobavljaču, u tablici', 'connect-by-code' ); ?></span>
                    <?php endif; ?>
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
            <?php if ( array() !== $cbc_activity ) : ?>
            <ul class="cdc-overview__logs">
                <?php foreach ( $cbc_activity as $cbc_log ) : ?>
                <li>
                    <span class="cdc-overview__log-icon <?php echo $cbc_log['is_error'] ? 'is-error dashicons dashicons-warning' : 'is-ok dashicons dashicons-yes'; ?>"></span>
                    <span class="cdc-overview__log-label">
                        <span class="cdc-overview__log-title"><?php echo esc_html( '' !== $cbc_log['message'] ? $cbc_log['message'] : $cbc_log['title'] ); ?></span>
                        <span class="cdc-overview__log-sub"><?php echo esc_html( '' !== $cbc_log['label'] ? $cbc_log['label'] : $cbc_log['type_label'] ); ?></span>
                    </span>
                    <strong title="<?php echo esc_attr( Format::moment( (int) $cbc_log['time'] ) ); ?>"><?php echo esc_html( Format::when( (int) $cbc_log['time'] ) ); ?></strong>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else : ?>
            <p class="cdc-overview__empty">Još nema zapisa. Uvozi i ažuriranja proizvoda pojavit će se ovdje.</p>
            <?php endif; ?>
            <div class="cdc-overview__links">
                <a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $cbc_logs_url ); ?>">
                    Prikaži sve
                </a>
            </div>
        </section>
    </div>

    <?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
