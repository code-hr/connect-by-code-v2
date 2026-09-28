<?php
/**
 * Tab Općenito — obavijesti, uvoz, logovi, pristup, cache.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Wizard_Controller;
use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Settings\Plugin_Settings;
use ConnectByCode\Support\Catalog_Store;

defined( 'ABSPATH' ) || exit;

$cbc_plugin   = Plugin_Settings::get();
$cbc_saved    = isset( $_GET['cbc_saved'] );
$cbc_cleared  = isset( $_GET['cbc_cleared'] );
$cbc_error    = isset( $_GET['cbc_error'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_error'] ) ) ) : '';
$cbc_success  = '';
$cbc_post     = admin_url( 'admin-post.php' );
$cbc_logs_url = admin_url( 'admin.php?page=connect-by-code-logs' );
$cbc_stats    = Log_Store::counts();
$cbc_errors_7d = (int) $cbc_stats['errors_7d'];
$cbc_cache    = Catalog_Store::usage_bytes();
$cbc_cache_l  = size_format( $cbc_cache, 1 );
$cbc_cache_l  = is_string( $cbc_cache_l ) ? $cbc_cache_l : '0 B';
$cbc_woo      = class_exists( 'WooCommerce' );

$cbc_policy_saved = isset( $_GET['cbc_policy'] );

if ( $cbc_policy_saved ) {
	$cbc_success = __( 'Pravila uvoza su spremljena.', 'connect-by-code' );
} elseif ( $cbc_saved ) {
	$cbc_success = __( 'Postavke su spremljene.', 'connect-by-code' );
} elseif ( $cbc_cleared ) {
	$cbc_success = __( 'Preuzeti katalozi su obrisani.', 'connect-by-code' );
}

$cbc_day_labels = array(
	30  => __( '30 dana', 'connect-by-code' ),
	90  => __( '90 dana', 'connect-by-code' ),
	180 => __( '180 dana', 'connect-by-code' ),
);
$cbc_max_labels = array(
	500  => __( '500 redova', 'connect-by-code' ),
	2000 => __( '2000 redova', 'connect-by-code' ),
	5000 => __( '5000 redova', 'connect-by-code' ),
);
$cbc_log_days = (int) $cbc_plugin['log_days'];
$cbc_log_max  = (int) $cbc_plugin['log_max'];
$cbc_cap      = Plugin_Settings::access_role();
$cbc_cap_labels = Plugin_Settings::role_choices();
$cbc_chevron  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"></polyline></svg>';

$cbc_policy          = Plugin_Settings::import_policy();
$cbc_skip_no_image   = ! empty( $cbc_policy['skip_no_image'] );
$cbc_skip_no_stock   = ! empty( $cbc_policy['skip_no_stock'] );
$cbc_create_new      = ! empty( $cbc_policy['create_new'] );
$cbc_product_status  = Wizard_Controller::sanitize_product_status( (string) $cbc_policy['product_status'] );
$cbc_oos_action      = Wizard_Controller::sanitize_missing_action( (string) ( $cbc_policy['out_of_stock_action'] ?? 'leave' ) );
$cbc_missing_action  = Wizard_Controller::sanitize_missing_action( (string) $cbc_policy['missing_action'] );
$cbc_removed_action  = Wizard_Controller::sanitize_removed_category_action( (string) ( $cbc_policy['removed_category_action'] ?? 'leave' ) );
$cbc_status_labels   = Wizard_Controller::product_status_labels();
$cbc_missing_labels  = Wizard_Controller::missing_action_labels();
$cbc_removed_labels  = Wizard_Controller::removed_category_action_labels();
$cbc_sync_catalog    = Wizard_Controller::sanitize_sync_interval( (string) $cbc_plugin['sync_catalog'], 'catalog' );
$cbc_sync_prices     = Wizard_Controller::sanitize_sync_interval( (string) $cbc_plugin['sync_prices'], 'prices' );
$cbc_cat_intervals   = Wizard_Controller::catalog_sync_intervals();
$cbc_price_intervals = Wizard_Controller::price_sync_intervals();
$cbc_match           = Plugin_Settings::sanitize_match_strategy( (string) ( $cbc_plugin['match_strategy'] ?? 'cheapest_in_stock' ) );
$cbc_match_lbl       = Plugin_Settings::match_strategy_labels();
$cbc_margin          = (float) $cbc_plugin['margin'] > 0 ? (string) (float) $cbc_plugin['margin'] : '';
$cbc_min_profit      = (float) $cbc_plugin['min_profit'] > 0 ? (string) (float) $cbc_plugin['min_profit'] : '';
$cbc_vat             = (float) $cbc_plugin['vat_rate'] > 0 ? (string) (float) $cbc_plugin['vat_rate'] : '';
$cbc_rounding        = Calculator::sanitize_rounding( (string) $cbc_plugin['rounding'] );
$cbc_round_labels    = Calculator::rounding_labels();
$cbc_round_label     = Calculator::rounding_label( $cbc_rounding );
?>
<div class="cdc-plugin-settings">

	<div class="cdc-notice cdc-notice--error" role="alert"
		style="<?php echo '' !== $cbc_error ? 'display:flex;' : 'display:none;'; ?>">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p><?php echo esc_html( $cbc_error ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<div class="cdc-notice cdc-notice--success" role="status"
		style="<?php echo '' !== $cbc_success ? 'display:flex;' : 'display:none;'; ?>">
		<span class="cdc-notice__icon dashicons dashicons-yes"></span>
		<p><?php echo esc_html( $cbc_success ); ?></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<div class="cdc-plugin-settings__layout">

	<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" class="cdc-plugin-settings__form">
		<input type="hidden" name="action" value="cbc_save_plugin_settings">
		<input type="hidden" name="cbc_settings_tab" value="general">
		<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
		<input type="hidden" name="cbc_notify_errors" value="0">

		<div class="cdc-plugin-settings__panel">

		<div class="cdc-tab-head">
			<span class="dashicons dashicons-admin-generic cdc-tab-head__icon" aria-hidden="true"></span>
			<div>
				<h2><?php echo esc_html__( 'Plugin', 'connect-by-code' ); ?></h2>
				<p><?php echo esc_html__( 'Obavijesti, logovi i tko smije u plugin.', 'connect-by-code' ); ?></p>
			</div>
			<a class="cdc-btn cdc-btn--ghost cdc-btn--sm" href="<?php echo esc_url( $cbc_logs_url ); ?>">
				<span class="dashicons dashicons-list-view"></span>
				<?php echo esc_html__( 'Otvori logove', 'connect-by-code' ); ?>
			</a>
		</div>

		<div class="cdc-wizard-card">
			<div class="cdc-wizard-card__body">
				<div class="cdc-wizard-card__body-item">
					<span class="cdc-wizard-card__body-item-label">
						<?php echo esc_html__( 'Šalji email na greške', 'connect-by-code' ); ?>
						<button type="button" class="help dashicons dashicons-editor-help"
							data-tooltip="<?php echo esc_attr__( 'Samo connection.error i catalog.error. Najviše jedan mail po dobavljaču i vrsti greške u satu.', 'connect-by-code' ); ?>"
							aria-label="<?php echo esc_attr__( 'Samo connection.error i catalog.error. Najviše jedan mail po dobavljaču i vrsti greške u satu.', 'connect-by-code' ); ?>"></button>
					</span>
					<label class="cdc-toggle cdc-settings__toggle">
						<input type="checkbox" name="cbc_notify_errors" value="1"<?php echo ! empty( $cbc_plugin['notify_errors'] ) ? ' checked' : ''; ?>>
						<span></span>
						<?php echo esc_html__( 'Uključeno', 'connect-by-code' ); ?>
					</label>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_notify_email">
						<?php echo esc_html__( 'Primatelji', 'connect-by-code' ); ?>
						<button type="button" class="help dashicons dashicons-editor-help"
							data-tooltip="<?php echo esc_attr__( 'Prazno: admin email WordPressa. Više adresa odvojite zarezom.', 'connect-by-code' ); ?>"
							aria-label="<?php echo esc_attr__( 'Prazno: admin email WordPressa. Više adresa odvojite zarezom.', 'connect-by-code' ); ?>"></button>
					</label>
					<input type="text" id="cbc_notify_email" name="cbc_notify_email"
						class="cdc-wizard-card__body-item-input-field"
						placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>"
						value="<?php echo esc_attr( (string) $cbc_plugin['notify_email'] ); ?>">
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_log_days"><?php echo esc_html__( 'Čuvaj logove', 'connect-by-code' ); ?></label>
					<div class="cdc-dropdown">
						<input type="hidden" id="cbc_log_days" name="cbc_log_days" value="<?php echo (int) $cbc_log_days; ?>">
						<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
							<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_day_labels[ $cbc_log_days ] ?? $cbc_day_labels[90] ); ?></span>
							<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<ul class="cdc-dropdown__menu" role="listbox">
							<?php foreach ( $cbc_day_labels as $cbc_day_key => $cbc_day_label ) : ?>
							<li class="cdc-dropdown__option<?php echo $cbc_log_days === (int) $cbc_day_key ? ' is-selected' : ''; ?>"
								role="option" data-value="<?php echo (int) $cbc_day_key; ?>"
								aria-selected="<?php echo $cbc_log_days === (int) $cbc_day_key ? 'true' : 'false'; ?>">
								<?php echo esc_html( $cbc_day_label ); ?>
							</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_log_max"><?php echo esc_html__( 'Najviše redova', 'connect-by-code' ); ?></label>
					<div class="cdc-dropdown">
						<input type="hidden" id="cbc_log_max" name="cbc_log_max" value="<?php echo (int) $cbc_log_max; ?>">
						<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
							<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_max_labels[ $cbc_log_max ] ?? $cbc_max_labels[2000] ); ?></span>
							<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<ul class="cdc-dropdown__menu" role="listbox">
							<?php foreach ( $cbc_max_labels as $cbc_max_key => $cbc_max_label ) : ?>
							<li class="cdc-dropdown__option<?php echo $cbc_log_max === (int) $cbc_max_key ? ' is-selected' : ''; ?>"
								role="option" data-value="<?php echo (int) $cbc_max_key; ?>"
								aria-selected="<?php echo $cbc_log_max === (int) $cbc_max_key ? 'true' : 'false'; ?>">
								<?php echo esc_html( $cbc_max_label ); ?>
							</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
				<div class="cdc-wizard-card__body-item">
					<label class="cdc-wizard-card__body-item-label" for="cbc_capability">
						<?php echo esc_html__( 'Uloga', 'connect-by-code' ); ?>
						<button type="button" class="help dashicons dashicons-editor-help"
							data-tooltip="<?php echo esc_attr__( 'Tko vidi Connect by CODE u izborniku. Administratori uvijek mogu ući.', 'connect-by-code' ); ?>"
							aria-label="<?php echo esc_attr__( 'Tko vidi Connect by CODE u izborniku. Administratori uvijek mogu ući.', 'connect-by-code' ); ?>"></button>
					</label>
					<div class="cdc-dropdown">
						<input type="hidden" id="cbc_capability" name="cbc_capability" value="<?php echo esc_attr( $cbc_cap ); ?>">
						<button type="button" class="cdc-dropdown__trigger" aria-haspopup="listbox" aria-expanded="false">
							<span class="cdc-dropdown__trigger-text"><?php echo esc_html( $cbc_cap_labels[ $cbc_cap ] ?? $cbc_cap_labels['administrator'] ?? $cbc_cap ); ?></span>
							<?php echo $cbc_chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<ul class="cdc-dropdown__menu" role="listbox">
							<?php foreach ( $cbc_cap_labels as $cbc_cap_key => $cbc_cap_label ) : ?>
							<li class="cdc-dropdown__option<?php echo $cbc_cap === $cbc_cap_key ? ' is-selected' : ''; ?>"
								role="option" data-value="<?php echo esc_attr( $cbc_cap_key ); ?>"
								aria-selected="<?php echo $cbc_cap === $cbc_cap_key ? 'true' : 'false'; ?>">
								<?php echo esc_html( $cbc_cap_label ); ?>
							</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
			</div>
		</div>

		<div class="cdc-settings__actions">
			<button type="submit" class="cdc-btn cdc-btn--primary">
				<?php echo esc_html__( 'Spremi postavke', 'connect-by-code' ); ?>
			</button>
		</div>

		</div>
	</form>

	<aside class="cdc-stats">
		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-database"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Preuzeti katalozi', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( $cbc_cache_l ); ?></strong>
				</div>
			</div>
			<p class="cdc-stats__foot is-muted">
				<span class="dashicons dashicons-info"></span>
				<span><?php echo esc_html__( 'Očisti u opasnoj zoni', 'connect-by-code' ); ?></span>
			</p>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-warning"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Greške (7 dana)', 'connect-by-code' ); ?></span>
					<strong><?php echo $cbc_errors_7d; ?></strong>
				</div>
			</div>
			<?php if ( $cbc_errors_7d > 0 ) : ?>
			<p class="cdc-stats__foot">
				<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
				<a href="<?php echo esc_url( $cbc_logs_url ); ?>"><?php echo esc_html__( 'Otvori logove', 'connect-by-code' ); ?></a>
			</p>
			<?php else : ?>
			<p class="cdc-stats__foot is-ok">
				<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
				<a href="<?php echo esc_url( $cbc_logs_url ); ?>"><?php echo esc_html__( 'Otvori logove', 'connect-by-code' ); ?></a>
			</p>
			<?php endif; ?>
		</section>

		<section class="cdc-stats__card">
			<div class="cdc-stats__top">
				<span class="cdc-stats__icon dashicons dashicons-admin-plugins"></span>
				<div class="cdc-stats__copy">
					<span><?php echo esc_html__( 'Plugin', 'connect-by-code' ); ?></span>
					<strong><?php echo esc_html( CBC_VERSION ); ?></strong>
				</div>
			</div>
			<?php if ( $cbc_woo ) : ?>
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
	</aside>

	</div>

	<?php include CBC_PATH . 'templates/settings/partial-sync-policy.php'; ?>

	<section class="cdc-settings-danger" aria-labelledby="cbc-plugin-danger-title">
		<h3 id="cbc-plugin-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
		<div class="cdc-settings-danger__row">
			<div>
				<strong><?php echo esc_html__( 'Očisti preuzete kataloge', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Briše preuzete kataloge svih dobavljača. Mapiranja ostaju. Kategorije i polja bit će prazna dok se katalog ne osvježi.', 'connect-by-code' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( $cbc_post ); ?>" id="cbc-clear-all-catalog-form">
				<input type="hidden" name="action" value="cbc_clear_all_catalogs">
				<?php wp_nonce_field( Wizard_Controller::NONCE, 'cbc_nonce' ); ?>
				<button type="submit" class="cdc-btn cdc-btn--ghost" id="cbc-clear-all-catalogs"
					data-cdc-confirm-title="<?php echo esc_attr__( 'Očisti preuzete kataloge', 'connect-by-code' ); ?>"
					data-cdc-confirm="<?php echo esc_attr__( 'Očistiti preuzete kataloge? Mapiranja ostaju.', 'connect-by-code' ); ?>"
					data-cdc-confirm-ok="<?php echo esc_attr__( 'Očisti', 'connect-by-code' ); ?>"
					data-cdc-confirm-danger>
					<?php echo esc_html__( 'Očisti kataloge', 'connect-by-code' ); ?>
				</button>
			</form>
		</div>
	</section>
</div>
