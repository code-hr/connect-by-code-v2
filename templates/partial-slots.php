<?php
/**
 * Supplier slots on every screen: the result of a pause, resume, choice or removal, and while the suppliers
 * wait after a downgrade, a notice and the choice of the ones that work.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\License\License;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after a redirect.
$cbc_slots_done  = isset( $_GET['cbc_slots'] ) ? sanitize_key( wp_unslash( $_GET['cbc_slots'] ) ) : '';
$cbc_slots_error = isset( $_GET['cbc_slots_error'] ) ? sanitize_key( wp_unslash( $_GET['cbc_slots_error'] ) ) : '';
$cbc_slots_label = isset( $_GET['cbc_label'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['cbc_label'] ) ) ) : '';
$cbc_slots_count = isset( $_GET['cbc_count'] ) ? absint( $_GET['cbc_count'] ) : 0;
// phpcs:enable

$cbc_slots_sources = Sources::all();
$cbc_slots_name    = static fn ( string $id ): string => (string) ( $cbc_slots_sources[ $id ]['label'] ?? $id );
$cbc_slots_working = array_map( $cbc_slots_name, array_values( array_diff( array_keys( $cbc_slots_sources ), Slots::paused() ) ) );
$cbc_slots_done_texts = array(
	'paused'  => $cbc_slots_count > 1
		/* translators: %s: number of suppliers */
		? sprintf( __( 'Pauzirano je %s dobavljača.', 'connect-by-code' ), number_format_i18n( $cbc_slots_count ) ) . ' ' . Slots::products_note( Slots::MANUAL )
		: __( 'Dobavljač je pauziran.', 'connect-by-code' ) . ' ' . Slots::products_note( Slots::MANUAL ),
	'paused_none' => __( 'Odabrani dobavljači su već pauzirani.', 'connect-by-code' ),
	'resumed' => __( 'Dobavljač opet radi. Uvoz upisuje pripremljeni katalog.', 'connect-by-code' ),
	'kept'    => array() === $cbc_slots_working
		? __( 'Odabir je spremljen. Svi dobavljači su pauzirani.', 'connect-by-code' )
		/* translators: %s: supplier names */
		: sprintf( __( 'Odabir je spremljen. Rade: %s.', 'connect-by-code' ), implode( ', ', $cbc_slots_working ) ),
	/* translators: %s: connection name */
	'released' => '' !== $cbc_slots_label
		? sprintf( __( 'Veza %s je odvezana. Mjesto na planu je slobodno.', 'connect-by-code' ), $cbc_slots_label )
		: __( 'Veza je odvezana. Mjesto na planu je slobodno.', 'connect-by-code' ),
	'retried'  => '' !== $cbc_slots_label
		/* translators: %s: connection name */
		? sprintf( __( 'Veza %s se ponovno provjerava. Ako dobavljač traži razmak između poziva, provjera čeka svoj termin.', 'connect-by-code' ), $cbc_slots_label )
		: __( 'Veza se ponovno provjerava. Ako dobavljač traži razmak između poziva, provjera čeka svoj termin.', 'connect-by-code' ),
	/* translators: %s: supplier name */
	'deleted' => $cbc_slots_count > 1
		/* translators: %s: number of suppliers */
		? sprintf( __( 'Obrisano je %s dobavljača. Proizvodi se obrađuju u pozadini.', 'connect-by-code' ), number_format_i18n( $cbc_slots_count ) )
		/* translators: %s: supplier name */
		: sprintf( __( 'Dobavljač %s je obrisan. Proizvodi se obrađuju u pozadini.', 'connect-by-code' ), $cbc_slots_label ),
);
$cbc_slots_error_texts = array(
	'limit'    => __( 'Plan je popunjen. Pauziraj ili obriši drugog dobavljača, ili prijeđi na veći plan.', 'connect-by-code' ),
	'paused'   => __( 'Dobavljač je pauziran. Nastavi ga pa ponovi radnju.', 'connect-by-code' ),
	'supplier' => __( 'Odabrani dobavljač nije povezan na serveru.', 'connect-by-code' ),
	'server'   => __( 'Server trenutno ne prima promjenu. Pokušaj ponovo za minutu.', 'connect-by-code' ),
	'state'    => __( 'Veza se ne može ponovno provjeriti: nije neuspjela ili više ne postoji.', 'connect-by-code' ),
);

$cbc_notice_url = '';

if ( isset( $cbc_slots_error_texts[ $cbc_slots_error ] ) ) {
	$cbc_notice_type    = 'error';
	$cbc_notice_message = $cbc_slots_error_texts[ $cbc_slots_error ];
	include CBC_PATH . 'templates/partial-notice.php';
} elseif ( isset( $cbc_slots_done_texts[ $cbc_slots_done ] ) ) {
	$cbc_notice_type    = 'success';
	$cbc_notice_message = $cbc_slots_done_texts[ $cbc_slots_done ];
	include CBC_PATH . 'templates/partial-notice.php';
}

if ( ! License::is_active() || ! Slots::over() ) {
	return;
}

