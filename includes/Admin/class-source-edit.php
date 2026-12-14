<?php
/**
 * A supplier's sources, the same in the wizard (step 2) and on the supplier page (tab Povezivanje):
 * add one with the source form (partials/source-form.php: name, transport, address and access data,
 * format), edit, rename, make it the main one, remove it. Every change goes to a Probe draft first:
 * there a new or changed source is fetched once (within its limits), the others are read again from
 * their kept samples, and every other source than the main one is joined by the values it shares
 * with the main source's skus (Probe::join()). The wizard saves the draft at its end; the supplier
 * page saves one tested source at a time (commit) and renames, removes or changes the main source
 * with its own form (Supplier_Page::save_connection(), through remove() and main() here).
 *
 * A source's id never changes. The first source of the form is "feed" with the variables url, user,
 * pass, cert, cert_pin, key and key_pass; every other one is "src_…" with its own (src_…_url…). An
 * SFTP source signs in with a password or a private key (auth type key: key, pass = its passphrase)
 * and keeps the server key's fingerprint (host_key) while its server stays the same: typed by the
 * user, or offered by the server on the first test and confirmed by the user (trust()), never taken
 * over by itself. A ZIP download's source reads one file of it (entry): the only data file, or one
 * the user chooses from the archive's list (entry()) or types; another file of the same download is
 * read without downloading it again. An FTP, FTPS or SFTP server is browsed read-only (browse(),
 * Browse) with the access data typed or saved, and several files chosen become several sources at
 * once (add_files()): the first with the access data of the form, the others with the same (same).
 * A source may use the access data of another source of the same transport (same): the same
 * variables, never a copy, so a change of them or the removal of one source leaves the others as
 * they are. A template's source
 * is edited the same way (build()): what is left empty keeps the template's variables, also those
 * several sources share. Secrets never leave the server: an empty field keeps the stored value.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Browse;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Per_Item;
use ConnectByCode\Source\Recent;
use ConnectByCode\Source\Sftp;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Source_Edit {

	/** Transports of the source form. */
	public const TRANSPORTS = array( 'http', 'ftp', 'sftp', 'cert' );

	/** A source's own variables, after its prefix. */
	private const VARS = array( 'url', 'user', 'pass', 'cert', 'cert_pin', 'key', 'key_pass' );

	public static function register(): void {
		foreach ( array( 'put' => 'put', 'name' => 'name', 'main' => 'main_source', 'drop' => 'drop', 'commit' => 'commit', 'trust' => 'trust', 'entry' => 'entry', 'browse' => 'browse' ) as $action => $method ) {
			add_action( "wp_ajax_cbc_source_{$action}", array( self::class, $method ) );
		}
	}

	/** @return array<string, string> Transport => how it is shown. */
	public static function transports(): array {
		return array(
			'http' => 'URL',
			'ftp'  => 'FTP',
			'sftp' => 'SFTP',
			'cert' => __( 'HTTPS + certifikat', 'connect-by-code' ),
			'file' => __( 'Datoteka', 'connect-by-code' ),
		);
	}

	/** Prefix of a source's own variables. */
	public static function prefix( string $id ): string {
		return 'feed' === $id ? '' : $id . '_';
	}

	/**
	 * Adds the source $id to the profile data, or changes its connection (transport, address,
	 * access data, format, record path): a source of the source form and a template's alike; a new
	 * one is the main source when it is the first. A field left empty keeps what the source had,
	 * also a template's address ({base_url}/…) and access data other sources share. A value typed
	 * goes to the variable the source alone uses for it ({catalog_url}), otherwise to its own
	 * ({prefix}url…), so an edit never changes another source. Variables no source uses any more
	 * go. Certificates stay as the browser sent them, for certificates().
	 *
	 * @param array $posted name, transport, url, format, record, user, pass, cert (base64), cert_pin,
	 *                      key (base64), key_pass, host_key; same: the id of another source of the
	 *                      transport whose access data this one uses (its variables, never a copy);
	 *                      path: a file on the server of the address typed, of same or of the source
	 *                      (browsed), which makes the address.
	 * @return array{0: array, 1: array} The data and the variable values.
	 */
	public static function build( array $data, array $values, string $id, array $posted ): array {
		$sources   = array_values( (array) ( $data['sources'] ?? array() ) );
		$index     = array_search( $id, array_column( $sources, 'id' ), true );
		$old       = false === $index ? array() : $sources[ $index ];
		$vars      = (array) ( $data['vars'] ?? array() );
		$shared    = self::uses( array_filter( $sources, static fn( $s ) => $s['id'] !== $id ) );
		$p         = self::prefix( $id );
		$transport = in_array( $posted['transport'] ?? '', self::TRANSPORTS, true ) ? (string) $posted['transport'] : 'http';
		$typed     = trim( (string) ( $posted['url'] ?? '' ) );
		$name      = sanitize_text_field( (string) ( $posted['name'] ?? '' ) );
		$format    = in_array( $posted['format'] ?? '', Profile::FORMATS, true ) ? (string) ( $posted['format'] ?? '' ) : '';
		$record    = isset( $posted['record'] ) ? trim( sanitize_text_field( (string) $posted['record'] ) ) : ( $format === ( $old['format'] ?? null ) ? (string) ( $old['record'] ?? '' ) : '' );
		$value     = static fn( string $expr ): string => (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => (string) ( $values[ $m[1] ] ?? $vars[ $m[1] ]['default'] ?? '' ), $expr );
		$same      = null;

		if ( '' !== (string) ( $posted['same'] ?? '' ) ) {
			$same = self::find( $sources, sanitize_key( (string) $posted['same'] ) );

			if ( ! $same || $same['id'] === $id || $same['transport'] !== $transport ) {
				Admin::fail( __( 'Izvor čije pristupne podatke koristiš više ne postoji ili je druge vrste. Odaberi pristupne podatke ponovno.', 'connect-by-code' ), 400, 'same' );
			}
		}

		// A file chosen on the server: the address of the server typed, of same, or the source's own.
		if ( '' !== (string) ( $posted['path'] ?? '' ) ) {
			try {
				$typed = Browse::url( '' !== $typed ? $typed : $value( (string) ( $same['url'] ?? $old['url'] ?? '' ) ), (string) $posted['path'] );
			} catch ( \RuntimeException $e ) {
				Admin::fail( $e->getMessage(), 400, 'path' );
			}
		} elseif ( '' === $typed && $same && ! $old ) {
			$typed = $value( (string) $same['url'] );
		}

		// The variable a typed value goes to, and its definition when it is a new one.
		$slot = static function ( string $expr, string $var ) use ( &$vars, $shared, $data, $p, $name ): string {
			$own = preg_match( '/^\{([a-z0-9_-]+)\}$/', $expr, $m ) && ! in_array( $m[1], $shared, true ) ? $m[1] : $p . $var;

			for ( $n = 2; in_array( $own, $shared, true ); $n++ ) {
				$own = $p . $var . '_' . $n;
			}

			$template = (array) ( Wizard::templates()[ (string) ( $data['id'] ?? '' ) ]['vars'] ?? array() );

			if ( ! isset( $template[ $own ] ) ) {
				$vars[ $own ] = array_filter(
					array(
						'secret'   => 'user' !== $var,
						'type'     => 'cert' === $var ? 'certificate' : '',
						'optional' => in_array( $var, array( 'cert_pin', 'key_pass' ), true ),
						'label'    => self::label( $var, $p, $name ),
					)
				);
			}

			return $own;
		};

		if ( '' !== $typed || ! $old ) {
			$url  = esc_url_raw( $typed, Profile::SCHEMES[ $transport ] );
			$var  = $slot( (string) ( $old['url'] ?? '' ), 'url' );
			$expr = "{{$var}}";

			$values[ $var ] = $url;
		} else {
			$expr = (string) $old['url'];
			$url  = esc_url_raw( $value( $expr ), Profile::SCHEMES[ $transport ] );
		}

		if ( '' === $url ) {
			/* translators: %s: allowed address beginnings, e.g. ftp:// ili ftps:// */
			Admin::fail( sprintf( __( 'Upiši adresu izvora koja počinje s %s.', 'connect-by-code' ), implode( ' ili ', array_map( static fn( $x ) => $x . '://', Profile::SCHEMES[ $transport ] ) ) ), 400, 'url' );
		}

		// The rest of an edited source stays (limits, decimal…); a new one with another's access data takes its limits.
		$rest   = $old ? array_diff_key( $old, array_flip( array( 'id', 'name', 'role', 'transport', 'url', 'entry', 'format', 'record', 'auth', 'cert', 'host_key', 'fields' ) ) ) : array_intersect_key( (array) $same, array_flip( array( 'min_interval', 'timeout' ) ) );
		$source = array( 'id' => $id ) + ( '' !== $name ? array( 'name' => $name ) : array() ) + array(
			'role'      => (string) ( $old['role'] ?? ( $sources ? 'price_stock' : 'catalog' ) ),
			'transport' => $transport,
			'url'       => $expr,
			// A ZIP's file: as typed (a name of the archive, never a path here), else the old one.
			'entry'     => (string) preg_replace( '/[\x00-\x1F\x7F]/', '', trim( (string) ( $posted['entry'] ?? $old['entry'] ?? '' ) ) ),
			'format'    => $format,
			'record'    => $record,
		) + $rest;

		// No file of a ZIP and no path to the records (found when read) are no keys, so an unchanged source is the same JSON.
		$source = array_diff_key( $source, array_filter( array_intersect_key( $source, array( 'entry' => 1, 'record' => 1 ) ), static fn( $v ) => '' === $v ) );

		// CSV separator and encoding, the wait for data: as chosen, the default ('' or auto) is none.
		foreach ( array( 'delimiter' => Profile::DELIMITERS, 'encoding' => Profile::ENCODINGS ) as $key => $allowed ) {
			if ( isset( $posted[ $key ] ) ) {
				$chosen = (string) $posted[ $key ];

				if ( '' !== $chosen && ! in_array( $chosen, $allowed, true ) ) {
					Admin::fail( __( 'Odabrana postavka CSV-a nije ponuđena.', 'connect-by-code' ), 400, $key );
				}

				unset( $source[ $key ] );
				$source += '' === $chosen ? array() : array( $key => $chosen );
			}
		}

		if ( isset( $posted['timeout'] ) ) {
			$wait = trim( (string) $posted['timeout'] );

			if ( '' !== $wait && ( ! ctype_digit( $wait ) || (int) $wait < 5 || (int) $wait > 600 ) ) {
				Admin::fail( __( 'Vrijeme čekanja izvora je broj sekundi od 5 do 600.', 'connect-by-code' ), 400, 'timeout' );
			}

			unset( $source['timeout'] );
			$source += '' === $wait || 120 === (int) $wait ? array() : array( 'timeout' => (int) $wait );
		}

		// One product at a time (Per_Item): the parameters as typed (name={sku}&…), checked like a profile's; only over HTTP(S).
		if ( ! in_array( $transport, array( 'http', 'cert' ), true ) ) {
			unset( $source['per_item'] );
		} elseif ( isset( $posted['items'] ) ) {
			parse_str( trim( (string) $posted['items'] ), $query );
			unset( $source['per_item'] );

			if ( $query ) {
				$number = static function ( string $key, int $min, int $max, string $why ) use ( $posted ): ?int {
					$value = trim( (string) ( $posted[ $key ] ?? '' ) );

					if ( '' !== $value && ( ! ctype_digit( $value ) || (int) $value < $min || (int) $value > $max ) ) {
						Admin::fail( $why, 400, $key );
					}

					return '' === $value ? null : (int) $value;
				};
				$days   = $number( 'items_refresh', 1, 365, __( 'Osvježavanje podataka proizvoda je broj dana od 1 do 365.', 'connect-by-code' ) );
				$item   = array_filter(
					array(
						'query'   => $query,
						'file'    => trim( (string) ( $posted['items_file'] ?? '' ) ),
						'batch'   => $number( 'items_batch', 1, 5000, __( 'Broj proizvoda po ciklusu je od 1 do 5000.', 'connect-by-code' ) ),
						'pause'   => $number( 'items_pause', 0, 60, __( 'Razmak između poziva je od 0 do 60 sekundi.', 'connect-by-code' ) ),
						'refresh' => null === $days ? null : $days * DAY_IN_SECONDS,
						'except'  => $old['per_item']['except'] ?? null,
					),
					static fn( $v ) => null !== $v && '' !== $v
				);

				try {
					Per_Item::spec( $item );
				} catch ( \InvalidArgumentException $e ) {
					Admin::fail( $e->getMessage(), 400, 'items' );
				}

				$source['per_item'] = $item;
			}
		}

		$user   = $same ? '' : trim( (string) ( $posted['user'] ?? '' ) );
		$auth   = (array) ( $old['auth'] ?? array() );

		// Another source's access data: its variables.
		if ( $same ) {
			$source += array_filter( array( 'auth' => $same['auth'] ?? null, 'cert' => $same['cert'] ?? null ) );
		} elseif ( '' === $user && $auth && null === self::user( $old, $vars, $values ) ) {
			// A user the form could not show stays when the field is left empty.
			$user = $value( (string) $auth['user'] );
		}

		if ( 'http' === $transport && 'header' === (string) ( $posted['http_auth'] ?? '' ) && ! $same ) {
			$name = trim( (string) ( $posted['header_name'] ?? '' ) );
			$name = '' !== $name ? $name : (string) ( $auth['name'] ?? '' );

			if ( ! \ConnectByCode\Source\Http::allowed_header( $name ) ) {
				Admin::fail( __( 'Naziv zaglavlja nije dopušten. Transportna zaglavlja (Host, Content-Length, Range i slična) nisu dostupna.', 'connect-by-code' ), 400, 'header_name' );
			}

			$typed_header = (string) ( $posted['header_value'] ?? '' );
			$kept         = 'header' === ( $auth['type'] ?? '' ) ? (string) ( $auth['value'] ?? '' ) : '';

			if ( '' === $typed_header && '' === $kept ) {
				Admin::fail( __( 'Upiši vrijednost zaglavlja.', 'connect-by-code' ), 400, 'header_value' );
			}

			$var                    = $slot( $kept, 'header_value' );
			$values[ $var ]         = '' !== $typed_header ? $typed_header : $value( $kept );
			$source['auth']         = array(
				'type'  => 'header',
				'name'  => $name,
				'value' => '{' . $var . '}',
			);
			$user                   = '';
		}

		$key   = 'sftp' === $transport ? (string) base64_decode( (string) ( $posted['key'] ?? '' ), true ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$typed = (string) ( $posted['pass'] ?? '' );
		$keyed = 'key' === ( $auth['type'] ?? '' );
		$asked = $same ? '' : (string) ( $posted['sftp_auth'] ?? '' );

		// The sign-in the form asked for, checked as for a new source: a key needs a file unless one is stored.
		if ( 'sftp' === $transport && 'key' === $asked && '' === $key && ! $keyed ) {
			Admin::fail( __( 'Odaberi datoteku privatnog ključa.', 'connect-by-code' ), 400, 'key' );
		}

		// SFTP with a private key: a new key file, or the stored key while no password is typed (and a password is not asked for).
		if ( '' !== $user && 'sftp' === $transport && ( '' !== $key || ( $keyed && '' === $typed && 'pass' !== $asked ) ) ) {
			$phrase = (string) ( $posted['key_pass'] ?? '' );
			$text   = '' !== $key ? $key : $value( (string) $auth['key'] );
			$phrase = '' !== $phrase || '' !== $key ? $phrase : $value( (string) ( $auth['pass'] ?? '' ) );

			try {
				Sftp::key( $text, $phrase );
			} catch ( \InvalidArgumentException $e ) {
				Admin::fail( $e->getMessage(), 400, '' !== $key ? 'key' : 'key_pass' );
			}

			$auth = array(
				'type' => 'key',
				'user' => '{' . $slot( (string) ( $auth['user'] ?? '' ), 'user' ) . '}',
				'key'  => '{' . $slot( $keyed ? (string) $auth['key'] : '', 'key' ) . '}',
				'pass' => '{' . $slot( $keyed ? (string) ( $auth['pass'] ?? '' ) : '', 'key_pass' ) . '}',
			);

			$values[ trim( $auth['user'], '{}' ) ] = $user;
			$values[ trim( $auth['key'], '{}' ) ]  = $text;
			$values[ trim( $auth['pass'], '{}' ) ] = $phrase;
			$source['auth']                        = $auth;
		} elseif ( '' !== $user && 'cert' !== $transport ) {
			// The same user without a new password keeps the access data as they are.
			if ( ! $auth || $keyed || $user !== $value( (string) $auth['user'] ) || '' !== $typed ) {
				$pass = '' !== $typed ? $typed : ( $keyed ? '' : $value( (string) ( $auth['pass'] ?? '' ) ) );
				$auth = array(
					'type' => 'basic',
					'user' => '{' . $slot( (string) ( $auth['user'] ?? '' ), 'user' ) . '}',
					'pass' => '{' . $slot( $keyed ? '' : (string) ( $auth['pass'] ?? '' ), 'pass' ) . '}',
				);

				$values[ trim( $auth['user'], '{}' ) ] = $user;
				$values[ trim( $auth['pass'], '{}' ) ] = $pass;
			}

			$source['auth'] = $auth;
		}

		if ( 'cert' === $transport && ! $same ) {
			$cert = (string) ( $posted['cert'] ?? '' );
			$pin  = (string) ( $posted['cert_pin'] ?? '' );
			$was  = (array) ( $old['cert'] ?? array() );

			// No new file and no new PIN keep the certificate as it is, also one other sources share.
			if ( ! $was || '' !== $cert || '' !== $pin ) {
				$file = '' !== $cert ? $cert : $value( (string) ( $was['file'] ?? '' ) );
				$was  = array(
					'file' => '{' . $slot( (string) ( $was['file'] ?? '' ), 'cert' ) . '}',
					'pin'  => '{' . $slot( (string) ( $was['pin'] ?? '' ), 'cert_pin' ) . '}',
				);

				$values[ trim( $was['file'], '{}' ) ] = $file;
				$values[ trim( $was['pin'], '{}' ) ]  = $pin;
			}

			$source['cert'] = $was;
		}

		if ( 'sftp' === $transport ) {
			$print = trim( (string) ( $posted['host_key'] ?? '' ) );

			if ( '' !== $print ) {
				$source['host_key'] = Sftp::expected( $print );

				if ( '' === $source['host_key'] ) {
					Admin::fail( __( 'Otisak ključa poslužitelja nije ispravan: upiši ga kao SHA256: i 43 znaka (kako ga prikazuje ssh-keygen -lf).', 'connect-by-code' ), 400, 'host_key' );
				}
			} elseif ( '' !== (string) ( $old['host_key'] ?? '' ) && self::server( $value( (string) $old['url'] ) ) === self::server( $url ) ) {
				// Another server is never trusted by the fingerprint of the last one.
				$source['host_key'] = $old['host_key'];
			} elseif ( '' !== (string) ( $same['host_key'] ?? '' ) && self::server( $value( (string) $same['url'] ) ) === self::server( $url ) ) {
				$source['host_key'] = $same['host_key'];
			}
		}

		$source['fields'] = (array) ( $old['fields'] ?? array() );

		$sources[ false === $index ? count( $sources ) : $index ] = $source;

		// Variables the source used and no source uses now go.
		$gone   = array_diff( self::uses( array( $old ) ), self::uses( $sources ) );
		$vars   = array_diff_key( $vars, array_flip( $gone ) );
		$values = array_diff_key( $values, array_flip( $gone ) );

		return array( array_merge( $data, array( 'vars' => $vars, 'sources' => $sources ) ), $values );
	}

	/**
	 * What the source form shows when the source $id is edited, never a secret: name, label, transport,
	 * format, record path, user (when it is one variable that is not a secret), for FTP, FTPS and SFTP
	 * the server, port and connection, the sign-in, and the other
	 * sources that share its access data (an empty field keeps them shared).
	 */
	public static function form( array $data, array $values, string $id ): array {
		$source  = (array) self::find( $data['sources'], $id );
		$mine    = self::uses( array( $source ) );
		$vars    = (array) ( $data['vars'] ?? array() );
		$user    = self::user( $source, $vars, $values );
		$net     = in_array( $source['transport'] ?? '', array( 'ftp', 'sftp' ), true );
		$address = (array) wp_parse_url( (string) preg_replace_callback( '/\{([a-z0-9_-]+)\}/', static fn( $m ) => (string) ( $values[ $m[1] ] ?? $vars[ $m[1] ]['default'] ?? '' ), (string) ( $source['url'] ?? '' ) ) );

		return array(
			'name'      => (string) ( $source['name'] ?? '' ),
			'label'     => Progress::label( $source ),
			'transport' => (string) ( $source['transport'] ?? 'http' ),
			'format'    => (string) ( $source['format'] ?? '' ),
			'record'    => (string) ( $source['record'] ?? '' ),
			'entry'     => (string) ( $source['entry'] ?? '' ),
			'delimiter' => (string) ( $source['delimiter'] ?? '' ),
			'encoding'  => 'auto' === ( $source['encoding'] ?? '' ) ? '' : (string) ( $source['encoding'] ?? '' ),
			'timeout'   => isset( $source['timeout'] ) && 120 !== (int) $source['timeout'] ? (string) (int) $source['timeout'] : '',
			'items'         => empty( $source['per_item']['query'] ) ? '' : urldecode( http_build_query( (array) $source['per_item']['query'] ) ),
			'items_file'    => (string) ( $source['per_item']['file'] ?? '' ),
			'items_batch'   => isset( $source['per_item']['batch'] ) ? (string) (int) $source['per_item']['batch'] : '',
			'items_pause'   => isset( $source['per_item']['pause'] ) ? (string) (int) $source['per_item']['pause'] : '',
			'items_refresh' => isset( $source['per_item']['refresh'] ) ? (string) intdiv( (int) $source['per_item']['refresh'], DAY_IN_SECONDS ) : '',
			'user'      => (string) $user,
			'host_key'  => (string) ( $source['host_key'] ?? '' ),
			// The server and port (already shown in the sources' table), never the path or an account in the address.
			'host'      => $net ? (string) ( $address['host'] ?? '' ) : '',
			'port'      => $net && isset( $address['port'] ) ? (string) $address['port'] : '',
			'tls'       => 'ftps' === ( $address['scheme'] ?? '' ) ? 'ftps' : 'ftp',
			'http_auth' => 'header' === ( $source['auth']['type'] ?? '' ) ? 'header' : ( ! empty( $source['auth'] ) ? 'pass' : 'none' ),
			'header_name' => 'header' === ( $source['auth']['type'] ?? '' ) ? (string) ( $source['auth']['name'] ?? '' ) : '',
			'sftp_auth' => 'key' === ( $source['auth']['type'] ?? '' ) ? 'key' : 'pass',
			'shared'    => implode( ', ', array_map( array( Progress::class, 'label' ), array_filter( $data['sources'], static fn( $s ) => $s['id'] !== $id && array_intersect( $mine, self::uses( array( $s ) ) ) ) ) ),
		);
	}

	/** A source's user name when the form may show it (one variable, not a secret), else null. */
	private static function user( array $source, array $vars, array $values ): ?string {
		if ( ! preg_match( '/^\{([a-z0-9_-]+)\}$/', (string) ( $source['auth']['user'] ?? '' ), $m ) || ! empty( $vars[ $m[1] ]['secret'] ) ) {
			return null;
		}

		return (string) ( $values[ $m[1] ] ?? '' );
	}

	/** Label of a source's variable; one of another source than the first says whose it is. */
	private static function label( string $var, string $prefix, string $name ): string {
		$labels = array(
			'url'      => __( 'Adresa feeda', 'connect-by-code' ),
			'user'     => __( 'Korisničko ime', 'connect-by-code' ),
			'pass'     => __( 'Lozinka', 'connect-by-code' ),
			'cert'     => __( 'Klijentski certifikat (.p12 ili PEM datoteke)', 'connect-by-code' ),
			'cert_pin' => __( 'PIN certifikata ili zaporka ključa', 'connect-by-code' ),
			'key'          => __( 'Privatni SSH ključ', 'connect-by-code' ),
			'key_pass'     => __( 'Zaporka privatnog ključa', 'connect-by-code' ),
			'header_value' => __( 'Vrijednost HTTP zaglavlja', 'connect-by-code' ),
		);

		return $labels[ $var ] . ( '' !== $prefix && '' !== $name ? ' · ' . $name : '' );
	}

	/**
	 * Certificate values the browser sent (base64, files comma-separated) stored as a file's name; a
	 * value that already is one stays. Ends the request when a certificate is missing or unreadable.
	 */
	public static function certificates( array $data, array $values ): array {
		$raw = array();

		foreach ( (array) ( $data['vars'] ?? array() ) as $name => $var ) {
			if ( 'certificate' === ( $var['type'] ?? '' ) && ! Certs::is_name( (string) ( $values[ $name ] ?? '' ) ) ) {
				$raw[ $name ] = array_map( static fn( $b ) => (string) base64_decode( $b, true ), explode( ',', (string) ( $values[ $name ] ?? '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				unset( $values[ $name ] );
			}
		}

		try {
			$values = Certs::accept( $data, $values, $raw );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400, 'cert' );
		}

		foreach ( array_keys( $raw ) as $name ) {
			if ( ! Certs::is_name( (string) ( $values[ $name ] ?? '' ) ) ) {
				Admin::fail( __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ), 400, 'cert' );
			}
		}

		return $values;
	}

	/**
	 * The main source becomes $id; every other one is joined to it. A source in require_sources
	 * that was the main one is replaced by the new one.
	 *
	 * @throws \InvalidArgumentException When there is no such other source.
	 */
	public static function main( array $data, string $id ): array {
		$old = Profile::main( $data['sources'] );

		if ( $id === $old || ! self::find( $data['sources'], $id ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Taj izvor ne postoji ili je već glavni.', 'connect-by-code' ) );
		}

		foreach ( $data['sources'] as &$source ) {
			$source['role'] = $source['id'] === $id ? 'catalog' : 'price_stock';

			// The main source decides the products: it is linked to none.
			if ( $source['id'] === $id ) {
				unset( $source['link'] );
			}
		}
		unset( $source );

		usort( $data['sources'], static fn( $a, $b ) => ( 'catalog' !== $a['role'] ) <=> ( 'catalog' !== $b['role'] ) );

		if ( isset( $data['require_sources'] ) ) {
			$data['require_sources'] = array_values( array_unique( array_map( static fn( $r ) => $r === $old ? $id : $r, (array) $data['require_sources'] ) ) );
		}

		return $data;
	}

	/**
	 * The data without the source $id, its variables (those no other source uses) and its place in
	 * require_sources. Never the main source; with $check, never one whose removal leaves a
	 * required field (name, cost, stock) that no other source fills.
	 *
	 * @throws \InvalidArgumentException When it may not be removed.
	 */
	public static function remove( array $data, string $id, bool $check = true ): array {
		$source = self::find( $data['sources'], $id );

		if ( ! $source ) {
			throw new \InvalidArgumentException( esc_html__( 'Taj izvor ne postoji.', 'connect-by-code' ) );
		}

		if ( $id === Profile::main( $data['sources'] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Glavni izvor se ne može ukloniti: on određuje proizvode. Najprije postavi drugi izvor kao glavni.', 'connect-by-code' ) );
		}

		$using = Profile::dependents( $data['sources'], $id );

		if ( $using ) {
			$names = array_map( static fn( $s ) => Progress::label( $s ), array_filter( $data['sources'], static fn( $s ) => in_array( $s['id'], $using, true ) ) );

			/* translators: %s: source names, comma-separated */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'Ovaj izvor koriste povezani izvori: %s. Najprije njih poveži s drugim izvorom ili ih ukloni.', 'connect-by-code' ), implode( ', ', $names ) ) ) );
		}

		$rest    = array_values( array_filter( $data['sources'], static fn( $s ) => $s['id'] !== $id ) );
		$filled  = self::filled( $rest );
		$missing = $check ? array_diff( array_intersect( Field_Map::required(), self::filled( array( $source ) ) ), $filled ) : array();

		if ( $missing ) {
			/* translators: %s: fields, comma-separated */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'Bez ovog izvora nijedan izvor ne daje: %s. Najprije to mapiraj u drugom izvoru.', 'connect-by-code' ), implode( ', ', array_map( static fn( $f ) => Profile::targets()[ $f ]['label'], $missing ) ) ) ) );
		}

		$drop = array_diff( self::uses( array( $source ) ), self::uses( $rest ) );

		$data['sources'] = $rest;
		$data['vars']    = array_diff_key( (array) ( $data['vars'] ?? array() ), array_flip( $drop ) );

		if ( isset( $data['require_sources'] ) ) {
			$data['require_sources'] = array_values( array_diff( (array) $data['require_sources'], array( $id ) ) );
		}

		return $data;
	}

	/** @return string[] Fields the sources fill (in_stock counts as stock). */
	private static function filled( array $sources ): array {
		$out = array();

		foreach ( $sources as $source ) {
			$out = array_merge( $out, array_keys( (array) $source['fields'] ), isset( $source['fields']['in_stock'] ) ? array( 'stock' ) : array() );
		}

		return array_values( array_unique( $out ) );
	}

	/** @return string[] Variables the sources use. */
	private static function uses( array $sources ): array {
		preg_match_all( '/\{([a-z0-9_-]+)\}/', (string) wp_json_encode( array_map( static fn( $s ) => array( $s['url'] ?? '', $s['auth'] ?? array(), $s['cert'] ?? array() ), $sources ) ), $used );

		return array_values( array_unique( $used[1] ) );
	}

	/** What a confirmation of the removal says: the fields of this source's mapping that go with it. */
	public static function mapped_text( array $source ): string {
		$names = array_map( static fn( $f ) => Profile::targets()[ $f ]['label'] ?? $f, array_diff( array_keys( (array) $source['fields'] ), array( 'sku' ) ) );

		return ( $names
			/* translators: %s: fields, comma-separated */
			? sprintf( __( 'Uklanja se i mapiranje ovog izvora: %s.', 'connect-by-code' ), implode( ', ', $names ) ) . ' '
			: '' ) . __( 'Proizvodi ostaju; polja koja je davao samo ovaj izvor zadržavaju zadnju vrijednost. Sljedeći ciklus ponovno čita sve izvore.', 'connect-by-code' );
	}

	/**
	 * A new source of each file on the server of the source $first, with its access data (same) and
	 * a name from the file; the format is found when it is read.
	 *
	 * @return array{0: array, 1: array, 2: string[]} The data, the variable values and the new ids.
	 */
	public static function add_files( array $data, array $values, string $first, array $paths ): array {
		$ids       = array();
		$transport = (string) self::find( $data['sources'], $first )['transport'];

		foreach ( $paths as $path ) {
			$id                = self::new_id( array_column( $data['sources'], 'id' ) );
			[ $data, $values ] = self::build( $data, $values, $id, array( 'transport' => $transport, 'same' => $first, 'path' => $path, 'name' => Browse::name( $path ) ) );
			$ids[]             = $id;
		}

		return array( $data, $values, $ids );
	}

	/** A source id none of $ids is. */
	public static function new_id( array $ids ): string {
		do {
			$id = 'src_' . strtolower( wp_generate_password( 6, false ) );
		} while ( in_array( $id, $ids, true ) );

		return $id;
	}

	/**
	 * @param array|null $posted The paths sent with another source (Wizard::more()); null: the request's.
	 * @return string[] The files chosen on the server (paths), each once; at most Browse::MAX_ENTRIES.
	 */
	public static function paths( ?array $posted = null ): array {
		$posted = $posted ?? ( isset( $_POST['paths'] ) && is_array( $_POST['paths'] ) ? wp_unslash( $_POST['paths'] ) : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in ajax_guard(); a path, cleaned by Browse::path().
		$out    = array();

		foreach ( array_slice( array_filter( $posted, 'is_string' ), 0, Browse::MAX_ENTRIES ) as $path ) {
			try {
				$out[] = Browse::path( $path );
			} catch ( \RuntimeException $e ) {
				Admin::fail( $e->getMessage(), 400 );
			}
		}

		return array_values( array_unique( array_diff( $out, array( '/' ) ) ) );
	}

	private static function find( array $sources, string $id ): ?array {
		foreach ( $sources as $source ) {
			if ( $source['id'] === $id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * AJAX: a new source (no id) or a source of the form changed. Only it is fetched again; on the
	 * supplier page it waits in the sample until it is saved (commit). With files chosen on the
	 * server (paths): the source reads the first, and a new one is added for each other file, with
	 * the same access data and a name from the file (an edited source takes one file only).
	 */
	public static function put(): void {
		[ $token, $draft, $supplier ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$posted = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), wp_unslash( $_POST['values'] ) ) : array();
		$local  = self::local( sanitize_key( wp_unslash( $_POST['data'] ?? '' ) ) );
		// phpcs:enable

		$data   = $draft ? $draft['profile'] : Profiles::all()[ $supplier ];
		$values = $draft ? array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) : Profiles::values( $supplier );
		$ids    = array_column( $data['sources'], 'id' );
		$paths  = self::paths();
		$new    = '' === $id;

		if ( $new ) {
			$id = self::new_id( $ids );
		} elseif ( ! in_array( $id, $ids, true ) ) {
			Admin::fail( __( 'Taj izvor ne postoji.', 'connect-by-code' ), 400 );
		} elseif ( count( $paths ) > 1 ) {
			Admin::fail( __( 'Uređeni izvor čita jednu datoteku: odaberi samo jednu.', 'connect-by-code' ), 400 );
		}

		// Files chosen on the server: the first is this source, each other one a new source with its access data.
		if ( $paths ) {
			$posted = array( 'path' => $paths[0] ) + ( $new && ( count( $paths ) > 1 || '' === (string) ( $posted['name'] ?? '' ) ) ? array( 'name' => Browse::name( $paths[0] ) ) : array() ) + $posted;
		}

		$before                  = $draft && ! $new ? Probe::profile( $draft ) : null;
		[ $data, $values ]       = self::build( $data, $values, $id, $posted );
		[ $data, $values, $more ] = self::add_files( $data, $values, $id, array_slice( $paths, 1 ) );
		$values                  = self::certificates( $data, $values );

		try {
			$after = Probe::profile( array( 'profile' => $data, 'values' => array_map( array( Crypto::class, 'encrypt' ), $values ) ) );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		// The same address and access of a ZIP download: its other file is read from the archive the draft has.
		$same = $before && isset( $draft['archives'][ $id ] ) && Recent::key( self::find( $before->sources, $id ), $before ) === Recent::key( self::find( $after->sources, $id ), $after );

		// A new source takes the detected mapping; an edited one keeps its own (a template's too).
		$built = array_merge( $new ? array( $id ) : array(), $more );

		if ( ! $draft ) {
			wp_send_json_success( array( 'token' => Supplier_Page::new_sample( $supplier, $data, $values, array( 'built' => $built, 'pending' => array_merge( array( $id ), $more ), 'local' => array_filter( array( $id => $local ) ) ) ), 'id' => $id ) );
		}

		unset( $draft['local'][ $id ] );

		if ( '' !== $local ) {
			$draft['local'][ $id ] = $local;
			$same                  = false;
		}

		$draft['profile'] = $data;
		$draft['values']  = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );
		$draft['built']   = array_values( array_unique( array_merge( (array) ( $draft['built'] ?? array() ), $built ) ) );

		if ( '' !== $supplier ) {
			$draft['pending'] = array_values( array_unique( array_merge( (array) ( $draft['pending'] ?? array() ), array( $id ), $more ) ) );
		}

		if ( $same ) {
			Probe::rechoose( $draft, $id );
		} else {
			Probe::drop_sample( $draft, $id );
		}

		foreach ( $more as $one ) {
			Probe::drop_sample( $draft, $one );
		}

		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token, 'id' => $id ) );
	}

	/**
	 * AJAX: the file of its ZIP download a source reads, chosen from the archive's list (the probe
	 * found several, or not the one chosen before). Read from the archive the draft has: no new download.
	 */
	public static function entry(): void {
		[ $token, $draft, $supplier ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id    = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$entry = (string) wp_unslash( $_POST['entry'] ?? '' );
		// phpcs:enable

		if ( ! $draft || ! in_array( $entry, (array) ( $draft['entries'][ $id ] ?? array() ), true ) || ( '' !== $supplier && ! in_array( $id, (array) ( $draft['pending'] ?? array() ), true ) ) ) {
			Admin::fail( __( 'Odaberi jednu od datoteka iz arhive. Ako je popis zastario, ponovno testiraj izvor.', 'connect-by-code' ), 400 );
		}

		foreach ( $draft['profile']['sources'] as &$source ) {
			if ( $source['id'] === $id ) {
				$source['entry'] = $entry;
			}
		}
		unset( $source );

		Probe::rechoose( $draft, $id );
		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token ) );
	}

	/**
	 * AJAX: one folder of an FTP, FTPS or SFTP server (Browse), read-only, with the access data of
	 * the form as they would be saved (build(): typed, of another source (same), or the edited
	 * source's own when left empty). Nothing is saved or fetched; the answer has names, sizes and
	 * times, never an address or access data. An SFTP server whose key is not confirmed answers with
	 * its fingerprint (host_key), for the form to confirm and ask again.
	 */
	public static function browse(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$alone = '' === sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ) && '' === sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) );

		if ( $alone ) {
			Admin::ajax_guard();
			$draft    = null;
			$supplier = '';
		} else {
			[ , $draft, $supplier ] = self::draft( false, true );
		}

		$id      = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$posted  = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), wp_unslash( $_POST['values'] ) ) : array();
		$dir     = (string) wp_unslash( $_POST['dir'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a path, cleaned by Browse::path().
		$refresh = ! empty( $_POST['refresh'] );
		// phpcs:enable

		$data   = $draft ? $draft['profile'] : ( '' !== $supplier ? Profiles::all()[ $supplier ] : array( 'id' => 'browse', 'vars' => array(), 'sources' => array() ) );
		$values = $draft ? array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) : ( '' !== $supplier ? Profiles::values( $supplier ) : array() );
		$id     = in_array( $id, array_column( $data['sources'], 'id' ), true ) ? $id : self::new_id( array_column( $data['sources'], 'id' ) );

		if ( ! in_array( $posted['transport'] ?? '', array( 'ftp', 'sftp' ), true ) ) {
			Admin::fail( __( 'Pregled mapa postoji samo za FTP, FTPS i SFTP.', 'connect-by-code' ), 400 );
		}

		[ $data, $values ] = self::build( $data, $values, $id, array_diff_key( $posted, array( 'path' => 1 ) ) );

		try {
			$profile = Probe::profile( array( 'profile' => $data, 'values' => array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) ) ) );

			wp_send_json_success( Browse::dir( (array) self::find( $profile->sources, $id ), $profile, $dir, $refresh ) );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * AJAX: the user confirms the fingerprint an SFTP server offered on the source's test (it waits
	 * in the draft); the source keeps it and is tested again, now signing in. Only what the server
	 * offered can be confirmed: another fingerprint is typed in the source form.
	 */
	public static function trust(): void {
		[ $token, $draft, $supplier ] = self::draft();

		$id    = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$print = (string) ( $draft['host_keys'][ $id ] ?? '' );

		if ( '' === $print || ( '' !== $supplier && ! in_array( $id, (array) ( $draft['pending'] ?? array() ), true ) ) ) {
			Admin::fail( __( 'Nema ključa poslužitelja za potvrdu. Ponovno testiraj izvor.', 'connect-by-code' ), 400 );
		}

		// The same server (host and port) is the same key: every SFTP source of it that has none takes it,
		// those of an optional group that is off too (Profile::settle()), so one confirmation does for a shared login.
		$profile = Probe::profile( $draft );
		$server  = '';
		$same    = array( $id );

		foreach ( $draft['profile']['sources'] as $source ) {
			$server = $source['id'] === $id ? self::server( $profile->expand( (string) $source['url'] ) ) : $server;
		}

		// On the supplier page only the sources being added (pending): a saved one keeps what it has.
		$open = static fn( array $source ): bool => '' === $supplier || in_array( $source['id'], (array) ( $draft['pending'] ?? array() ), true );
		$take = static function ( array &$source ) use ( $id, $print, $profile, $server, $open, &$same ): void {
			if ( $source['id'] === $id || ( $open( $source ) && 'sftp' === ( $source['transport'] ?? '' ) && '' === (string) ( $source['host_key'] ?? '' ) && self::server( $profile->expand( (string) $source['url'] ) ) === $server ) ) {
				$source['host_key'] = $print;
				$same[]             = $source['id'];
			}
		};

		array_walk( $draft['profile']['sources'], $take );

		foreach ( (array) ( $draft['profile']['groups'] ?? array() ) as $name => $group ) {
			if ( isset( $group['sources'] ) ) {
				array_walk( $draft['profile']['groups'][ $name ]['sources'], $take );
			}
		}

		Log::info( $supplier, 'settings', __( 'Ključ SFTP poslužitelja potvrđen je u sučelju.', 'connect-by-code' ), array( 'source' => implode( ', ', array_unique( $same ) ), 'host_key' => $print ) );

		// Read again: the source confirmed, and the others of its server that were refused on the key.
		foreach ( array_unique( $same ) as $other ) {
			if ( $other === $id || isset( $draft['host_keys'][ $other ] ) || isset( $draft['errors'][ $other ] ) ) {
				Probe::drop_sample( $draft, $other );
			}
		}
		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token ) );
	}

	/** An SFTP address's server: host and port (a fingerprint is the server's, whatever the file). */
	public static function server( string $address ): string {
		return strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) . ':' . (int) ( wp_parse_url( $address, PHP_URL_PORT ) ?: 22 );
	}

	/** AJAX (wizard): a source's name; nothing is fetched. */
	public static function name(): void {
		[ $token, $draft ] = self::draft( true );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id   = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		// phpcs:enable

		foreach ( $draft['profile']['sources'] as &$source ) {
			if ( $source['id'] === $id ) {
				unset( $source['name'] );
				$source = array_slice( $source, 0, 1 ) + ( '' !== $name ? array( 'name' => $name ) : array() ) + $source;
				$p      = self::prefix( $id );
				$tpl    = (array) ( Wizard::templates()[ (string) $draft['profile']['id'] ]['vars'] ?? array() );

				// Labels of the source's own variables say its name; a template's stay.
				foreach ( self::VARS as $var ) {
					if ( isset( $draft['profile']['vars'][ $p . $var ] ) && ! isset( $tpl[ $p . $var ] ) && in_array( $p . $var, self::uses( array( $source ) ), true ) ) {
						$draft['profile']['vars'][ $p . $var ]['label'] = self::label( $var, $p, $name );
					}
				}
			}
		}
		unset( $source );

		Probe::store( $token, $draft );

		wp_send_json_success( array( 'sources' => self::list_html( $draft ) ) );
	}

	/** AJAX (wizard): another main source; the samples are read again, nothing is fetched. */
	public static function main_source(): void {
		[ $token, $draft ] = self::draft( true );

		try {
			$draft['profile'] = self::main( $draft['profile'], sanitize_key( wp_unslash( $_POST['id'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token ) );
	}

	/**
	 * AJAX: removes a source from the draft (wizard), or drops a change not saved yet (supplier page:
	 * a new source goes, a changed one is fetched again as it is saved).
	 */
	public static function drop(): void {
		[ $token, $draft, $supplier ] = self::draft();

		$id = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		if ( ! $draft || ( '' !== $supplier && ! in_array( $id, (array) ( $draft['pending'] ?? array() ), true ) ) ) {
			Admin::fail( __( 'Taj izvor ne postoji.', 'connect-by-code' ), 400 );
		}

		$values = array_map( array( Crypto::class, 'decrypt' ), $draft['values'] );

		if ( '' !== $supplier && isset( array_flip( array_column( Profiles::all()[ $supplier ]['sources'], 'id' ) )[ $id ] ) ) {
			$draft['pending'] = array_values( array_diff( $draft['pending'], array( $id ) ) );
			$draft            = self::rebase( $draft, $supplier );
		} else {
			try {
				$draft['profile'] = self::remove( $draft['profile'], $id, false );
			} catch ( \InvalidArgumentException $e ) {
				Admin::fail( $e->getMessage(), 400 );
			}

			array_map( array( Certs::class, 'delete' ), array_diff_key( $values, $draft['profile']['vars'] ) );
			$draft['values']  = array_intersect_key( $draft['values'], $draft['profile']['vars'] );
			$draft['pending'] = array_values( array_diff( (array) ( $draft['pending'] ?? array() ), array( $id ) ) );
		}

		$draft['built'] = array_values( array_diff( (array) ( $draft['built'] ?? array() ), array( $id ) ) );

		Probe::drop_sample( $draft, $id );
		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token ) );
	}

	/**
	 * "Podaci za analizu" of the source form: '' (a download), kept (the kept copy of the source's
	 * address and access, Recent, whatever the wait: no call) or an uploaded file, moved to a private
	 * temp file the draft deletes with its others (Probe::download(): an operator's file, not a fetch).
	 *
	 * @return string '', kept, or the uploaded file's path.
	 */
	private static function local( string $data ): string {
		if ( 'kept' === $data || 'file' !== $data ) {
			return 'kept' === $data ? 'kept' : '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in ajax_guard(); a file, moved as it is.
		$file = $_FILES['data_file'] ?? null;

		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			/* translators: %s: largest upload, e.g. 64 MB */
			Admin::fail( sprintf( __( 'Datoteka za analizu nije učitana (najviše %s).', 'connect-by-code' ), size_format( wp_max_upload_size() ) ), 400, 'data_file' );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$into = wp_tempnam( 'cbc-feed' );

		if ( ! move_uploaded_file( (string) $file['tmp_name'], $into ) ) {
			Admin::fail( __( 'Datoteka za analizu ne može se spremiti u privremenu mapu.', 'connect-by-code' ), 400, 'data_file' );
		}

		return $into;
	}

	/**
	 * AJAX (supplier page): saves a tested source of the sample to the supplier. Another than the
	 * main source is joined by the key the probe found, or the one picked (key); a changed source
	 * keeps its mapping. Nothing else of the supplier changes; the next cycle reads every source again.
	 */
	public static function commit(): void {
		[ $token, $draft, $supplier ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$key    = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
		$posted = json_decode( (string) wp_unslash( $_POST['link'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, checked in Field_Map::link().
		$posted = is_array( $posted ) ? $posted : array();
		$parent = sanitize_key( (string) ( $posted['source'] ?? '' ) );
		// phpcs:enable

		$found = $draft['probe']['sources'][ $id ] ?? null;

		if ( '' === $supplier || ! $draft || ! in_array( $id, (array) ( $draft['pending'] ?? array() ), true ) || 'done' !== $draft['probe']['status'] || ! $found ) {
			Admin::fail( __( 'Izvor najprije treba uspješno testirati.', 'connect-by-code' ), 400 );
		}

		if ( Lock::until( $supplier ) ) {
			Admin::fail( __( 'Uvoz ovog dobavljača je u tijeku. Izvore promijeni kad završi.', 'connect-by-code' ), 409 );
		}

		$data   = Profiles::all()[ $supplier ];
		$stored = Profiles::values( $supplier );
		$source = (array) self::find( $draft['profile']['sources'], $id );
		$was    = self::find( $data['sources'], $id );
		$fields = (array) ( $was['fields'] ?? array() );
		$main   = Profile::main( $data['sources'] );

		// An edited source whose key is still in its sample keeps it (Probe::join() did not look again).
		if ( $id !== $main && ( '' !== $key || '' !== $parent || isset( $found['join_check'] ) || ! isset( $fields['sku'] ) ) ) {
			$path = Profile::PATH === $key ? $key : ( '' !== $key ? ( $found['fields'][ (int) $key ]['path'] ?? null ) : ( 'ok' === ( $found['join_check']['status'] ?? '' ) && '' === $parent ? $found['join_check']['path'] : null ) );

			if ( ! is_string( $path ) ) {
				Admin::fail( __( 'Odaberi ključ ovog izvora po kojem se spaja.', 'connect-by-code' ), 400 );
			}

			$fields = array( 'sku' => $path ) + $fields;
		}

		unset( $source['link'], $source['tree'] );

		// Linked to another source (partials/source-link.php): a saved one of the supplier, by one of
		// its keys (or several in order, for a tree's full path); a tree with its keys.
		if ( $id !== $main && '' !== $parent ) {
			$other = self::find( $data['sources'], $parent );

			if ( ! $other || $parent === $id ) {
				/* translators: %s: source name */
				Admin::fail( sprintf( __( 'Povezani izvor %s još nije spremljen. Najprije spremi njega, zatim ovaj izvor.', 'connect-by-code' ), Progress::label( (array) self::find( $draft['profile']['sources'], $parent ) ) ), 400 );
			}

			try {
				$link = Field_Map::link( array( 'key' => $fields['sku'] ?? '' ) + $posted, array_column( (array) $found['fields'], 'path' ), array( $parent => array_column( (array) ( $draft['probe']['sources'][ $parent ]['fields'] ?? array() ), 'path' ) ), Progress::label( $source ) );
			} catch ( \InvalidArgumentException $e ) {
				Admin::fail( $e->getMessage(), 400 );
			}

			if ( null === $link ) {
				Admin::fail( __( 'Odaberi ključ povezanog izvora.', 'connect-by-code' ), 400 );
			}

			$source = array_merge( $source, array_filter( array( 'link' => $link['link'], 'tree' => $link['tree'] ) ) );
		}

		$source = array_merge( $source, array( 'role' => $was['role'] ?? 'price_stock', 'format' => (string) $found['format'], 'record' => (string) $found['record'], 'fields' => $fields ) );
		$index  = array_search( $id, array_column( $data['sources'], 'id' ), true );
		$refs   = array_flip( self::uses( array( $source ) ) );
		$values = array_intersect_key( array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ), $refs );

		$data['sources'][ false === $index ? count( $data['sources'] ) : $index ] = $source;

		// The variables it uses come with it; those it used and no source uses any more go.
		$data['vars'] = array_merge( array_diff_key( (array) ( $data['vars'] ?? array() ), array_flip( array_diff( self::uses( array( (array) $was ) ), self::uses( $data['sources'] ) ) ) ), array_intersect_key( (array) ( $draft['profile']['vars'] ?? array() ), $refs ) );

		// The main source decides which products there are; another one alone never creates one.
		if ( count( $data['sources'] ) > 1 && empty( $data['require_sources'] ) ) {
			$data['require_sources'] = array( $main );
		}

		try {
			Profiles::save( $data, $values );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		Cycle::refresh( $supplier );

		// A certificate no variable holds any more is deleted.
		foreach ( array_diff( $stored, Profiles::values( $supplier ) ) as $old ) {
			if ( Certs::is_name( $old ) ) {
				Certs::delete( $old );
			}
		}

		Supplier_Page::rewrite( $supplier );
		Log::info( $supplier, 'settings', $was ? __( 'Izvor je promijenjen u sučelju.', 'connect-by-code' ) : __( 'Izvor je dodan u sučelju.', 'connect-by-code' ), array( 'source' => $id ) );

		$draft['pending'] = array_values( array_diff( $draft['pending'], array( $id ) ) );
		$draft['built']   = array_values( array_diff( (array) ( $draft['built'] ?? array() ), array( $id ) ) );
		Probe::store( $token, self::rebase( $draft, $supplier ) );

		wp_send_json_success( array( 'redirect' => Supplier_Page::url( $supplier, 'connection', array( 'cbc_saved' => 'rewrite' ) ) ) );
	}

	/**
	 * The draft an action works on: the wizard's (token), or the supplier's sample (supplier) with
	 * the saved profile under its changes not saved yet; never while its probe runs.
	 *
	 * @param bool $wizard Only the wizard's.
	 * @param bool $read   Only read (browse()): also while its probe runs.
	 * @return array{0: string, 1: ?array, 2: string} Token, draft (null: the supplier has no sample yet), supplier id.
	 */
	private static function draft( bool $wizard = false, bool $read = false ): array {
		Admin::ajax_guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$token    = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
		$supplier = $wizard ? '' : sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) );
		// phpcs:enable

		if ( '' !== $supplier ) {
			if ( ! isset( Profiles::all()[ $supplier ] ) ) {
				Admin::fail( __( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), 400 );
			}

			[ $token, $draft ] = Supplier_Page::sample_draft( $supplier );
			$draft             = $draft ? self::rebase( $draft, $supplier ) : null;
		} else {
			$draft = Probe::load( $token );

			if ( null === $draft || isset( $draft['supplier'] ) ) {
				Admin::fail( __( 'Čarobnjak je istekao. Počni ponovo.', 'connect-by-code' ), 410 );
			}
		}

		if ( ! $read && $draft && in_array( $draft['probe']['status'], array( 'queued', 'running' ), true ) ) {
			Admin::fail( __( 'Test izvora još traje. Pričekaj da završi.', 'connect-by-code' ), 409 );
		}

		return array( $token, $draft, $supplier );
	}

	/**
	 * A supplier's sample on its saved profile, with the sources not saved yet (pending) over it;
	 * samples of sources it no longer has go.
	 */
	public static function rebase( array $draft, string $supplier ): array {
		$data   = Profiles::all()[ $supplier ];
		$values = Profiles::values( $supplier );
		$mine   = array_map( array( Crypto::class, 'decrypt' ), $draft['values'] );

		foreach ( (array) ( $draft['pending'] ?? array() ) as $id ) {
			$source = self::find( $draft['profile']['sources'], $id );

			if ( $source ) {
				$refs  = array_flip( self::uses( array( $source ) ) );
				$index = array_search( $id, array_column( $data['sources'], 'id' ), true );

				$data['sources'][ false === $index ? count( $data['sources'] ) : $index ] = $source;

				$data['vars'] = array_merge( (array) ( $data['vars'] ?? array() ), array_intersect_key( (array) ( $draft['profile']['vars'] ?? array() ), $refs ) );
				$values       = array_merge( $values, array_intersect_key( $mine, $refs ) );
			}
		}

		foreach ( array_diff( array_keys( $draft['probe']['sources'] + $draft['files'] + (array) ( $draft['archives'] ?? array() ) ), array_column( $data['sources'], 'id' ) ) as $gone ) {
			Probe::drop_sample( $draft, (string) $gone );
		}

		$draft['profile'] = $data;
		$draft['values']  = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );

		return $draft;
	}

	/**
	 * What the source list says of how a source is joined: its link and the probe's count of it, or
	 * the main sku's check (with the link the values suggest when the main sku does not join it).
	 */
	private static function link_note( array $source, array $scan, ?array $check ): string {
		if ( ! empty( $source['link'] ) ) {
			$spec = $source['fields']['sku'] ?? null;
			$key  = is_string( $spec ) ? $spec : (string) ( $spec['path'] ?? '' );

			foreach ( (array) ( $scan['link_pairs'] ?? array() ) as $pair ) {
				if ( $pair['key'] === $key && $pair['source'] === $source['link']['source'] && $pair['to'] === $source['link']['to'] ) {
					return $pair['text'];
				}
			}

			return Field_Map::link_text( $source ) . '. ' . ( ! empty( $source['tree'] ) || is_array( $source['link']['to'] ) ? __( 'Putanje i podudaranje pokazuje „Pregledaj vezu”.', 'connect-by-code' ) : __( 'Podudaranje se provjerava nakon analize.', 'connect-by-code' ) );
		}

		return trim( ( $check ? Probe::join_text( $check ) : '' ) . ( $check && 'ok' !== $check['status'] && isset( $scan['link_check'] ) ? ' ' . $scan['link_check']['text'] : '' ) );
	}

	/**
	 * The source list (partials/source-list.php): every source of the wizard's draft; on the
	 * supplier page the sources of its sample not saved yet.
	 */
	public static function list_html( array $draft ): string {
		$cbc_source_rows  = self::rows( $draft );
		$cbc_source_saved = isset( $draft['supplier'] );
		$cbc_source_state = (string) $draft['probe']['status'];

		ob_start();
		include CBC_PATH . 'templates/partials/source-list.php';

		return (string) ob_get_clean();
	}

	/**
	 * @return array[] Per source: id, name, label, main, transport, format, records, tested,
	 *                 error, host_key (an SFTP fingerprint to confirm), zip, entries and entry
	 *                 (a ZIP download's data files and the one read), join (Probe::join() check, or
	 *                 null: the main one or a template's own key),
	 *                 note, keys (index => name, for picking a join key), form (form()).
	 */
	private static function rows( array $draft ): array {
		$sources = (array) $draft['profile']['sources'];
		$main    = Profile::main( $sources );
		$pending = isset( $draft['supplier'] ) ? (array) ( $draft['pending'] ?? array() ) : null;
		$values  = array_map( array( Crypto::class, 'decrypt' ), (array) $draft['values'] );
		$out     = array();

		usort( $sources, static fn( $a, $b ) => ( $a['id'] !== $main ) <=> ( $b['id'] !== $main ) );

		foreach ( $sources as $source ) {
			$id = (string) $source['id'];

			if ( null !== $pending && ! in_array( $id, $pending, true ) ) {
				continue;
			}

			$scan  = (array) ( $draft['probe']['sources'][ $id ] ?? array() );
			$check = $id === $main || ! empty( $source['link'] ) ? null : ( $scan['join_check'] ?? null );
			$plain = array_filter( (array) ( $scan['fields'] ?? array() ), static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) );
			$spec  = $source['fields']['sku'] ?? null;
			$own   = is_string( $spec ) ? $spec : ( is_array( $spec ) && is_string( $spec['path'] ?? null ) ? $spec['path'] : ( 'ok' === ( $check['status'] ?? '' ) ? (string) $check['path'] : '' ) );
			$key   = array_search( $own, array_map( static fn( $f ) => $f['path'], $plain ), true );
			$names = static fn( array $fields ) => array_map( static fn( $f ) => array( 'name' => (string) preg_replace( '#(^|/)@#', '$1', $f['path'] ), 'path' => $f['path'] ), array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) ) );
			$others = array();

			foreach ( $sources as $other ) {
				if ( $other['id'] !== $id ) {
					$others[ (string) $other['id'] ] = array(
						'label' => Progress::label( $other ),
						'keys'  => $names( (array) ( $draft['probe']['sources'][ $other['id'] ]['fields'] ?? array() ) ),
					);
				}
			}
			$out[] = array(
				'id'        => $id,
				'name'      => (string) ( $source['name'] ?? '' ),
				'label'     => Progress::label( $source ),
				'main'      => $id === $main,
				'transport' => (string) $source['transport'],
				'format'    => strtoupper( (string) ( $scan['format'] ?? $source['format'] ?? '' ) ),
				'records'   => (int) ( $scan['records'] ?? 0 ),
				// A limited source answered from its last download (seconds since, seconds until a new call).
				'age'       => (int) ( $scan['age'] ?? 0 ),
				'wait'      => (int) ( $scan['wait'] ?? 0 ),
				// Local data the user chose for the test (kept, file): read without a call, no fetch.
				'local'     => (string) ( $scan['local'] ?? '' ),
				'interval'  => (int) ( $source['min_interval'] ?? 0 ),
				'tested'    => isset( $scan['records'] ),
				'error'     => (string) ( $draft['errors'][ $id ] ?? '' ),
				// An SFTP server's fingerprint waiting for the user's confirmation (trust()).
				'host_key'  => (string) ( $draft['host_keys'][ $id ] ?? '' ),
				// A ZIP download: the archive's data files when it has several (entry()), the one read.
				'zip'       => isset( $draft['archives'][ $id ] ),
				'entries'   => (array) ( $draft['entries'][ $id ] ?? array() ),
				'entry'     => (string) ( $source['entry'] ?? '' ),
				'join'      => $check ?? ( $id !== $main && isset( $scan['records'] ) ? array( 'status' => empty( $source['link'] ) ? 'none' : 'linked' ) : null ),
				'note'      => self::link_note( $source, $scan, $check ),
				// partials/source-link.php: the link of a source not saved yet, as the probe found it or the profile has it.
				'link'      => array(
					'id'       => $id,
					'own'      => $names( $plain ),
					'key'      => false === $key ? null : $key,
					'attr'     => 'data-source-key',
					'parents'  => $others,
					'source'   => (string) ( $source['link']['source'] ?? '' ),
					'to'       => $source['link']['to'] ?? '',
					'tree'     => (array) ( $source['tree'] ?? array() ),
					'path'     => Profile::PATH === $own,
					'pairs'    => (array) ( $scan['link_pairs'] ?? array() ),
					'dropdown' => true,
				),
				'form'      => self::form( $draft['profile'], $values, $id ),
			);
		}

		return $out;
	}
}
