<?php
/**
 * The source form, one for every place a source is set (sources.js): the first source of an own
 * supplier (wizard step 1) and "Dodaj izvor" / "Uredi" in the wizard's step 2 and on the supplier's
 * tab Povezivanje. Only what the chosen transport and sign-in need is shown and sent
 * (data-source-show, -auth, -own, -manual, -format):
 * - URL and HTTPS with a client certificate: the address; for a URL an optional user and password,
 *   for a certificate its files and PIN;
 * - FTP, FTPS and SFTP: the server and port (sources.js makes the address of them and of a path), a
 *   password or for SFTP a private key, the access data of another source of the supplier (same; its
 *   own fields are then not asked), "Odaberi datoteke" to browse the server read-only and choose files (each
 *   a source), or the file's path typed under "Znam točnu putanju datoteke";
 * - "Napredne postavke", closed: format, record path, the file of a ZIP download and the SFTP
 *   server key's fingerprint.
 * Secrets are never printed: when a source is edited, an empty field keeps the stored value.
 *
 * @var string $cbc_source_form  Prefix of the fields' ids.
 * @var string $cbc_source_field Name of the fields' array (values or source).
 * @var bool   $cbc_source_named Asks for the source's name.
 * @var string $cbc_source_level Heading of the form's groups (h3 or h4).
 * @var bool   $cbc_source_local The source list's form ("Dodaj izvor", "Uredi"): "Podaci za analizu" in
 *                               Napredne postavke (a download, the kept local copy or an uploaded file).
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

$cbc_source_level = $cbc_source_level ?? 'h4';
$cbc_hint_button  = static fn( string $text ): string => '' === $text ? '' : '<button type="button" class="hint" data-tooltip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '"></button>';

/*
 * One field. $o: type (text, password, file, cert, key, select, check), options (select), show
 * (transports), auth (sign-ins), format (formats), own (access data another source may stand in for),
 * manual (under "Znam točnu putanju"), part (a part of the address or a choice of the form, not sent
 * as it is), wide, silent (set by the buttons of the ways of connecting, never shown), hint (a
 * tooltip), note (under the field), placeholder, required.
 */
