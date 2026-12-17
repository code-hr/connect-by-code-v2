<?php
/**
 * Tab Postavke: pause the supplier or let it work again, and its danger zone, where the shop removes it.
 * While the server sends nothing for the supplier, only the danger zone shows, below the overview.
 *
 * @var string               $cbc_supplier_id
 * @var string               $cbc_supplier_tab
 * @var array<string, mixed> $cbc_source   Sources::get().
 * @var bool                 $cbc_editable The server sends the supplier and the license is active.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Imports;
use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

$cbc_state     = Slots::state( $cbc_supplier_id );
$cbc_label     = (string) $cbc_source['label'];
$cbc_products  = Sources::imported( $cbc_supplier_id );
$cbc_rule      = Settings::paused_actions()[ Settings::get()['paused'] ] ?? '';
$cbc_rules_url = admin_url( 'admin.php?page=connect-by-code-settings' );
$cbc_post_url  = admin_url( 'admin-post.php' );

if ( '' === $cbc_state ) {
	$cbc_state_text = __( 'Server osvježava katalog, cijene i zalihe, i trgovina upisuje izmjene po rasporedu.', 'connect-by-code' );
} elseif ( Slots::MANUAL === $cbc_state ) {
	$cbc_state_text = __( 'Pauziran ručno. Proizvodi u trgovini se ne mijenjaju, a katalog se i dalje priprema. „Nastavi rad” upisuje pripremljeni katalog.', 'connect-by-code' );
} else {
	$cbc_state_text = Imports::paused_title( $cbc_state );
}

$cbc_resume_blocked = Slots::MANUAL === $cbc_state && ! Slots::free();
?>
<div class="cdc-supplier-settings<?php echo $cbc_editable ? ' cdc-supplier-settings--split' : ''; ?>" data-tab="settings"<?php echo 'settings' === $cbc_supplier_tab || ! $cbc_editable ? '' : ' hidden'; ?>>
	<?php if ( $cbc_editable ) : ?>
	<div class="cdc-wizard-card">
		<div class="cdc-wizard-card__head">
			<span class="dashicons dashicons-controls-pause"></span>
			<div class="cdc-wizard-card__title">
				<strong><?php echo esc_html__( 'Rad dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Pauza zaustavlja svaki upis u trgovinu. Veza, katalog, odabir, polja i marže i dalje se mogu pripremati i mijenjati.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="cdc-wizard-card__body">
			<div class="cdc-supplier-state<?php echo '' === $cbc_state ? ' is-active' : ' is-paused'; ?>">
				<span class="cdc-supplier-state__badge"><?php echo esc_html( '' === $cbc_state ? __( 'Radi', 'connect-by-code' ) : __( 'Pauziran', 'connect-by-code' ) ); ?></span>
				<p><?php echo esc_html( $cbc_state_text ); ?></p>
			</div>

			<p class="cdc-supplier-settings__rule">
				<?php
				/* translators: %s: what happens to the products, e.g. Označi da nije na stanju */
				echo esc_html( sprintf( __( 'Kad plan licence ne pokriva dobavljača, njegovi proizvodi: %s.', 'connect-by-code' ), $cbc_rule ) );
				?>
				<a href="<?php echo esc_url( $cbc_rules_url ); ?>"><?php echo esc_html__( 'Promijeni pravilo', 'connect-by-code' ); ?></a>
			</p>

			<div class="cdc-supplier-settings__actions">
				<?php if ( Slots::PLAN === $cbc_state || ( Slots::MANUAL === $cbc_state && Slots::over() ) ) : ?>
				<button type="button" class="cdc-btn cdc-btn--primary" data-cbc-slots-open><?php echo esc_html__( 'Odaberi dobavljače', 'connect-by-code' ); ?></button>
				<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( License::ACCOUNT_URL ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( 'Prijeđi na veći plan', 'connect-by-code' ); ?></a>
				<?php else : ?>
				<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
					<input type="hidden" name="action" value="cbc_supplier_pause">
					<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
					<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
					<?php if ( '' === $cbc_state ) : ?>
					<input type="hidden" name="cbc_paused" value="1">
					<button type="submit" class="cdc-btn cdc-btn--ghost"
						data-cdc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Pauzirati dobavljača %s?', 'connect-by-code' ), $cbc_label ) ); ?>"
						data-cdc-confirm="<?php echo esc_attr( __( 'Uvoz u trgovinu staje.', 'connect-by-code' ) . ' ' . Slots::products_note( Slots::MANUAL ) . ' ' . __( 'Mjesto u planu se oslobađa.', 'connect-by-code' ) ); ?>"
						data-cdc-confirm-ok="<?php echo esc_attr__( 'Pauziraj', 'connect-by-code' ); ?>">
						<span class="dashicons dashicons-controls-pause" aria-hidden="true"></span>
						<?php echo esc_html__( 'Pauziraj dobavljača', 'connect-by-code' ); ?>
					</button>
					<?php else : ?>
					<input type="hidden" name="cbc_paused" value="0">
					<button type="submit" class="cdc-btn cdc-btn--primary"<?php disabled( $cbc_resume_blocked ); ?>>
						<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
						<?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?>
					</button>
					<?php endif; ?>
				</form>
				<?php if ( $cbc_resume_blocked ) : ?>
				<p class="cdc-supplier-settings__hint">
					<?php
					/* translators: %s: supplier slots */
					echo esc_html( sprintf( __( 'Plan dopušta %s dobavljača i sva mjesta su zauzeta. Pauziraj ili obriši drugog dobavljača, ili prijeđi na veći plan.', 'connect-by-code' ), number_format_i18n( Slots::limit() ) ) );
					?>
				</p>
				<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
	<?php endif; ?>

	<section class="cdc-settings-danger<?php echo $cbc_editable ? ' cdc-settings-danger--card' : ''; ?>" aria-labelledby="cbc-supplier-danger-title">
		<h3 id="cbc-supplier-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
		<form class="cdc-settings-danger__row" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
			<input type="hidden" name="action" value="cbc_supplier_delete">
			<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>

			<div>
				<strong><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Briše vezu sa serverom, pristupne podatke, odabir kategorija, marže i stanje uvoza. Zapisi u logu ostaju.', 'connect-by-code' ); ?></p>

				<fieldset class="cdc-pick">
					<legend>
						<?php
						/* translators: %s: number of products */
						echo esc_html( sprintf( __( 'Proizvodi dobavljača u trgovini: %s', 'connect-by-code' ), number_format_i18n( $cbc_products ) ) );
						?>
					</legend>
					<label class="cdc-pick__option">
						<input type="radio" name="cbc_products" value="keep" checked>
						<span>
							<strong><?php echo esc_html__( 'Zadrži proizvode u trgovini', 'connect-by-code' ); ?></strong>
							<small><?php echo esc_html__( 'Ostaju kakvi su sada i dalje ih uređuješ ručno.', 'connect-by-code' ); ?></small>
						</span>
					</label>
					<label class="cdc-pick__option">
						<input type="radio" name="cbc_products" value="trash">
						<span>
							<strong><?php echo esc_html__( 'Premjesti proizvode u smeće', 'connect-by-code' ); ?></strong>
							<small><?php echo esc_html__( 'Iz smeća ih možeš vratiti ručno.', 'connect-by-code' ); ?></small>
						</span>
					</label>
				</fieldset>

				<p><?php echo esc_html__( 'Proizvod koji nudi i drugi dobavljač ostaje u trgovini, s cijenom i zalihom tog dobavljača.', 'connect-by-code' ); ?></p>
			</div>

			<button type="submit" class="cdc-btn cdc-btn--danger"
				data-cdc-confirm-danger
				data-cdc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Obrisati dobavljača %s?', 'connect-by-code' ), $cbc_label ) ); ?>"
				data-cdc-confirm="<?php echo esc_attr__( 'Veza, pristupni podaci, odabir i marže brišu se trajno. Proizvodi se obrađuju u pozadini, kako si odabrao.', 'connect-by-code' ); ?>"
				data-cdc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>">
				<span class="dashicons dashicons-trash" aria-hidden="true"></span>
				<?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?>
			</button>
		</form>
	</section>
</div>
