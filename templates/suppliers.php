<?php
/**
 * Dobavljači: add a supplier, search and filter, bulk actions, the supplier table.
 *
 * @var list<array<string, mixed>>    $cbc_rows     Supplier_List::rows().
 * @var string                        $cbc_can_add  Why a supplier cannot be added now, or ''.
 * @var string[]                      $cbc_removing Suppliers being removed in the background.
 * @var array{0: string, 1: int}|null $cbc_done     Bulk action just done and how many suppliers.
 * @var array[]                       $cbc_results  Alerts of manual runs that ended, each shown once.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Dobavljači', 'connect-by-code' );
$cbc_head_subtitle = __( 'Povezani dobavljači, njihov raspored i stanje uvoza.', 'connect-by-code' );
$cbc_wizard_url    = Admin::url( Admin::NEW_PAGE );
$cbc_head_new_url  = '' === $cbc_can_add ? $cbc_wizard_url : '';
$cbc_post_url      = admin_url( 'admin-post.php' );
$cbc_done_texts    = array(
	/* translators: %s: number of suppliers */
	'added'   => __( 'Dobavljač je dodan (%s) i raspored je uključen. Ako si pokrenuo uvoz, napredak se vidi ispod.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'paused'  => __( 'Pauzirano dobavljača: %s. Raspored je isključen; uvoz pokrećeš ručno ili nastavkom rada.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'resumed' => __( 'Nastavljen rad dobavljača: %s. Raspored je uključen.', 'connect-by-code' ),
	/* translators: %s: number of suppliers */
	'deleted' => __( 'Obrisano dobavljača: %s. Njihovi proizvodi obrađuju se u pozadini.', 'connect-by-code' ),
);
$cbc_alerts        = array();

if ( null !== $cbc_done ) {
	$cbc_alerts[] = array( 'success', sprintf( $cbc_done_texts[ $cbc_done[0] ], number_format_i18n( $cbc_done[1] ) ) );
}
array_push( $cbc_alerts, ...array_values( $cbc_results ) );
if ( $cbc_removing ) {
	/* translators: %s: supplier names */
	$cbc_alerts[] = array( 'info', sprintf( __( 'Uklanjanje u tijeku: %s. Proizvodi se obrađuju u pozadini.', 'connect-by-code' ), implode( ', ', $cbc_removing ) ) );
}

// Status filter.
$cbc_status_count = array_count_values( array_map( static fn ( array $row ): string => $row['status']['key'], $cbc_rows ) );
$cbc_filters      = array(
	'all'       => array( __( 'Svi', 'connect-by-code' ), count( $cbc_rows ) ),
	'connected' => array( __( 'Aktivni', 'connect-by-code' ), $cbc_status_count['connected'] ?? 0 ),
	'inactive'  => array( __( 'Pauzirani', 'connect-by-code' ), $cbc_status_count['inactive'] ?? 0 ),
	'error'     => array( __( 'S problemima', 'connect-by-code' ), $cbc_status_count['error'] ?? 0 ),
);
$cbc_filter_label = static fn ( array $filter ): string => $filter[0] . ' (' . number_format_i18n( $filter[1] ) . ')';

// Bulk dialogs: id => [action, paused flag or null, icon, title, text, confirm button, danger].
$cbc_dialogs = array(
	'cbc-bulk-pause'  => array( 'cbc_suppliers_pause', '1', 'info', __( 'Pauzirati odabrane dobavljače?', 'connect-by-code' ), __( 'Raspored se isključuje: cijene, zalihe i katalog odabranih dobavljača više se ne osvježavaju sami. Proizvodi ostaju kakvi jesu; uvoz možeš pokrenuti ručno.', 'connect-by-code' ), __( 'Pauziraj', 'connect-by-code' ), false ),
	'cbc-bulk-resume' => array( 'cbc_suppliers_pause', '0', 'play', __( 'Nastaviti rad odabranih dobavljača?', 'connect-by-code' ), __( 'Raspored se uključuje, a pauza nakon uzastopnih grešaka se poništava. Sljedeći ciklusi kreću po rasporedu.', 'connect-by-code' ), __( 'Nastavi rad', 'connect-by-code' ), false ),
	'cbc-bulk-delete' => array( 'cbc_suppliers_delete', null, 'warning', __( 'Obrisati odabrane dobavljače?', 'connect-by-code' ), __( 'Profil, pristupni podaci, kategorije, marže i raspored brišu se trajno. Proizvodi ostaju u trgovini i obrađuju se u pozadini; zapisi u logu ostaju.', 'connect-by-code' ), __( 'Obriši', 'connect-by-code' ), true ),
);
$cbc_keep_choices = array(
	''     => array( __( 'Prema pravilu proizvoda svakog dobavljača', 'connect-by-code' ), __( 'Pravilo „Kada se ukloni dobavljač” iz Postavki (globalno ili dobavljača). Proizvod koji nudi i drugi dobavljač prelazi na njega.', 'connect-by-code' ) ),
	'keep' => array( __( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ), __( 'Cijena i zaliha ostaju zadnje upisane i više se ne osvježavaju. Proizvod koji nudi i drugi dobavljač prelazi na njega.', 'connect-by-code' ) ),
);

