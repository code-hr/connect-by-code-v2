<?php
/**
 * A shop's own supplier file. The connection id is c and eight hex characters.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

class Custom {

	/** Name of the connection method, never the name of one saved supplier. */
	public const TYPE_LABEL = 'Univerzalno povezivanje';

	private const LOGOS = 'cbc_custom_logos';

	public static function is( string $id ): bool {
		return 1 === preg_match( '/^c[a-f0-9]{8}$/', $id );
	}

	/**
	 * A name the merchant typed. The connection-method title is not one.
	 */
	public static function named( string $label ): bool {
		$label = trim( $label );

		return '' !== $label && self::TYPE_LABEL !== $label;
	}

	/**
	 * Credential fields for the wizard. The id is the connection, the form posts as "custom".
	 *
	 * @return array<string, mixed>
	 */
	public static function describe( string $id ): array {
		$label  = self::posted_name();
		$label  = self::named( $label ) ? $label : self::TYPE_LABEL;

		$fields = array(
			array(
				'name'        => 'label',
				'label'       => 'Naziv dobavljača',
				'type'        => 'text',
				'required'    => true,
				'description' => 'Ime veze u trgovini.',
			),
			array(
				'name'        => 'logo',
				'label'       => 'Logo',
				'type'        => 'file',
				'accept'      => '.png,.jpg,.jpeg,.webp,.gif,.svg,image/png,image/jpeg,image/webp,image/gif,image/svg+xml',
				'description' => 'PNG, JPG, WEBP, GIF ili SVG, do 1 MB.',
			),
			array(
				'name'     => 'mode',
				'label'    => 'Način povezivanja',
				'type'     => 'choice',
				'default'  => 'link',
				'required' => true,
				'options'  => array(
					'link' => array(
						'label'    => 'Link',
						'type'     => 'Adresa kataloga',
						'icon'     => 'dashicons-admin-links',
						'features' => array(),
					),
					'cert' => array(
						'label'    => 'Certifikat',
						'type'     => 'HTTPS i certifikat',
						'icon'     => 'dashicons-lock',
						'features' => array(),
					),
					'ftp'  => array(
						'label'    => 'FTP/SFTP',
						'type'     => 'Poslužitelj i putanja',
						'icon'     => 'dashicons-portfolio',
						'features' => array(),
					),
				),
			),
			array(
				'name'        => 'url',
				'label'       => 'Adresa kataloga',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'link,cert',
				'required'    => true,
				'description' => 'HTTPS adresa JSON, XML ili CSV kataloga. Može biti i zip.',
			),
			array(
				'name'        => 'offers_url',
				'label'       => 'Adresa cijena i zaliha',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'link,cert',
				'description' => 'Prazno: ista datoteka. Inače lakši popis samo s cijenama i zalihama.',
			),
			array(
				'name'        => 'auth',
				'label'       => 'Način prijave',
				'description' => '',
				'type'      => 'choice',
				'default'   => 'embedded',
				'show_when' => 'link',
				'required'  => true,
				'options'   => array(
					'embedded' => array(
						'label'    => 'Pristup je u linku',
						'type'     => '',
						'icon'     => 'dashicons-admin-links',
						'features' => array(),
					),
					'none'     => array(
						'label'    => 'Bez prijave',
						'type'     => '',
						'icon'     => 'dashicons-unlock',
						'features' => array(),
					),
					'basic'    => array(
						'label'    => 'Korisnik i lozinka',
						'type'     => '',
						'icon'     => 'dashicons-admin-users',
						'features' => array(),
					),
					'header'   => array(
						'label'    => 'Ključ u zaglavlju',
						'type'     => '',
						'icon'     => 'dashicons-admin-network',
						'features' => array(),
					),
				),
			),
			array(
				'name'      => 'user',
				'label'     => 'Korisničko ime',
				'type'      => 'text',
				'show_when' => 'basic,ftp',
				'required'  => true,
			),
			array(
				'name'      => 'password',
				'label'     => 'Lozinka',
				'type'      => 'password',
				'show_when' => 'basic,ftp',
				'required'  => true,
			),
			array(
				'name'        => 'header',
				'label'       => 'Ime zaglavlja',
				'type'        => 'text',
				'show_when'   => 'header',
				'required'    => true,
				'description' => 'Na primjer Authorization ili X-Api-Key.',
			),
			array(
				'name'      => 'token',
				'label'     => 'Ključ',
				'type'      => 'password',
				'show_when' => 'header',
				'required'  => true,
			),
			array(
				'name'      => 'cert_mode',
				'label'     => 'Certifikat',
				'type'      => 'choice',
				'default'   => 'p12',
				'show_when' => 'cert',
				'required'  => true,
				'options'   => array(
					'p12' => array(
						'label'    => '.p12 paket',
						'type'     => '',
						'icon'     => 'dashicons-lock',
						'features' => array(),
					),
					'pem' => array(
						'label'    => 'PEM datoteke',
						'type'     => '',
						'icon'     => 'dashicons-media-text',
						'features' => array(),
					),
				),
			),
			array(
				'name'        => 'p12',
				'label'       => 'Certifikat (.p12)',
				'type'        => 'file',
				'accept'      => '.p12,.pfx',
				'show_when'   => 'p12',
				'required'    => true,
				'description' => '.p12 ili .pfx paket koji je izdao dobavljač.',
			),
			array(
				'name'      => 'client_file',
				'label'     => 'client.pem',
				'type'      => 'file',
				'accept'    => '.pem,.crt',
				'show_when' => 'pem',
				'required'  => true,
			),
			array(
				'name'      => 'key_file',
				'label'     => 'key.pem',
				'type'      => 'file',
				'accept'    => '.pem,.key',
				'show_when' => 'pem',
				'required'  => true,
			),
			array(
				'name'        => 'ca_file',
				'label'       => 'ca.pem',
				'type'        => 'file',
				'accept'      => '.pem,.crt',
				'show_when'   => 'pem',
				'description' => 'Neobavezno. CA dobavljača, ako ga javni certifikati ne pokrivaju.',
			),
			array(
				'name'        => 'passphrase',
				'label'       => 'Lozinka certifikata',
				'type'        => 'password',
				'show_when'   => 'cert',
				'description' => 'PIN .p12 paketa, odnosno lozinka key.pem ako je ima.',
			),
			array(
				'name'      => 'host',
				'label'     => 'Poslužitelj',
				'type'      => 'text',
				'show_when' => 'ftp',
				'required'  => true,
			),
			array(
				'name'        => 'port',
				'label'       => 'Port',
				'type'        => 'text',
				'default'     => '22',
				'show_when'   => 'ftp',
				'description' => '22 je SFTP, 21 je FTP.',
			),
			array(
				'name'        => 'host_key',
				'label'       => 'Host ključ',
				'type'        => 'text',
				'show_when'   => 'ftp',
				'description' => '64 heksadecimalna znaka. SFTP kreće samo ako se ključ poklapa.',
			),
			array(
				'name'        => 'host_key_next',
				'label'       => 'Rezervni host ključ',
				'type'        => 'text',
				'show_when'   => 'ftp',
				'description' => 'Drugi potvrđeni otisak, ako postoji.',
			),
			array(
				'name'        => 'catalog_path',
				'label'       => 'Putanja kataloga',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'ftp',
				'required'    => true,
				'description' => 'Datoteka na poslužitelju. Može biti JSON, XML, CSV ili zip.',
			),
			array(
				'name'        => 'offers_path',
				'label'       => 'Putanja cijena i zaliha',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'ftp',
				'description' => 'Prazno: ista datoteka.',
			),
			array(
				'name'        => 'extra_code',
				'label'       => 'Dodatna šifra',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'link,ftp',
				'description' => 'Neobavezno. SCI, korisnički broj ili drugi broj koji dobavljač traži. Katalog se skida i bez nje.',
			),
			array(
				'name'        => 'sheets_path',
				'label'       => 'Putanja tehničkih listova',
				'type'        => 'text',
				'wide'        => true,
				'show_when'   => 'link,ftp',
				'description' => 'Neobavezno. Mapa na FTP-u gdje su tehnički listovi, ako nisu u katalogu.',
			),
		);

		foreach ( $fields as $index => $field ) {
			$fields[ $index ] = array_merge(
				array(
					'description' => '',
					'default'     => '',
					'accept'      => '',
					'show_when'   => '',
					'required'    => false,
					'options'     => array(),
				),
				$field
			);
		}

		return array(
			'id'         => $id,
			'label'      => $label,
			'logo'       => '',
			'connection' => 'Vlastiti izvor',
			'ready'      => true,
			'features'   => array(),
			'steps'      => array(
				'Upiši naziv i, ako želiš, logo.',
				'Glavni katalog: način povezivanja, adresa i prijava.',
				'Dodatni izvor koristi istu ili novu prijavu, samo na svom poslužitelju.',
				'Za SFTP upiši potvrđeni host ključ od 64 heksadecimalna znaka.',
				'Klikni „Poveži”. Server pripremi polja.',
			),
			'fields'     => $fields,
		);
	}

	/**
	 * Keeps an uploaded logo for this connection. No file means the saved one stays.
	 * The picture never goes to the hub.
	 *
	 * @return \WP_Error|null Null when there is nothing to store.
	 */
	public static function store_logo( string $id ) {
		$files = isset( $_FILES['credentials'] ) && is_array( $_FILES['credentials'] ) ? $_FILES['credentials'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the wizard before this runs.
		$error = (int) ( $files['error']['custom']['logo'] ?? UPLOAD_ERR_NO_FILE );
		$tmp   = (string) ( $files['tmp_name']['custom']['logo'] ?? '' );
		$size  = (int) ( $files['size']['custom']['logo'] ?? 0 );

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return null;
		}

		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'upload', __( 'Logo se nije učitao. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		if ( $size <= 0 || $size > MB_IN_BYTES ) {
			return new \WP_Error( 'upload', __( 'Logo može imati najviše 1 MB.', 'connect-by-code' ) );
		}

		$original = sanitize_file_name( (string) ( $files['name']['custom']['logo'] ?? '' ) );
		$ext      = strtolower( pathinfo( $original, PATHINFO_EXTENSION ) );

		if ( ! in_array( $ext, array( 'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg' ), true ) || ! self::image( $tmp, $ext ) ) {
			return new \WP_Error( 'upload', __( 'Logo treba biti PNG, JPG, WEBP, GIF ili SVG.', 'connect-by-code' ) );
		}

		$upload = wp_upload_dir();

		if ( ! empty( $upload['error'] ) ) {
			return new \WP_Error( 'upload', __( 'Logo se nije spremio. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		$dir = $upload['basedir'] . '/connect-by-code/logos';

		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'upload', __( 'Logo se nije spremio. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		$previous = glob( $dir . '/' . $id . '.*' );

		if ( is_array( $previous ) ) {
			foreach ( $previous as $path ) {
				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}

		$dest = $dir . '/' . $id . '.' . $ext;

		if ( ! move_uploaded_file( $tmp, $dest ) ) {
			return new \WP_Error( 'upload', __( 'Logo se nije spremio. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		$url  = $upload['baseurl'] . '/connect-by-code/logos/' . $id . '.' . $ext;
		$all  = get_option( self::LOGOS, array() );
		$all  = is_array( $all ) ? $all : array();
		$all[ $id ] = esc_url_raw( $url );

		update_option( self::LOGOS, $all, false );

		$source = Sources::get( $id );

		if ( is_array( $source ) ) {
			$source['logo'] = $all[ $id ];
			Sources::save( $id, $source );
		}

		return null;
	}

	/**
	 * The logo address saved for this connection, or empty.
	 */
	public static function remembered( string $id ): string {
		$all = get_option( self::LOGOS, array() );
		$url = is_array( $all ) ? (string) ( $all[ $id ] ?? '' ) : '';

		return str_starts_with( $url, 'http://' ) || str_starts_with( $url, 'https://' ) ? $url : '';
	}

	/**
	 * The name posted with the wizard, from the explicit field or the connection form.
	 */
	public static function posted_name(): string {
		$candidates = array();

		if ( isset( $_POST['cbc_custom_label'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the wizard before this runs.
			$candidates[] = wp_unslash( $_POST['cbc_custom_label'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		}

		if ( isset( $_POST['credentials']['custom']['label'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the wizard before this runs.
			$candidates[] = wp_unslash( $_POST['credentials']['custom']['label'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
		}

		foreach ( $candidates as $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}

			$name = sanitize_text_field( (string) $raw );

			if ( self::named( $name ) ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * @param array<string, string> $form Fields the connection form can show again.
	 * @return array<string, string>
	 */
	public static function form_values( string $id, array $form ): array {
		if ( ! self::named( (string) ( $form['label'] ?? '' ) ) ) {
			$known = Sources::label( $id );

			if ( self::named( $known ) ) {
				$form['label'] = $known;
			}
		}

		$source = Sources::get( $id );
		$logo   = Sources::logo_url( is_array( $source ) ? (string) ( $source['logo'] ?? '' ) : '' );

		if ( '' === $logo ) {
			$logo = self::remembered( $id );
		}

		if ( '' !== $logo ) {
			$form['file_logo']    = __( 'Spremljeni logo', 'connect-by-code' );
			$form['logo_preview'] = $logo;
		}

		return $form;
	}

	public static function forget_logo( string $id ): void {
		$all = get_option( self::LOGOS, array() );

		if ( is_array( $all ) && isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( self::LOGOS, $all, false );
		}

		$upload = wp_upload_dir();
		$found  = glob( $upload['basedir'] . '/connect-by-code/logos/' . $id . '.*' );

		if ( is_array( $found ) ) {
			foreach ( $found as $path ) {
				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
	}

	/**
	 * A real picture, or an SVG without a script.
	 */
	private static function image( string $tmp, string $ext ): bool {
		if ( 'svg' === $ext ) {
			$raw = (string) file_get_contents( $tmp, false, null, 0, 200000 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload, size already capped.

			return str_contains( $raw, '<svg' ) && ! preg_match( '/<script|javascript:|on[a-z]+\s*=/i', $raw );
		}

		return is_array( getimagesize( $tmp ) );
	}
}
