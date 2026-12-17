<?php
/**
 * Postavke — tko smije u plugin, pravila za proizvode, cijene, početni raspored i opasna zona.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Prior;
use ConnectByCode\License\License;
use ConnectByCode\Migration\V1_Hub;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Support\Format;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

$cbc_head_title    = 'Postavke';
$cbc_head_subtitle = 'Tko smije u plugin, obavijesti, pravila za proizvode i cijene.';
$cbc_head_new_url  = '';

$cbc_settings    = Settings::get();
$cbc_post        = admin_url( 'admin-post.php' );
$cbc_linked      = 0;
$cbc_last_update = 0;

foreach ( array_keys( Sources::all() ) as $cbc_source_id ) {
	$cbc_story = Import::story( (string) $cbc_source_id );

	$cbc_last_update = max( $cbc_last_update, $cbc_story['updated_at'], $cbc_story['imported_at'] );
}

foreach ( array_keys( Sources::all() ) as $cbc_source ) {
	$cbc_linked += Sources::imported( (string) $cbc_source );
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after saving.
$cbc_saved  = isset( $_GET['cbc_saved'] );
$cbc_prices = isset( $_GET['cbc_prices'] );
$cbc_stock  = isset( $_GET['cbc_stock'] );
$cbc_rules  = isset( $_GET['cbc_rules'] );
$cbc_mail   = isset( $_GET['cbc_mail'] ) ? sanitize_key( wp_unslash( $_GET['cbc_mail'] ) ) : '';
$cbc_erase  = isset( $_GET['cbc_erase'] ) ? sanitize_key( wp_unslash( $_GET['cbc_erase'] ) ) : '';
$cbc_prior  = isset( $_GET['cbc_prior'] );
$cbc_purge  = isset( $_GET['cbc_purge'] ) ? sanitize_key( wp_unslash( $_GET['cbc_purge'] ) ) : '';
// phpcs:enable

$cbc_amount = static fn ( float $value ): string => $value > 0 ? (string) $value : '';
$cbc_help   = static fn ( string $text ): string => '<button type="button" class="help dashicons dashicons-editor-help" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';
?>
<div class="wrap" id="cbc-settings-page">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( $cbc_saved ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Postavke su spremljene.', 'connect-by-code' );

		if ( $cbc_prices ) {
			$cbc_notice_message .= ' ' . __( 'Cijene se preračunavaju u pozadini.', 'connect-by-code' );
		}

		if ( $cbc_stock ) {
			$cbc_notice_message .= ' ' . __( 'Zalihe se ponovno upisuju na postojeće proizvode.', 'connect-by-code' );
		}

		if ( $cbc_rules ) {
			$cbc_notice_message .= ' ' . __( 'Uvoz primjenjuje nova pravila na postojeće proizvode.', 'connect-by-code' );
		}

		if ( $cbc_prior ) {
			$cbc_notice_message .= ' ' . __( 'Uvoz povezuje proizvode koji su u trgovini bili prije plugina.', 'connect-by-code' );
		}

		if ( 'on' === $cbc_erase ) {
			$cbc_notice_message .= ' ' . __( 'Brisanje plugina sada briše i sve njegove podatke.', 'connect-by-code' );
		} elseif ( 'off' === $cbc_erase ) {
			$cbc_notice_message .= ' ' . __( 'Podaci ostaju spremljeni i kad obrišeš plugin.', 'connect-by-code' );
		}

		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( '1' === $cbc_purge ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Trajno brisanje proizvoda koji nisu uvezeni pluginom je pokrenuto. Traje u pozadini.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( 'need' === $cbc_purge ) {
		$cbc_notice_type    = 'error';
		$cbc_notice_message = __( 'Označi da razumiješ da se ti proizvodi brišu trajno.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( '' !== $cbc_mail ) {
		$cbc_notice_type    = 'sent' === $cbc_mail ? 'success' : 'error';
		$cbc_notice_message = 'sent' === $cbc_mail
			/* translators: %s: recipients */
			? sprintf( __( 'Probni e-mail je poslan na %s.', 'connect-by-code' ), implode( ', ', Settings::recipients() ) )
			: __( 'WordPress javlja grešku pri slanju. Provjeri kako stranica šalje poštu, npr. u SMTP dodatku.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_server_note = Import::server_note();

	if ( '' !== $cbc_server_note ) {
		$cbc_notice_type    = 'info';
		$cbc_notice_message = $cbc_server_note;
		include CBC_PATH . 'templates/partial-notice.php';
	}
	?>

	<hr class="wp-header-end">

	<div class="cdc-plugin-settings">
		<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" class="cdc-plugin-settings__form">
			<input type="hidden" name="action" value="cbc_save_settings">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>

			<div class="cdc-stats">
				<section class="cdc-stats__card">
					<div class="cdc-stats__top">
						<span class="cdc-stats__icon dashicons dashicons-products"></span>
						<div class="cdc-stats__copy">
							<span><?php echo esc_html__( 'Proizvodi dobavljača', 'connect-by-code' ); ?></span>
							<strong><?php echo esc_html( $cbc_linked > 0 ? number_format_i18n( $cbc_linked ) : '—' ); ?></strong>
						</div>
					</div>
					<p class="cdc-stats__foot is-muted">
						<span class="dashicons dashicons-info"></span>
						<span><?php echo esc_html__( 'Povezani s dobavljačima u trgovini', 'connect-by-code' ); ?></span>
					</p>
				</section>

				<section class="cdc-stats__card">
					<div class="cdc-stats__top">
						<span class="cdc-stats__icon dashicons dashicons-update"></span>
						<div class="cdc-stats__copy">
							<span><?php echo esc_html__( 'Zadnji upis u trgovinu', 'connect-by-code' ); ?></span>
							<strong><?php echo esc_html( Format::when( $cbc_last_update ) ); ?></strong>
						</div>
					</div>
					<p class="cdc-stats__foot is-muted">
						<span class="dashicons dashicons-info"></span>
						<span><?php echo esc_html__( 'Novi proizvodi, cijene i zalihe', 'connect-by-code' ); ?></span>
					</p>
				</section>

				<section class="cdc-stats__card">
					<div class="cdc-stats__top">
						<span class="cdc-stats__icon dashicons dashicons-admin-plugins"></span>
						<div class="cdc-stats__copy">
							<span><?php echo esc_html__( 'Plugin', 'connect-by-code' ); ?></span>
							<strong><?php echo esc_html( CBC_VERSION ); ?></strong>
						</div>
					</div>
					<?php if ( class_exists( 'WooCommerce' ) ) : ?>
					<p class="cdc-stats__foot is-ok">
						<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
						<span><?php echo esc_html__( 'WooCommerce aktivan', 'connect-by-code' ); ?></span>
					</p>
					<?php else : ?>
					<p class="cdc-stats__foot">
						<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
						<span><?php echo esc_html__( 'WooCommerce nije aktivan', 'connect-by-code' ); ?></span>
					</p>
					<?php endif; ?>
				</section>
			</div>

			<div class="cdc-plugin-settings__layout">
				<div class="cdc-plugin-settings__split cdc-plugin-settings__split--top">
					<div class="cdc-wizard-card">
						<div class="cdc-wizard-card__head">
							<span class="dashicons dashicons-cart"></span>
							<div class="cdc-wizard-card__title">
								<strong><?php echo esc_html__( 'Sinkronizacija u WooCommerce', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Jedna pravila za sve dobavljače.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="cdc-wizard-card__body cdc-wizard-card__body--split">
							<div class="cdc-wizard-card__group">
								<h3 class="cdc-wizard-card__group-title"><?php echo esc_html__( 'Novi proizvodi', 'connect-by-code' ); ?></h3>
								<?php
								$cbc_toggles_before = array(
									'create_new'    => array( __( 'Stvaraj nove proizvode', 'connect-by-code' ), __( 'Isključeno: uvoz samo ažurira proizvode koji su već u trgovini.', 'connect-by-code' ) ),
									'skip_no_stock' => array( __( 'Preskoči bez zalihe', 'connect-by-code' ), __( 'Proizvod se stvara kad dobavljač opet ima zalihu.', 'connect-by-code' ) ),
								);
								foreach ( $cbc_toggles_before as $cbc_key => $cbc_toggle ) :
									?>
								<div class="cdc-wizard-card__body-item">
									<span class="cdc-wizard-card__body-item-label">
										<?php echo esc_html( $cbc_toggle[0] ); ?>
										<?php echo '' !== $cbc_toggle[1] ? $cbc_help( $cbc_toggle[1] ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</span>
									<input type="hidden" name="cbc_<?php echo esc_attr( $cbc_key ); ?>" value="0">
									<label class="cdc-toggle">
										<input type="checkbox" name="cbc_<?php echo esc_attr( $cbc_key ); ?>" value="1"<?php checked( ! empty( $cbc_settings[ $cbc_key ] ) ); ?>>
										<span></span>
									</label>
								</div>
								<?php endforeach; ?>
								<div class="cdc-wizard-card__body-item">
									<label class="cdc-wizard-card__body-item-label" for="cbc_stock_mode">
										<?php echo esc_html__( 'Zaliha', 'connect-by-code' ); ?>
										<?php echo $cbc_help( __( 'Samo status: Na zalihi ili nije, bez praćenja komada. Količinu zalihe: Woo prati komade. Na dobavljaču s poljem stock checkbox na Poljima može uključiti količinu.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</label>
									<?php
									$cbc_dd_name    = 'cbc_stock_mode';
									$cbc_dd_id      = 'cbc_stock_mode';
									$cbc_dd_value   = $cbc_settings['stock_mode'];
									$cbc_dd_choices = Settings::stock_modes();
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								</div>
								<?php
								$cbc_toggles_after = array(
									'import_on_request' => array( __( 'Uvezi artikle na upit', 'connect-by-code' ), __( 'Dobavljač nudi artikl bez komada (ALSO Na upit, Microline samo narudžba).', 'connect-by-code' ) ),
									'skip_no_image'     => array( __( 'Preskoči bez slike', 'connect-by-code' ), '' ),
								);
								foreach ( $cbc_toggles_after as $cbc_key => $cbc_toggle ) :
									?>
								<div class="cdc-wizard-card__body-item">
									<span class="cdc-wizard-card__body-item-label">
										<?php echo esc_html( $cbc_toggle[0] ); ?>
										<?php echo '' !== $cbc_toggle[1] ? $cbc_help( $cbc_toggle[1] ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</span>
									<input type="hidden" name="cbc_<?php echo esc_attr( $cbc_key ); ?>" value="0">
									<label class="cdc-toggle">
										<input type="checkbox" name="cbc_<?php echo esc_attr( $cbc_key ); ?>" value="1"<?php checked( ! empty( $cbc_settings[ $cbc_key ] ) ); ?>>
										<span></span>
									</label>
								</div>
								<?php endforeach; ?>
								<div class="cdc-wizard-card__body-item" data-cdc-when="cbc_import_on_request">
									<label class="cdc-wizard-card__body-item-label" for="cbc_on_request_status">
										<?php echo esc_html__( 'Status na upit', 'connect-by-code' ); ?>
										<?php echo $cbc_help( __( 'Bez praćenja komada. Na zalihi: kupac naručuje kao dostupno, ti šalješ upit dobavljaču. U procesu nabave: Woo backorder.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</label>
									<?php
									$cbc_dd_name    = 'cbc_on_request_status';
									$cbc_dd_id      = 'cbc_on_request_status';
									$cbc_dd_value   = $cbc_settings['on_request_status'];
									$cbc_dd_choices = Settings::on_request_statuses();
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								</div>
								<div class="cdc-wizard-card__body-item">
									<label class="cdc-wizard-card__body-item-label" for="cbc_product_status"><?php echo esc_html__( 'Status novih', 'connect-by-code' ); ?></label>
									<?php
									$cbc_dd_name    = 'cbc_product_status';
									$cbc_dd_id      = 'cbc_product_status';
									$cbc_dd_value   = $cbc_settings['product_status'];
									$cbc_dd_choices = Settings::statuses();
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								</div>
							</div>
							<div class="cdc-wizard-card__group">
								<h3 class="cdc-wizard-card__group-title"><?php echo esc_html__( 'Postojeći proizvodi', 'connect-by-code' ); ?></h3>
								<?php
								$cbc_rules_list = array(
									'out_of_stock' => array( __( 'Kad nisu na stanju', 'connect-by-code' ), __( 'Proizvod se vraća sam čim dobavljač opet ima zalihu.', 'connect-by-code' ), Settings::hide_actions() ),
									'missing'      => array( __( 'Kad nestanu iz kataloga', 'connect-by-code' ), __( 'Dobavljač više ne nudi artikl. Proizvod se vraća sam ako se artikl opet pojavi.', 'connect-by-code' ), Settings::hide_actions() ),
									'excluded'     => array( __( 'Kad maknete kategoriju ili brend', 'connect-by-code' ), __( 'Za proizvode čija kategorija ili brend više nisu u odabiru uvoza.', 'connect-by-code' ), Settings::excluded_actions() ),
									'paused'       => array( __( 'Kad plan ne pokriva dobavljača', 'connect-by-code' ), __( 'Plan s manje dobavljača pauzira višak. Cijene i zalihe tada ne stižu. Novo pravilo odmah vrijedi i za već pauzirane, a kad dobavljač opet radi, uvoz vraća proizvode. Ručna pauza nikad ne mijenja proizvode.', 'connect-by-code' ), Settings::paused_actions() ),
								);
								foreach ( $cbc_rules_list as $cbc_key => $cbc_rule ) :
									?>
								<div class="cdc-wizard-card__body-item">
									<label class="cdc-wizard-card__body-item-label" for="cbc_<?php echo esc_attr( $cbc_key ); ?>">
										<?php echo esc_html( $cbc_rule[0] ); ?>
										<?php echo $cbc_help( $cbc_rule[1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
									</label>
									<?php
									$cbc_dd_name    = 'cbc_' . $cbc_key;
									$cbc_dd_id      = 'cbc_' . $cbc_key;
									$cbc_dd_value   = $cbc_settings[ $cbc_key ];
									$cbc_dd_choices = $cbc_rule[2];
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								</div>
								<?php endforeach; ?>
							</div>
						</div>
					</div>

					<div class="cdc-wizard-card">
						<div class="cdc-wizard-card__head">
							<span class="dashicons dashicons-chart-line"></span>
							<div class="cdc-wizard-card__title">
								<strong><?php echo esc_html__( 'Cijene', 'connect-by-code' ); ?></strong>
								<p><?php echo esc_html__( 'Prodajna cijena iz nabavne: marža, najmanja zarada, PDV i zaokruživanje. Dobavljač može imati svoje vrijednosti, u čarobnjaku na koraku s kategorijama.', 'connect-by-code' ); ?></p>
							</div>
						</div>
						<div class="cdc-wizard-card__body">
							<?php
							$cbc_amounts = array(
								'margin'     => array( __( 'Zadana marža', 'connect-by-code' ), '%', __( 'Postotak na nabavnu cijenu. Nabavna je polje dobavljača koje ste povezali s cijenom.', 'connect-by-code' ) ),
								'min_profit' => array( __( 'Min. zarada po proizvodu', 'connect-by-code' ), '€', __( 'Kad marža donosi manje, cijena dobiva ovaj iznos na nabavnu.', 'connect-by-code' ) ),
								'vat'        => array( __( 'PDV', 'connect-by-code' ), '%', __( 'Dodaje se na nabavnu s maržom. Prazno: cijena ostaje bez PDV-a.', 'connect-by-code' ) ),
							);
							foreach ( $cbc_amounts as $cbc_key => $cbc_field ) :
								?>
							<div class="cdc-wizard-card__body-item">
								<label class="cdc-wizard-card__body-item-label" for="cbc_<?php echo esc_attr( $cbc_key ); ?>">
									<?php echo esc_html( $cbc_field[0] ); ?>
									<?php echo $cbc_help( $cbc_field[2] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
								</label>
								<div class="cdc-suffix-input">
									<input type="number" id="cbc_<?php echo esc_attr( $cbc_key ); ?>" name="cbc_<?php echo esc_attr( $cbc_key ); ?>"
										class="cdc-wizard-card__body-item-input-field" min="0" step="any" placeholder="0"
										value="<?php echo esc_attr( $cbc_amount( (float) $cbc_settings[ $cbc_key ] ) ); ?>">
									<span class="suffix"><?php echo esc_html( $cbc_field[1] ); ?></span>
								</div>
							</div>
							<?php endforeach; ?>
							<div class="cdc-wizard-card__body-item">
								<label class="cdc-wizard-card__body-item-label" for="cbc_rounding"><?php echo esc_html__( 'Zaokruživanje cijena', 'connect-by-code' ); ?></label>
								<?php
								$cbc_dd_name    = 'cbc_rounding';
								$cbc_dd_id      = 'cbc_rounding';
								$cbc_dd_value   = $cbc_settings['rounding'];
								$cbc_dd_choices = Calculator::roundings();
								include CBC_PATH . 'templates/partial-dropdown.php';
								?>
							</div>
							<div class="cdc-wizard-card__body-item">
								<?php if ( License::allows_offers() ) : ?>
								<label class="cdc-wizard-card__body-item-label" for="cbc_ean_rule">
									<?php echo esc_html__( 'Isti barkod kod više dobavljača', 'connect-by-code' ); ?>
									<?php echo $cbc_help( __( 'Artikl s istim EAN-om ostaje jedan proizvod, s opisom i slikama dobavljača koji ga je donio. Pravilo bira čija nabavna cijena i zaliha idu na njega, a prodajnu cijenu daje marža tog dobavljača. Ponuda bez zalihe pobjeđuje u prva dva pravila samo kad zalihe nema nitko.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
								</label>
									<?php
									$cbc_dd_name    = 'cbc_ean_rule';
									$cbc_dd_id      = 'cbc_ean_rule';
									$cbc_dd_value   = $cbc_settings['ean_rule'];
									$cbc_dd_choices = Offers::rules();
									include CBC_PATH . 'templates/partial-dropdown.php';
									?>
								<?php else : ?>
								<span class="cdc-wizard-card__body-item-label">
									<?php echo esc_html__( 'Isti barkod kod više dobavljača', 'connect-by-code' ); ?>
									<span class="cdc-soon-badge"><?php echo esc_html__( 'Pro', 'connect-by-code' ); ?></span>
								</span>
								<p class="cdc-plugin-settings__note"><?php echo esc_html__( 'S Pro i Business planom isti barkod ostaje jedan artikl, a ovdje biraš čija nabavna cijena i zaliha idu na njega.', 'connect-by-code' ); ?></p>
								<?php endif; ?>
							</div>
						</div>
					</div>
				</div>

				<div class="cdc-wizard-card">
					<div class="cdc-wizard-card__head">
						<span class="dashicons dashicons-update"></span>
						<div class="cdc-wizard-card__title">
							<strong><?php echo esc_html__( 'Početni raspored za nove', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Novi dobavljač dobije ove intervale; svaki se mijenja na stranici Sinkronizacija.', 'connect-by-code' ); ?></p>
						</div>
					</div>
					<div class="cdc-wizard-card__body">
						<div class="cdc-wizard-card__body-item">
							<label class="cdc-wizard-card__body-item-label" for="cbc_catalog_every">
								<?php echo esc_html__( 'Katalog', 'connect-by-code' ); ?>
								<?php echo $cbc_help( __( 'Server preuzima cijeli katalog: nazive, opise, slike i kategorije.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
							</label>
							<?php
							$cbc_dd_name    = 'cbc_catalog_every';
							$cbc_dd_id      = 'cbc_catalog_every';
							$cbc_dd_value   = $cbc_settings['catalog_every'];
							$cbc_dd_choices = Settings::catalog_intervals();
							include CBC_PATH . 'templates/partial-dropdown.php';
							?>
						</div>
						<div class="cdc-wizard-card__body-item">
							<label class="cdc-wizard-card__body-item-label" for="cbc_offers_every">
								<?php echo esc_html__( 'Cijene i zalihe', 'connect-by-code' ); ?>
								<?php echo $cbc_help( __( 'Server preuzima samo cjenik i stanje zaliha, a trgovina ih upisuje pri sljedećoj provjeri.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
							</label>
							<?php
							$cbc_dd_name    = 'cbc_offers_every';
							$cbc_dd_id      = 'cbc_offers_every';
							$cbc_dd_value   = $cbc_settings['offers_every'];
							$cbc_dd_choices = Settings::offer_intervals();
							include CBC_PATH . 'templates/partial-dropdown.php';
							?>
						</div>
					</div>
				</div>
			</div>

			<?php
			$cbc_prior_count   = Prior::count();
			$cbc_prior_running = Prior::running();
			$cbc_prior_choices = Settings::prior_choices();
			?>
			<div class="cdc-wizard-card cdc-prior-card">
				<div class="cdc-wizard-card__head">
					<span class="dashicons dashicons-archive"></span>
					<div class="cdc-wizard-card__title">
						<strong><?php echo esc_html__( 'Proizvodi prije plugina', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html__( 'Prvo se traži isti SKU. Ako ga nema, traži se isti EAN, Woo barkod. Vrijedi samo dok proizvod još nije povezan s pluginom.', 'connect-by-code' ); ?></p>
					</div>
				</div>
				<div class="cdc-wizard-card__body">
					<div class="cdc-prior">
						<?php foreach ( $cbc_prior_choices as $cbc_prior_value => $cbc_prior_choice ) : ?>
						<label class="cdc-prior__choice">
							<input type="radio" name="cbc_prior" value="<?php echo esc_attr( $cbc_prior_value ); ?>"<?php checked( $cbc_settings['prior'], $cbc_prior_value ); ?>>
							<span>
								<strong><?php echo esc_html( $cbc_prior_choice['label'] ); ?></strong>
								<ul>
									<?php foreach ( $cbc_prior_choice['lines'] as $cbc_prior_line ) : ?>
									<li><?php echo esc_html( $cbc_prior_line ); ?></li>
									<?php endforeach; ?>
								</ul>
							</span>
						</label>
						<?php endforeach; ?>
					</div>
					<div class="cdc-prior__purge">
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: number of products */
									_n( '%s proizvod nije uvezen pluginom. Trajno brisanje ga uklanja zajedno sa slikama. Narudžbe ostaju. Povezani proizvodi ostaju, pa i oni koje je plugin stavio u smeće. Povratka nema.', '%s proizvoda nije uvezeno pluginom. Trajno brisanje ih uklanja zajedno sa slikama. Narudžbe ostaju. Povezani proizvodi ostaju, pa i oni koje je plugin stavio u smeće. Povratka nema.', $cbc_prior_count, 'connect-by-code' ),
									number_format_i18n( $cbc_prior_count )
								)
							);
							?>
						</p>
						<label class="cdc-prior__sure">
							<input type="checkbox" name="cbc_prior_sure" value="1" form="cbc-prior-purge"<?php disabled( $cbc_prior_count < 1 || $cbc_prior_running || ! current_user_can( Admin::ADMIN ) ); ?>>
							<?php echo esc_html__( 'Razumijem da se ovi proizvodi brišu trajno.', 'connect-by-code' ); ?>
						</label>
						<button type="submit" class="cdc-btn cdc-btn--danger" form="cbc-prior-purge"<?php disabled( $cbc_prior_count < 1 || $cbc_prior_running || ! current_user_can( Admin::ADMIN ) ); ?>>
							<?php
							echo esc_html(
								$cbc_prior_running
									? __( 'Brisanje je u tijeku', 'connect-by-code' )
									: sprintf(
										/* translators: %s: number of products */
										__( 'Trajno obriši %s', 'connect-by-code' ),
										number_format_i18n( $cbc_prior_count )
									)
							);
							?>
						</button>
					</div>
				</div>
			</div>

			<?php
			$cbc_move = V1_Hub::state();

			if ( current_user_can( 'manage_options' ) && 'none' !== $cbc_move['status'] ) :
				$cbc_move_text = array(
					'pending'     => __( 'Postavke dobavljača prenose se sa starog poslužitelja Connect by CODE. Sinkronizacija čeka dok prijenos ne završi; prijenos se ponavlja sam.', 'connect-by-code' ),
					'pausing'     => __( 'Prijenos je u tijeku: stari poslužitelj se zaustavlja. Sinkronizacija čeka.', 'connect-by-code' ),
					'imported'    => __( 'Prijenos je u tijeku: postavke su prenesene, a stari poslužitelj mora potpuno stati prije prve sinkronizacije (najmanje 16 minuta). Sinkronizacija čeka.', 'connect-by-code' ),
					'done'        => __( 'Postavke dobavljača prenesene su sa starog poslužitelja. Trgovina više ne ovisi o njemu.', 'connect-by-code' ),
					'undoing'     => __( 'Prijenos se poništava: poslovi ove verzije se dovršavaju, zatim se stari poslužitelj ponovno pokreće. Sinkronizacija čeka.', 'connect-by-code' ),
					'rolled_back' => __( 'Prijenos je poništen. Sinkronizacija ove verzije stoji dok se ne vratiš na V1 ili ponovno pokreneš prijenos.', 'connect-by-code' ),
					'skipped'     => __( 'Prijenos je preskočen. Dobavljače poveži ponovno; proizvodi, veze i postavke trgovine su sačuvani.', 'connect-by-code' ),
				)[ $cbc_move['status'] ] ?? '';
				$cbc_move_report = (array) ( $cbc_move['report'] ?? array() );
				?>
			<div class="cdc-wizard-card">
				<div class="cdc-wizard-card__head">
					<span class="dashicons dashicons-migrate"></span>
					<div class="cdc-wizard-card__title">
						<strong><?php echo esc_html__( 'Prijenos sa starog poslužitelja', 'connect-by-code' ); ?></strong>
						<p><?php echo esc_html( $cbc_move_text ); ?></p>
					</div>
				</div>
				<?php if ( array() !== $cbc_move_report ) : ?>
				<div class="cdc-wizard-card__body">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: suppliers moved, 2: links kept */
								__( 'Preneseno dobavljača: %1$d. Povezanih proizvoda zadržano: %2$d.', 'connect-by-code' ),
								count( (array) ( $cbc_move['made'] ?? array() ) ),
								(int) ( $cbc_move_report['links']['total'] ?? 0 )
							)
						);
						?>
					</p>
					<?php if ( ! empty( $cbc_move_report['skipped'] ) ) : ?>
					<p><?php echo esc_html( sprintf( /* translators: %s: supplier ids */ __( 'Nije preneseno, poveži ponovno: %s.', 'connect-by-code' ), implode( ', ', array_keys( (array) $cbc_move_report['skipped'] ) ) ) ); ?></p>
					<?php endif; ?>
				</div>
				<?php endif; ?>
				<?php if ( V1_Hub::skippable( $cbc_move ) ) : ?>
				<div class="cdc-wizard-card__body">
					<p><?php echo esc_html__( 'Stari poslužitelj ne odgovara za ovu trgovinu. Ako je ugašen, prijenos se može preskočiti: postavke dobavljača tada se ne prenose i dobavljače treba ponovno povezati.', 'connect-by-code' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="cbc_v1_pass">
						<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
						<button class="cdc-btn cdc-btn--ghost cdc-btn--sm" type="submit"
							data-cdc-confirm-danger
							data-cdc-confirm-title="<?php echo esc_attr__( 'Preskočiti prijenos?', 'connect-by-code' ); ?>"
							data-cdc-confirm="<?php echo esc_attr__( 'Rezervni postupak, samo ako je stari poslužitelj ugašen. Pristupni podaci, mapiranja, kategorije i rasporedi dobavljača ostali su na starom poslužitelju i neće se prenijeti: svakog dobavljača treba ponovno povezati. Proizvodi, veze, marže, postavke i narudžbe ostaju. Vlastiti dobavljač dobiva novu oznaku, pa se njegovi postojeći proizvodi ne povezuju sami. Prijenos se poslije ne može pokrenuti.', 'connect-by-code' ); ?>"
							data-cdc-confirm-ok="<?php echo esc_attr__( 'Preskoči prijenos', 'connect-by-code' ); ?>">
							<?php echo esc_html__( 'Preskoči prijenos', 'connect-by-code' ); ?>
						</button>
					</form>
				</div>
				<?php endif; ?>
				<?php $cbc_move_until = V1_Hub::undoable( $cbc_move ); ?>
				<?php if ( $cbc_move_until > 0 ) : ?>
				<div class="cdc-wizard-card__body">
					<p>
						<?php
						echo esc_html(
							'done' === $cbc_move['status']
								/* translators: %s: date */
								? sprintf( __( 'Povratak na V1 moguć je do %s.', 'connect-by-code' ), wp_date( 'j. n. Y.', $cbc_move_until ) )
								: __( 'Prijenos se može prekinuti i vratiti na V1.', 'connect-by-code' )
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="cbc_v1_undo">
						<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
						<button class="cdc-btn cdc-btn--ghost cdc-btn--sm" type="submit"
							data-cdc-confirm-danger
							data-cdc-confirm-title="<?php echo esc_attr__( 'Vratiti na V1?', 'connect-by-code' ); ?>"
							data-cdc-confirm="<?php echo esc_attr__( 'Sinkronizacija ove verzije odmah staje. Kad njezini poslovi i zadnji pozivi dobavljačima sigurno završe (do 16 minuta), stari poslužitelj ponovno pokreće dobavljače koje je prijenos zaustavio. Zatim instaliraj V1 0.5.24 (Dodaci → Dodaj novi → Učitaj, „Zamijeni postojeće”). Proizvodi, veze, narudžbe, zalihe, marže i postavke ostaju; cijene i zalihe koje je ova verzija već upisala ostaju dok ih V1 ne promijeni.', 'connect-by-code' ); ?>"
							data-cdc-confirm-ok="<?php echo esc_attr__( 'Vrati na V1', 'connect-by-code' ); ?>">
							<?php echo esc_html__( 'Vrati na V1', 'connect-by-code' ); ?>
						</button>
					</form>
				</div>
				<?php elseif ( 'rolled_back' === $cbc_move['status'] ) : ?>
				<div class="cdc-wizard-card__body">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="cbc_v1_restart">
						<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
						<button class="cdc-btn cdc-btn--ghost cdc-btn--sm" type="submit"
							data-cdc-confirm-title="<?php echo esc_attr__( 'Ponovno pokrenuti prijenos?', 'connect-by-code' ); ?>"
							data-cdc-confirm="<?php echo esc_attr__( 'Stari poslužitelj se ponovno zaustavlja i postavke dobavljača prenose se ispočetka. Sinkronizacija čeka dok prijenos ne završi.', 'connect-by-code' ); ?>"
							data-cdc-confirm-ok="<?php echo esc_attr__( 'Pokreni prijenos', 'connect-by-code' ); ?>">
							<?php echo esc_html__( 'Ponovno pokreni prijenos', 'connect-by-code' ); ?>
						</button>
					</form>
				</div>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<div class="cdc-plugin-settings__split cdc-plugin-settings__split--third">
				<div class="cdc-wizard-card">
					<div class="cdc-wizard-card__head">
						<span class="dashicons dashicons-admin-generic"></span>
						<div class="cdc-wizard-card__title">
							<strong><?php echo esc_html__( 'Plugin', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Tko smije u plugin i tko dobiva obavijesti.', 'connect-by-code' ); ?></p>
						</div>
					</div>
					<div class="cdc-wizard-card__body">
						<?php if ( current_user_can( Admin::ADMIN ) ) : ?>
						<div class="cdc-wizard-card__body-item">
							<label class="cdc-wizard-card__body-item-label" for="cbc_role">
								<?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?>
								<?php echo $cbc_help( __( 'Tko vidi Connect by CODE. u izborniku. Administratori uvijek mogu ući.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
							</label>
							<?php
							$cbc_dd_name    = 'cbc_role';
							$cbc_dd_id      = 'cbc_role';
							$cbc_dd_value   = $cbc_settings['role'];
							$cbc_dd_choices = Settings::roles();
							include CBC_PATH . 'templates/partial-dropdown.php';
							?>
						</div>
						<?php endif; ?>
						<div class="cdc-wizard-card__body-item">
							<span class="cdc-wizard-card__body-item-label">
								<?php echo esc_html__( 'Obavijesti e-mailom', 'connect-by-code' ); ?>
								<?php echo $cbc_help( __( 'Jedan e-mail kad katalog, cijene i zalihe ili uvoz kod nekog dobavljača zapnu, i jedan kad opet prorade. Sve ostaje zapisano i u Logovima.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
							</span>
							<input type="hidden" name="cbc_notify" value="0">
							<label class="cdc-toggle">
								<input type="checkbox" name="cbc_notify" value="1"<?php checked( $cbc_settings['notify'] ); ?>>
								<span></span>
							</label>
						</div>
						<div class="cdc-wizard-card__body-item">
							<label class="cdc-wizard-card__body-item-label" for="cbc_notify_email">
								<?php echo esc_html__( 'Primatelji', 'connect-by-code' ); ?>
								<?php echo $cbc_help( __( 'Prazno polje šalje na e-mail administratora WordPressa. Više adresa odvoji zarezom.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_help. ?>
							</label>
							<div class="cdc-plugin-settings__mail">
								<input type="text" id="cbc_notify_email" name="cbc_notify_email" class="cdc-wizard-card__body-item-input-field"
									placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>"
									value="<?php echo esc_attr( $cbc_settings['notify_email'] ); ?>">
								<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cbc_test_mail' ), Admin::NONCE, 'cbc_nonce' ) ); ?>">
									<?php echo esc_html__( 'Pošalji probni e-mail', 'connect-by-code' ); ?>
								</a>
							</div>
						</div>
					</div>
				</div>

				<section class="cdc-settings-danger cdc-settings-danger--card" id="cbc-danger" aria-labelledby="cbc-danger-title">
					<h3 id="cbc-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
					<div class="cdc-settings-danger__row">
						<div>
							<strong><?php echo esc_html__( 'Obriši podatke zajedno s pluginom', 'connect-by-code' ); ?></strong>
							<p><?php echo esc_html__( 'Kad obrišeš plugin u Dodacima, s njim odlaze dobavljači s vezama i preuzetim katalozima, odabir kategorija, marže, logovi, postavke i kopije slika, a licenca se odspaja od ove trgovine. Proizvodi ostaju u trgovini, bez slika dobavljača, jer njih prikazuje plugin.', 'connect-by-code' ); ?></p>
							<p><?php echo esc_html__( 'Proizvode dobavljača prije toga možeš premjestiti u smeće brisanjem dobavljača, u njegovim Postavkama.', 'connect-by-code' ); ?></p>
							<p class="cdc-settings-danger__state<?php echo $cbc_settings['erase'] ? ' is-on' : ''; ?>">
								<?php echo esc_html( $cbc_settings['erase'] ? __( 'Uključeno: brisanje plugina briše i sve njegove podatke.', 'connect-by-code' ) : __( 'Isključeno: podaci ostaju spremljeni i kad obrišeš plugin.', 'connect-by-code' ) ); ?>
							</p>
						</div>
						<?php if ( ! current_user_can( Admin::ADMIN ) ) : ?>
						<?php elseif ( $cbc_settings['erase'] ) : ?>
						<button type="submit" form="cbc-erase-form" class="cdc-btn cdc-btn--ghost"><?php echo esc_html__( 'Isključi brisanje', 'connect-by-code' ); ?></button>
						<?php else : ?>
						<button type="submit" form="cbc-erase-form" class="cdc-btn cdc-btn--danger"
							data-cdc-confirm-danger
							data-cdc-confirm-title="<?php echo esc_attr__( 'Brisati podatke zajedno s pluginom?', 'connect-by-code' ); ?>"
							data-cdc-confirm="<?php echo esc_attr__( 'Kad obrišeš plugin u Dodacima, njegovi podaci odlaze trajno i licenca se odspaja od ove trgovine. Isključivanje plugina zadržava sve podatke.', 'connect-by-code' ); ?>"
							data-cdc-confirm-ok="<?php echo esc_attr__( 'Uključi', 'connect-by-code' ); ?>">
							<?php echo esc_html__( 'Uključi brisanje', 'connect-by-code' ); ?>
						</button>
						<?php endif; ?>
					</div>
				</section>
			</div>

			<div class="cdc-settings__actions">
				<button type="submit" class="cdc-btn cdc-btn--primary">
					<?php echo esc_html__( 'Spremi pravila', 'connect-by-code' ); ?>
				</button>
			</div>
		</form>

		<form id="cbc-prior-purge" method="post" action="<?php echo esc_url( $cbc_post ); ?>">
			<input type="hidden" name="action" value="cbc_purge_prior">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		</form>

		<?php if ( current_user_can( Admin::ADMIN ) ) : ?>
		<form id="cbc-erase-form" method="post" action="<?php echo esc_url( $cbc_post ); ?>">
			<input type="hidden" name="action" value="cbc_save_settings">
			<input type="hidden" name="cbc_erase" value="<?php echo $cbc_settings['erase'] ? '0' : '1'; ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		</form>
		<?php endif; ?>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