// Table.
$cbc_hint    = static fn ( string $text ): string => '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
$cbc_run_tip = __( 'Pokreni puni uvoz sada: katalog, zatim cijene i zalihe', 'connect-by-code' );
$cbc_busy    = __( 'Uvoz je u tijeku', 'connect-by-code' );
$cbc_points  = array(
	'code'       => __( 'Poveži XML, CSV ili JSON feed dobavljača', 'connect-by-code' ),
	'networking' => __( 'Poveži polja i kategorije s WooCommerceom', 'connect-by-code' ),
	'update'     => __( 'Katalog, cijene i zalihe osvježavaju se po rasporedu', 'connect-by-code' ),
);
?>
<div class="wrap cbc" data-cbc-root>
	<div class="suppliers">
		<div class="container">
			<div class="suppliers__inner">
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<?php
				foreach ( $cbc_alerts as list( $cbc_alert_type, $cbc_alert_message ) ) {
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>

				<hr class="wp-header-end">

				<?php include CBC_PATH . 'templates/partials/progress.php'; ?>

				<div class="suppliers__add">
					<div class="suppliers__card">
						<div class="suppliers__card-head">
							<span class="suppliers__card-icon suppliers__card-icon--plus" aria-hidden="true"></span>
							<div class="suppliers__card-text">
								<h3><?php echo esc_html__( 'Dodaj novog dobavljača', 'connect-by-code' ); ?></h3>
								<p><?php echo esc_html__( 'Poveži novog dobavljača i proširi ponudu proizvoda.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="suppliers__card-actions">
							<?php if ( '' === $cbc_can_add ) : ?>
							<a class="btn btn--primary btn--plus" href="<?php echo esc_url( $cbc_wizard_url ); ?>"><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></a>
							<?php else : ?>
							<button type="button" class="btn btn--primary btn--plus" disabled aria-describedby="cbc-add-blocked"><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></button>
							<a class="btn btn--link" href="<?php echo esc_url( License::is_active() ? Links::PRICING : License::page_url() ); ?>">
								<?php echo esc_html( License::is_active() ? __( 'Prijeđi na veći plan', 'connect-by-code' ) : __( 'Licenca', 'connect-by-code' ) ); ?>
							</a>
							<?php endif; ?>
							<a class="btn btn--link" href="<?php echo esc_url( Links::SUPPLIERS ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Pogledaj podržane dobavljače', 'connect-by-code' ); ?></a>
						</div>
						<?php if ( '' !== $cbc_can_add ) : ?>
						<p class="suppliers__card-note" id="cbc-add-blocked"><?php echo esc_html( $cbc_can_add ); ?></p>
						<?php endif; ?>
					</div>
					<div class="suppliers__card">
						<div class="suppliers__card-head">
							<span class="suppliers__card-icon suppliers__card-icon--book" aria-hidden="true"></span>
							<div class="suppliers__card-text">
								<h3><?php echo esc_html__( 'Vodič', 'connect-by-code' ); ?></h3>
								<p><?php echo esc_html__( 'Detaljne upute za povezivanje i postavke dobavljača.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="suppliers__card-actions">
							<a class="btn btn--ghost btn--document" href="<?php echo esc_url( Links::GUIDE ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Pogledaj vodič', 'connect-by-code' ); ?></a>
							<a class="btn btn--link" href="<?php echo esc_url( Links::CONTACT ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Otvori centar za podršku', 'connect-by-code' ); ?></a>
						</div>
					</div>
				</div>

				<div class="suppliers__tools" data-supplier-tools>
					<div class="search">
						<input type="search" placeholder="<?php echo esc_attr__( 'Pretraži dobavljače...', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Pretraži dobavljače', 'connect-by-code' ); ?>" data-supplier-search>
					</div>
					<div class="suppliers__bulk" data-supplier-bulk hidden>
						<button type="button" class="btn btn--ghost btn--pause" data-supplier-dialog="cbc-bulk-pause"><?php echo esc_html__( 'Pauziraj', 'connect-by-code' ); ?></button>
						<button type="button" class="btn btn--ghost btn--play" data-supplier-dialog="cbc-bulk-resume"><?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
						<button type="button" class="btn btn--danger btn--trash" data-supplier-dialog="cbc-bulk-delete"><?php echo esc_html__( 'Obriši', 'connect-by-code' ); ?></button>
					</div>
					<div class="dropdown suppliers__filter" data-cbc-dropdown data-supplier-filter>
						<button type="button" class="dropdown__trigger" aria-haspopup="listbox" aria-expanded="false" data-cbc-dropdown-trigger>
							<span data-cbc-dropdown-label><?php echo esc_html( $cbc_filter_label( $cbc_filters['all'] ) ); ?></span>
						</button>
						<ul class="dropdown__menu" role="listbox">
							<?php foreach ( $cbc_filters as $cbc_filter => $cbc_filter_view ) : ?>
							<li<?php echo 'all' === $cbc_filter ? ' class="is-selected"' : ''; ?> role="option" data-value="<?php echo esc_attr( $cbc_filter ); ?>" aria-selected="<?php echo 'all' === $cbc_filter ? 'true' : 'false'; ?>"><?php echo esc_html( $cbc_filter_label( $cbc_filter_view ) ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>

				<?php foreach ( $cbc_dialogs as $cbc_dialog_id => list( $cbc_action, $cbc_paused, $cbc_icon, $cbc_title, $cbc_text, $cbc_ok, $cbc_danger ) ) : ?>
				<dialog class="confirm<?php echo $cbc_danger ? ' confirm--danger' : ''; ?>" id="<?php echo esc_attr( $cbc_dialog_id ); ?>" aria-labelledby="<?php echo esc_attr( $cbc_dialog_id ); ?>-title">
					<form class="confirm__box" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( $cbc_action ); ?>">
						<?php if ( null !== $cbc_paused ) : ?>
						<input type="hidden" name="cbc_paused" value="<?php echo esc_attr( $cbc_paused ); ?>">
						<?php endif; ?>
						<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce', true, true ); ?>
						<div data-supplier-fields></div>
						<button type="button" class="confirm__close" aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>" data-cbc-dialog-close></button>
						<div class="confirm__head">
							<span class="confirm__icon confirm__icon--<?php echo esc_attr( $cbc_icon ); ?>" aria-hidden="true"></span>
							<h1 id="<?php echo esc_attr( $cbc_dialog_id ); ?>-title"><?php echo esc_html( $cbc_title ); ?></h1>
						</div>
						<p><?php echo esc_html( $cbc_text ); ?></p>
						<p data-supplier-names></p>
						<?php if ( $cbc_danger ) : ?>
						<fieldset class="pick">
							<legend><?php echo esc_html__( 'Proizvodi odabranih dobavljača', 'connect-by-code' ); ?></legend>
							<?php foreach ( $cbc_keep_choices as $cbc_choice => list( $cbc_choice_title, $cbc_choice_text ) ) : ?>
							<label class="pick__option">
								<input type="radio" name="cbc_products" value="<?php echo esc_attr( $cbc_choice ); ?>"<?php checked( '', $cbc_choice ); ?>>
								<span>
									<strong><?php echo esc_html( $cbc_choice_title ); ?></strong>
									<small><?php echo esc_html( $cbc_choice_text ); ?></small>
								</span>
							</label>
							<?php endforeach; ?>
						</fieldset>
						<?php endif; ?>
						<div class="confirm__actions">
							<button type="button" class="btn btn--ghost" data-cbc-dialog-close><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></button>
							<button type="submit" class="btn <?php echo $cbc_danger ? 'btn--danger' : 'btn--primary'; ?>"><?php echo esc_html( $cbc_ok ); ?></button>
						</div>
					</form>
				</dialog>
				<?php endforeach; ?>

				<table class="table suppliers__table" data-supplier-table>
					<thead>
						<tr>
							<th class="suppliers__check"><input type="checkbox" aria-label="<?php echo esc_attr__( 'Označi sve', 'connect-by-code' ); ?>" data-supplier-check-all></th>
							<th class="suppliers__name"><?php echo esc_html__( 'Dobavljač', 'connect-by-code' ); ?></th>
							<th class="suppliers__source"><?php echo esc_html__( 'Izvor', 'connect-by-code' ); ?></th>
							<th class="suppliers__products"><?php echo esc_html__( 'Proizvodi', 'connect-by-code' ); ?></th>
							<th class="suppliers__warnings"><?php echo esc_html__( 'Upozorenja', 'connect-by-code' ); ?></th>
							<th class="suppliers__cycle"><?php echo esc_html__( 'Cijene i zalihe', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Zadnji uspješan ciklus cijena i zaliha i kad kreće sljedeći.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
							<th class="suppliers__cycle"><?php echo esc_html__( 'Sadržaj', 'connect-by-code' ); ?> <?php echo $cbc_hint( __( 'Zadnji uspješan ciklus sadržaja kataloga (nazivi, opisi, kategorije) i kad kreće sljedeći.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint. ?></th>
							<th class="suppliers__schedule"><?php echo esc_html__( 'Raspored', 'connect-by-code' ); ?></th>
							<th class="suppliers__status"><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></th>
							<th class="suppliers__actions"></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $cbc_rows as $cbc_row ) :
							$cbc_cycles = $cbc_row['cycles'];
							$cbc_busy_r = $cbc_row['progress']['running'];
							?>
						<tr class="is-clickable" data-href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" data-supplier-id="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-status="<?php echo esc_attr( $cbc_row['status']['key'] ); ?>" data-name="<?php echo esc_attr( $cbc_row['label'] ); ?>">
							<td class="suppliers__check"><input type="checkbox" value="<?php echo esc_attr( $cbc_row['id'] ); ?>" aria-label="<?php echo esc_attr( $cbc_row['label'] ); ?>" data-supplier-check></td>
							<td class="suppliers__name">
								<a href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>">
									<?php if ( '' !== $cbc_row['logo'] ) : ?>
									<img src="<?php echo esc_url( $cbc_row['logo'] ); ?>" alt="">
									<?php endif; ?>
									<?php echo esc_html( $cbc_row['label'] ); ?>
								</a>
							</td>
							<td class="suppliers__source"><?php echo esc_html( '' !== $cbc_row['source'] ? $cbc_row['source'] : '—' ); ?></td>
							<td class="suppliers__products"><?php echo esc_html( $cbc_row['products'] > 0 ? number_format_i18n( $cbc_row['products'] ) : '—' ); ?></td>
							<td class="suppliers__warnings"<?php echo $cbc_row['warnings'] ? ' title="' . esc_attr( implode( "\n", $cbc_row['warnings'] ) ) . '"' : ''; ?>><?php echo esc_html( $cbc_row['warnings'] ? number_format_i18n( count( $cbc_row['warnings'] ) ) : '—' ); ?></td>
							<?php foreach ( array( 'offer', 'content' ) as $cbc_kind ) : ?>
							<td class="suppliers__cycle">
								<span class="suppliers__last"><?php echo esc_html( $cbc_cycles[ $cbc_kind ]['last'] ?? '—' ); ?></span>
								<?php if ( '' !== ( $cbc_cycles[ $cbc_kind ]['next'] ?? '' ) ) : ?>
								<span class="suppliers__next"><?php echo esc_html( $cbc_cycles[ $cbc_kind ]['next'] ); ?></span>
								<?php endif; ?>
							</td>
							<?php endforeach; ?>
							<td class="suppliers__schedule">
								<?php if ( $cbc_row['enabled'] ) : ?>
								<?php /* translators: %s: interval */ ?>
								<span><?php echo esc_html( sprintf( __( 'Cijene %s', 'connect-by-code' ), $cbc_cycles['offer']['every'] ) ); ?></span>
								<?php /* translators: %s: interval */ ?>
								<span><?php echo esc_html( sprintf( __( 'Sadržaj %s', 'connect-by-code' ), $cbc_cycles['content']['every'] ) ); ?></span>
								<?php else : ?>
								<span><?php echo esc_html__( 'Isključen', 'connect-by-code' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="suppliers__status <?php echo esc_attr( $cbc_row['status']['class'] ); ?>"<?php echo '' !== $cbc_row['status']['title'] ? ' title="' . esc_attr( '' !== $cbc_row['error'] ? $cbc_row['error'] : $cbc_row['status']['title'] ) . '"' : ''; ?>>
								<span><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
							</td>
							<td class="suppliers__actions">
								<div class="suppliers__buttons">
									<span class="suppliers__tip" data-tooltip="<?php echo esc_attr__( 'Otvori dobavljača', 'connect-by-code' ); ?>">
										<a class="btn btn--ghost btn--edit suppliers__button" href="<?php echo esc_url( $cbc_row['edit_url'] ); ?>" aria-label="<?php echo esc_attr__( 'Otvori dobavljača', 'connect-by-code' ); ?>"></a>
									</span>
									<?php if ( ! empty( $cbc_cycles ) ) : ?>
									<span class="suppliers__tip" data-tooltip="<?php echo esc_attr( $cbc_busy_r ? $cbc_busy : $cbc_run_tip ); ?>">
										<button type="button" class="btn btn--ghost btn--update suppliers__button<?php echo $cbc_busy_r ? ' is-running' : ''; ?>" aria-label="<?php echo esc_attr( $cbc_run_tip ); ?>" data-cbc-run="<?php echo esc_attr( $cbc_row['id'] ); ?>" data-cbc-run-kind="full"<?php disabled( $cbc_busy_r ); ?>></button>
									</span>
									<?php endif; ?>
								</div>
							</td>
						</tr>
						<?php endforeach; ?>
						<?php if ( array() !== $cbc_rows ) : ?>
						<tr class="suppliers__no-match" data-supplier-empty hidden>
							<td colspan="10"><?php echo esc_html__( 'Nema dobavljača koji odgovaraju ovom filteru.', 'connect-by-code' ); ?></td>
						</tr>
						<?php else : ?>
						<tr>
							<td class="suppliers__empty" colspan="10">
								<div class="suppliers__intro">
									<img src="<?php echo esc_url( CBC_URL . 'assets/img/illustrations/empty-suppliers.webp' ); ?>" alt="">
									<div class="suppliers__intro-text">
										<strong><?php echo esc_html__( 'Još nema povezanih dobavljača', 'connect-by-code' ); ?></strong>
										<p><?php echo esc_html__( 'Dodaj prvog dobavljača i Connect by CODE. će u tvojoj trgovini održavati njegov katalog, cijene i zalihe.', 'connect-by-code' ); ?></p>
										<div class="suppliers__intro-actions">
											<?php if ( '' === $cbc_can_add ) : ?>
											<a class="btn btn--primary btn--plus" href="<?php echo esc_url( $cbc_wizard_url ); ?>"><?php echo esc_html__( 'Dodaj dobavljača', 'connect-by-code' ); ?></a>
											<?php else : ?>
											<a class="btn btn--primary" href="<?php echo esc_url( License::page_url() ); ?>"><?php echo esc_html__( 'Licenca', 'connect-by-code' ); ?></a>
											<?php endif; ?>
										</div>
										<ul class="suppliers__points">
											<?php foreach ( $cbc_points as $cbc_point_icon => $cbc_point ) : ?>
											<li class="suppliers__point suppliers__point--<?php echo esc_attr( $cbc_point_icon ); ?>"><?php echo esc_html( $cbc_point ); ?></li>
											<?php endforeach; ?>
										</ul>
									</div>
								</div>
							</td>
						</tr>
						<?php endif; ?>
					</tbody>
				</table>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>
