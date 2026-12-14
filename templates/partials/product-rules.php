<?php
/**
 * Product rules (Settings::PRODUCT): new products, existing products and the shop's own products.
 * The same fields on Postavke → Proizvodi (global) and on a supplier's tab Postavke (its own copy).
 *
 * Set before the include:
 * @var array $cbc_rule_values Settings::PRODUCT keys.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

$cbc_statuses = array(
	'publish' => __( 'Objavljeno', 'connect-by-code' ),
	'draft'   => __( 'Skica', 'connect-by-code' ),
	'pending' => __( 'Na čekanju za pregled', 'connect-by-code' ),
	'private' => __( 'Privatno', 'connect-by-code' ),
);
$cbc_actions  = array(
	'keep'        => __( 'Zadrži stanje', 'connect-by-code' ),
	'unavailable' => __( 'Označi kao nedostupan', 'connect-by-code' ),
	'draft'       => __( 'Postavi kao skicu', 'connect-by-code' ),
	'trash'       => __( 'Premjesti u smeće', 'connect-by-code' ),
);
// Situation => label, the action labels it changes, the note under the field.
$cbc_situations = array(
	'out_of_stock' => array( __( 'Kada proizvoda nema na zalihi', 'connect-by-code' ), array( 'unavailable' => __( 'Zadrži kao nedostupan', 'connect-by-code' ) ), __( 'Dobavljač ga i dalje nudi, ali bez zalihe. Kad se zaliha vrati, proizvod se vraća u prijašnje stanje.', 'connect-by-code' ) ),
	'gone'         => array( __( 'Kada proizvod nestane iz kataloga', 'connect-by-code' ), array(), __( 'Samo nakon uspješnog i potpunog dohvata kataloga; neuspješan dohvat nikad ne uklanja proizvode.', 'connect-by-code' ) ),
	'excluded'     => array( __( 'Kada se isključi kategorija', 'connect-by-code' ), array(), __( 'Kategorija je na kartici Kategorije i marže isključena iz uvoza.', 'connect-by-code' ) ),
	'paused'       => array( __( 'Kada se pauzira dobavljač', 'connect-by-code' ), array(), __( 'Uz „Zadrži stanje” cijena i zaliha ostaju kakve jesu, ali se više ne osvježavaju dok je dobavljač pauziran.', 'connect-by-code' ) ),
	'removed'      => array( __( 'Kada se ukloni dobavljač', 'connect-by-code' ), array( 'keep' => __( 'Zadrži kakav jest', 'connect-by-code' ) ), __( 'Uz „Zadrži kakav jest” proizvodi ostaju u prodaji s posljednjom cijenom i zalihom koje više nitko ne osvježava.', 'connect-by-code' ) ),
);
$cbc_adopt = array(
	'none'  => array( __( 'Ne mijenjaj', 'connect-by-code' ), __( 'Proizvod trgovine s istim SKU-om (šifrom proizvoda) ostaje kakav jest; dobavljač ga preskače.', 'connect-by-code' ) ),
	'offer' => array( __( 'Poveži cijenu i zalihu', 'connect-by-code' ), __( 'Dobavljač mu piše samo cijenu i zalihu; naziv, opis, slike i kategorije ostaju.', 'connect-by-code' ) ),
	'full'  => array( __( 'Potpuno poveži', 'connect-by-code' ), __( 'Dobavljač mu piše cijenu, zalihu i mapirana polja. Šifra (SKU) se nikad ne mijenja.', 'connect-by-code' ) ),
);
?>
<div class="panel panel--products">
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Novi proizvodi', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Proizvodi iz kataloga dobavljača koji još nisu u trgovini.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<div class="panel__row">
			<label class="toggle">
				<input type="checkbox" name="create" value="1" <?php checked( $cbc_rule_values['create'] ); ?>>
				<span></span>
				<?php echo esc_html__( 'Stvaraj nove proizvode', 'connect-by-code' ); ?>
			</label>
			<p><?php echo esc_html__( 'Isključeno: dobavljač samo osvježava proizvode koji već postoje.', 'connect-by-code' ); ?></p>
		</div>
		<div class="panel__row">
			<label class="toggle">
				<input type="checkbox" name="skip_out_of_stock" value="1" <?php checked( $cbc_rule_values['skip_out_of_stock'] ); ?>>
				<span></span>
				<?php echo esc_html__( 'Preskoči proizvode bez zalihe', 'connect-by-code' ); ?>
			</label>
			<p><?php echo esc_html__( 'Proizvod se stvara kasnije, kad postane dostupan.', 'connect-by-code' ); ?></p>
		</div>
		<div class="panel__row">
			<label class="toggle">
				<input type="checkbox" name="skip_no_image" value="1" <?php checked( $cbc_rule_values['skip_no_image'] ); ?>>
				<span></span>
				<?php echo esc_html__( 'Preskoči nove proizvode bez fotografije', 'connect-by-code' ); ?>
			</label>
			<p><?php echo esc_html__( 'Samo pri stvaranju, i samo kad feed nema adresu fotografije. Neuspješno preuzimanje u pozadini nije isto što i nepostojanje fotografije. Postojeći proizvodi bez slike ostaju.', 'connect-by-code' ); ?></p>
		</div>
		<div class="panel__row">
			<label class="toggle">
				<input type="checkbox" name="backorder" value="1" <?php checked( $cbc_rule_values['backorder'] ); ?>>
				<span></span>
				<?php echo esc_html__( 'Uvozi proizvode po narudžbi', 'connect-by-code' ); ?>
			</label>
			<p><?php echo esc_html__( 'Proizvodi kojima pravila zalihe daju status „Po narudžbi”.', 'connect-by-code' ); ?></p>
		</div>
		<div class="panel__row">
			<label for="cbc-rule-status"><?php echo esc_html__( 'Status novih proizvoda', 'connect-by-code' ); ?></label>
			<select id="cbc-rule-status" name="status" data-cbc-dropdown>
				<?php foreach ( $cbc_statuses as $cbc_value => $cbc_label ) : ?>
				<option value="<?php echo esc_attr( $cbc_value ); ?>" <?php selected( $cbc_rule_values['status'], $cbc_value ); ?>><?php echo esc_html( $cbc_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><?php echo esc_html__( 'Samo za proizvode koje plugin tek stvara; postojećima se status ne mijenja.', 'connect-by-code' ); ?></p>
		</div>
	</div>
</div>

<div class="panel panel--randomize">
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Postojeći proizvodi', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Što se događa s proizvodom kad ga više nijedan aktivni dobavljač ne nudi. Skicu i smeće dobivaju samo proizvodi koje je stvorio plugin; proizvod trgovine se samo označava kao nedostupan. Ništa se ne briše trajno, a proizvod se vraća u prijašnje stanje kad ga dobavljač ponovno ponudi.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<div class="panel__body">
		<?php foreach ( $cbc_situations as $cbc_situation => [ $cbc_label, $cbc_own, $cbc_note ] ) : ?>
		<div class="panel__row">
			<label for="cbc-rule-<?php echo esc_attr( $cbc_situation ); ?>"><?php echo esc_html( $cbc_label ); ?></label>
			<select id="cbc-rule-<?php echo esc_attr( $cbc_situation ); ?>" name="<?php echo esc_attr( $cbc_situation ); ?>" data-cbc-dropdown>
				<?php foreach ( Settings::SITUATIONS[ $cbc_situation ] as $cbc_value ) : ?>
				<option value="<?php echo esc_attr( $cbc_value ); ?>" <?php selected( $cbc_rule_values[ $cbc_situation ], $cbc_value ); ?>><?php echo esc_html( $cbc_own[ $cbc_value ] ?? $cbc_actions[ $cbc_value ] ); ?></option>
				<?php endforeach; ?>
			</select>
			<p><?php echo esc_html( $cbc_note ); ?></p>
		</div>
		<?php endforeach; ?>
	</div>
</div>

<div class="panel panel--links">
	<div class="panel__head">
		<div>
			<strong><?php echo esc_html__( 'Postojeći proizvodi u trgovini', 'connect-by-code' ); ?></strong>
			<p><?php echo esc_html__( 'Proizvodi koje plugin nije stvorio, a imaju isti SKU (šifru proizvoda) kao proizvod dobavljača; EAN se ne koristi za povezivanje. Promjena ne povezuje ništa odmah: povezivanje postojećih proizvoda potvrđuješ na kartici Postavke dobavljača.', 'connect-by-code' ); ?></p>
		</div>
	</div>
	<fieldset class="pick">
		<legend class="screen-reader-text"><?php echo esc_html__( 'Postojeći proizvodi u trgovini', 'connect-by-code' ); ?></legend>
		<?php foreach ( $cbc_adopt as $cbc_value => [ $cbc_label, $cbc_note ] ) : ?>
		<label class="pick__option">
			<input type="radio" name="adopt" value="<?php echo esc_attr( $cbc_value ); ?>" <?php checked( $cbc_rule_values['adopt'], $cbc_value ); ?>>
			<span><strong><?php echo esc_html( $cbc_label ); ?></strong>
			<small><?php echo esc_html( $cbc_note ); ?></small></span>
		</label>
		<?php endforeach; ?>
	</fieldset>
</div>
