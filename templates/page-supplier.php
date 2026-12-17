<?php
/**
 * Jedan dobavljač: tabovi za sve što je čarobnjak postavio kod dodavanja.
 *
 * Pregled se crta na serveru; ostali tabovi su koraci čarobnjaka koje wizard.js puni iz kataloga
 * i sprema bez napuštanja stranice.
 *
 * @var string                     $cbc_supplier_id
 * @var string                     $cbc_supplier_tab
 * @var array<string, mixed>       $cbc_source       Sources::get().
 * @var array<string, mixed>|null  $cbc_hub_supplier Suppliers::ready(), null while the server is away.
 * @var list<array<string, mixed>> $cbc_suppliers    Only this supplier, for Povezivanje.
 * @var list<array<string, mixed>> $cbc_rows         This supplier's Imports row, with schedule.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Hub\Catalog\Gaps;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections as Hub_Connections;
use ConnectByCode\License\License;
use ConnectByCode\Migration\First_Sync;
use ConnectByCode\Suppliers\Connections;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

$cbc_head_title      = (string) $cbc_source['label'];
$cbc_head_subtitle   = 'Veza, odabir, polja, cijene i sinkronizacija ovog dobavljača.';
$cbc_head_new_url    = '';
$cbc_head_brand_logo = Sources::logo_url( (string) ( $cbc_source['logo'] ?? '' ) );
$cbc_tabs            = true;
$cbc_editable        = License::is_active() && null !== $cbc_hub_supplier;
$cbc_form            = $cbc_editable ? Connections::form( $cbc_supplier_id ) : array();

if ( ! $cbc_editable ) {
	$cbc_supplier_tab = 'overview';
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, after saving the schedule.
$cbc_saved  = isset( $_GET['cbc_saved'] );
$cbc_failed = isset( $_GET['cbc_failed'] ) ? sanitize_text_field( wp_unslash( $_GET['cbc_failed'] ) ) : '';
$cbc_catalog = isset( $_GET['cbc_catalog'] ) ? sanitize_key( wp_unslash( $_GET['cbc_catalog'] ) ) : '';
// phpcs:enable
?>
<div class="wrap" id="cbc-supplier-page">
	<?php include CBC_PATH . 'templates/partial-header.php'; ?>

	<?php
	if ( ! License::is_active() ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = License::is_expired()
			? __( 'Licenca je istekla. Obnovi je pa uredi dobavljača.', 'connect-by-code' )
			: __( 'Aktiviraj licencu pa uredi dobavljača.', 'connect-by-code' );
		$cbc_notice_url       = License::page_url();
		$cbc_notice_url_label = __( 'Licenca', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( null === $cbc_hub_supplier ) {
		$cbc_notice_type    = 'error';
		$cbc_notice_message = __( 'Server trenutno ne šalje podatke ovog dobavljača. Pregled je dostupan, a ostali tabovi se otvaraju kad se server javi.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( Slots::MANUAL === Slots::state( $cbc_supplier_id ) ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = __( 'Dobavljač je pauziran: trgovina se ne mijenja. Postavke, odabir i cijene možeš spremati, a katalog se i dalje priprema; promjene se primjenjuju nakon nastavka rada.', 'connect-by-code' );
		$cbc_notice_url       = Supplier_Page::url( $cbc_supplier_id, 'settings' );
		$cbc_notice_url_label = __( 'Nastavi rad', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_notice_url = '';

	$cbc_gaps = Gaps::of( $cbc_supplier_id );

	if ( array() !== $cbc_gaps ) {
		$cbc_notice_type    = 'warning';
		$cbc_notice_message = Gaps::message( $cbc_gaps );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_unread = Gaps::unread_message( $cbc_supplier_id );

	if ( '' !== $cbc_unread ) {
		$cbc_notice_type    = 'warning';
		$cbc_notice_message = $cbc_unread;
		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( '' !== $cbc_failed ) {
		$cbc_notice_type    = 'error';
		/* translators: %s: supplier name */
		$cbc_notice_message = sprintf( __( 'Server trenutno ne prima raspored za: %s. Pokušaj ponovo za minutu.', 'connect-by-code' ), $cbc_failed );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( $cbc_saved ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Raspored je spremljen. Server ga primjenjuje od sljedećeg osvježavanja.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	if ( 'accepted' === $cbc_catalog ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Smanjenje kataloga je potvrđeno. Artikli kojih dobavljač više nema uklanjaju se prema pravilima trgovine.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( 'removals' === $cbc_catalog ) {
		$cbc_notice_type    = 'success';
		$cbc_notice_message = __( 'Uklanjanje je potvrđeno. Svaki proizvod se ponovno provjerava prema trenutačnom katalogu i uklanja prema pravilima trgovine.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	} elseif ( 'busy' === $cbc_catalog ) {
		$cbc_notice_type    = 'warning';
		$cbc_notice_message = __( 'Katalog se upravo osvježava. Potvrdi smanjenje ponovo za minutu.', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
	}

	$cbc_held = Store::held( $cbc_supplier_id );

	if ( null !== $cbc_held ) :
		$cbc_held_admin = current_user_can( Admin::ADMIN );
		?>
	<div class="cdc-notice cdc-notice--warning" role="alert">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p>
			<?php
			echo esc_html( Store::held_message( $cbc_held['kept'], $cbc_held['gone'], $cbc_held['last'] ) );

			if ( ! $cbc_held_admin ) {
				echo ' ' . esc_html__( 'Smanjenje potvrđuje administrator trgovine.', 'connect-by-code' );
			}
			?>
		</p>
		<?php if ( $cbc_held_admin ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-notice__action">
			<input type="hidden" name="action" value="cbc_catalog_accept">
			<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
			<button type="submit" class="cdc-btn cdc-btn--ghost cdc-btn--sm"><?php esc_html_e( 'Potvrdi smanjenje kataloga', 'connect-by-code' ); ?></button>
		</form>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<?php
	$cbc_first = First_Sync::of( $cbc_supplier_id );

	if ( null !== $cbc_first && ! $cbc_first['accepted'] && $cbc_first['held'] > 0 ) :
		$cbc_first_admin = current_user_can( Admin::ADMIN );
		?>
	<div class="cdc-notice cdc-notice--warning" role="alert">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: products held, 2: products of the supplier in the shop, 3: some SKUs */
					__( 'Nakon prijenosa sa starog poslužitelja prva sinkronizacija uklonila bi %1$s od %2$s proizvoda ovog dobavljača (nema ih u novom katalogu ili odabiru). Ništa nije uklonjeno. Primjeri šifri: %3$s.', 'connect-by-code' ),
					number_format_i18n( $cbc_first['held'] ),
					number_format_i18n( $cbc_first['links'] ),
					implode( ', ', array_slice( $cbc_first['skus'], 0, 10 ) )
				)
			);

			if ( $cbc_first['permanent'] > 0 ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: %s: products the rule "Trajno obriši" would delete */
						__( 'Od toga bi %s proizvoda bilo trajno obrisano (pravilo „Trajno obriši”).', 'connect-by-code' ),
						number_format_i18n( $cbc_first['permanent'] )
					)
				);
			}

			if ( ! $cbc_first_admin ) {
				echo ' ' . esc_html__( 'Uklanjanje potvrđuje administrator trgovine.', 'connect-by-code' );
			}
			?>
		</p>
		<?php if ( $cbc_first_admin ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cdc-notice__action">
			<input type="hidden" name="action" value="cbc_first_sync_accept">
			<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
			<button type="submit" class="cdc-btn cdc-btn--ghost cdc-btn--sm"><?php esc_html_e( 'Potvrdi uklanjanje', 'connect-by-code' ); ?></button>
		</form>
		<?php endif; ?>
	</div>
	<?php endif; ?>

	<?php
	if ( Hub_Connections::plain( $cbc_supplier_id ) ) {
		$cbc_notice_type      = 'warning';
		$cbc_notice_message   = __( 'Izvor ovog dobavljača preuzima se nešifriranom vezom (HTTP ili anonimni FTP). Podaci se na putu mogu pročitati ili izmijeniti. Ako dobavljač nudi HTTPS, FTPS ili SFTP, promijeni adresu u postavkama veze.', 'connect-by-code' );
		$cbc_notice_url       = $cbc_editable ? Supplier_Page::url( $cbc_supplier_id, 'connection' ) : '';
		$cbc_notice_url_label = __( 'Povezivanje', 'connect-by-code' );
		include CBC_PATH . 'templates/partial-notice.php';
		$cbc_notice_url = '';
	}
	?>

	<hr class="wp-header-end">

	<?php
	if ( $cbc_editable ) {
		include CBC_PATH . 'templates/partial-supplier-nav.php';
	}
	?>

	<div class="cdc-notice cdc-notice--success" id="cbc-save-success" role="status" style="display:none;">
		<span class="cdc-notice__icon dashicons dashicons-yes"></span>
		<p data-cbc-success-text></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<div class="cdc-notice cdc-notice--error" id="cbc-save-error" role="alert" style="display:none;">
		<span class="cdc-notice__icon dashicons dashicons-warning"></span>
		<p data-cbc-error-text></p>
		<button type="button" class="cdc-notice__close" aria-label="Zatvori">
			<span class="dashicons dashicons-no-alt"></span>
		</button>
	</div>

	<?php include CBC_PATH . 'templates/partial-import-progress.php'; ?>

	<?php include CBC_PATH . 'templates/supplier/tab-overview.php'; ?>

	<?php if ( $cbc_editable ) : ?>
	<form method="post" enctype="multipart/form-data" id="cbc-wizard-form" class="cdc-supplier-tabs" novalidate>
		<input type="hidden" name="cbc_supplier" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<?php include CBC_PATH . 'templates/wizard/step-2.php'; ?>
		<?php include CBC_PATH . 'templates/wizard/step-3.php'; ?>
		<?php include CBC_PATH . 'templates/wizard/step-4.php'; ?>
		<?php
		if ( License::allows_article_margin() ) {
			include CBC_PATH . 'templates/supplier/tab-articles.php';
		}
		?>
		<?php include CBC_PATH . 'templates/wizard/step-5.php'; ?>
		<?php include CBC_PATH . 'templates/supplier/tab-pricing.php'; ?>
	</form>
	<?php endif; ?>

	<?php include CBC_PATH . 'templates/supplier/tab-settings.php'; ?>

	<?php include CBC_PATH . 'templates/partial-footer.php'; ?>
</div>
