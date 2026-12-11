<?php
/**
 * The source form: transport (URL, FTP, SFTP where cURL speaks it, HTTPS with a client
 * certificate), address, format, record path and access data; with $cbc_source_named also the
 * source's name.
 * The first source of an own supplier (wizard step 1) and "Dodaj izvor" / "Uredi" in the wizard's
 * step 2 and the supplier's tab Povezivanje (sources.js). Secrets are never printed: when a source
 * is edited, an empty field keeps the stored value.
 *
 * @var string $cbc_source_form  Prefix of the fields' ids.
 * @var string $cbc_source_field Name of the fields' array (values or source).
 * @var bool   $cbc_source_named Asks for the source's name.
 * @var string $cbc_source_block Block of the field classes: wizard (step 1) or sources.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Source\Ftp;

defined( 'ABSPATH' ) || exit;

$cbc_sftp  = Ftp::sftp_supported();
$cbc_input = static function ( string $key, string $label, string $type = 'text', string $show = '', string $hint = '', bool $required = false ) use ( $cbc_source_form, $cbc_source_field, $cbc_source_block ): void {
	$id = $cbc_source_form . '-' . $key;
	?>
	<div class="<?php echo esc_attr( $cbc_source_block . '__field' ); ?>"<?php echo '' !== $show ? ' data-source-show="' . esc_attr( $show ) . '"' : ''; ?>>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' <span>*</span>' : ''; ?></label>
		<?php if ( 'certificate' === $type ) : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( "{$cbc_source_field}[{$key}]" ); ?>" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple data-source-cert data-source-field="<?php echo esc_attr( $key ); ?>">
		<p><?php echo esc_html__( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom. Sprema se šifrirano, izvan javne mape weba kad hosting to dopušta.', 'connect-by-code' ); ?></p>
		<?php else : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( "{$cbc_source_field}[{$key}]" ); ?>" type="<?php echo esc_attr( $type ); ?>" autocomplete="<?php echo 'password' === $type ? 'new-password' : 'off'; ?>" spellcheck="false" data-source-field="<?php echo esc_attr( $key ); ?>"<?php echo $required ? ' required' : ''; ?>>
			<?php if ( '' !== $hint ) : ?>
		<p><?php echo esc_html( $hint ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
};

if ( $cbc_source_named ) {
	$cbc_input( 'name', __( 'Naziv izvora', 'connect-by-code' ), 'text', '', __( 'Npr. Cjenik ili Slike. Služi samo za prikaz.', 'connect-by-code' ) );
}
?>
<div class="<?php echo esc_attr( $cbc_source_block . '__field' ); ?>">
	<label for="<?php echo esc_attr( $cbc_source_form . '-transport' ); ?>"><?php echo esc_html__( 'Vrsta izvora', 'connect-by-code' ); ?></label>
	<select id="<?php echo esc_attr( $cbc_source_form . '-transport' ); ?>" name="<?php echo esc_attr( $cbc_source_field . '[transport]' ); ?>" aria-label="<?php echo esc_attr__( 'Vrsta izvora', 'connect-by-code' ); ?>" data-source-transport data-source-field="transport" data-cbc-dropdown>
		<option value="http"><?php echo esc_html__( 'URL (http:// ili https://)', 'connect-by-code' ); ?></option>
		<option value="ftp"><?php echo esc_html__( 'FTP (ftp://, ili ftps:// za TLS)', 'connect-by-code' ); ?></option>
		<option value="sftp"<?php disabled( ! $cbc_sftp ); ?>><?php echo esc_html( $cbc_sftp ? __( 'SFTP (sftp://)', 'connect-by-code' ) : __( 'SFTP: nije dostupan na ovom hostingu', 'connect-by-code' ) ); ?></option>
		<option value="cert"><?php echo esc_html__( 'HTTPS s klijentskim certifikatom', 'connect-by-code' ); ?></option>
	</select>
	<?php if ( ! $cbc_sftp ) : ?>
	<p><?php echo esc_html( Ftp::no_sftp() ); ?></p>
	<?php endif; ?>
</div>
<?php
$cbc_input( 'url', __( 'Adresa feeda', 'connect-by-code' ), 'password', '', __( 'Za FTP i SFTP cijela putanja do datoteke, npr. ftp://ftp.dobavljac.hr/izvoz/katalog.xml. Ako je token u adresi, upiši cijelu adresu. Sprema se šifrirano i ne prikazuje se ponovno.', 'connect-by-code' ), true );
?>
<div class="<?php echo esc_attr( $cbc_source_block . '__field' ); ?>">
	<label for="<?php echo esc_attr( $cbc_source_form . '-format' ); ?>"><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></label>
	<select id="<?php echo esc_attr( $cbc_source_form . '-format' ); ?>" name="<?php echo esc_attr( $cbc_source_field . '[format]' ); ?>" aria-label="<?php echo esc_attr__( 'Format', 'connect-by-code' ); ?>" data-source-field="format" data-cbc-dropdown>
		<option value=""><?php echo esc_html__( 'Prepoznaj automatski', 'connect-by-code' ); ?></option>
		<option value="xml">XML</option>
		<option value="csv">CSV</option>
		<option value="json">JSON</option>
	</select>
</div>
<?php
$cbc_input( 'record', __( 'Putanja do zapisa (neobavezno)', 'connect-by-code' ), 'text', '', __( 'Prazno: zapis se prepoznaje sam. Upiši je ako nije dobro prepoznat, npr. /artikli/artikl za XML ili data/items za JSON.', 'connect-by-code' ) );
$cbc_input( 'user', __( 'Korisničko ime (neobavezno za URL)', 'connect-by-code' ), 'text', 'http ftp sftp' );
$cbc_input( 'pass', __( 'Lozinka (neobavezno za URL)', 'connect-by-code' ), 'password', 'http ftp sftp' );
$cbc_input( 'cert', __( 'Klijentski certifikat', 'connect-by-code' ), 'certificate', 'cert' );
$cbc_input( 'cert_pin', __( 'PIN certifikata ili zaporka ključa', 'connect-by-code' ), 'password', 'cert', __( 'Prazno ako ključ nije šifriran.', 'connect-by-code' ) );