$cbc_slots_limit = Slots::limit();
$cbc_slots_plan  = ucfirst( License::plan() );
$cbc_slots_rule  = Settings::paused_actions()[ Settings::get()['paused'] ] ?? '';
?>
<div class="cdc-notice cdc-notice--warning cdc-slots-notice" role="alert">
	<span class="cdc-notice__icon dashicons dashicons-warning"></span>
	<p>
		<?php
		/* translators: 1: plan name, 2: supplier slots, 3: connected suppliers */
		echo esc_html( sprintf( __( 'Plan %1$s dopušta %2$s dobavljača, a povezano ih je %3$s. Svi su pauzirani dok ne odabereš koji rade.', 'connect-by-code' ), $cbc_slots_plan, number_format_i18n( $cbc_slots_limit ), number_format_i18n( count( $cbc_slots_sources ) ) ) );
		?>
	</p>
	<button type="button" class="cdc-btn cdc-btn--primary cdc-slots-notice__open" data-cbc-slots-open><?php echo esc_html__( 'Odaberi dobavljače', 'connect-by-code' ); ?></button>
</div>

<dialog class="cdc-confirm cdc-slots" id="cbc-slots" aria-labelledby="cbc-slots-title" data-cbc-slots-max="<?php echo esc_attr( (string) $cbc_slots_limit ); ?>"
	data-cbc-slots-seen="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( Admin::NONCE ) ); ?>"<?php echo Slots::prompt() ? ' data-cbc-slots-auto' : ''; ?>>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-confirm-box cdc-slots__box">
		<input type="hidden" name="action" value="cbc_keep_suppliers">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<button class="cdc-confirm-close" type="button" data-cbc-slots-close aria-label="<?php echo esc_attr__( 'Zatvori', 'connect-by-code' ); ?>">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
		<div class="cdc-confirm-head">
			<span class="cdc-confirm-icon dashicons dashicons-info"></span>
			<h1 id="cbc-slots-title" class="cdc-confirm-title"><?php echo esc_html__( 'Odaberi dobavljače koji rade', 'connect-by-code' ); ?></h1>
		</div>
		<p class="cdc-confirm-text">
			<?php
			/* translators: 1: plan name, 2: supplier slots */
			echo esc_html( sprintf( __( 'Plan %1$s dopušta najviše %2$s. Odabrani odmah nastavljaju s punim uvozom. Neodabrani ostaju pauzirani, a nastavljaš ih u postavkama dobavljača kad imaš slobodno mjesto.', 'connect-by-code' ), $cbc_slots_plan, number_format_i18n( $cbc_slots_limit ) ) );
			?>
		</p>
		<ul class="cdc-slots__list">
			<?php
			foreach ( $cbc_slots_sources as $cbc_slots_id => $cbc_slots_source ) :
				$cbc_slots_id    = (string) $cbc_slots_id;
				$cbc_slots_state = Slots::state( $cbc_slots_id );
				$cbc_slots_count = Sources::imported( $cbc_slots_id );
				?>
			<li>
				<label class="cdc-pick__option">
					<input type="checkbox" name="cbc_keep[]" value="<?php echo esc_attr( $cbc_slots_id ); ?>">
					<?php if ( '' !== (string) ( $cbc_slots_source['logo'] ?? '' ) ) : ?>
					<img src="<?php echo esc_url( Sources::logo_url( (string) $cbc_slots_source['logo'] ) ); ?>" alt="" width="28" height="28">
					<?php endif; ?>
					<span>
						<strong><?php echo esc_html( (string) $cbc_slots_source['label'] ); ?></strong>
						<small>
							<?php
							/* translators: %s: number of products */
							echo esc_html( sprintf( _n( '%s proizvod', '%s proizvoda', $cbc_slots_count, 'connect-by-code' ), number_format_i18n( $cbc_slots_count ) ) );
							echo ' · ';
							echo esc_html( Slots::MANUAL === $cbc_slots_state ? __( 'pauziran ručno', 'connect-by-code' ) : __( 'čeka odabir', 'connect-by-code' ) );
							?>
						</small>
					</span>
				</label>
			</li>
			<?php endforeach; ?>
		</ul>
		<p class="cdc-slots__note">
			<?php
			/* translators: %s: what happens to the products, e.g. Označi da nije na stanju */
			echo esc_html( sprintf( __( 'Proizvodi pauziranih: %s.', 'connect-by-code' ), $cbc_slots_rule ) );
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=connect-by-code-settings' ) ); ?>"><?php echo esc_html__( 'Pravilo u Postavkama', 'connect-by-code' ); ?></a>
		</p>
		<div class="cdc-confirm-actions">
			<span class="cdc-slots__count" data-cbc-slots-count
				data-text="<?php /* translators: 1: chosen, 2: supplier slots */ echo esc_attr__( 'Odabrano %1$s od najviše %2$s', 'connect-by-code' ); ?>"></span>
			<a class="cdc-btn cdc-btn--ghost" href="<?php echo esc_url( License::ACCOUNT_URL ); ?>" target="_blank" rel="noopener"><?php echo esc_html__( 'Veći plan', 'connect-by-code' ); ?></a>
			<button type="button" class="cdc-btn cdc-btn--ghost" data-cbc-slots-close><?php echo esc_html__( 'Kasnije', 'connect-by-code' ); ?></button>
			<button type="submit" class="cdc-btn cdc-btn--primary" data-cbc-slots-save
				data-text="<?php echo esc_attr__( 'Aktiviraj odabrane', 'connect-by-code' ); ?>"
				data-none="<?php echo esc_attr__( 'Ostavi sve pauzirane', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Ostavi sve pauzirane', 'connect-by-code' ); ?></button>
		</div>
	</form>
</dialog>
