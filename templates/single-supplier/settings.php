<?php
/**
 * Tab Postavke: the product rules (global or the supplier's own, Settings), their effect on the
 * products the supplier has now (preview, then apply in the background: Sweep), linking the shop's
 * own products, pause and resume, and the danger zone that deletes the supplier. Nothing is ever
 * deleted permanently; other suppliers take over the shared products.
 *
 * @var string   $cbc_supplier_id
 * @var array    $cbc_row
 * @var string   $cbc_post_url
 * @var callable $cbc_hidden
 * @var Profile|null $cbc_profile Null when the stored profile is not valid: only pause and delete.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Schedule\Sweep;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_working     = $cbc_row['enabled'] && 'is-active' === $cbc_row['status']['class'];
$cbc_pause       = $cbc_row['enabled'] && 'is-error' !== $cbc_row['status']['class'];
$cbc_own         = Settings::custom( $cbc_supplier_id );
$cbc_effective   = Settings::for( $cbc_supplier_id );
$cbc_rule_values = $cbc_own['values'] ? array_merge( Settings::PRODUCT, $cbc_own['values'] ) : array_intersect_key( Settings::all(), Settings::PRODUCT );
$cbc_preview     = get_transient( Supplier_Page::PREVIEW . $cbc_supplier_id );
$cbc_preview     = is_array( $cbc_preview ) && ( $cbc_preview['rules'] ?? null ) === $cbc_effective ? $cbc_preview : null;
$cbc_sweeping    = isset( Sweep::pending()[ $cbc_supplier_id ] );
$cbc_adopt_wait  = 'none' !== $cbc_effective['adopt'] && Settings::adopted( $cbc_supplier_id ) !== $cbc_effective['adopt'];
$cbc_adopt_note  = (string) ( Alerts::all()[ $cbc_supplier_id ]['adopt']['message'] ?? '' );
$cbc_removals    = array(
	'unavailable' => array( __( 'Označi proizvode koje nitko drugi ne nudi kao nedostupne', 'connect-by-code' ), __( 'Zajedničke proizvode preuzima drugi dobavljač s njegovom cijenom i zalihom.', 'connect-by-code' ) ),
	'draft'       => array( __( 'Postavi ih kao skicu', 'connect-by-code' ), __( 'Samo proizvode koje je stvorio plugin; ostali se označavaju kao nedostupni.', 'connect-by-code' ) ),
	'trash'       => array( __( 'Premjesti ih u smeće', 'connect-by-code' ), __( 'Samo proizvode koje je stvorio plugin; iz smeća ih vraćaš u WooCommerceu.', 'connect-by-code' ) ),
	'keep'        => array( __( 'Ostavi proizvode kakvi jesu', 'connect-by-code' ), __( 'Pažnja: ostaju u prodaji s posljednjom cijenom i zalihom koje više nitko ne osvježava.', 'connect-by-code' ) ),
);
?>
<?php if ( $cbc_profile ) : ?>
<form class="supplier__rules" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>" data-cbc-dirty>
	<?php $cbc_hidden( 'products' ); ?>
	<div class="panel panel--generic">
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Pravila proizvoda', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Novi proizvodi, postojeći proizvodi i proizvodi trgovine s istom šifrom. Mapiranje, zaliha, marže i raspored su na svojim karticama.', 'connect-by-code' ); ?></p>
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
	</div>
	<fieldset class="supplier__custom" data-supplier-rules-fields<?php echo $cbc_own['custom'] ? '' : ' hidden disabled'; ?>>
		<legend class="screen-reader-text"><?php echo esc_html__( 'Prilagođene postavke', 'connect-by-code' ); ?></legend>
		<?php include CBC_PATH . 'templates/partials/product-rules.php'; ?>
	</fieldset>
	<div class="supplier__foot">
		<p class="supplier__note" data-cbc-dirty-note hidden><?php echo esc_html__( 'Imaš nespremljene promjene.', 'connect-by-code' ); ?></p>
		<button type="submit" class="btn btn--primary btn--saved"><?php echo esc_html__( 'Spremi pravila', 'connect-by-code' ); ?></button>
	</div>
</form>

<div class="panel panel--randomize supplier__effect">
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Postojeći proizvodi dobavljača', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Pravila se primjenjuju u ciklusima uvoza. Za proizvode koji su već bez ponude (nisu u feedu, u isključenoj su kategoriji, dobavljač je pauziran) pregledaj učinak i primijeni ga ovdje; primjena radi u pozadini i čeka da uvoz koji je u tijeku završi.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<?php if ( $cbc_sweeping ) : ?>
		<p class="supplier__note"><?php echo esc_html__( 'Primjena pravila je u tijeku u pozadini. Rezultat se upisuje u Logove.', 'connect-by-code' ); ?></p>
		<?php elseif ( $cbc_preview ) : ?>
		<table class="table supplier__counts" data-supplier-preview>
			<tbody>
				<?php
				foreach ( array(
					'products'    => __( 'Povezanih proizvoda pregledano', 'connect-by-code' ),
					'orphans'     => __( 'Proizvoda dobavljača bez ponude i bez veze', 'connect-by-code' ),
					'unavailable' => __( 'Bit će označeno kao nedostupno', 'connect-by-code' ),
					'draft'       => __( 'Bit će postavljeno kao skica', 'connect-by-code' ),
					'trash'       => __( 'Bit će premješteno u smeće', 'connect-by-code' ),
					'restored'    => __( 'Vraća se u prijašnje stanje', 'connect-by-code' ),
				) as $cbc_key => $cbc_label ) :
					?>
				<tr>
					<th scope="row"><?php echo esc_html( $cbc_label ); ?></th>
					<td data-supplier-preview-count="<?php echo esc_attr( $cbc_key ); ?>"><?php echo esc_html( number_format_i18n( (int) $cbc_preview[ $cbc_key ] ) ); ?></td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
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

<?php if ( $cbc_adopt_wait ) : ?>
<form class="panel panel--links supplier__adopt" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
	<?php $cbc_hidden( 'adopt' ); ?>
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Povezivanje postojećih proizvoda trgovine', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html( '' !== $cbc_adopt_note ? $cbc_adopt_note : __( 'Pravilo povezuje proizvode trgovine s istom šifrom ili EAN-om. Prije prvog povezivanja potrebna je potvrda; broj proizvoda koji čekaju vidi se nakon sljedećeg ciklusa uvoza.', 'connect-by-code' ) ); ?></p>
		</div>
	</div>
	<div class="supplier__actions">
		<button type="submit" class="btn btn--primary btn--yes"
			data-cbc-confirm-title="<?php echo esc_attr__( 'Potvrditi povezivanje?', 'connect-by-code' ); ?>"
			data-cbc-confirm="<?php echo esc_attr( 'full' === $cbc_effective['adopt'] ? __( 'Dobavljač će tim proizvodima pisati cijenu, zalihu i mapirana polja od sljedećeg ciklusa. Šifra se ne mijenja.', 'connect-by-code' ) : __( 'Dobavljač će tim proizvodima pisati cijenu i zalihu od sljedećeg ciklusa.', 'connect-by-code' ) ); ?>"
			data-cbc-confirm-ok="<?php echo esc_attr__( 'Potvrdi', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Potvrdi povezivanje', 'connect-by-code' ); ?></button>
	</div>
</form>
<?php endif; ?>
<?php endif; ?>

<div class="supplier__settings">
	<form class="panel panel--pause" method="post" action="<?php echo esc_url( $cbc_post_url ); ?>">
		<input type="hidden" name="action" value="cbc_suppliers_pause">
		<input type="hidden" name="cbc_suppliers[]" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_back" value="<?php echo esc_attr( $cbc_supplier_id ); ?>">
		<input type="hidden" name="cbc_paused" value="<?php echo $cbc_pause ? '1' : '0'; ?>">
		<?php wp_nonce_field( Admin::NONCE, 'cbc_nonce' ); ?>
		<div class="panel__head">
			<div>
				<strong><?php echo esc_html__( 'Rad dobavljača', 'connect-by-code' ); ?></strong>
				<p><?php echo esc_html__( 'Pauza isključuje raspored. Povezivanje, kategorije i marže ostaju spremljeni, a uvoz se i dalje može pokrenuti ručno. Što se događa s proizvodima određuje pravilo „Kada se pauzira dobavljač”; uz „Zadrži stanje” cijene i zalihe se ne osvježavaju dok je pauziran.', 'connect-by-code' ); ?></p>
			</div>
		</div>
		<div class="panel__body">
			<div class="supplier__state <?php echo $cbc_working ? 'is-active' : ( 'is-error' === $cbc_row['status']['class'] ? 'is-error' : 'is-paused' ); ?>">
				<span><?php echo esc_html( $cbc_row['status']['label'] ); ?></span>
				<p><?php echo esc_html( $cbc_row['status']['title'] ); ?></p>
			</div>
			<div class="supplier__actions">
				<?php if ( $cbc_pause ) : ?>
				<button type="submit" class="btn btn--ghost btn--pause"><?php echo esc_html__( 'Pauziraj dobavljača', 'connect-by-code' ); ?></button>
				<?php else : ?>
				<button type="submit" class="btn btn--primary btn--play"><?php echo esc_html__( 'Nastavi rad', 'connect-by-code' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
	</form>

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
