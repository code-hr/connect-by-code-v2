<?php
/**
 * Step 1: the source. First "Gotov predložak" or "Vlastiti izvor", then only that choice. A custom
 * source is a URL, FTP, SFTP (only where cURL speaks it) or HTTPS with a client certificate.
 * Templates already added are listed in one row below.
 *
 * @var array<string, array> $cbc_templates
 * @var string               $cbc_list_url
 *
 * @package ConnectByCode
 */

use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\Ftp;

defined( 'ABSPATH' ) || exit;

$cbc_added_ids = Profiles::all();
$cbc_open      = array_diff_key( $cbc_templates, $cbc_added_ids );
$cbc_added     = array_intersect_key( $cbc_templates, $cbc_added_ids );
$cbc_sftp      = Ftp::sftp_supported();
$cbc_mark      = static function ( string $id, string $name ): string {
	$logo = Supplier_List::logo( $id );

	if ( '' !== $logo ) {
		return '<img src="' . esc_url( $logo ) . '" alt="">';
	}

	$words    = preg_split( '/\s+/', trim( $name ) ) ?: array( $name );
	$initials = count( $words ) > 1 ? mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 ) : mb_substr( $name, 0, mb_strlen( $name ) <= 3 ? 3 : 2 );

	return '<span class="wizard__monogram" aria-hidden="true">' . esc_html( mb_strtoupper( $initials ) ) . '</span>';
};
// $show: transports of a custom source the field belongs to ('' = always).
$cbc_row       = static function ( string $form, string $name, string $label, bool $secret, bool $required, string $hint = '', string $type = '', string $show = '', string $placeholder = '' ): void {
	$id = 'cbc-' . $form . '-' . $name;
	?>
	<div class="wizard__field"<?php echo '' !== $show ? ' data-wizard-show="' . esc_attr( $show ) . '"' : ''; ?>>
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo $required ? ' <span>*</span>' : ''; ?></label>
		<?php if ( 'certificate' === $type ) : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="file" accept=".p12,.pfx,.pem,.crt,.key" multiple data-wizard-cert<?php echo $required ? ' required' : ''; ?>>
		<?php else : ?>
		<input id="<?php echo esc_attr( $id ); ?>" name="values[<?php echo esc_attr( $name ); ?>]" type="<?php echo $secret ? 'password' : 'text'; ?>" autocomplete="off" spellcheck="false"<?php echo '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''; ?><?php echo $required ? ' required' : ''; ?>>
		<?php endif; ?>
		<?php if ( 'certificate' === $type ) : ?>
		<p><?php echo esc_html__( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom. Sprema se šifrirano, izvan javne mape weba kad hosting to dopušta.', 'connect-by-code' ); ?></p>
		<?php elseif ( '' !== $hint ) : ?>
		<p><?php echo esc_html( $hint ); ?></p>
		<?php endif; ?>
	</div>
	<?php
};
?>
<section class="wizard__panel is-active" data-step="1" data-wizard-panel>
	<div class="wizard__box">
		<div class="wizard__head">
			<h2><?php echo esc_html__( 'Odaberi izvor', 'connect-by-code' ); ?></h2>
			<p><?php echo esc_html__( 'Gotov predložak već zna strukturu feeda; vlastiti izvor povezuješ u sljedećim koracima.', 'connect-by-code' ); ?></p>
		</div>

		<div class="wizard__modes">
			<label class="wizard__choice<?php echo $cbc_open ? '' : ' is-disabled'; ?>">
				<input type="radio" name="cbc_source_mode" value="template" <?php disabled( ! $cbc_open ); ?>>
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--templates" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Gotov predložak', 'connect-by-code' ); ?></strong>
					<span class="wizard__choice-text">
						<?php
						echo esc_html(
							$cbc_open
								? sprintf( /* translators: %d: number of templates that can still be added */ _n( '%d predložak spreman za dodavanje; struktura feeda je već poznata.', '%d predloška spremna za dodavanje; struktura feeda je već poznata.', count( $cbc_open ), 'connect-by-code' ), count( $cbc_open ) )
								: __( 'Svi gotovi predlošci su već dodani.', 'connect-by-code' )
						);
						?>
					</span>
				</span>
			</label>
			<label class="wizard__choice">
				<input type="radio" name="cbc_source_mode" value="custom">
				<span class="wizard__choice-body">
					<span class="wizard__choice-logo wizard__choice-logo--custom" aria-hidden="true"></span>
					<strong><?php echo esc_html__( 'Vlastiti izvor', 'connect-by-code' ); ?></strong>
					<span class="wizard__choice-text"><?php echo esc_html__( 'Katalog u XML, CSV ili JSON obliku: preko URL-a, FTP-a ili SFTP-a, ili HTTPS-a s klijentskim certifikatom.', 'connect-by-code' ); ?></span>
					<span class="wizard__formats">
						<span class="wizard__tag">XML</span>
						<span class="wizard__tag">CSV</span>
						<span class="wizard__tag">JSON</span>
						<span class="wizard__tag">HTTPS</span>
						<span class="wizard__tag">FTP</span>
						<?php if ( $cbc_sftp ) : ?>
						<span class="wizard__tag">SFTP</span>
						<?php else : ?>
						<span class="wizard__tag" title="<?php echo esc_attr( Ftp::no_sftp() ); ?>"><s>SFTP</s></span>
						<?php endif; ?>
						<span class="wizard__tag"><?php echo esc_html__( 'Certifikat', 'connect-by-code' ); ?></span>
					</span>
				</span>
			</label>
		</div>

		<div class="wizard__templates" data-wizard-mode="template" hidden>
			<h3><?php echo esc_html__( 'Gotovi predlošci', 'connect-by-code' ); ?></h3>
			<div class="wizard__template-list">
				<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
					<?php
					$cbc_sources = (array) ( $cbc_tpl['sources'] ?? array() );
					$cbc_formats = implode( ' / ', array_unique( array_map( static fn( $s ) => strtoupper( (string) ( $s['format'] ?? '' ) ), $cbc_sources ) ) );
					$cbc_needs   = count( array_filter( (array) ( $cbc_tpl['vars'] ?? array() ), static fn( $v ) => empty( $v['default'] ) ) );
					$cbc_cert    = in_array( 'cert', array_column( $cbc_sources, 'transport' ), true );
					?>
				<label class="wizard__choice">
					<input type="radio" name="template" value="<?php echo esc_attr( $cbc_id ); ?>">
					<span class="wizard__choice-body">
						<span class="wizard__choice-logo"><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?></span>
						<strong><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></strong>
						<span class="wizard__choice-text"><?php echo esc_html( sprintf( /* translators: 1: feed formats, 2: number of sources */ _n( '%1$s, %2$d izvor', '%1$s, %2$d izvora', count( $cbc_sources ), 'connect-by-code' ), $cbc_formats, count( $cbc_sources ) ) ); ?></span>
						<span class="wizard__choice-text"><?php echo esc_html( $cbc_cert ? __( 'Treba: klijentski certifikat (.p12 ili PEM) i PIN ili zaporku', 'connect-by-code' ) : ( 1 === $cbc_needs ? __( 'Treba: adresu feeda s pristupnim podacima', 'connect-by-code' ) : sprintf( /* translators: %d: number of feed addresses to enter */ _n( 'Treba: %d adresu s pristupnim podacima', 'Treba: %d adrese s pristupnim podacima', $cbc_needs, 'connect-by-code' ), $cbc_needs ) ) ); ?></span>
					</span>
				</label>
				<?php endforeach; ?>
			</div>
		</div>

		<input type="radio" name="template" value="custom" hidden>

		<?php foreach ( $cbc_open as $cbc_id => $cbc_tpl ) : ?>
		<fieldset class="wizard__fields" data-wizard-form="<?php echo esc_attr( $cbc_id ); ?>" hidden disabled>
			<?php
			$cbc_vars = (array) ( $cbc_tpl['vars'] ?? array() );

			foreach ( array_filter( $cbc_vars, static fn( $v ) => empty( $v['default'] ) ) as $cbc_var => $cbc_def ) {
				$cbc_row( $cbc_id, (string) $cbc_var, (string) ( $cbc_def['label'] ?? $cbc_var ), ! empty( $cbc_def['secret'] ), empty( $cbc_def['optional'] ), '', (string) ( $cbc_def['type'] ?? '' ) );
			}

			$cbc_preset = array_filter( $cbc_vars, static fn( $v ) => ! empty( $v['default'] ) );
			?>
			<?php if ( $cbc_preset ) : ?>
			<details class="wizard__advanced">
				<summary><?php echo esc_html__( 'Napredno', 'connect-by-code' ); ?></summary>
				<?php
				foreach ( $cbc_preset as $cbc_var => $cbc_def ) {
					/* translators: %s: the template's default value */
					$cbc_row( $cbc_id, (string) $cbc_var, (string) ( $cbc_def['label'] ?? $cbc_var ), false, false, sprintf( __( 'Mijenja se samo ako dobavljač promijeni poslužitelj. Prazno polje znači zadano: %s', 'connect-by-code' ), (string) $cbc_def['default'] ), '', '', (string) $cbc_def['default'] );
				}
				?>
			</details>
			<?php endif; ?>
		</fieldset>
		<?php endforeach; ?>

		<fieldset class="wizard__fields" data-wizard-form="custom" hidden disabled>
			<?php
			$cbc_row( 'custom', 'name', __( 'Naziv dobavljača', 'connect-by-code' ), false, true );
			?>
			<div class="wizard__field">
				<label for="cbc-custom-transport"><?php echo esc_html__( 'Vrsta izvora', 'connect-by-code' ); ?></label>
				<select id="cbc-custom-transport" name="values[transport]" data-wizard-transport>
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
			$cbc_row( 'custom', 'url', __( 'Adresa feeda', 'connect-by-code' ), true, true, __( 'Za FTP i SFTP cijela putanja do datoteke, npr. ftp://ftp.dobavljac.hr/izvoz/katalog.xml. Ako je token u adresi, upiši cijelu adresu. Sprema se šifrirano i ne prikazuje se ponovno.', 'connect-by-code' ) );
			?>
			<div class="wizard__field">
				<label for="cbc-custom-format"><?php echo esc_html__( 'Format', 'connect-by-code' ); ?></label>
				<select id="cbc-custom-format" name="values[format]">
					<option value=""><?php echo esc_html__( 'Prepoznaj automatski', 'connect-by-code' ); ?></option>
					<option value="xml">XML</option>
					<option value="csv">CSV</option>
					<option value="json">JSON</option>
				</select>
			</div>
			<?php
			$cbc_row( 'custom', 'user', __( 'Korisničko ime (neobavezno za URL)', 'connect-by-code' ), false, false, '', '', 'http ftp sftp' );
			$cbc_row( 'custom', 'pass', __( 'Lozinka (neobavezno za URL)', 'connect-by-code' ), true, false, '', '', 'http ftp sftp' );
			$cbc_row( 'custom', 'cert', __( 'Klijentski certifikat', 'connect-by-code' ), true, false, '', 'certificate', 'cert' );
			$cbc_row( 'custom', 'cert_pin', __( 'PIN certifikata ili zaporka ključa', 'connect-by-code' ), true, false, __( 'Prazno ako ključ nije šifriran.', 'connect-by-code' ), '', 'cert' );
			?>
		</fieldset>

		<p class="wizard__note" data-wizard-note hidden>
			<span><strong><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?>:</strong>
			<?php echo esc_html__( 'Ostaju u tvojoj trgovini, spremljeni šifrirano, i služe samo za dohvat feeda dobavljača. Ne prikazuju se ponovno ni u logovima.', 'connect-by-code' ); ?></span>
		</p>

		<?php if ( $cbc_added ) : ?>
		<div class="wizard__others">
			<span class="wizard__others-group">
				<strong><?php echo esc_html__( 'Već dodano:', 'connect-by-code' ); ?></strong>
				<?php foreach ( $cbc_added as $cbc_id => $cbc_tpl ) : ?>
				<span class="wizard__others-item" data-wizard-other><?php echo $cbc_mark( $cbc_id, (string) $cbc_tpl['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_mark. ?><?php echo esc_html( (string) $cbc_tpl['name'] ); ?></span>
				<?php endforeach; ?>
			</span>
		</div>
		<?php endif; ?>

		<div class="wizard__footer">
			<a href="<?php echo esc_url( $cbc_list_url ); ?>" class="btn btn--ghost"><?php echo esc_html__( 'Odustani', 'connect-by-code' ); ?></a>
			<span class="wizard__hint" data-wizard-hint><?php echo esc_html__( 'Odaberi predložak ili vlastiti izvor.', 'connect-by-code' ); ?></span>
			<button type="button" class="btn btn--primary btn--next" data-wizard="start" disabled><?php echo esc_html__( 'Testiraj izvor', 'connect-by-code' ); ?></button>
		</div>
	</div>
</section>
