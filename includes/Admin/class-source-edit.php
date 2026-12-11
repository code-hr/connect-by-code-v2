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
 * pass, cert and cert_pin; every other one is "src_…" with its own (src_…_url…). A template's source
 * is edited the same way (build()): what is left empty keeps the template's variables, also those
 * several sources share. Secrets never leave the server: an empty field keeps the stored value.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Source_Edit {

	/** Transports of the source form. */
	public const TRANSPORTS = array( 'http', 'ftp', 'sftp', 'cert' );

	/** A source's own variables, after its prefix. */
	private const VARS = array( 'url', 'user', 'pass', 'cert', 'cert_pin' );

	public static function register(): void {
		foreach ( array( 'put' => 'put', 'name' => 'name', 'main' => 'main_source', 'drop' => 'drop', 'commit' => 'commit' ) as $action => $method ) {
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
	 * @param array $posted name, transport, url, format, record, user, pass, cert (base64), cert_pin.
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
						'optional' => 'cert_pin' === $var,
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
			Admin::fail( sprintf( __( 'Upiši adresu izvora koja počinje s %s.', 'connect-by-code' ), implode( ' ili ', array_map( static fn( $x ) => $x . '://', Profile::SCHEMES[ $transport ] ) ) ), 400 );
		}

		// The rest of an edited source stays (limits, decimal…).
		$rest   = array_diff_key( $old, array_flip( array( 'id', 'name', 'role', 'transport', 'url', 'format', 'record', 'auth', 'cert', 'fields' ) ) );
		$source = array( 'id' => $id ) + ( '' !== $name ? array( 'name' => $name ) : array() ) + array(
			'role'      => (string) ( $old['role'] ?? ( $sources ? 'price_stock' : 'catalog' ) ),
			'transport' => $transport,
			'url'       => $expr,
			'format'    => $format,
			'record'    => $record,
		) + $rest;
		$user   = trim( (string) ( $posted['user'] ?? '' ) );
		$auth   = (array) ( $old['auth'] ?? array() );

		// A user the form could not show stays when the field is left empty.
		if ( '' === $user && $auth && null === self::user( $old, $vars, $values ) ) {
			$user = $value( (string) $auth['user'] );
		}

		if ( '' !== $user && 'cert' !== $transport ) {
			// The same user without a new password keeps the access data as they are.
			if ( ! $auth || $user !== $value( (string) $auth['user'] ) || '' !== (string) ( $posted['pass'] ?? '' ) ) {
				$pass = '' !== (string) ( $posted['pass'] ?? '' ) ? (string) $posted['pass'] : $value( (string) ( $auth['pass'] ?? '' ) );
				$auth = array(
					'type' => 'basic',
					'user' => '{' . $slot( (string) ( $auth['user'] ?? '' ), 'user' ) . '}',
					'pass' => '{' . $slot( (string) ( $auth['pass'] ?? '' ), 'pass' ) . '}',
				);

				$values[ trim( $auth['user'], '{}' ) ] = $user;
				$values[ trim( $auth['pass'], '{}' ) ] = $pass;
			}

			$source['auth'] = $auth;
		}

		if ( 'cert' === $transport ) {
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

		$source['fields'] = (array) ( $old['fields'] ?? array() );

		$sources[ false === $index ? count( $sources ) : $index ] = $source;

		// Variables the source used and no source uses now go.
		$gone   = array_diff( self::uses( array( $old ) ), self::uses( $sources ) );
		$vars   = array_diff_key( $vars, array_flip( $gone ) );
		$values = array_diff_key( $values, array_flip( $gone ) );

		return array( array_merge( $data, array( 'vars' => $vars, 'sources' => $sources ) ), $values );
	}

	/**
	 * What the source form shows when the source $id is edited, never a secret: name, transport,
	 * format, record path, user (when it is one variable that is not a secret) and the other
	 * sources that share its access data (an empty field keeps them shared).
	 */
	public static function form( array $data, array $values, string $id ): array {
		$source = (array) self::find( $data['sources'], $id );
		$mine   = self::uses( array( $source ) );
		$user   = self::user( $source, (array) ( $data['vars'] ?? array() ), $values );

		return array(
			'name'      => (string) ( $source['name'] ?? '' ),
			'transport' => (string) ( $source['transport'] ?? 'http' ),
			'format'    => (string) ( $source['format'] ?? '' ),
			'record'    => (string) ( $source['record'] ?? '' ),
			'user'      => (string) $user,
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
			Admin::fail( $e->getMessage(), 400 );
		}

		foreach ( array_keys( $raw ) as $name ) {
			if ( ! Certs::is_name( (string) ( $values[ $name ] ?? '' ) ) ) {
				Admin::fail( __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ), 400 );
			}
		}

		return $values;
	}

	/** Ends the request when a source needs SFTP and the hosting has none. */
	public static function sftp( array $data ): void {
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			if ( 'sftp' === ( $source['transport'] ?? '' ) && ! Ftp::sftp_supported() ) {
				Admin::fail( Ftp::no_sftp(), 400 );
			}
		}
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
	 * supplier page it waits in the sample until it is saved (commit).
	 */
	public static function put(): void {
		[ $token, $draft, $supplier ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$posted = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), wp_unslash( $_POST['values'] ) ) : array();
		// phpcs:enable

		$data   = $draft ? $draft['profile'] : Profiles::all()[ $supplier ];
		$values = $draft ? array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) : Profiles::values( $supplier );
		$ids    = array_column( $data['sources'], 'id' );

		$new    = '' === $id;

		if ( $new ) {
			do {
				$id = 'src_' . strtolower( wp_generate_password( 6, false ) );
			} while ( in_array( $id, $ids, true ) );
		} elseif ( ! in_array( $id, $ids, true ) ) {
			Admin::fail( __( 'Taj izvor ne postoji.', 'connect-by-code' ), 400 );
		}

		[ $data, $values ] = self::build( $data, $values, $id, $posted );
		$values            = self::certificates( $data, $values );
		self::sftp( $data );

		try {
			Probe::profile( array( 'profile' => $data, 'values' => array_map( array( Crypto::class, 'encrypt' ), $values ) ) );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		// A new source takes the detected mapping; an edited one keeps its own (a template's too).
		$built = $new ? array( $id ) : array();

		if ( ! $draft ) {
			wp_send_json_success( array( 'token' => Supplier_Page::new_sample( $supplier, $data, $values, array( 'built' => $built, 'pending' => array( $id ) ) ), 'id' => $id ) );
		}

		$draft['profile'] = $data;
		$draft['values']  = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );
		$draft['built']   = array_values( array_unique( array_merge( (array) ( $draft['built'] ?? array() ), $built ) ) );

		if ( '' !== $supplier ) {
			$draft['pending'] = array_values( array_unique( array_merge( (array) ( $draft['pending'] ?? array() ), array( $id ) ) ) );
		}

		Probe::drop_sample( $draft, $id );
		Probe::queue( $token, $draft );

		wp_send_json_success( array( 'token' => $token, 'id' => $id ) );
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
	 * AJAX (supplier page): saves a tested source of the sample to the supplier. Another than the
	 * main source is joined by the key the probe found, or the one picked (key); a changed source
	 * keeps its mapping. Nothing else of the supplier changes; the next cycle reads every source again.
	 */
	public static function commit(): void {
		[ $token, $draft, $supplier ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id  = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$key = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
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
		if ( $id !== $main && ( '' !== $key || isset( $found['join_check'] ) || ! isset( $fields['sku'] ) ) ) {
			$path = '' !== $key ? ( $found['fields'][ (int) $key ]['path'] ?? null ) : ( 'ok' === ( $found['join_check']['status'] ?? '' ) ? $found['join_check']['path'] : null );

			if ( ! is_string( $path ) ) {
				Admin::fail( __( 'Odaberi ključ po kojem se ovaj izvor spaja s glavnim.', 'connect-by-code' ), 400 );
			}

			$fields = array( 'sku' => $path ) + $fields;
		}

		$source = array_merge( $source, array( 'role' => $was['role'] ?? 'price_stock', 'format' => (string) $found['format'], 'record' => (string) $found['record'], 'fields' => $fields ) );
		$index  = array_search( $id, array_column( $data['sources'], 'id' ), true );
		$refs   = array_flip( self::uses( array( $source ) ) );
		$values = array_intersect_key( array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ), $refs );

		$data['sources'][ false === $index ? count( $data['sources'] ) : $index ] = $source;

		// The variables it uses come with it; those it used and no source uses any more go.
		$data['vars'] = array_merge( array_diff_key( (array) ( $data['vars'] ?? array() ), array_flip( array_diff( self::uses( array( (array) $was ) ), self::uses( $data['sources'] ) ) ) ), array_intersect_key( (array) $draft['profile']['vars'], $refs ) );

		// The main source decides which products there are; another one alone never creates one.
		if ( count( $data['sources'] ) > 1 && empty( $data['require_sources'] ) ) {
			$data['require_sources'] = array( $main );
		}

		try {
			Profiles::save( $data, $values );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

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
	 * @return array{0: string, 1: ?array, 2: string} Token, draft (null: the supplier has no sample yet), supplier id.
	 */
	private static function draft( bool $wizard = false ): array {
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

		if ( $draft && in_array( $draft['probe']['status'], array( 'queued', 'running' ), true ) ) {
			Admin::fail( __( 'Test izvora još traje. Pričekaj da završi.', 'connect-by-code' ), 409 );
		}

		return array( $token, $draft, $supplier );
	}

	/**
	 * A supplier's sample on its saved profile, with the sources not saved yet (pending) over it;
	 * samples of sources it no longer has go.
	 */
	private static function rebase( array $draft, string $supplier ): array {
		$data   = Profiles::all()[ $supplier ];
		$values = Profiles::values( $supplier );
		$mine   = array_map( array( Crypto::class, 'decrypt' ), $draft['values'] );

		foreach ( (array) ( $draft['pending'] ?? array() ) as $id ) {
			$source = self::find( $draft['profile']['sources'], $id );

			if ( $source ) {
				$refs  = array_flip( self::uses( array( $source ) ) );
				$index = array_search( $id, array_column( $data['sources'], 'id' ), true );

				$data['sources'][ false === $index ? count( $data['sources'] ) : $index ] = $source;

				$data['vars'] = array_merge( (array) ( $data['vars'] ?? array() ), array_intersect_key( (array) $draft['profile']['vars'], $refs ) );
				$values       = array_merge( $values, array_intersect_key( $mine, $refs ) );
			}
		}

		foreach ( array_diff( array_keys( $draft['probe']['sources'] + $draft['files'] ), array_column( $data['sources'], 'id' ) ) as $gone ) {
			Probe::drop_sample( $draft, (string) $gone );
		}

		$draft['profile'] = $data;
		$draft['values']  = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );

		return $draft;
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
	 * @return array[] Per source: id, name, label, main, transport, format, records, cut, tested,
	 *                 error, join (Probe::join() check, or null: the main one or a template's own key),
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
			$check = $id === $main ? null : ( $scan['join_check'] ?? null );
			$out[] = array(
				'id'        => $id,
				'name'      => (string) ( $source['name'] ?? '' ),
				'label'     => Progress::label( $source ),
				'main'      => $id === $main,
				'transport' => (string) $source['transport'],
				'format'    => strtoupper( (string) ( $scan['format'] ?? $source['format'] ?? '' ) ),
				'records'   => (int) ( $scan['records'] ?? 0 ),
				'cut'       => ! empty( $scan['cut'] ),
				// A limited source answered from its last download (seconds since, seconds until a new call).
				'age'       => (int) ( $scan['age'] ?? 0 ),
				'wait'      => (int) ( $scan['wait'] ?? 0 ),
				'interval'  => (int) ( $source['min_interval'] ?? 0 ),
				'tested'    => isset( $scan['records'] ),
				'error'     => (string) ( $draft['errors'][ $id ] ?? '' ),
				'join'      => $check,
				'note'      => $check ? Probe::join_text( $check ) : '',
				'keys'      => array_map( static fn( $f ) => (string) preg_replace( '#(^|/)@#', '$1', $f['path'] ), array_filter( (array) ( $scan['fields'] ?? array() ), static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) ) ),
				'form'      => self::form( $draft['profile'], $values, $id ),
			);
		}

		return $out;
	}
}
