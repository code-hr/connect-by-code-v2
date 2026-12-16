<?php
/**
 * Licenca — aktivacija, nevažeći ključ, aktivna i istekla.
 *
 * @var array<string, mixed> $cbc_license
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_license         = isset( $cbc_license ) && is_array( $cbc_license ) ? $cbc_license : array();
$show_activate_form  = ! empty( $cbc_license['show_activate_form'] );
$is_expired          = ! empty( $cbc_license['is_expired'] );
$is_active           = ! empty( $cbc_license['is_active'] );
$days_left           = (int) ( $cbc_license['days_left'] ?? 0 );
$suppliers_used      = (int) ( $cbc_license['suppliers_used'] ?? 0 );
$suppliers_limit     = (int) ( $cbc_license['suppliers_limit'] ?? 0 );
$suppliers_note      = (string) ( $cbc_license['suppliers_note'] ?? '' );
$sync_30d            = (int) ( $cbc_license['sync_30d'] ?? 0 );
$sku_used            = (int) ( $cbc_license['sku_used'] ?? 0 );
$logs_url            = admin_url( 'admin.php?page=connect-by-code-logs' );
$products_url        = post_type_exists( 'product' ) ? admin_url( 'edit.php?post_type=product' ) : admin_url( 'admin.php?page=connect-by-code' );
$activate_state      = isset( $cbc_license['activate_state'] ) ? (string) $cbc_license['activate_state'] : 'empty';
$activate_alert      = isset( $cbc_license['activate_alert'] ) ? (string) $cbc_license['activate_alert'] : '';
$activate_field      = isset( $cbc_license['activate_field'] ) ? (string) $cbc_license['activate_field'] : '';
$posted_key          = isset( $cbc_license['posted_key'] ) ? (string) $cbc_license['posted_key'] : '';
$license_key         = isset( $cbc_license['key'] ) ? (string) $cbc_license['key'] : '';
$license_key_masked  = isset( $cbc_license['key_masked'] ) ? (string) $cbc_license['key_masked'] : '';
$new_key_url         = isset( $cbc_license['new_key_url'] ) ? (string) $cbc_license['new_key_url'] : admin_url( 'admin.php?page=connect-by-code-license&cbc_new_key=1' );
$includes            = isset( $cbc_license['includes'] ) && is_array( $cbc_license['includes'] ) ? $cbc_license['includes'] : array();
$input_invalid       = 'invalid' === $activate_state;
$cbc_post            = admin_url( 'admin-post.php' );
$cbc_hero_img        = is_readable( CBC_PATH . 'assets/img/licenca.webp' ) ? CBC_URL . 'assets/img/licenca.webp' : '';
$cbc_head_new_url    = '';
$cbc_can_license     = current_user_can( Admin::ADMIN );

if ( $show_activate_form ) :
	$cbc_head_title    = 'Connect by CODE.';
	$cbc_head_subtitle = 'Aktiviraj licencu kako bi otključao sinkronizaciju, mapiranja i napredne značajke plugina.';
	?>
<div class="wrap cdc-license cdc-license--activate">
	<h1 class="screen-reader-text">Licenca</h1>
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<?php if ( '' !== $activate_alert ) : ?>
	<div class="cdc-license__alert" role="alert">
		<span class="cdc-license__alert-icon dashicons dashicons-warning"></span>
		<p><?php echo esc_html( $activate_alert ); ?></p>
		<button type="button" class="cdc-license__alert-close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>
	<?php endif; ?>

	<section class="cdc-license__hero<?php echo '' === $cbc_hero_img ? ' cdc-license__hero--form-only' : ''; ?>">
		<?php if ( '' !== $cbc_hero_img ) : ?>
		<div class="cdc-license__hero-art">
			<img src="<?php echo esc_url( $cbc_hero_img ); ?>" alt="">
		</div>
		<?php endif; ?>
		<div class="cdc-license__hero-form">
			<h2>Aktiviraj licencu</h2>
			<p>Unesi svoj licencni ključ kako bi aktivirao Connect by CODE. i omogućio sinkronizaciju, mapiranja i podršku.</p>
			<?php if ( $cbc_can_license ) : ?>
			<form method="post" action="<?php echo esc_url( $cbc_post ); ?>">
				<input type="hidden" name="action" value="cbc_license_activate">
				<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
				<label for="cbc_license_key">Licencni ključ</label>
				<input class="cdc-license__key-field<?php echo $input_invalid ? ' is-invalid' : ''; ?>" type="text"
					id="cbc_license_key" name="cbc_license_key" value="<?php echo esc_attr( $posted_key ); ?>"
					placeholder="CC-XXXX-XXXX-XXXX" autocomplete="off" spellcheck="false"
					<?php echo $input_invalid ? 'aria-invalid="true"' : ''; ?>>
				<?php if ( '' !== $activate_field ) : ?>
				<span class="cdc-license__field-error"><?php echo esc_html( $activate_field ); ?></span>
				<?php endif; ?>
				<div class="cdc-license__hero-actions">
					<button class="cdc-btn cdc-btn--primary" type="submit">
						Aktiviraj licencu
					</button>
					<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( Links::PRICING ); ?>" target="_blank" rel="noopener noreferrer">
						Kako do licence?
					</a>
				</div>
			</form>
			<?php else : ?>
			<p><?php echo esc_html( License::message( 'admin' ) ); ?></p>
			<?php endif; ?>
			<p class="cdc-license__hero-note">
				<span class="dashicons dashicons-info"></span>
				Licenca je vezana uz ovu instalaciju i domenu.
			</p>
		</div>
	</section>

	<div class="cdc-overview cdc-license__info-grid">
		<section class="cdc-overview__card">
			<div class="cdc-overview__head">
				<span class="cdc-overview__icon dashicons dashicons-products"></span>
				<h2>Što dobivaš</h2>
			</div>
			<ul>
				<li>Sinkronizacija dobavljača</li>
				<li>Mapiranje polja i kategorija</li>
				<li>Automatske sinkronizacije kataloga, cijena i zaliha</li>
			</ul>
		</section>
		<section class="cdc-overview__card">
			<div class="cdc-overview__head">
				<span class="cdc-overview__icon dashicons dashicons-shield"></span>
				<h2>Sigurnost</h2>
			</div>
			<p>Tvoj licencni ključ sigurno se pohranjuje i povezan je samo s ovom web stranicom.</p>
		</section>
		<section class="cdc-overview__card">
			<div class="cdc-overview__head">
				<span class="cdc-overview__icon dashicons dashicons-list-view"></span>
				<h2>Brzi koraci</h2>
			</div>
			<ol>
				<li>Unesi ključ</li>
				<li>Aktiviraj licencu</li>
				<li>Dodaj prvog dobavljača</li>
			</ol>
		</section>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
	<?php
	return;
endif;

$cbc_head_title    = 'Upravljanje licencom';
$cbc_head_subtitle = 'Aktiviraj svoju Connect by CODE. licencu za automatske sinkronizacije i podršku.';
?>
<div class="wrap cdc-license">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<hr class="wp-header-end">

	<?php if ( $is_expired ) : ?>
	<div class="cdc-banner is-expired">
		<span class="cdc-banner__icon dashicons dashicons-warning"></span>
		<div class="cdc-banner__text">
			<strong>Licenca je istekla</strong>
			<span>Sinkronizacija je pauzirana dok ne obnoviš licencu. Proizvodi u trgovini ostaju.</span>
		</div>
		<div class="cdc-banner__actions">
			<a class="cdc-btn cdc-btn--primary" href="<?php echo esc_url( (string) ( $cbc_license['renew_url'] ?? $new_key_url ) ); ?>" target="_blank" rel="noopener noreferrer">
				Obnovi licencu
			</a>
		</div>
	</div>
	<?php elseif ( $is_active ) : ?>
	<div class="cdc-banner">
		<span class="cdc-banner__icon dashicons dashicons-yes"></span>
		<div class="cdc-banner__text">
			<strong>Licenca je aktivna</strong>
			<span>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: expiry date */
						__( 'Vaša Connect by CODE. licenca je aktivna. Ističe %s', 'connect-by-code' ),
						(string) ( $cbc_license['expires_label'] ?? '—' )
					)
				);
				?>
			</span>
		</div>
	</div>
	<?php endif; ?>

	<div class="cdc-license__row">
		<section class="cdc-license__card">
			<h2>Informacije o licenci</h2>
			<ul class="cdc-license__facts">
				<li>
					<span class="dashicons dashicons-yes-alt"></span>
					<span>Status</span>
					<strong class="cdc-license__badge<?php echo $is_expired ? ' is-expired' : ''; ?>">
						<?php echo $is_expired ? 'Istekla' : 'Aktivna'; ?>
					</strong>
				</li>
				<li class="cdc-license__fact-key">
					<span class="dashicons dashicons-admin-network"></span>
					<span>Ključ</span>
					<?php if ( '' !== $license_key ) : ?>
					<div class="cdc-license__key">
						<input class="cdc-license__key-reveal screen-reader-text" type="checkbox" id="cdc-license-key-reveal">
						<input class="cdc-license__key-input cdc-license__key-input--masked" type="text"
							value="<?php echo esc_attr( $license_key_masked ); ?>" readonly autocomplete="off"
							spellcheck="false" tabindex="-1" aria-hidden="true" aria-label="Licencni ključ">
						<input class="cdc-license__key-input cdc-license__key-input--full" type="text"
							value="<?php echo esc_attr( $license_key ); ?>" readonly autocomplete="off"
							spellcheck="false" aria-label="Licencni ključ">
						<label class="cdc-license__key-toggle" for="cdc-license-key-reveal">
							<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
							<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
						</label>
					</div>
					<?php else : ?>
					<strong>Licencni ključ nije unesen</strong>
					<?php endif; ?>
				</li>
				<li>
					<span class="dashicons dashicons-tag"></span>
					<span>Tip licence</span>
					<strong>
						<?php echo esc_html( (string) ( $cbc_license['plan'] ?? '—' ) ); ?>
						<?php if ( ! $is_expired ) : ?>
						<span class="cdc-license__popular">Most popular</span>
						<?php endif; ?>
					</strong>
				</li>
				<li>
					<span class="dashicons dashicons-calendar-alt"></span>
					<span>Ističe</span>
					<strong class="<?php echo $is_expired ? 'is-expired' : ''; ?>">
						<?php echo esc_html( (string) ( $cbc_license['expires_label'] ?? '—' ) ); ?>
					</strong>
				</li>
				<li>
					<span class="dashicons dashicons-admin-site-alt3"></span>
					<span>Web stranica</span>
					<strong><?php echo esc_html( (string) ( $cbc_license['site_host'] ?? '—' ) ); ?></strong>
				</li>
				<li>
					<span class="dashicons dashicons-clock"></span>
					<span>Aktivirano</span>
					<strong><?php echo esc_html( (string) ( $cbc_license['activated_label'] ?? '—' ) ); ?></strong>
				</li>
			</ul>
			<?php if ( $cbc_can_license ) : ?>
			<div class="cdc-license__card-actions">
				<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( $new_key_url ); ?>">
					<span class="dashicons dashicons-update"></span>
					Promijeni licencu
				</a>
				<form method="post" action="<?php echo esc_url( $cbc_post ); ?>">
					<input type="hidden" name="action" value="cbc_license_deactivate">
					<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
					<button class="cdc-btn cdc-btn--link" type="submit"
						data-cdc-confirm-title="Ukloni licencu"
						data-cdc-confirm="Licenca će se ukloniti s ovog shopa. Sinkronizacija se gasi dok ponovno ne uneseš ključ."
						data-cdc-confirm-ok="Ukloni"
						data-cdc-confirm-danger>
						Ukloni licencu
					</button>
				</form>
			</div>
			<?php endif; ?>
		</section>

		<section class="cdc-license__card">
			<h2>Vaša licenca uključuje</h2>
			<ul class="cdc-license__includes">
				<?php foreach ( $includes as $item ) : ?>
				<li>
					<span class="cdc-license__check dashicons dashicons-yes"></span>
					<?php echo esc_html( (string) $item ); ?>
				</li>
				<?php endforeach; ?>
			</ul>
		</section>
	</div>

	<div class="cdc-license__usage-row">
		<div class="cdc-stats">
			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-groups"></span>
					<div class="cdc-stats__copy">
						<span><?php echo esc_html__( 'Dobavljači', 'connect-by-code' ); ?></span>
						<strong><?php echo esc_html( (string) ( $cbc_license['suppliers_usage'] ?? '' ) ); ?></strong>
					</div>
				</div>
				<?php if ( $suppliers_limit > 0 && $suppliers_used >= $suppliers_limit ) : ?>
				<p class="cdc-stats__foot">
					<span class="cdc-stats__mark is-error dashicons dashicons-warning"></span>
					<span><?php echo esc_html( $suppliers_note ); ?></span>
				</p>
				<?php elseif ( $suppliers_limit > 0 ) : ?>
				<p class="cdc-stats__foot is-ok">
					<span class="cdc-stats__mark is-ok dashicons dashicons-yes"></span>
					<span><?php echo esc_html( $suppliers_note ); ?></span>
				</p>
				<?php else : ?>
				<p class="cdc-stats__foot is-muted">
					<span class="dashicons dashicons-info"></span>
					<span><?php echo esc_html( $suppliers_note ); ?></span>
				</p>
				<?php endif; ?>
			</section>

			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-update"></span>
					<div class="cdc-stats__copy">
						<span><?php echo esc_html__( 'Sinkronizacija (30 dana)', 'connect-by-code' ); ?></span>
						<strong><?php echo esc_html( number_format_i18n( $sync_30d ) ); ?></strong>
					</div>
				</div>
				<p class="cdc-stats__foot">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $logs_url ); ?>"><?php echo esc_html__( 'Detalji', 'connect-by-code' ); ?></a>
				</p>
			</section>

			<section class="cdc-stats__card">
				<div class="cdc-stats__top">
					<span class="cdc-stats__icon dashicons dashicons-products"></span>
					<div class="cdc-stats__copy">
						<span><?php echo esc_html__( 'Artikala sinkronizirano', 'connect-by-code' ); ?></span>
						<strong><?php echo esc_html( number_format_i18n( $sku_used ) ); ?></strong>
					</div>
				</div>
				<p class="cdc-stats__foot">
					<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $products_url ); ?>"><?php echo esc_html__( 'Detalji', 'connect-by-code' ); ?></a>
				</p>
			</section>
		</div>

		<section class="cdc-license__card cdc-license__renew<?php echo $is_expired ? ' is-expired' : ''; ?>">
			<h2><?php echo esc_html__( 'Obnovi licencu', 'connect-by-code' ); ?></h2>
			<p>
				<?php if ( $is_expired ) : ?>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: expiry date */
							__( 'Vaša licenca je istekla %s', 'connect-by-code' ),
							'<strong>' . esc_html( (string) ( $cbc_license['expires_label'] ?? '—' ) ) . '</strong>'
						),
						array( 'strong' => array() )
					);
					?>
				<?php elseif ( $days_left > 0 ) : ?>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: days remaining */
							_n( 'Vaša licenca istječe za %d dan.', 'Vaša licenca istječe za %d dana.', $days_left, 'connect-by-code' ),
							$days_left
						)
					);
					?>
				<?php else : ?>
					<?php echo esc_html__( 'Vaša licenca ne istječe.', 'connect-by-code' ); ?>
				<?php endif; ?>
			</p>
			<div class="cdc-license__renew-actions">
				<a class="cdc-btn cdc-btn--primary cdc-btn--block" href="<?php echo esc_url( (string) ( $cbc_license['renew_url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer">
					<span class="dashicons dashicons-calendar-alt"></span>
					<?php echo esc_html__( 'Obnovi licencu', 'connect-by-code' ); ?>
				</a>
				<?php if ( $cbc_can_license ) : ?>
				<a class="cdc-btn cdc-btn--link" href="<?php echo esc_url( $new_key_url ); ?>">
					<?php echo esc_html__( 'Unesi novi licencni ključ', 'connect-by-code' ); ?>
				</a>
				<?php endif; ?>
			</div>
		</section>
	</div>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
