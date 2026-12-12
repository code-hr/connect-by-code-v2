<?php
/**
 * Tab Postavke, three rows: the supplier's products now (their effect: preview, then apply in the
 * background, Sweep; the warning about products without an offer is here) beside linking the shop's
 * own products by SKU; the product rules (global or the supplier's own, Settings) with their save
 * button; the danger zone that deletes the supplier. Pause and resume are on Raspored. Nothing is
 * ever deleted permanently; other suppliers take over the shared products.
 *
 * @var string   $cbc_supplier_id
 * @var array    $cbc_row
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var Profile|null $cbc_profile Null when the stored profile is not valid: only the danger zone.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Lifecycle;
use ConnectByCode\Import\Links;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Sweep;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_own         = Settings::custom( $cbc_supplier_id );
$cbc_effective   = Settings::for( $cbc_supplier_id );
$cbc_rule_values = $cbc_own['values'] ? array_merge( Settings::PRODUCT, $cbc_own['values'] ) : array_intersect_key( Settings::all(), Settings::PRODUCT );
$cbc_preview     = get_transient( Supplier_Page::PREVIEW . $cbc_supplier_id );
$cbc_preview     = is_array( $cbc_preview ) && ( $cbc_preview['rules'] ?? null ) === $cbc_effective ? $cbc_preview : null;
$cbc_sweeping    = isset( Sweep::pending()[ $cbc_supplier_id ] );
$cbc_alerts_own  = Alerts::all()[ $cbc_supplier_id ] ?? array();
$cbc_adopt_wait  = 'none' !== $cbc_effective['adopt'] && Settings::adopted( $cbc_supplier_id ) !== $cbc_effective['adopt'];
// Linking the shop's products: the rule, and where it stands (off, waiting for the confirmation, confirmed).
$cbc_adopt_rule  = array(
	'none'  => __( 'Ne mijenjaj', 'connect-by-code' ),
	'offer' => __( 'Poveži cijenu i zalihu', 'connect-by-code' ),
	'full'  => __( 'Potpuno poveži', 'connect-by-code' ),
)[ $cbc_effective['adopt'] ] ?? '';
$cbc_adopt_state = 'none' === $cbc_effective['adopt']
	? array( 'is-paused', __( 'Isključeno', 'connect-by-code' ), __( 'Proizvodi trgovine s istim SKU-om se preskaču. Pravilo mijenjaš u Pravilima proizvoda.', 'connect-by-code' ) )
	: ( $cbc_adopt_wait
		? array( 'is-error', __( 'Čeka potvrdu', 'connect-by-code' ), __( 'Potvrdi povezivanje kako bi dobavljač mogao ažurirati postojeće proizvode tvoje trgovine prema odabranom pravilu.', 'connect-by-code' ) )
		: array( 'is-active', __( 'Potvrđeno', 'connect-by-code' ), __( 'Proizvodi trgovine s istim SKU-om povezuju se u ciklusima uvoza.', 'connect-by-code' ) ) );
$cbc_removals    = array(
	'unavailable' => array( __( 'Označi proizvode koje nitko drugi ne nudi kao nedostupne', 'connect-by-code' ), __( 'Zajedničke proizvode preuzima drugi dobavljač s njegovom cijenom i zalihom.', 'connect-by-code' ) ),
	'draft'       => array( __( 'Postavi ih kao skicu', 'connect-by-code' ), __( 'Samo proizvode koje je stvorio plugin; ostali se označavaju kao nedostupni.', 'connect-by-code' ) ),
	'trash'       => array( __( 'Premjesti ih u smeće', 'connect-by-code' ), __( 'Samo proizvode koje je stvorio plugin; iz smeća ih vraćaš u WooCommerceu.', 'connect-by-code' ) ),
	'keep'        => array( __( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ), __( 'Pažnja: ostaju u prodaji s posljednjom cijenom i zalihom koje više nitko ne osvježava.', 'connect-by-code' ) ),
);
?>
<?php if ( $cbc_profile ) : ?>
<div class="supplier__pair">
	<div class="panel panel--randomize supplier__effect" id="cbc-supplier-effect">
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Proizvodi bez aktivne ponude', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Pregledaj i primijeni pravila na ranije uvezene proizvode koji više nisu u katalogu ili pripadaju isključenim kategorijama.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<?php
			// The warning with the current count, here without the link to this tab.
			$cbc_orphans    = Lifecycle::orphan_count( $cbc_supplier_id );
			$cbc_alert_type = 'warning';
			[ $cbc_alert_title, $cbc_alert_message ] = isset( $cbc_alerts_own['lifecycle'] ) ? Lifecycle::notice( $cbc_orphans ) : array( '', '' );
			include CBC_PATH . 'templates/partials/alert.php';
			unset( $cbc_alert_title );
			?>
			<table class="table supplier__counts" data-supplier-preview>
				<tbody>
					<?php
					$cbc_counts = array(
						'linked'  => array( __( 'Povezanih proizvoda', 'connect-by-code' ), $cbc_row['products'] ),
						'orphans' => array( __( 'Čeka primjenu pravila', 'connect-by-code' ), $cbc_orphans ),
					);

					if ( $cbc_preview && ! $cbc_sweeping ) {
						foreach ( array(
							'unavailable' => __( 'Bit će označeno kao nedostupno', 'connect-by-code' ),
							'draft'       => __( 'Bit će postavljeno kao skica', 'connect-by-code' ),
							'trash'       => __( 'Bit će premješteno u smeće', 'connect-by-code' ),
							'restored'    => __( 'Vraća se u prijašnje stanje', 'connect-by-code' ),
						) as $cbc_key => $cbc_label ) {
							$cbc_counts[ $cbc_key ] = array( $cbc_label, $cbc_preview[ $cbc_key ] );
						}
					}

					foreach ( $cbc_counts as $cbc_key => [ $cbc_label, $cbc_count ] ) :
						?>
					<tr>
						<th scope="row"><?php echo esc_html( $cbc_label ); ?></th>
						<td data-supplier-preview-count="<?php echo esc_attr( $cbc_key ); ?>"><?php echo esc_html( number_format_i18n( (int) $cbc_count ) ); ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $cbc_sweeping ) : ?>
			<p class="supplier__note"><?php echo esc_html__( 'Primjena pravila je u tijeku u pozadini. Rezultat se upisuje u Logove.', 'connect-by-code' ); ?></p>
			<?php endif; ?>
			<div class="supplier__actions">
				<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
					<?php $cbc_hidden( 'preview' ); ?>
					<button type="submit" class="btn btn--ghost btn--search" <?php disabled( $cbc_sweeping ); ?>><?php echo esc_html__( 'Pregledaj učinak', 'connect-by-code' ); ?></button>
				</form>
				<?php if ( $cbc_preview && ! $cbc_sweeping ) : ?>
				<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
					<?php $cbc_hidden( 'apply' ); ?>
					<button type="submit" class="btn btn--primary btn--play"
						data-cbc-confirm-title="<?php echo esc_attr__( 'Primijeniti pravila na postojeće proizvode?', 'connect-by-code' ); ?>"
						data-cbc-confirm="<?php echo esc_attr( sprintf( /* translators: 1: unavailable, 2: draft, 3: trash, 4: restored */ __( 'Nedostupno: %1$d, skica: %2$d, smeće: %3$d, vraćeno: %4$d. Ništa se ne briše trajno; proizvod se vraća kad ga dobavljač ponovno ponudi.', 'connect-by-code' ), $cbc_preview['unavailable'], $cbc_preview['draft'], $cbc_preview['trash'], $cbc_preview['restored'] ) ); ?>"
						data-cbc-confirm-ok="<?php echo esc_attr__( 'Primijeni', 'connect-by-code' ); ?>"
						<?php echo $cbc_preview['trash'] || $cbc_preview['draft'] ? 'data-cbc-confirm-danger' : ''; ?>><?php echo esc_html__( 'Primijeni', 'connect-by-code' ); ?></button>
				</form>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<form class="panel panel--links supplier__adopt" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
		<?php $cbc_hidden( 'adopt' ); ?>
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Povezivanje proizvoda trgovine', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Poveži proizvode koje već imaš u trgovini s ponudom dobavljača prema njihovoj šifri (SKU).', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="supplier__state <?php echo esc_attr( $cbc_adopt_state[0] ); ?>">
				<span><?php echo esc_html( $cbc_adopt_state[1] ); ?></span>
				<p><?php echo esc_html( $cbc_adopt_state[2] ); ?></p>
			</div>
			<?php
			$cbc_alert_type    = 'warning';
			$cbc_alert_message = $cbc_adopt_wait ? (string) ( $cbc_alerts_own['adopt']['message'] ?? '' ) : '';
			include CBC_PATH . 'templates/partials/alert.php';
			?>
			<table class="table supplier__counts">
				<tbody>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Način povezivanja', 'connect-by-code' ); ?></th>
						<td><?php echo esc_html( $cbc_adopt_rule ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Povezanih proizvoda trgovine', 'connect-by-code' ); ?></th>
						<td data-supplier-adopted><?php echo esc_html( number_format_i18n( Links::adopted( $cbc_supplier_id ) ) ); ?></td>
					</tr>
				</tbody>
			</table>
			<?php if ( $cbc_adopt_wait ) : ?>
			<div class="supplier__actions">
				<button type="submit" class="btn btn--primary btn--yes"
					data-cbc-confirm-title="<?php echo esc_attr__( 'Potvrditi povezivanje?', 'connect-by-code' ); ?>"
					data-cbc-confirm="<?php echo esc_attr( 'full' === $cbc_effective['adopt'] ? __( 'Dobavljač će tim proizvodima pisati cijenu, zalihu i mapirana polja od sljedećeg ciklusa. SKU se ne mijenja.', 'connect-by-code' ) : __( 'Dobavljač će tim proizvodima pisati cijenu i zalihu od sljedećeg ciklusa.', 'connect-by-code' ) ); ?>"
					data-cbc-confirm-ok="<?php echo esc_attr__( 'Potvrdi', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Potvrdi povezivanje', 'connect-by-code' ); ?></button>
			</div>
			<?php endif; ?>
		</div>
	</form>
</div>

<form class="panel panel--generic supplier__rules" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
	<?php $cbc_hidden( 'products' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Pravila proizvoda', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Novi proizvodi, proizvodi bez ponude i proizvodi trgovine s istim SKU-om. Mapiranje, zaliha, marže i raspored su na svojim karticama.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<fieldset class="pick">
		<legend class="screen-reader-text"><?php echo esc_html__( 'Pravila proizvoda', 'connect-by-code' ); ?></legend>
		<label class="pick__option">
			<input type="radio" name="rules" value="global" <?php checked( ! $cbc_own['custom'] ); ?> data-supplier-rules>
			<span><strong><?php echo esc_html__( 'Koristi globalne postavke', 'connect-by-code' ); ?></strong>
			<small>
				<?php
				/* translators: %s: link to the settings page */
				echo wp_kses( sprintf( __( 'Dobavljač slijedi %s, i kad se one kasnije promijene.', 'connect-by-code' ), '<a href="' . esc_url( Settings_Page::url() ) . '">' . esc_html__( 'Postavke → Proizvodi', 'connect-by-code' ) . '</a>' ), array( 'a' => array( 'href' => array() ) ) );
				?>
			</small></span>
		</label>
		<label class="pick__option">
			<input type="radio" name="rules" value="custom" <?php checked( $cbc_own['custom'] ); ?> data-supplier-rules>
			<span><strong><?php echo esc_html__( 'Koristi prilagođene postavke', 'connect-by-code' ); ?></strong>
			<small><?php echo esc_html__( 'Vlastita pravila ovog dobavljača; prvi put su kopija globalnih. Povratkom na globalne ostaju spremljena za kasnije.', 'connect-by-code' ); ?></small></span>
		</label>
	</fieldset>
	<fieldset class="supplier__custom" data-supplier-rules-fields<?php echo $cbc_own['custom'] ? '' : ' hidden disabled'; ?>>
		<legend class="screen-reader-text"><?php echo esc_html__( 'Prilagođene postavke', 'connect-by-code' ); ?></legend>
		<?php include CBC_PATH . 'templates/partials/product-rules.php'; ?>
	</fieldset>
	<div class="supplier__foot">
		<p class="supplier__note" data-cbc-dirty-note hidden><?php echo esc_html__( 'Imaš nespremljene promjene.', 'connect-by-code' ); ?></p>
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi pravila', 'connect-by-code' ); ?></button>
	</div>
</form>
<?php endif; ?>

<div class="supplier__settings supplier__settings--rows">
	<section class="supplier__danger" aria-labelledby="cbc-supplier-danger-title">
		<h3 id="cbc-supplier-danger-title"><?php echo esc_html__( 'Opasna zona', 'connect-by-code' ); ?></h3>
		<form method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
			<input type="hidden" name="action" value="cbc_suppliers_delete">
			<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
			<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
			<div>
				<strong><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Briše povezivanje, pristupne podatke, kategorije, marže i raspored. Proizvodi ostaju u trgovini, a zapisi u logu ostaju.', 'connect-by-code' ); ?></p>
				<fieldset class="pick">
					<legend>
						<?php
						/* translators: %s: number of products */
						echo esc_html( sprintf( __( 'Proizvodi dobavljača u trgovini: %s', 'connect-by-code' ), number_format_i18n( $cbc_row['products'] ) ) );
						?>
					</legend>
					<?php foreach ( $cbc_removals as $cbc_value => [ $cbc_label, $cbc_note ] ) : ?>
					<label class="pick__option">
						<input type="radio" name="cbc_products" value="<?php echo esc_attr( $cbc_value ); ?>" <?php checked( $cbc_effective['removed'], $cbc_value ); ?>>
						<span><strong><?php echo esc_html( $cbc_label ); ?></strong>
						<small><?php echo esc_html( $cbc_note ); ?></small></span>
					</label>
					<?php endforeach; ?>
				</fieldset>
			</div>
			<button type="submit" class="btn btn--danger btn--trash"
				data-cbc-confirm-title="<?php echo esc_attr( sprintf( /* translators: %s: supplier name */ __( 'Obrisati dobavljača %s?', 'connect-by-code' ), $cbc_row['label'] ) ); ?>"
				data-cbc-confirm="<?php echo esc_attr__( 'Dobavljač se uklanja u pozadini. Ovo se ne može poništiti; ponovno ga dodaješ kroz čarobnjak.', 'connect-by-code' ); ?>"
				data-cbc-confirm-ok="<?php echo esc_attr__( 'Obriši', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Obriši dobavljača', 'connect-by-code' ); ?></button>
		</form>
	</section>
</div>