$cbc_field = static function ( string $key, string $label, array $o = array() ) use ( $cbc_source_form, $cbc_source_field, $cbc_hint_button ): void {
	$id    = $cbc_source_form . '-' . $key;
	$type  = (string) ( $o['type'] ?? 'text' );
	$attrs = array_filter(
		array(
			'data-source-show'   => $o['show'] ?? null,
			'data-source-auth'   => $o['auth'] ?? null,
			'data-source-format' => $o['format'] ?? null,
			'data-source-own'    => ! empty( $o['own'] ) ? '' : null,
			'data-source-manual' => ! empty( $o['manual'] ) ? '' : null,
			'data-source-access' => 'same' === $key ? '' : null,
			'hidden'             => 'same' === $key ? '' : null,
		),
		static fn( $v ) => null !== $v
	);
	$hook  = ! empty( $o['part'] ) ? 'data-source-part="' . esc_attr( $key ) . '"' : 'name="' . esc_attr( "{$cbc_source_field}[{$key}]" ) . '" data-source-field="' . esc_attr( $key ) . '"';
	$class = 'connect__field' . ( ! empty( $o['wide'] ) ? ' connect__field--wide' : '' ) . ( 'check' === $type ? ' connect__field--check' : '' ) . ( ! empty( $o['silent'] ) ? ' connect__field--silent' : '' );
	?>
	<div class="<?php echo esc_attr( $class ); ?>"<?php echo implode( '', array_map( static fn( $k, $v ) => ' ' . $k . ( '' !== $v ? '="' . esc_attr( $v ) . '"' : '' ), array_keys( $attrs ), $attrs ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- keys are fixed, values escaped. ?>>
		<?php if ( 'check' === $type ) : ?>
		<label><input type="checkbox" <?php echo $hook; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>> <?php echo esc_html( $label ); ?></label>
		<?php else : ?>
		<div class="connect__label">
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?><?php echo ! empty( $o['required'] ) ? ' <span>*</span>' : ''; ?></label>
			<?php echo $cbc_hint_button( (string) ( $o['hint'] ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $cbc_hint_button. ?>
		</div>
			<?php if ( 'select' === $type ) : ?>
		<select id="<?php echo esc_attr( $id ); ?>" <?php echo $hook; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?><?php echo 'transport' === $key ? ' data-source-transport' : ''; ?><?php echo 'same' === $key ? ' data-source-same' : ''; ?> aria-label="<?php echo esc_attr( $label ); ?>" data-cbc-dropdown>
				<?php foreach ( (array) ( $o['options'] ?? array() ) as $cbc_value => $cbc_text ) : ?>
			<option value="<?php echo esc_attr( (string) $cbc_value ); ?>"><?php echo esc_html( $cbc_text ); ?></option>
				<?php endforeach; ?>
		</select>
			<?php elseif ( in_array( $type, array( 'cert', 'key', 'file' ), true ) ) : ?>
		<span class="upload">
			<input id="<?php echo esc_attr( $id ); ?>" <?php echo $hook; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?> class="upload__input" type="file"<?php echo 'cert' === $type ? ' accept=".p12,.pfx,.pem,.crt,.key" multiple data-source-cert' : ''; ?>>
			<label for="<?php echo esc_attr( $id ); ?>" class="btn btn--ghost btn--upload"><?php echo esc_html( 'cert' === $type ? __( 'Odaberi datoteke', 'connect-by-code' ) : __( 'Odaberi datoteku', 'connect-by-code' ) ); ?></label>
			<span class="upload__name" data-cbc-upload-empty="<?php echo esc_attr__( 'Nije odabrana datoteka', 'connect-by-code' ); ?>"><?php echo esc_html__( 'Nije odabrana datoteka', 'connect-by-code' ); ?></span>
		</span>
			<?php else : ?>
		<input id="<?php echo esc_attr( $id ); ?>" <?php echo $hook; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?> type="<?php echo esc_attr( $type ); ?>" autocomplete="<?php echo 'password' === $type ? 'new-password' : 'off'; ?>" spellcheck="false"<?php echo 'port' === $key ? ' inputmode="numeric" maxlength="5"' : ''; ?><?php echo isset( $o['placeholder'] ) ? ' placeholder="' . esc_attr( $o['placeholder'] ) . '"' : ''; ?><?php echo ! empty( $o['required'] ) ? ' required' : ''; ?>>
			<?php endif; ?>
			<?php if ( ! empty( $o['note'] ) ) : ?>
		<p><?php echo esc_html( $o['note'] ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
};
?>
<?php
// The ways of connecting, each a button (sources.js sets the transport and, for FTP or FTPS, the connection).
$cbc_modes = array(
	'http' => array( 'URL', __( 'HTTP ili HTTPS', 'connect-by-code' ), 'http', '' ),
	'ftp'  => array( 'FTP', __( 'Poslužitelj', 'connect-by-code' ), 'ftp', 'ftp' ),
	'ftps' => array( 'FTPS', __( 'Šifrirani FTP', 'connect-by-code' ), 'ftp', 'ftps' ),
	'sftp' => array( 'SFTP', __( 'Preko SSH-a', 'connect-by-code' ), 'sftp', '' ),
	'cert' => array( __( 'Certifikat', 'connect-by-code' ), __( 'HTTPS s certifikatom', 'connect-by-code' ), 'cert', '' ),
);
?>
<div class="connect__group">
	<<?php echo esc_html( $cbc_source_level ); ?> class="connect__title"><?php echo esc_html__( 'Način povezivanja', 'connect-by-code' ); ?></<?php echo esc_html( $cbc_source_level ); ?>>
	<div class="connect__modes" role="group" aria-label="<?php echo esc_attr__( 'Način povezivanja', 'connect-by-code' ); ?>">
		<?php foreach ( $cbc_modes as $cbc_mode => [ $cbc_mode_name, $cbc_mode_text, $cbc_mode_transport, $cbc_mode_tls ] ) : ?>
		<button type="button" class="connect__mode connect__mode--<?php echo esc_attr( $cbc_mode ); ?>" data-source-mode="<?php echo esc_attr( $cbc_mode ); ?>" data-transport="<?php echo esc_attr( $cbc_mode_transport ); ?>" data-tls="<?php echo esc_attr( $cbc_mode_tls ); ?>" aria-pressed="<?php echo 'http' === $cbc_mode ? 'true' : 'false'; ?>">
			<strong><?php echo esc_html( $cbc_mode_name ); ?></strong>
			<span><?php echo esc_html( $cbc_mode_text ); ?></span>
		</button>
		<?php endforeach; ?>
	</div>
</div>
<div class="connect__grid">
	<?php
	if ( $cbc_source_named ) {
		$cbc_field( 'name', __( 'Naziv izvora', 'connect-by-code' ), array( 'placeholder' => __( 'Npr. Cjenik', 'connect-by-code' ) ) );
	}

	$cbc_field(
		'transport',
		__( 'Način povezivanja', 'connect-by-code' ),
		array(
			'silent'  => true,
			'type'    => 'select',
			'options' => array(
				'http' => __( 'URL (HTTP ili HTTPS)', 'connect-by-code' ),
				'ftp'  => __( 'FTP ili FTPS', 'connect-by-code' ),
				'sftp' => 'SFTP',
				'cert' => __( 'HTTPS s klijentskim certifikatom', 'connect-by-code' ),
			),
		)
	);
	?>
</div>

<div class="connect__group">
	<<?php echo esc_html( $cbc_source_level ); ?> class="connect__title"><?php echo esc_html__( 'Pristupni podaci', 'connect-by-code' ); ?></<?php echo esc_html( $cbc_source_level ); ?>>
	<div class="connect__grid">
		<?php
		$cbc_field(
			'url',
			__( 'URL izvora', 'connect-by-code' ),
			array(
				'type'     => 'password',
				'show'     => 'http cert',
				'wide'     => true,
				'required' => true,
				'hint'     => __( 'Cijela adresa feeda, s tokenom ako ga dobavljač daje u adresi. Sprema se šifrirano i ne prikazuje se ponovno.', 'connect-by-code' ),
			)
		);
		?>
		<div class="connect__server" data-source-show="ftp sftp" data-source-own>
			<?php
			$cbc_field(
				'host',
				__( 'Poslužitelj', 'connect-by-code' ),
				array(
					'part'        => true,
					'required'    => true,
					'placeholder' => 'ftp.dobavljac.hr',
					'hint'        => __( 'Adresa poslužitelja koju je dao dobavljač, bez putanje. Možeš zalijepiti i cijelu adresu (npr. sftp://…/katalog.xml): poslužitelj, port i putanja upišu se sami.', 'connect-by-code' ),
				)
			);
			$cbc_field( 'port', __( 'Port', 'connect-by-code' ), array( 'part' => true ) );
			?>
		</div>
		<?php
		$cbc_field(
			'same',
			__( 'Prijava na poslužitelj', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'show'    => 'ftp sftp',
				'wide'    => true,
				'options' => array( '' => __( 'Novi pristupni podaci', 'connect-by-code' ) ),
				'hint'    => __( 'Isti poslužitelj i korisnički račun kao drugi izvor ovog dobavljača: pristupni podaci se ne upisuju ponovno i ne kopiraju se.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'tls',
			__( 'Veza', 'connect-by-code' ),
			array(
				'silent'  => true,
				'type'    => 'select',
				'part'    => true,
				'show'    => 'ftp',
				'own'     => true,
				'options' => array(
					'ftp'  => 'FTP',
					'ftps' => __( 'FTPS (šifrirano, TLS)', 'connect-by-code' ),
				),
			)
		);
		$cbc_field(
			'http_auth',
			__( 'Prijava', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'part'    => true,
				'show'    => 'http',
				'wide'    => true,
				'options' => array(
					'none'   => __( 'Bez prijave', 'connect-by-code' ),
					'pass'   => __( 'Korisničko ime i lozinka', 'connect-by-code' ),
					'header' => __( 'Zaglavlje (Authorization, API ključ)', 'connect-by-code' ),
				),
			)
		);
		$cbc_field(
			'sftp_auth',
			__( 'Prijava', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'part'    => true,
				'show'    => 'sftp',
				'own'     => true,
				'wide'    => true,
				'options' => array(
					'pass' => __( 'Lozinka', 'connect-by-code' ),
					'key'  => __( 'Privatni ključ', 'connect-by-code' ),
				),
			)
		);
		$cbc_field( 'header_name', __( 'Naziv zaglavlja', 'connect-by-code' ), array( 'show' => 'http', 'auth' => 'header', 'placeholder' => 'Authorization' ) );
		$cbc_field(
			'header_value',
			__( 'Vrijednost zaglavlja', 'connect-by-code' ),
			array(
				'type'        => 'password',
				'show'        => 'http',
				'auth'        => 'header',
				'placeholder' => __( 'Prazno ostavlja spremljenu vrijednost', 'connect-by-code' ),
				'hint'        => __( 'Sprema se šifrirano, u sučelju je maskirana i ne ulazi u logove.', 'connect-by-code' ),
			)
		);
		$cbc_field( 'user', __( 'Korisničko ime', 'connect-by-code' ), array( 'show' => 'http ftp sftp', 'auth' => 'pass key', 'own' => true ) );
		$cbc_field( 'pass', __( 'Lozinka', 'connect-by-code' ), array( 'type' => 'password', 'show' => 'http ftp sftp', 'auth' => 'pass', 'own' => true ) );
		$cbc_field(
			'key',
			__( 'Privatni ključ', 'connect-by-code' ),
			array(
				'type' => 'key',
				'show' => 'sftp',
				'auth' => 'key',
				'own'  => true,
				'hint' => __( 'Datoteka ključa u formatu OpenSSH, PEM ili PuTTY (.ppk). Sprema se šifrirano i ne prikazuje se ponovno.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'key_pass',
			__( 'Zaporka ključa', 'connect-by-code' ),
			array(
				'type'        => 'password',
				'show'        => 'sftp',
				'auth'        => 'key',
				'own'         => true,
				'placeholder' => __( 'Prazno ako ključ nije šifriran', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'cert',
			__( 'Klijentski certifikat', 'connect-by-code' ),
			array(
				'type' => 'cert',
				'show' => 'cert',
				'wide' => true,
				'note' => __( '.p12 ili PEM datoteke (ca.pem, client.pem, key.pem): odaberi sve odjednom. Spremaju se šifrirano, izvan javne mape weba kad hosting to dopušta.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'cert_pin',
			__( 'PIN certifikata', 'connect-by-code' ),
			array(
				'type'        => 'password',
				'show'        => 'cert',
				'placeholder' => __( 'Prazno ako ključ nije šifriran', 'connect-by-code' ),
			)
		);
		?>
	</div>
</div>
<?php
$cbc_browse_text = array(
	/* translators: %s: number of files */
	'add'        => __( 'Dodaj izvore (%s)', 'connect-by-code' ),
	'use'        => __( 'Postavi odabranu datoteku', 'connect-by-code' ),
	/* translators: %s: number of files */
	'count'      => __( 'Odabrano: %s', 'connect-by-code' ),
	/* translators: %s: name of a file or folder */
	'pick'       => __( 'Odaberi %s', 'connect-by-code' ),
	/* translators: %s: name of a folder */
	'open'       => __( 'Otvori mapu %s', 'connect-by-code' ),
	'empty'      => __( 'Mapa je prazna.', 'connect-by-code' ),
	'none'       => __( 'Ništa u ovoj mapi ne odgovara pretrazi.', 'connect-by-code' ),
	/* translators: 1: entries shown, 2: all entries */
	'shown'      => __( 'Prikazano %1$s od %2$s. Suzi pretragom ili prikaži još.', 'connect-by-code' ),
	/* translators: %s: most entries of one folder */
	'more'       => __( 'Mapa ima više od %s stavki; prikazane su samo prve. Datoteku izvan njih upiši pod „Znam točnu putanju datoteke”.', 'connect-by-code' ),
	'needUrl'    => __( 'Upiši adresu poslužitelja (npr. sftp.dobavljac.hr) i, ako treba, port.', 'connect-by-code' ),
	'own'        => __( 'Pristupni podaci ovog izvora', 'connect-by-code' ),
	'new'        => __( 'Novi pristupni podaci', 'connect-by-code' ),
	/* translators: %s: a source's name */
	'as'         => __( 'Kao izvor: %s', 'connect-by-code' ),
	'trustTitle' => __( 'Potvrditi ključ SFTP poslužitelja?', 'connect-by-code' ),
	/* translators: %s: key fingerprint */
	'trust'      => __( 'Poslužitelj se predstavlja otiskom %s. Potvrdi samo ako je jednak otisku koji je dao dobavljač. Nakon potvrde šalju se pristupni podaci i prikazuju mape poslužitelja; otisak se sprema uz izvor, a promijenjeni ključ uvijek prekida vezu.', 'connect-by-code' ),
	'trustOk'    => __( 'Potvrdi ključ', 'connect-by-code' ),
	'link'       => __( 'Poveznica', 'connect-by-code' ),
	'folder'     => __( 'Mapa', 'connect-by-code' ),
);
?>
<div class="browse" data-source-show="ftp sftp" data-source-browser>
	<script type="application/json" data-source-browse-text><?php echo wp_json_encode( $cbc_browse_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
	<div class="browse__bar">
		<button type="button" class="btn btn--ghost btn--folder" data-source-browse><?php echo esc_html__( 'Odaberi datoteke', 'connect-by-code' ); ?></button>
		<p><?php echo esc_html__( 'Pregled mapa poslužitelja, samo za čitanje.', 'connect-by-code' ); ?></p>
		<?php $cbc_field( 'manual', __( 'Znam točnu putanju datoteke', 'connect-by-code' ), array( 'type' => 'check', 'part' => true ) ); ?>
	</div>
	<?php
	$cbc_field(
		'path',
		__( 'Putanja datoteke', 'connect-by-code' ),
		array(
			'part'        => true,
			'show'        => 'ftp sftp',
			'manual'      => true,
			'placeholder' => '/izvoz/katalog.xml',
			'hint'        => __( 'Za poslužitelje koji ne dopuštaju pregled mapa. Putanja od korijena poslužitelja; /~/datoteka.txt je u početnoj mapi korisnika.', 'connect-by-code' ),
		)
	);
	?>
	<div class="alert alert--error" role="alert" data-source-browse-error hidden>
		<span class="alert__icon" aria-hidden="true"></span>
		<p></p>
	</div>
	<div class="browse__panel" data-source-browse-panel hidden>
		<div class="browse__head">
			<button type="button" class="btn btn--ghost btn--icon btn--back" aria-label="<?php echo esc_attr__( 'Natrag u nadređenu mapu', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Natrag u nadređenu mapu', 'connect-by-code' ); ?>" data-source-browse-up></button>
			<strong class="browse__path" data-source-browse-path></strong>
			<div class="search">
				<input type="search" autocomplete="off" placeholder="<?php echo esc_attr__( 'Traži u mapi', 'connect-by-code' ); ?>" aria-label="<?php echo esc_attr__( 'Traži u mapi', 'connect-by-code' ); ?>" data-source-browse-search>
			</div>
			<button type="button" class="btn btn--ghost btn--icon btn--update" aria-label="<?php echo esc_attr__( 'Osvježi mapu', 'connect-by-code' ); ?>" data-tooltip="<?php echo esc_attr__( 'Osvježi mapu', 'connect-by-code' ); ?>" data-source-browse-refresh></button>
		</div>
		<div class="table__scroll browse__scroll">
			<table class="table browse__table">
				<thead>
					<tr>
						<th class="browse__check" aria-label="<?php echo esc_attr__( 'Odabir', 'connect-by-code' ); ?>"></th>
						<th><?php echo esc_html__( 'Naziv', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Veličina', 'connect-by-code' ); ?></th>
						<th><?php echo esc_html__( 'Promijenjeno', 'connect-by-code' ); ?></th>
					</tr>
				</thead>
				<tbody data-source-browse-rows></tbody>
			</table>
		</div>
		<p class="browse__note" data-source-browse-note hidden></p>
		<div class="browse__foot">
			<button type="button" class="btn btn--ghost browse__more" data-source-browse-more hidden><?php echo esc_html__( 'Prikaži još', 'connect-by-code' ); ?></button>
			<span class="browse__count" data-source-browse-count></span>
			<button type="button" class="btn btn--primary" data-source-browse-add disabled></button>
		</div>
	</div>
</div>

<details class="connect__advanced" data-source-advanced>
	<summary><?php echo esc_html__( 'Napredne postavke', 'connect-by-code' ); ?></summary>
	<div class="connect__grid">
		<?php
		$cbc_field(
			'format',
			__( 'Format datoteke', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'options' => array(
					''     => __( 'Prepoznaj automatski', 'connect-by-code' ),
					'xml'  => 'XML',
					'csv'  => __( 'CSV ili TXT', 'connect-by-code' ),
					'json' => 'JSON',
				),
				'hint'    => __( 'Razdjelnik i kodiranje CSV i TXT datoteka prepoznaju se sami; za CSV ili TXT mogu se i odabrati.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'delimiter',
			__( 'Separator CSV-a', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'format'  => 'csv',
				'options' => array(
					''   => __( 'Prepoznaj automatski', 'connect-by-code' ),
					';'  => __( 'Točka-zarez (;)', 'connect-by-code' ),
					','  => __( 'Zarez (,)', 'connect-by-code' ),
					'\t' => __( 'Tabulator', 'connect-by-code' ),
					'|'  => __( 'Okomita crta (|)', 'connect-by-code' ),
				),
				'hint'    => __( 'Samo ako stupci nisu dobro prepoznati.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'encoding',
			__( 'Kodiranje znakova', 'connect-by-code' ),
			array(
				'type'    => 'select',
				'format'  => 'csv',
				'options' => array_merge( array( '' => __( 'Prepoznaj automatski', 'connect-by-code' ) ), array_combine( \ConnectByCode\Profile\Profile::ENCODINGS, \ConnectByCode\Profile\Profile::ENCODINGS ) ),
				'hint'    => __( 'Samo ako su slova poput č, ć, ž ili š neispravna (stariji hrvatski feedovi često su Windows-1250).', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'record',
			__( 'Putanja do zapisa', 'connect-by-code' ),
			array(
				'format'      => 'xml json',
				'placeholder' => __( 'Prepoznaje se sama', 'connect-by-code' ),
				'hint'        => __( 'Samo ako zapis nije dobro prepoznat, npr. /artikli/artikl za XML ili data/items za JSON.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'entry',
			__( 'Datoteka u ZIP arhivi', 'connect-by-code' ),
			array(
				'placeholder' => __( 'Jedina datoteka u arhivi', 'connect-by-code' ),
				'hint'        => __( 'Samo kad dobavljač šalje ZIP s više datoteka, npr. katalog.txt. Prazno: jedina datoteka u arhivi; kod više datoteka test ih prikazuje za odabir.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'timeout',
			__( 'Vrijeme čekanja izvora (s)', 'connect-by-code' ),
			array(
				'type'        => 'number',
				'placeholder' => '120',
				'hint'        => __( 'Koliko sekundi preuzimanje smije čekati bez ijednog podatka od poslužitelja dobavljača prije greške (5–600). Prazno: 120 s.', 'connect-by-code' ),
			)
		);
		// One product at a time (Per_Item): the address's parameters with {sku}, its file, the plugin's policy.
		$cbc_field(
			'items',
			__( 'Dohvat po proizvodu: parametri adrese', 'connect-by-code' ),
			array(
				'show'        => 'http cert',
				'wide'        => true,
				'placeholder' => 'itemKey={sku}&extraInfo=true',
				'hint'        => __( 'Za izvore koji odgovaraju za jedan proizvod po pozivu: parametri dodani adresi, {sku} je šifra proizvoda. Dohvaćaju se samo povezani proizvodi, u pozadini, u ciklusu sadržaja. Prazno: izvor je cijela datoteka.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'items_file',
			__( 'Datoteka po proizvodu', 'connect-by-code' ),
			array(
				'show'        => 'http cert',
				'placeholder' => __( 'Ista kao u adresi', 'connect-by-code' ),
				'hint'        => __( 'Zamjenjuje zadnji dio putanje adrese, npr. ItemData.ashx; ostali parametri adrese ostaju.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'items_batch',
			__( 'Proizvoda po ciklusu', 'connect-by-code' ),
			array(
				'type'        => 'number',
				'show'        => 'http cert',
				'placeholder' => (string) \ConnectByCode\Source\Per_Item::BATCH,
				'hint'        => __( 'Najviše poziva po proizvodu u jednom ciklusu sadržaja (1–5000); ostali se nastavljaju u sljedećem.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'items_pause',
			__( 'Razmak između poziva (s)', 'connect-by-code' ),
			array(
				'type'        => 'number',
				'show'        => 'http cert',
				'placeholder' => (string) \ConnectByCode\Source\Per_Item::PAUSE,
				'hint'        => __( 'Sekunde između dva poziva po proizvodu (0–60). Zahtjev dobavljača za pauzom (Retry-After) uvijek ima prednost.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'items_refresh',
			__( 'Osvježi podatke proizvoda nakon (dana)', 'connect-by-code' ),
			array(
				'type'        => 'number',
				'show'        => 'http cert',
				'placeholder' => (string) ( \ConnectByCode\Source\Per_Item::REFRESH / DAY_IN_SECONDS ),
				'hint'        => __( 'Proizvod se ponovno dohvaća tek nakon ovoliko dana (1–365); novi proizvodi uvijek prvi.', 'connect-by-code' ),
			)
		);
		$cbc_field(
			'host_key',
			__( 'Otisak ključa poslužitelja', 'connect-by-code' ),
			array(
				'show'        => 'sftp',
				'placeholder' => 'SHA256:…',
				'hint'        => __( 'Kako ga daje dobavljač (ssh-keygen -lf). Prazno: pri prvom povezivanju otisak se prikazuje na potvrdu, prije slanja pristupnih podataka.', 'connect-by-code' ),
			)
		);

		// What the test reads: a download (within the supplier's limit), or without calling the supplier the
		// kept copy of this address and access (Recent) or a file the user uploads; neither is a fetch.
		if ( ! empty( $cbc_source_local ) ) {
			$cbc_field(
				'data',
				__( 'Podaci za analizu', 'connect-by-code' ),
				array(
					'type'    => 'select',
					'part'    => true,
					'options' => array(
						''     => __( 'Preuzmi od dobavljača', 'connect-by-code' ),
						'kept' => __( 'Postojeća lokalna kopija (bez poziva dobavljaču)', 'connect-by-code' ),
						'file' => __( 'Učitana datoteka (bez poziva dobavljaču)', 'connect-by-code' ),
					),
					'hint'    => __( 'Za analizu i postavljanje veza bez novog mrežnog poziva. Lokalna kopija je zadnje potpuno pročitano preuzimanje iste adrese i prijave (čuva se dan); učitana datoteka je datoteka koju imaš. Ni jedno nije dohvat: vrijeme zadnjeg dohvata i ograničenje poziva se ne mijenjaju.', 'connect-by-code' ),
				)
			);
			$cbc_field(
				'data_file',
				__( 'Datoteka za analizu', 'connect-by-code' ),
				array(
					'type' => 'key',
					'part' => true,
					/* translators: %s: largest upload, e.g. 64 MB */
					'note' => sprintf( __( 'Najviše %s (ograničenje hostinga za učitavanje).', 'connect-by-code' ), size_format( wp_max_upload_size() ) ),
				)
			);
		}
		?>
	</div>
</details>
