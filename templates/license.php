<?php
/**
 * Licenca: the activation form (no key, a refused key or "Promijeni licencu"), or the active or
 * expired license with its usage.
 *
 * @var array<string, mixed> $cbc_license License::view() data.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Support\Links;

defined( 'ABSPATH' ) || exit;

$cbc_license    = isset( $cbc_license ) && is_array( $cbc_license ) ? $cbc_license : array();
$cbc_expired    = ! empty( $cbc_license['is_expired'] );
$cbc_days_left  = (int) ( $cbc_license['days_left'] ?? 0 );
$cbc_used       = (int) ( $cbc_license['suppliers_used'] ?? 0 );
$cbc_limit      = array_key_exists( 'suppliers_limit', $cbc_license ) ? $cbc_license['suppliers_limit'] : 0;
$cbc_key        = (string) ( $cbc_license['key'] ?? '' );
$cbc_new_key    = (string) ( $cbc_license['new_key_url'] ?? admin_url( 'admin.php?page=connect-by-code-license&cbc_new_key=1' ) );
$cbc_expires    = (string) ( $cbc_license['expires_label'] ?? '—' );
$cbc_post       = admin_url( 'admin-post.php' );
$cbc_hero_img   = is_readable( CBC_PATH . 'assets/img/licenca.webp' ) ? CBC_URL . 'assets/img/licenca.webp' : '';
$cbc_products   = post_type_exists( 'product' ) ? admin_url( 'edit.php?post_type=product' ) : admin_url( 'admin.php?page=connect-by-code' );
$cbc_foot_state = null === $cbc_limit ? 'ok' : ( $cbc_limit <= 0 ? 'info' : ( $cbc_used >= $cbc_limit ? 'error' : 'ok' ) );
$cbc_state      = (string) ( $cbc_license['state'] ?? '' );
$cbc_badge      = array(
	'suspended' => __( 'Suspendirana', 'connect-by-code' ),
	'blocked'   => __( 'Domena blokirana', 'connect-by-code' ),
)[ $cbc_state ] ?? ( $cbc_expired ? ( ! empty( $cbc_license['unverified'] ) ? __( 'Nije potvrđena', 'connect-by-code' ) : __( 'Istekla', 'connect-by-code' ) ) : __( 'Aktivna', 'connect-by-code' ) );
$cbc_refresh    = static function ( string $class ) use ( $cbc_post ): void {
	?>
	<form method="post" action="<?php echo esc_url( $cbc_post ); ?>">
		<input type="hidden" name="action" value="cbc_license_refresh">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<button class="<?php echo esc_attr( $class ); ?>" type="submit"><?php echo esc_html__( 'Osvježi', 'connect-by-code' ); ?></button>
	</form>
	<?php
};

if ( ! empty( $cbc_license['show_activate_form'] ) ) {
	$cbc_head_title    = 'Connect by CODE.';
	$cbc_head_subtitle = __( 'Aktiviraj licencu kako bi otključao sinkronizaciju, mapiranja i napredne značajke plugina.', 'connect-by-code' );
	$cbc_invalid       = 'invalid' === ( $cbc_license['activate_state'] ?? 'empty' );
	$cbc_field_error   = (string) ( $cbc_license['activate_field'] ?? '' );
} else {
	$cbc_head_title    = __( 'Upravljanje licencom', 'connect-by-code' );
	$cbc_head_subtitle = __( 'Aktiviraj svoju Connect by CODE. licencu za automatske sinkronizacije i podršku.', 'connect-by-code' );
}
?>
<div class="wrap cbc" data-cbc-root>
	<div class="license">
		<div class="container">
			<div class="license__inner">
				<?php if ( ! empty( $cbc_license['show_activate_form'] ) ) : ?>
				<h1 class="screen-reader-text"><?php echo esc_html__( 'Licenca', 'connect-by-code' ); ?></h1>
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<hr class="wp-header-end">

				<?php
				$cbc_alert_type    = 'error';
				$cbc_alert_message = (string) ( $cbc_license['activate_alert'] ?? '' );
				include CBC_PATH . 'templates/partials/alert.php';
				?>

				<section class="license__hero">
					<?php if ( '' !== $cbc_hero_img ) : ?>
					<div class="license__art">
						<img src="<?php echo esc_url( $cbc_hero_img ); ?>" alt="">
					</div>
					<?php endif; ?>
					<div class="license__activate">
						<h2><?php echo esc_html__( 'Aktiviraj licencu', 'connect-by-code' ); ?></h2>
						<p><?php echo esc_html__( 'Unesi svoj licencni ključ kako bi aktivirao Connect by CODE. i omogućio sinkronizaciju, mapiranja i podršku.', 'connect-by-code' ); ?></p>
						<div data-cbc-save-error hidden></div>
						<form method="post" action="<?php echo esc_url( $cbc_post ); ?>">
							<input type="hidden" name="action" value="cbc_license_activate" data-cbc-keep>
							<?php if ( ! empty( $cbc_license['force_new_key'] ) ) : ?>
							<input type="hidden" name="cbc_new_key" value="1">
							<?php endif; ?>
							<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
							<label for="cbc_license_key"><?php echo esc_html__( 'Licencni ključ', 'connect-by-code' ); ?></label>
							<input type="text" id="cbc_license_key" name="cbc_license_key" value="<?php echo esc_attr( (string) ( $cbc_license['posted_key'] ?? '' ) ); ?>"
								placeholder="CC-XXXX-XXXX-XXXX" autocomplete="off" spellcheck="false"<?php echo $cbc_invalid ? ' aria-invalid="true"' : ''; ?>>
							<?php if ( '' !== $cbc_field_error ) : ?>
							<span class="license__error"><?php echo esc_html( $cbc_field_error ); ?></span>
							<?php endif; ?>
							<div class="license__buttons">
								<button class="btn btn--primary" type="submit"><?php echo esc_html__( 'Aktiviraj licencu', 'connect-by-code' ); ?></button>
								<a class="btn btn--ghost" href="<?php echo esc_url( Links::PRICING ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Kako do licence?', 'connect-by-code' ); ?></a>
							</div>
						</form>
						<p class="license__note"><?php echo esc_html__( 'Licenca je vezana uz ovu instalaciju i domenu.', 'connect-by-code' ); ?></p>
					</div>
				</section>

				<div class="license__info">
					<section class="license__info-card">
						<h2><?php echo esc_html__( 'Što dobivaš', 'connect-by-code' ); ?></h2>
						<ul>
							<li><?php echo esc_html__( 'Sinkronizacija dobavljača', 'connect-by-code' ); ?></li>
							<li><?php echo esc_html__( 'Mapiranje polja i kategorija', 'connect-by-code' ); ?></li>
							<li><?php echo esc_html__( 'Automatske sinkronizacije kataloga, cijena i zaliha', 'connect-by-code' ); ?></li>
						</ul>
					</section>
					<section class="license__info-card license__info-card--shield">
						<h2><?php echo esc_html__( 'Sigurnost', 'connect-by-code' ); ?></h2>
						<p><?php echo esc_html__( 'Tvoj licencni ključ sigurno se pohranjuje i povezan je samo s ovom web stranicom.', 'connect-by-code' ); ?></p>
					</section>
					<section class="license__info-card license__info-card--list">
						<h2><?php echo esc_html__( 'Brzi koraci', 'connect-by-code' ); ?></h2>
						<ol>
							<li><?php echo esc_html__( 'Unesi ključ', 'connect-by-code' ); ?></li>
							<li><?php echo esc_html__( 'Aktiviraj licencu', 'connect-by-code' ); ?></li>
							<li><?php echo esc_html__( 'Dodaj prvog dobavljača', 'connect-by-code' ); ?></li>
						</ol>
					</section>
				</div>
				<?php else : ?>
				<?php include CBC_PATH . 'templates/partials/header.php'; ?>

				<hr class="wp-header-end">

				<?php
				$cbc_alert_type    = 'error';
				$cbc_alert_message = (string) ( $cbc_license['refresh_alert'] ?? '' );
				include CBC_PATH . 'templates/partials/alert.php';

				if ( ! empty( $cbc_license['refreshed'] ) ) {
					$cbc_alert_type    = 'success';
					$cbc_alert_message = __( 'Licenca je osvježena. Prava vrijede odmah.', 'connect-by-code' );
					include CBC_PATH . 'templates/partials/alert.php';
				}
				?>

				<?php if ( '' !== $cbc_state ) : ?>
				<div class="license__banner is-expired">
					<div>
						<strong><?php echo esc_html( 'suspended' === $cbc_state ? __( 'Licenca je suspendirana', 'connect-by-code' ) : __( 'Licenca ne vrijedi za ovu domenu', 'connect-by-code' ) ); ?></strong>
						<span><?php echo esc_html__( 'Sinkronizacija je pauzirana. Proizvodi i postavke u trgovini ostaju. Za pomoć se javi na info@code.hr.', 'connect-by-code' ); ?></span>
					</div>
					<?php $cbc_refresh( 'btn btn--primary' ); ?>
				</div>
				<?php elseif ( $cbc_expired && ! empty( $cbc_license['unverified'] ) ) : ?>
				<div class="license__banner is-expired">
					<div>
						<strong><?php echo esc_html__( 'Licenca nije potvrđena', 'connect-by-code' ); ?></strong>
						<span><?php echo esc_html__( 'Poslužitelj licence ne odgovara više od 7 dana. Sinkronizacija je pauzirana dok se licenca ponovno ne potvrdi. Proizvodi u trgovini ostaju.', 'connect-by-code' ); ?></span>
					</div>
					<?php $cbc_refresh( 'btn btn--primary' ); ?>
				</div>
				<?php elseif ( $cbc_expired ) : ?>
				<div class="license__banner is-expired">
					<div>
						<strong><?php echo esc_html__( 'Licenca je istekla', 'connect-by-code' ); ?></strong>
						<span><?php echo esc_html__( 'Sinkronizacija je pauzirana dok ne obnoviš licencu. Proizvodi u trgovini ostaju.', 'connect-by-code' ); ?></span>
					</div>
					<a class="btn btn--primary" href="<?php echo esc_url( (string) ( $cbc_license['renew_url'] ?? $cbc_new_key ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Obnovi licencu', 'connect-by-code' ); ?></a>
				</div>
				<?php elseif ( ! empty( $cbc_license['is_active'] ) ) : ?>
				<div class="license__banner">
					<div>
						<strong><?php echo esc_html__( 'Licenca je aktivna', 'connect-by-code' ); ?></strong>
						<span>
							<?php
							if ( ! empty( $cbc_license['lifetime'] ) ) {
								echo esc_html__( 'Vaša Connect by CODE. licenca je aktivna i ne istječe.', 'connect-by-code' );
							} else {
								/* translators: %s: expiry date */
								echo esc_html( sprintf( __( 'Vaša Connect by CODE. licenca je aktivna. Ističe %s', 'connect-by-code' ), $cbc_expires ) );
							}
							?>
						</span>
					</div>
				</div>
				<?php endif; ?>

				<div class="license__row">
					<section class="license__card">
						<h2><?php echo esc_html__( 'Informacije o licenci', 'connect-by-code' ); ?></h2>
						<ul class="license__facts">
							<li class="license__fact">
								<span><?php echo esc_html__( 'Status', 'connect-by-code' ); ?></span>
								<strong class="license__badge<?php echo $cbc_expired ? ' is-expired' : ''; ?>"><?php echo esc_html( $cbc_badge ); ?></strong>
							</li>
							<li class="license__fact license__fact--key">
								<span><?php echo esc_html__( 'Ključ', 'connect-by-code' ); ?></span>
								<?php if ( '' !== $cbc_key ) : ?>
								<div class="license__key">
									<input class="screen-reader-text" type="checkbox" id="cbc-license-key-reveal">
									<input class="license__key-masked" type="text" value="<?php echo esc_attr( (string) ( $cbc_license['key_masked'] ?? '' ) ); ?>" readonly autocomplete="off" spellcheck="false" tabindex="-1" aria-hidden="true" aria-label="<?php echo esc_attr__( 'Licencni ključ', 'connect-by-code' ); ?>">
									<input class="license__key-full" type="text" value="<?php echo esc_attr( $cbc_key ); ?>" readonly autocomplete="off" spellcheck="false" aria-label="<?php echo esc_attr__( 'Licencni ključ', 'connect-by-code' ); ?>">
									<label for="cbc-license-key-reveal" aria-label="<?php echo esc_attr__( 'Prikaži ili sakrij ključ', 'connect-by-code' ); ?>"></label>
								</div>
								<?php else : ?>
								<strong><?php echo esc_html__( 'Licencni ključ nije unesen', 'connect-by-code' ); ?></strong>
								<?php endif; ?>
							</li>
							<li class="license__fact license__fact--tag">
								<span><?php echo esc_html__( 'Tip licence', 'connect-by-code' ); ?></span>
								<strong>
									<?php echo esc_html( (string) ( $cbc_license['plan'] ?? '—' ) ); ?>
									<?php if ( ! $cbc_expired ) : ?>
									<span class="license__popular"><?php echo esc_html__( 'Most popular', 'connect-by-code' ); ?></span>
									<?php endif; ?>
								</strong>
							</li>
							<li class="license__fact license__fact--calendar">
								<span><?php echo esc_html__( 'Ističe', 'connect-by-code' ); ?></span>
								<strong<?php echo $cbc_expired ? ' class="is-expired"' : ''; ?>><?php echo esc_html( $cbc_expires ); ?></strong>
							</li>
							<li class="license__fact license__fact--site">
								<span><?php echo esc_html__( 'Web stranica', 'connect-by-code' ); ?></span>
								<strong><?php echo esc_html( (string) ( $cbc_license['site_host'] ?? '—' ) ); ?></strong>
							</li>
							<li class="license__fact license__fact--clock">
								<span><?php echo esc_html__( 'Aktivirano', 'connect-by-code' ); ?></span>
								<strong><?php echo esc_html( (string) ( $cbc_license['activated_label'] ?? '—' ) ); ?></strong>
							</li>
						</ul>
						<div class="license__actions">
							<a class="btn btn--ghost btn--update" href="<?php echo esc_url( $cbc_new_key ); ?>"><?php echo esc_html__( 'Promijeni licencu', 'connect-by-code' ); ?></a>
							<?php $cbc_refresh( 'btn btn--link' ); ?>
							<form method="post" action="<?php echo esc_url( $cbc_post ); ?>">
								<input type="hidden" name="action" value="cbc_license_deactivate">
								<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
								<button class="btn btn--link" type="submit"
									data-cbc-confirm-title="<?php echo esc_attr__( 'Ukloni licencu', 'connect-by-code' ); ?>"
									data-cbc-confirm="<?php echo esc_attr__( 'Licenca će se ukloniti s ovog shopa. Sinkronizacija se gasi dok ponovno ne uneseš ključ.', 'connect-by-code' ); ?>"
									data-cbc-confirm-ok="<?php echo esc_attr__( 'Ukloni', 'connect-by-code' ); ?>"
									data-cbc-confirm-danger><?php echo esc_html__( 'Ukloni licencu', 'connect-by-code' ); ?></button>
							</form>
						</div>
					</section>

					<section class="license__card">
						<h2><?php echo esc_html__( 'Vaša licenca uključuje', 'connect-by-code' ); ?></h2>
						<ul class="license__includes">
							<?php foreach ( (array) ( $cbc_license['includes'] ?? array() ) as $cbc_item ) : ?>
							<li><?php echo esc_html( (string) $cbc_item ); ?></li>
							<?php endforeach; ?>
						</ul>
					</section>
				</div>

				<div class="license__usage">
					<div class="stats">
						<section class="stats__card stats__card--groups">
							<div class="stats__top">
								<div>
									<span><?php echo esc_html__( 'Dobavljači', 'connect-by-code' ); ?></span>
									<strong><?php echo esc_html( (string) ( $cbc_license['suppliers_usage'] ?? '' ) ); ?></strong>
								</div>
							</div>
							<p class="stats__foot stats__foot--<?php echo esc_attr( $cbc_foot_state . ( 'info' === $cbc_foot_state ? ' is-muted' : '' ) ); ?>"><?php echo esc_html( (string) ( $cbc_license['suppliers_note'] ?? '' ) ); ?></p>
						</section>
						<section class="stats__card stats__card--update">
							<div class="stats__top">
								<div>
									<span><?php echo esc_html__( 'Sinkronizacija (30 dana)', 'connect-by-code' ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( (int) ( $cbc_license['sync_30d'] ?? 0 ) ) ); ?></strong>
								</div>
							</div>
							<p class="stats__foot"><a class="btn btn--link" href="<?php echo esc_url( Admin::url( Admin::LOGS_PAGE ) ); ?>"><?php echo esc_html__( 'Detalji', 'connect-by-code' ); ?></a></p>
						</section>
						<section class="stats__card">
							<div class="stats__top">
								<div>
									<span><?php echo esc_html__( 'Artikala sinkronizirano', 'connect-by-code' ); ?></span>
									<strong><?php echo esc_html( number_format_i18n( (int) ( $cbc_license['sku_used'] ?? 0 ) ) ); ?></strong>
								</div>
							</div>
							<p class="stats__foot"><a class="btn btn--link" href="<?php echo esc_url( $cbc_products ); ?>"><?php echo esc_html__( 'Detalji', 'connect-by-code' ); ?></a></p>
						</section>
					</div>

					<section class="license__card license__renew<?php echo $cbc_expired ? ' is-expired' : ''; ?>">
						<h2><?php echo esc_html__( 'Obnovi licencu', 'connect-by-code' ); ?></h2>
						<p>
							<?php
							if ( $cbc_expired ) {
								/* translators: %s: expiry date */
								echo wp_kses( sprintf( __( 'Vaša licenca je istekla %s', 'connect-by-code' ), '<strong>' . esc_html( $cbc_expires ) . '</strong>' ), array( 'strong' => array() ) );
							} elseif ( $cbc_days_left > 0 ) {
								/* translators: %d: days remaining */
								echo esc_html( sprintf( _n( 'Vaša licenca istječe za %d dan.', 'Vaša licenca istječe za %d dana.', $cbc_days_left, 'connect-by-code' ), $cbc_days_left ) );
							} else {
								echo esc_html__( 'Vaša licenca ne istječe.', 'connect-by-code' );
							}
							?>
						</p>
						<div>
							<a class="btn btn--primary btn--block btn--calendar" href="<?php echo esc_url( (string) ( $cbc_license['renew_url'] ?? '' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__( 'Obnovi licencu', 'connect-by-code' ); ?></a>
							<a class="btn btn--link" href="<?php echo esc_url( $cbc_new_key ); ?>"><?php echo esc_html__( 'Unesi novi licencni ključ', 'connect-by-code' ); ?></a>
						</div>
					</section>
				</div>
				<?php endif; ?>

				<?php include CBC_PATH . 'templates/partials/footer.php'; ?>
			</div>
		</div>
	</div>
</div>
