<?php
/**
 * Tab Postavke — identitet, pauza, cache, brisanje.
 *
 * @var array<string, mixed>                             $cbc_supplier_row
 * @var \ConnectByCode\Suppliers\Supplier_Interface|null $cbc_supplier
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;

defined( 'ABSPATH' ) || exit;

if ( ! $cbc_supplier ) {
	echo '<p>Dobavljač nije pronađen.</p>';
	return;
}

$cbc_supplier_id = (int) ( $cbc_supplier_row['id'] ?? 0 );
$cbc_error       = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_saved       = isset( $_GET['cbc_saved'] );
$cbc_cleared     = isset( $_GET['cbc_cleared'] );
$cbc_success     = '';

if ( $cbc_saved ) {
	$cbc_success = __( 'Postavke su spremljene.', 'connect-by-code' );
} elseif ( $cbc_cleared ) {
	$cbc_success = __( 'Preuzeti katalog je obrisan.', 'connect-by-code' );
}

$cbc_settings = is_array( $cbc_supplier_row['settings'] ?? null ) ? $cbc_supplier_row['settings'] : array();
$cbc_enabled  = Wizard_Controller::is_enabled( $cbc_settings );
$cbc_name     = (string) ( $cbc_supplier_row['name'] ?? $cbc_supplier->label() );
$cbc_created  = (string) ( $cbc_supplier_row['created_at'] ?? '' );
$cbc_created_fmt = '' !== $cbc_created ? mysql2date( 'j.n.Y. H:i', $cbc_created ) : '—';
$cbc_logo     = CBC_URL . 'assets/img/suppliers/' . $cbc_supplier->logo();
$cbc_post     = admin_url( 'admin-post.php' );
$cbc_removed_raw = sanitize_key( (string) ( $cbc_settings['removed_category_action'] ?? '' ) );
$cbc_removed     = in_array( $cbc_removed_raw, array( 'leave', 'draft', 'delete' ), true ) ? $cbc_removed_raw : 'inherit';
$cbc_removed_labels = array(
	'inherit' => __( 'Iz postavki dodatka', 'connect-by-code' ),
) + Wizard_Controller::removed_category_action_labels();
$cbc_chevron = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';
?>
<div class="cdc-settings">

	<div class="cdc-settings__main">

		<div class="cdc-notice cdc-notice--error" id="cbc-settings-error" role="alert"
			style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-warning"></span>
			<p data-cbc-error-text><?php echo esc_html( $cbc_error ); ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-notice cdc-notice--success" id="cbc-settings-success" role="status"
			style="<?php echo '' !== $cbc_success ? 'display:flex;' : 'display:none;'; ?>">
			<span class="cdc-notice__icon dashicons dashicons-yes"></span>
			<p data-cbc-success-text><?php echo esc_html( $cbc_success ); ?></p>
			<button type="button" class="cdc-notice__close" aria-label="Zatvori">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-admin-generic cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2>Postavke</h2>
				<p>Identitet ovog dobavljača u Connect by CODE. Vezu, mapiranja i cijene mijenjate na njihovim tabovima. Raspored i uvoz su na Sinkronizaciji.</p>
			</div>
		</div>

		<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" id="cbc-settings-form">
			<input type="hidden" name="action" value="cbc_save_settings">
			<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
			<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">
			<input type="hidden" name="cbc_enabled" value="0">

			<div class="cdc-wizard-card">
				<div class="cdc-wizard-card__body">
					<div class="cdc-wizard-card__body-item">
						<label class="cdc-wizard-card__body-item-label" for="cbc_supplier_name">Naziv</label>
						<input type="text" id="cbc_supplier_name" name="cbc_supplier_name"
							class="cdc-wizard-card__body-item-input-field" required maxlength="191"
							value="<?php echo esc_attr( $cbc_name ); ?>">
						<p class="cdc-settings__hint">Prikaz u listi i zaglavlju. Connector (<?php echo esc_html( $cbc_supplier->label() ); ?>) se ne mijenja.</p>
					</div>
					<div class="cdc-wizard-card__body-item">
						<label class="cdc-wizard-card__body-item-label" for="cbc_sku_prefix">SKU prefiks</label>
						<input type="text" id="cbc_sku_prefix" name="cbc_sku_prefix"
							class="cdc-wizard-card__body-item-input-field" maxlength="32" placeholder="npr. ML-"
							value="<?php echo esc_attr( Wizard_Controller::sanitize_sku_prefix( (string) ( $cbc_settings['sku_prefix'] ?? '' ) ) ); ?>">
						<p class="cdc-settings__hint">Dodaje se na SKU dobavljača kad je ovaj dobavljač pobjednik. Woo SKU prati pobjednika.</p>
					</div>
					<div class="cdc-wizard-card__body-item">
						<label class="cdc-wizard-card__body-item-label" for="cbc_removed_category_action"><?php echo esc_html__( 'Kad maknemo kategoriju', 'connect-by-code' ); ?></label>
						<div class="cdc-dropdown">
							<input type="hidden" id="cbc_removed_category_action" name="cbc_removed_category_action"
								value="<?php echo esc_attr( $cbc_removed ); ?>">
							<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
								<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_removed_labels[ $cbc_removed ] ); ?></span>
								<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</button>
							<ul class="cdc-dropdown__menu" role="listbox">
								<?php foreach ( $cbc_removed_labels as $cbc_removed_key => $cbc_removed_label ) : ?>
								<li class="cdc-dropdown__option<?php echo $cbc_removed === $cbc_removed_key ? ' is-selected' : ''; ?>"
									role="option" data-value="<?php echo esc_attr( $cbc_removed_key ); ?>"
									aria-selected="<?php echo $cbc_removed === $cbc_removed_key ? 'true' : 'false'; ?>">
									<?php echo esc_html( $cbc_removed_label ); ?>
								</li>
								<?php endforeach; ?>
							</ul>
						</div>
						<p class="cdc-settings__hint"><?php echo esc_html__( 'Proizvodi iz kategorije koju odznačite. Sljedeći sync kataloga ih zadržava, prebacuje u skicu ili trajno briše.', 'connect-by-code' ); ?></p>
					</div>
					<div class="cdc-wizard-card__body-item">
						<span class="cdc-wizard-card__body-item-label">Status</span>
						<label class="cdc-toggle cdc-settings__toggle">
							<input type="checkbox" name="cbc_enabled" value="1"<?php echo $cbc_enabled ? ' checked' : ''; ?>>
							<span></span>
							Aktivan
						</label>
						<p class="cdc-settings__hint">Isključeni dobavljač ostaje spremljen s mapiranjima. Ručno osvježavanje kataloga i dalje smije; budući automatski sync se preskače.</p>
					</div>
				</div>
			</div>

			<div class="cdc-settings__actions">
				<button type="submit" class="cdc-btn cdc-btn--primary">
					Spremi postavke
				</button>
			</div>
		</form>

		<section class="cdc-settings-danger" aria-labelledby="cbc-settings-danger-title">
			<h3 id="cbc-settings-danger-title">Opasna zona</h3>

			<div class="cdc-settings-danger__row">
				<div>
					<strong>Očisti preuzeti katalog</strong>
					<p>Briše preuzeti katalog. Mapiranja kategorija i polja ostaju. Kategorije i polja bit će prazna dok ponovno ne osvježite katalog.</p>
				</div>
				<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" id="cbc-clear-catalog-form">
					<input type="hidden" name="action" value="cbc_clear_catalog">
					<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
					<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">
					<button type="submit" class="cdc-btn cdc-btn--ghost" id="cbc-clear-catalog"
						data-cdc-confirm-title="<?php echo esc_attr__( 'Očisti preuzeti katalog', 'connect-by-code' ); ?>"
						data-cdc-confirm="<?php echo esc_attr__( 'Očistiti preuzeti katalog? Mapiranja ostaju; kategorije i polja bit će prazna dok se katalog ne osvježi.', 'connect-by-code' ); ?>"
						data-cdc-confirm-ok="<?php echo esc_attr__( 'Očisti', 'connect-by-code' ); ?>"
						data-cdc-confirm-danger>
						Očisti katalog
					</button>
				</form>
			</div>

			<div class="cdc-settings-danger__row">
				<div>
					<strong>Obriši dobavljača</strong>
					<p>Trajno briše ovaj red, vjerodajnice i preuzeti katalog. WooCommerce proizvodi se ne diraju.</p>
					<label class="cdc-settings-danger__check">
						<input type="checkbox" id="cbc-delete-confirm">
						Razumijem da se veza, mapiranja i preuzeti katalog brišu.
					</label>
				</div>
				<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" id="cbc-delete-supplier-form">
					<input type="hidden" name="action" value="cbc_delete_supplier">
					<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
					<input type="hidden" name="cbc_supplier_id" value="<?php echo esc_attr( (string) $cbc_supplier_id ); ?>">
					<button type="submit" class="cdc-btn cdc-btn--danger" id="cbc-delete-supplier" disabled
						data-cdc-confirm-title="<?php echo esc_attr__( 'Obriši dobavljača', 'connect-by-code' ); ?>"
						data-cdc-confirm="<?php echo esc_attr__( 'Trajno obrisati ovog dobavljača? Woo proizvodi se ne diraju.', 'connect-by-code' ); ?>"
						data-cdc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>"
						data-cdc-confirm-danger>
						Obriši dobavljača
					</button>
				</form>
			</div>
		</section>
	</div>

	<aside class="cdc-settings__aside">
		<div class="cdc-summary-card cdc-settings-id">
			<div class="cdc-summary-card__head">
				<span class="dashicons dashicons-id"></span>
				<strong>Identitet</strong>
			</div>
			<p class="cdc-summary-card__sub">Connector i protokol se ne mijenjaju ovdje.</p>
			<div class="cdc-settings-id__brand">
				<img src="<?php echo esc_url( $cbc_logo ); ?>" alt="<?php echo esc_attr( $cbc_supplier->label() ); ?>">
				<div>
					<strong><?php echo esc_html( $cbc_supplier->label() ); ?></strong>
					<span><?php echo esc_html( $cbc_supplier->connection_type() ); ?></span>
				</div>
			</div>
			<dl class="cdc-settings-id__list">
				<dt>Unesen</dt>
				<dd><?php echo esc_html( $cbc_created_fmt ); ?></dd>
			</dl>
		</div>

		<div class="cdc-help-box">
			<div class="cdc-help-box__head">
				<span class="dashicons dashicons-info"></span>
				<strong>Što je ovdje</strong>
			</div>
			<ul class="cdc-help-box__list">
				<li>Naziv je samo prikaz. Connector ostaje <?php echo esc_html( $cbc_supplier->label() ); ?>.</li>
				<li>SKU prefiks ide na Woo SKU kad ovaj dobavljač pobijedi. Ako drugi preuzme EAN, SKU se mijenja na njihov.</li>
				<li>Pauza zaustavlja budući automatski sync. Ručno pokretanje na Sinkronizaciji i dalje smije.</li>
				<li>Brisanje je trajno za ovaj red i preuzeti katalog, ne za Woo proizvode.</li>
			</ul>
		</div>
	</aside>
</div>
