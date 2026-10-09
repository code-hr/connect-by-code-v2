<?php
/**
 * A shop's own supplier file. The connection id is c and eight hex characters.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

class Custom {

	public static function is( string $id ): bool {
		return 1 === preg_match( '/^c[a-f0-9]{8}$/', $id );
	}

	/**
	 * Credential fields for the wizard. The id is the connection, the form posts as "custom".
	 *
	 * @return array<string, mixed>
	 */
	public static function describe( string $id ): array {
		$label = 'Prilagođeno povezivanje';

		if ( isset( $_POST['cbc_custom_label'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the wizard before this runs.
			$posted = sanitize_text_field( wp_unslash( (string) $_POST['cbc_custom_label'] ) );

			if ( '' !== $posted ) {
				$label = $posted;
			}
		}

		$fields = array(
			array(
				'name'        => 'label',
				'label'       => 'Naziv dobavljača',
				'type'        => 'text',
				'required'    => true,
				'description' => 'Ime pod kojim će veza stajati u trgovini.',
			),
			array(
				'name'        => 'url',
				'label'       => 'Adresa kataloga',
				'type'        => 'text',
				'required'    => true,
				'description' => 'https://, ftp:// ili sftp:// put do JSON, XML ili CSV kataloga.',
			),
			array(
				'name'     => 'auth',
				'label'    => 'Prijava',
				'type'     => 'choice',
				'default'  => 'none',
				'required' => true,
				'options'  => array(
					'none'   => array(
						'label'    => 'Bez prijave',
						'type'     => '',
						'icon'     => 'dashicons-unlock',
						'features' => array(),
					),
					'basic'  => array(
						'label'    => 'Korisnik i lozinka',
						'type'     => '',
						'icon'     => 'dashicons-admin-users',
						'features' => array(),
					),
					'header' => array(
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
				'show_when' => 'basic',
				'required'  => true,
			),
			array(
				'name'      => 'password',
				'label'     => 'Lozinka',
				'type'      => 'password',
				'show_when' => 'basic',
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
				'name'        => 'offers_url',
				'label'       => 'Adresa cijena i zaliha',
				'type'        => 'text',
				'wide'        => true,
				'description' => 'Prazno: ista datoteka. Inače lakši popis samo s cijenama i zalihama.',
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
				'Upiši naziv i adresu kataloga. Adresa može biti HTTPS, FTP ili SFTP.',
				'Ako dobavljač traži prijavu, odaberi korisnika i lozinku ili ključ u zaglavlju.',
				'Klikni „Poveži”. Server otvori datoteku i pokaže ključeve.',
				'Odaberi kategoriju, brend i zalihu ako ih katalog ima. Šifra, naziv i cijena dolaze na poljima.',
			),
			'fields'     => $fields,
		);
	}
}
