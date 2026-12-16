<?php
/**
 * Tab Raspored — intervali na serveru i ručno pokretanje po dobavljaču.
 *
 * @var list<array<string, mixed>> $cbc_rows
 * @var string                     $cbc_schedule_return Supplier whose page shows this table, optional.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Imports;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Admin\Wizard;
use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_can_run         = License::is_active();
$cbc_soon            = __( 'uskoro', 'connect-by-code' );
$cbc_when            = static fn ( int $ts ): string => $ts > 0 && $ts <= time() ? $cbc_soon : Format::when( $ts );
// What the next refresh waits for, in its tooltip: the same line, no new elements.
$cbc_waits = static function ( array $plan, int $next, int $resume ): string {
	$why = array(
		'paused'   => __( 'Dobavljač je pauziran.', 'connect-by-code' ),
		'license'  => __( 'Licenca nije aktivna.', 'connect-by-code' ),
		'plan'     => __( 'Dobavljač je izvan broja dobavljača u paketu.', 'connect-by-code' ),
		'supplier' => __( 'Čeka dopušteni razmak poziva dobavljača ili novi pokušaj.', 'connect-by-code' ),
	);
	$out = array( __( 'Sljedeće osvježavanje', 'connect-by-code' ) );

	if ( isset( $why[ (string) ( $plan['waits'] ?? '' ) ] ) ) {
		$out[] = $why[ (string) $plan['waits'] ];
	}

	if ( $resume > time() ) {
		/* translators: %s: time a waiting job goes on */
		$out[] = sprintf( __( 'Nastavlja se %s.', 'connect-by-code' ), Format::when( $resume ) );
	} elseif ( $next > 0 && $next < time() - 5 * MINUTE_IN_SECONDS && '' === (string) ( $plan['waits'] ?? '' ) ) {
		/* translators: %s: how long ago the refresh was due */
		$out[] = sprintf( __( 'Kasni %s: pozadinski zadaci čekaju posjet trgovini ili cron hostinga.', 'connect-by-code' ), human_time_diff( $next ) );
	}

	return implode( ' ', $out );
};
$cbc_schedule_return = isset( $cbc_schedule_return ) ? (string) $cbc_schedule_return : '';
?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-page-sync__jobs">
	<input type="hidden" name="action" value="cbc_save_schedule">
	<?php if ( '' !== $cbc_schedule_return ) : ?>
	<input type="hidden" name="cbc_return" value="<?php echo esc_attr( $cbc_schedule_return ); ?>">
	<?php endif; ?>
	<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>

	<div class="cdc-tab-head">
		<span class="dashicons dashicons-update cdc-tab-head__icon" aria-hidden="true"></span>
		<div>
			<h2><?php echo esc_html( '' !== $cbc_schedule_return ? __( 'Sinkronizacija', 'connect-by-code' ) : __( 'Dobavljači', 'connect-by-code' ) ); ?></h2>
			<p><?php echo esc_html__( 'Odaberi koliko često server preuzima katalog te cijene i zalihe. Trgovina upisuje nove proizvode i izmjene.', 'connect-by-code' ); ?></p>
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
					<th class="cdc-data-table__actions"><?php echo esc_html__( 'Pokreni', 'connect-by-code' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( array() === $cbc_rows ) : ?>
				<tr class="cdc-data-table__empty-row">
					<td colspan="6">
						<div class="cdc-data-table__empty">
							<strong><?php echo esc_html__( 'Još nema dobavljača', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Dodajte dobavljača pa ovdje podesite raspored i pokrenite uvoz.', 'connect-by-code' ); ?></p>
							<?php if ( $cbc_can_run ) : ?>
							<a href="<?php echo esc_url( Wizard::url() ); ?>" class="cdc-btn cdc-btn--primary"><?php echo esc_html__( 'Novi dobavljač', 'connect-by-code' ); ?></a>
							<?php endif; ?>
						</div>
					</td>
				</tr>
				<?php else : ?>
					<?php
					foreach ( $cbc_rows as $cbc_row ) :
						$cbc_id       = (string) $cbc_row['id'];
						$cbc_plan     = is_array( $cbc_row['schedule'] ) ? $cbc_row['schedule'] : null;
						$cbc_busy     = is_array( $cbc_row['import'] ) && $cbc_row['import']['busy'];
						$cbc_kind     = $cbc_busy ? (string) $cbc_row['import']['kind'] : '';
						$cbc_selected = (int) $cbc_row['mapping']['selected'];
						$cbc_ready    = array(
							array(
								null !== $cbc_plan && 'connected' === $cbc_plan['connection'],
								null === $cbc_plan ? __( 'Server se trenutno ne javlja', 'connect-by-code' ) : ( 'connected' === $cbc_plan['connection'] ? __( 'Veza u redu', 'connect-by-code' ) : __( 'Veza nije spremna', 'connect-by-code' ) ),
							),
							array(
								$cbc_selected > 0,
								$cbc_selected > 0
									/* translators: %s: number of categories */
									? sprintf( _n( '%s kategorija u odabiru', '%s kategorija u odabiru', $cbc_selected, 'connect-by-code' ), number_format_i18n( $cbc_selected ) )
									: __( 'Nema odabranih kategorija', 'connect-by-code' ),
							),
							array(
								null !== $cbc_plan && 'ready' === $cbc_plan['catalog'],
								null !== $cbc_plan && 'ready' === $cbc_plan['catalog'] ? __( 'Katalog je spreman', 'connect-by-code' ) : __( 'Server osvježava katalog', 'connect-by-code' ),
							),
						);
						$cbc_lines    = array(
							array( 'category', __( 'Katalog na serveru', 'connect-by-code' ), null !== $cbc_plan ? $cbc_plan['catalog_at'] : 0, null !== $cbc_plan ? $cbc_plan['next_catalog'] : 0, null !== $cbc_plan ? $cbc_waits( $cbc_plan, (int) $cbc_plan['next_catalog'], (int) ( $cbc_plan['resume_catalog'] ?? 0 ) ) : __( 'Sljedeće osvježavanje', 'connect-by-code' ) ),
							array( 'tag', __( 'Cijene i zalihe na serveru', 'connect-by-code' ), null !== $cbc_plan ? $cbc_plan['offers_at'] : 0, null !== $cbc_plan ? $cbc_plan['next_offers'] : 0, null !== $cbc_plan ? $cbc_waits( $cbc_plan, (int) $cbc_plan['next_offers'], (int) ( $cbc_plan['resume_offers'] ?? 0 ) ) : __( 'Sljedeće osvježavanje', 'connect-by-code' ) ),
						);
						?>
				<tr class="cdc-sync-table__row" data-supplier-id="<?php echo esc_attr( $cbc_id ); ?>">
					<td class="cdc-data-table__name">
						<div class="cdc-sync-table__who">
							<?php if ( '' !== $cbc_row['logo'] ) : ?>
							<img src="<?php echo esc_url( Sources::logo_url( (string) $cbc_row['logo'] ) ); ?>" alt="" width="28" height="28">
							<?php endif; ?>
							<div>
								<a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>"><?php echo esc_html( $cbc_row['label'] ); ?></a>
							</div>
						</div>
					</td>
					<td>
						<?php
						$cbc_dd_name    = 'cbc_schedule[' . $cbc_id . '][catalog]';
						$cbc_dd_id      = '';
						$cbc_dd_value   = null !== $cbc_plan ? $cbc_plan['catalog_every'] : Settings::get()['catalog_every'];
						$cbc_dd_choices = Settings::catalog_intervals();
						include CBC_PATH . 'templates/partial-dropdown.php';
						?>
					</td>
					<td>
						<?php
						$cbc_dd_name    = 'cbc_schedule[' . $cbc_id . '][offers]';
						$cbc_dd_id      = '';
						$cbc_dd_value   = null !== $cbc_plan ? $cbc_plan['offers_every'] : Settings::get()['offers_every'];
						$cbc_dd_choices = Settings::offer_intervals();
						include CBC_PATH . 'templates/partial-dropdown.php';
						?>
					</td>
					<td class="cdc-sync-table__when">
						<?php foreach ( $cbc_lines as $cbc_line ) : ?>
						<div>
							<span class="dashicons dashicons-<?php echo esc_attr( $cbc_line[0] ); ?>" tabindex="0"
								data-tooltip="<?php echo esc_attr( $cbc_line[1] ); ?>" aria-label="<?php echo esc_attr( $cbc_line[1] ); ?>"></span>
							<strong tabindex="0" data-tooltip="<?php echo esc_attr__( 'Zadnje osvježavanje', 'connect-by-code' ); ?>"><?php echo esc_html( Format::when( (int) $cbc_line[2] ) ); ?></strong>
							<span class="cdc-sync-table__when-sep" aria-hidden="true">→</span>
							<small tabindex="0" data-tooltip="<?php echo esc_attr( $cbc_line[4] ); ?>"><?php echo esc_html( $cbc_when( (int) $cbc_line[3] ) ); ?></small>
						</div>
						<?php endforeach; ?>
					</td>
					<td>
						<ul class="cdc-sync-table__ready">
							<?php foreach ( $cbc_ready as $cbc_check ) : ?>
							<li class="<?php echo $cbc_check[0] ? 'is-ok' : 'is-missing'; ?>">
								<span class="dashicons dashicons-<?php echo $cbc_check[0] ? 'yes' : 'warning'; ?>" tabindex="0"
									data-tooltip="<?php echo esc_attr( $cbc_check[1] ); ?>" aria-label="<?php echo esc_attr( $cbc_check[1] ); ?>"></span>
							</li>
							<?php endforeach; ?>
						</ul>
					</td>
					<td class="cdc-data-table__actions">
						<?php if ( '' !== $cbc_row['paused'] ) : ?>
						<a class="cdc-sync-table__paused" href="<?php echo esc_url( Supplier_Page::url( $cbc_id, 'settings' ) ); ?>"
							data-tooltip="<?php echo esc_attr( $cbc_row['status']['title'] ); ?>"><?php echo esc_html__( 'Pauziran', 'connect-by-code' ); ?></a>
						<?php elseif ( $cbc_can_run ) : ?>
						<div class="cdc-table-actions">
							<?php
							foreach ( Imports::buttons() as $cbc_button_kind => $cbc_button ) :
								$cbc_tip = $cbc_busy ? Imports::running_tip( (string) $cbc_row['import']['label'] ) : $cbc_button['tip'];
								?>
							<span class="cdc-table-actions__hit" data-tooltip="<?php echo esc_attr( $cbc_tip ); ?>" data-cbc-import-tip>
								<button type="button" class="cdc-btn cdc-btn--ghost cdc-table-actions__btn<?php echo $cbc_kind === $cbc_button_kind ? ' is-running' : ''; ?>"
									data-cbc-import-start="<?php echo esc_attr( $cbc_id ); ?>" data-cbc-import-kind="<?php echo esc_attr( $cbc_button_kind ); ?>"
									data-cbc-import-label="<?php echo esc_attr( $cbc_button['label'] ); ?>" data-cbc-import-hint="<?php echo esc_attr( $cbc_button['tip'] ); ?>"
									aria-label="<?php echo esc_attr( $cbc_button['label'] ); ?>" <?php disabled( $cbc_busy ); ?>>
									<span class="dashicons dashicons-<?php echo esc_attr( $cbc_button['icon'] ); ?>" aria-hidden="true"></span>
								</button>
							</span>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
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
