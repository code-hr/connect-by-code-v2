<?php
/**
 * Postavke: the plugin's global settings, one tab at a time (Settings_Page). Each tab is one form
 * that saves only its own keys (cbc_settings_save); nothing runs when it is saved.
 *
 * @var string     $cbc_settings_tab
 * @var array      $cbc_settings Settings::all().
 * @var string     $cbc_saved    '1' after a save.
 * @var int|null   $cbc_cleaned  Temp files deleted, after the cleanup.
 * @var string     $cbc_error    Why the last save was refused, or ''.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Access;
use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Pricing;
use ConnectByCode\License\License;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = __( 'Postavke', 'connect-by-code' );
$cbc_head_subtitle = __( 'Pravila za proizvode i početne vrijednosti novih dobavljača. Spremanje ništa ne pokreće: pravila vrijede od sljedećeg ciklusa uvoza.', 'connect-by-code' );
$cbc_post_url      = admin_url( 'admin-post.php' );
$cbc_hidden        = static function ( string $tab ): void {
	echo '<input type="hidden" name="action" value="cbc_settings_save" data-cbc-keep><input type="hidden" name="cbc_tab" value="' . esc_attr( $tab ) . '">';
	wp_nonce_field( Admin::NONCE, 'cbc_nonce' );
};
$cbc_foot          = static function (): void {
	echo '<div class="supplier__foot"><p class="supplier__note" data-cbc-dirty-note hidden>' . esc_html__( 'Imaš nespremljene promjene.', 'connect-by-code' ) . '</p><button type="submit" class="btn btn--primary btn--saved">' . esc_html__( 'Spremi', 'connect-by-code' ) . '</button></div>';
};
$cbc_pct           = static fn( $v ): string => null === $v ? '' : rtrim( rtrim( number_format( (float) $v * 100, 2, '.', '' ), '0' ), '.' );
$cbc_offers        = Offers::licensed( License::allows_offers() );
// Access and the uninstall switch: shown to everyone with access, changed only by an administrator.
$cbc_admin         = current_user_can( Admin::ADMIN );
$cbc_alerts        = array(
	array( 'error', $cbc_error ),
	array( 'success', '1' === $cbc_saved ? __( 'Spremljeno. Promjena vrijedi od sljedećeg ciklusa uvoza; postojeći proizvodi se sada ne mijenjaju.', 'connect-by-code' ) : '' ),
	/* translators: %d: number of files */
	array( 'success', null !== $cbc_cleaned ? sprintf( _n( 'Obrisana je %d privremena datoteka.', 'Obrisano je privremenih datoteka: %d.', $cbc_cleaned, 'connect-by-code' ), $cbc_cleaned ) : '' ),
);
?>
<div class="wrap cbc" data-cbc-root>
	<div class="supplier supplier--global">
		<div class="container">
			<div class="supplier__inner">
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<?php
				foreach ( $cbc_alerts as [ $cbc_alert_type, $cbc_alert_message ] ) {
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>
				<div data-cbc-save-error hidden></div>

				<hr class="wp-header-end">

				<ul class="supplier__tabs">
					<?php foreach ( Settings_Page::tabs() as $cbc_tab => $cbc_label ) : ?>
					<li<?php echo $cbc_settings_tab === $cbc_tab ? ' class="is-active"' : ''; ?>>
						<a class="supplier__tab supplier__tab--<?php echo esc_attr( $cbc_tab ); ?>" href="<?php echo esc_url( Settings_Page::url( $cbc_tab ) ); ?>" data-settings-tab="<?php echo esc_attr( $cbc_tab ); ?>"<?php echo $cbc_settings_tab === $cbc_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $cbc_label ); ?></a>
					</li>
					<?php endforeach; ?>
				</ul>

				<?php if ( 'products' === $cbc_settings_tab ) : ?>
				<form class="settings settings--products" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
					<?php
					$cbc_hidden( 'products' );
					$cbc_rule_values = $cbc_settings;
					?>
					<p class="supplier__note"><?php echo esc_html__( 'Vrijede za svakog dobavljača koji koristi globalne postavke. Dobavljač može imati vlastita pravila na svojoj kartici Postavke.', 'connect-by-code' ); ?></p>
					<?php include CBC_PATH . 'templates/partials/product-rules.php'; ?>
					<?php $cbc_foot(); ?>
				</form>

				<?php elseif ( 'prices' === $cbc_settings_tab ) : ?>
				<form class="settings settings--prices" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
					<?php $cbc_hidden( 'prices' ); ?>
					<div class="panel panel--money">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Početne vrijednosti novih dobavljača', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Predpopunjavaju čarobnjak novog dobavljača. Postojeći dobavljači zadržavaju svoje marže, pravilo i pravila cijene (kartica Ponuda); marže po kategoriji, brendu i artiklu su na stranici dobavljača.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<div class="panel__row">
								<label for="cbc-settings-margin"><?php echo esc_html__( 'Zadana marža', 'connect-by-code' ); ?></label>
								<div class="suffix">
									<input type="number" id="cbc-settings-margin" name="margin" min="0" max="999" step="any" value="<?php echo esc_attr( $cbc_pct( $cbc_settings['margin'] ) ); ?>">
									<span>%</span>
								</div>
								<p><?php echo esc_html__( 'Prazno: marža se upisuje u čarobnjaku.', 'connect-by-code' ); ?></p>
							</div>
							<fieldset class="pick">
								<legend><?php echo esc_html__( 'Pravilo za zajedničke proizvode', 'connect-by-code' ); ?></legend>
								<label class="pick__option">
									<input type="radio" name="winner_rule" value="price" <?php checked( $cbc_settings['winner_rule'], 'price' ); ?>>
									<span><strong><?php echo esc_html__( 'Najniža nabavna cijena', 'connect-by-code' ); ?></strong>
									<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najjeftinija; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
								</label>
								<label class="pick__option">
									<input type="radio" name="winner_rule" value="dearest" <?php checked( $cbc_settings['winner_rule'], 'dearest' ); ?>>
									<span><strong><?php echo esc_html__( 'Najviša nabavna cijena', 'connect-by-code' ); ?></strong>
									<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najskuplja; kod iste cijene viši prioritet.', 'connect-by-code' ); ?></small></span>
								</label>
								<label class="pick__option">
									<input type="radio" name="winner_rule" value="most_stock" <?php checked( $cbc_settings['winner_rule'], 'most_stock' ); ?>>
									<span><strong><?php echo esc_html__( 'Najveća zaliha', 'connect-by-code' ); ?></strong>
									<small><?php echo esc_html__( 'Od ponuda na zalihi pobjeđuje najveća brojčana količina. Status bez količine ne dobiva izmišljen broj.', 'connect-by-code' ); ?></small></span>
								</label>
								<label class="pick__option<?php echo $cbc_offers ? '' : ' is-disabled'; ?>">
									<input type="radio" name="winner_rule" value="priority" <?php checked( $cbc_offers ? $cbc_settings['winner_rule'] : 'price', 'priority' ); ?> <?php disabled( ! $cbc_offers ); ?>>
									<span><strong><?php echo esc_html__( 'Prioritet dobavljača', 'connect-by-code' ); ?></strong>
									<small><?php echo esc_html( $cbc_offers ? __( 'Od ponuda na zalihi pobjeđuje dobavljač s višim prioritetom, pa niža cijena.', 'connect-by-code' ) : __( 'Dostupno u višem paketu licence.', 'connect-by-code' ) ); ?></small></span>
								</label>
							</fieldset>
							<?php
							$cbc_pricing = array_merge( Pricing::NONE, (array) $cbc_settings['pricing'] );
							include CBC_PATH . 'templates/partials/price-rules.php';
							?>
						</div>
					</div>
					<?php
					$cbc_tax     = Pricing::tax();
					$cbc_wc_tax  = 'yes' === get_option( 'woocommerce_calc_taxes' );
					$cbc_classes = class_exists( 'WC_Tax' ) ? array_combine( \WC_Tax::get_tax_class_slugs(), \WC_Tax::get_tax_classes() ) : array();
					$cbc_pending = Pricing::tax_pending();
					?>
					<div class="panel panel--chart" data-tax-example data-tax-mode="<?php echo esc_attr( $cbc_wc_tax ? $cbc_tax['mode'] : 'off' ); ?>" data-tax-rate="<?php echo esc_attr( (string) Pricing::rate( '' ) ); ?>" data-tax-currency="<?php echo esc_attr( html_entity_decode( get_woocommerce_currency_symbol() ) ); ?>">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Kako se računa cijena', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Redom: nabavna cijena bez PDV-a dobavljača, preračunata tečajem kad je u drugoj valuti, × (1 + marža), najmanje nabavna + minimalna zarada, preporučena cijena prema pravilu, porez trgovine jednom i zaokruživanje (nikad ispod minimalne zarade). Zarada je cijena bez poreza umanjena za nabavnu. Vrijedi za sve postojeće i nove dobavljače; primjer iz stvarnih podataka je na kartici Ponuda svakog dobavljača.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<?php
							if ( $cbc_pending ) {
								$cbc_alert_type    = 'warning';
								$cbc_alert_title   = __( 'Porezne postavke su promijenjene.', 'connect-by-code' );
								/* translators: %s: supplier names */
								$cbc_alert_message = sprintf( __( 'Prodajne cijene ponovno se izračunavaju iz izvornih nabavnih cijena (nikad iz dosadašnjih prodajnih) pri sljedećoj sinkronizaciji dobavljača: %s. Sinkronizaciju možeš pokrenuti i sam na popisu dobavljača.', 'connect-by-code' ), implode( ', ', $cbc_pending ) );
								include CBC_PATH . 'templates/partials/alert.php';
								unset( $cbc_alert_title );
							}
							?>
							<div class="panel__row">
								<span><?php echo esc_html__( 'Valuta trgovine', 'connect-by-code' ); ?></span>
								<strong><?php echo esc_html( get_woocommerce_currency() . ' (' . html_entity_decode( get_woocommerce_currency_symbol() ) . ')' ); ?></strong>
							</div>
							<div class="panel__row">
								<span><?php echo esc_html__( 'Porezi u WooCommerceu', 'connect-by-code' ); ?></span>
								<strong><?php echo esc_html( $cbc_wc_tax ? ( 'gross' === $cbc_tax['mode'] ? __( 'uključeni, cijene se upisuju s porezom', 'connect-by-code' ) : __( 'uključeni, cijene se upisuju bez poreza', 'connect-by-code' ) ) : __( 'isključeni', 'connect-by-code' ) ); ?></strong>
								<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=' . ( $cbc_wc_tax ? 'tax' : 'general' ) ) ); ?>"><?php echo esc_html__( 'Porezne postavke WooCommercea', 'connect-by-code' ); ?></a></p>
							</div>
							<?php if ( 'gross' === $cbc_tax['mode'] ) : ?>
							<div class="panel__row">
								<span><?php echo esc_html__( 'Porez u prodajnoj cijeni', 'connect-by-code' ); ?></span>
								<strong>
									<?php
									/* translators: %s: rate */
									echo esc_html( sprintf( __( 'Standardna stopa: %s %%', 'connect-by-code' ), number_format_i18n( Pricing::rate( '' ), 2 ) ) );
									foreach ( $cbc_classes as $cbc_slug => $cbc_class_name ) {
										echo '<br>' . esc_html( $cbc_class_name . ': ' . number_format_i18n( Pricing::rate( $cbc_slug ), 2 ) . ' %' );
									}
									?>
								</strong>
								<p><?php echo esc_html__( 'Dodaje se jednom, prema poreznoj klasi i poreznom statusu svakog proizvoda (osnovna lokacija trgovine). Neoporezivi proizvodi i nulta stopa ne dobivaju porez.', 'connect-by-code' ); ?></p>
							</div>
							<?php elseif ( 'net' === $cbc_tax['mode'] && $cbc_wc_tax ) : ?>
							<div class="panel__row">
								<span><?php echo esc_html__( 'Porez u prodajnoj cijeni', 'connect-by-code' ); ?></span>
								<strong><?php echo esc_html__( 'ne upisuje se', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Plugin upisuje neto cijene; WooCommerce dodaje porez na narudžbi prema poreznoj klasi proizvoda.', 'connect-by-code' ); ?></p>
							</div>
							<?php endif; ?>
							<div class="panel__row">
								<label class="toggle"><input type="checkbox" name="tax_markup" value="1" data-tax-markup <?php checked( ! empty( $cbc_settings['tax_markup'] ) ); ?> <?php disabled( $cbc_wc_tax ); ?>><span></span><?php echo esc_html__( 'Uvećaj cijene za postotak', 'connect-by-code' ); ?></label>
								<div class="suffix">
									<input type="number" id="cbc-settings-tax_markup_rate" name="tax_markup_rate" min="0" max="99.99" step="any" placeholder="25" value="<?php echo esc_attr( null === $cbc_settings['tax_markup_rate'] ? '' : (string) $cbc_settings['tax_markup_rate'] ); ?>" aria-label="<?php echo esc_attr__( 'Uvećanje cijene u postotku', 'connect-by-code' ); ?>" data-tax-markup-rate <?php disabled( $cbc_wc_tax ); ?>>
									<span>%</span>
								</div>
								<p><?php echo esc_html( $cbc_wc_tax ? __( 'Nije aktivno: porezima upravlja WooCommerce.', 'connect-by-code' ) : __( 'Samo dok su porezi WooCommercea isključeni, npr. za PDV uključen u cijenu. Uvećanje je dio cijene: nije zasebno evidentirani PDV na narudžbi ni računu.', 'connect-by-code' ) ); ?></p>
							</div>
							<table class="table supplier__counts supplier__example settings__example" aria-live="polite">
								<caption><?php echo esc_html__( 'Primjer: nabavna 100, zadana marža (bez nje 15 %)', 'connect-by-code' ); ?></caption>
								<tbody>
									<tr><th><?php echo esc_html__( 'Nabavna cijena', 'connect-by-code' ); ?></th><td data-tax-step="cost"></td></tr>
									<tr><th data-tax-label="margin"></th><td data-tax-step="net"></td></tr>
									<tr data-tax-row><th data-tax-label="tax"></th><td data-tax-step="tax"></td></tr>
									<tr><th><?php echo esc_html__( 'Prodajna cijena', 'connect-by-code' ); ?></th><td data-tax-step="price"></td></tr>
								</tbody>
							</table>
							<script type="application/json" data-tax-text><?php echo wp_json_encode( array( 'margin' => __( 'Neto prodajna cijena (marža %s %%)', 'connect-by-code' ), 'gross' => __( 'Porez %s %% (standardna stopa)', 'connect-by-code' ), 'manual' => __( 'Uvećanje %s %% (nije PDV na narudžbi)', 'connect-by-code' ), 'none' => __( 'Porez se ne dodaje (neto cijena)', 'connect-by-code' ) ) ); ?></script>
						</div>
					</div>
					<?php $cbc_foot(); ?>
				</form>

				<?php elseif ( 'sync' === $cbc_settings_tab ) : ?>
				<form class="settings settings--sync" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
					<?php $cbc_hidden( 'sync' ); ?>
					<div class="panel panel--clock">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Raspored novih dobavljača', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Početni raspored dobavljača dodanog čarobnjakom. Postojeći dobavljači zadržavaju svoj raspored (kartica Raspored); izvor s najkraćim dopuštenim razmakom uvijek ima prednost.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<?php
							foreach ( array(
								'offer_interval'   => __( 'Cijene i zalihe', 'connect-by-code' ),
								'content_interval' => __( 'Sadržaj kataloga', 'connect-by-code' ),
							) as $cbc_key => $cbc_label ) :
								?>
							<div class="panel__row">
								<label for="cbc-settings-<?php echo esc_attr( $cbc_key ); ?>"><?php echo esc_html( $cbc_label ); ?></label>
								<select id="cbc-settings-<?php echo esc_attr( $cbc_key ); ?>" name="<?php echo esc_attr( $cbc_key ); ?>" data-cbc-dropdown>
									<?php foreach ( Scheduler::INTERVALS as $cbc_every ) : ?>
									<option value="<?php echo esc_attr( (string) $cbc_every ); ?>" <?php selected( (int) $cbc_settings[ $cbc_key ], $cbc_every ); ?>>
										<?php
										/* translators: %s: interval, e.g. 1 h */
										echo esc_html( sprintf( __( 'svakih %s', 'connect-by-code' ), Format::duration( $cbc_every ) ) );
										?>
									</option>
									<?php endforeach; ?>
								</select>
							</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php $cbc_foot(); ?>
				</form>

				<?php elseif ( 'general' === $cbc_settings_tab ) : ?>
				<form class="settings settings--general" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
					<?php $cbc_hidden( 'general' ); ?>
					<div class="panel panel--lock">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Pristup', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Odaberi koji korisnici smiju otvoriti Connect by CODE. i raditi s dobavljačima. Administrator uvijek ima pristup. Licencu, pristup i brisanje podataka mijenjaju samo administratori.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<div class="panel__row">
								<label for="cbc-settings-roles"><?php echo esc_html__( 'Uloge s pristupom', 'connect-by-code' ); ?></label>
								<select id="cbc-settings-roles" name="roles[]" multiple data-cbc-dropdown <?php disabled( ! $cbc_admin ); ?>>
									<?php foreach ( Access::roles() as $cbc_role => $cbc_access ) : ?>
									<option value="<?php echo esc_attr( $cbc_role ); ?>" <?php selected( $cbc_access['access'] ); ?> <?php disabled( $cbc_access['fixed'] ); ?>><?php echo esc_html( $cbc_access['name'] ); ?></option>
									<?php endforeach; ?>
								</select>
							</div>
						</div>
					</div>
					<div class="panel panel--warning">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Obavijesti', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Greške i upozorenja (neuspio dohvat, nagli pad broja proizvoda, proizvodi koji čekaju potvrdu) prikazuju se kao obavijest u administraciji i upisuju u Logove. Plugin ne šalje e-poštu.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<p><a class="btn btn--ghost btn--document" href="<?php echo esc_url( Admin::url( Admin::LOGS_PAGE ) ); ?>"><?php echo esc_html__( 'Otvori logove', 'connect-by-code' ); ?></a></p>
						</div>
					</div>
					<?php
					if ( $cbc_admin ) {
						$cbc_foot();
					}
					?>
				</form>

				<?php else : ?>
				<div class="supplier__settings">
					<div class="panel panel--settings">
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Okruženje', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Podaci za podršku.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<?php
							foreach ( array(
								__( 'Connect by CODE.', 'connect-by-code' ) => CBC_VERSION,
								'WordPress'                                => get_bloginfo( 'version' ),
								'WooCommerce'                              => defined( 'WC_VERSION' ) ? WC_VERSION : '—',
								'PHP'                                      => PHP_VERSION,
								__( 'Ograničenje memorije', 'connect-by-code' ) => (string) ini_get( 'memory_limit' ),
								__( 'Najdulje trajanje skripte', 'connect-by-code' ) => (string) ini_get( 'max_execution_time' ) . ' s',
								'SOAP'                                     => class_exists( 'SoapClient' ) ? '✓' : '✗',
							) as $cbc_label => $cbc_value ) :
								?>
							<div class="panel__row">
								<span><?php echo esc_html( $cbc_label ); ?></span>
								<strong><?php echo esc_html( $cbc_value ); ?></strong>
							</div>
							<?php endforeach; ?>
						</div>
					</div>
					<form class="panel panel--update" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
						<input type="hidden" name="action" value="cbc_settings_clean">
						<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
						<div class="panel__head">
							<div>
								<strong><?php echo esc_html__( 'Privremene datoteke', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Preuzimanja feedova starija od jednog dana i certifikati nedovršenih čarobnjaka. Briše ih i dnevno čišćenje; datoteke koje uvoz koristi ostaju.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="panel__body">
							<p><button type="submit" class="btn btn--ghost btn--trash"><?php echo esc_html__( 'Očisti sada', 'connect-by-code' ); ?></button></p>
						</div>
					</form>
					<?php include CBC_PATH . 'templates/partials/v1-import.php'; ?>
					<?php if ( $cbc_admin ) : ?>
					<section class="supplier__danger" aria-labelledby="cbc-settings-danger-title">
						<h3 id="cbc-settings-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
						<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
							<?php $cbc_hidden( 'advanced' ); ?>
							<div>
								<strong><?php echo esc_html__( 'Brisanje podataka pri deinstalaciji', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Kad je uključeno, brisanje plugina u Dodacima briše i njegove podatke: dobavljače, pristupne podatke, certifikate, marže, raspored, postavke, logove i zadatke u pozadini. Proizvodi, njihove cijene, zalihe, slike i kategorije te narudžbe uvijek ostaju u trgovini. Isključeno: podaci ostaju za ponovnu instalaciju.', 'connect-by-code' ); ?></p>
								<label class="toggle">
									<input type="checkbox" name="erase" value="1" <?php checked( $cbc_settings['erase'] ); ?>>
									<span></span>
									<?php echo esc_html__( 'Obriši podatke plugina pri deinstalaciji', 'connect-by-code' ); ?>
								</label>
							</div>
							<button type="submit" class="btn btn--danger btn--saved"
								data-cbc-confirm-title="<?php echo esc_attr__( 'Spremiti postavku brisanja?', 'connect-by-code' ); ?>"
								data-cbc-confirm="<?php echo esc_attr__( 'Ako je brisanje uključeno, deinstalacija plugina nepovratno briše dobavljače, pristupne podatke i logove. Proizvodi i narudžbe ostaju.', 'connect-by-code' ); ?>"
								data-cbc-confirm-ok="<?php echo esc_attr__( 'Spremi', 'connect-by-code' ); ?>"
								data-cbc-confirm-danger><?php echo esc_html__( 'Spremi', 'connect-by-code' ); ?></button>
						</form>
					</section>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>
