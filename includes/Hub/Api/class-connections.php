<?php
/**
 * The shop's supplier connections: new credentials, the connection with its form, and the column
 * choice of an own supplier file. The answers are the hub's, as hub.code.hr gave them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Api;

use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Connections as Store;
use ConnectByCode\Hub\Http_Error;
use ConnectByCode\Hub\Jobs\Connection_Check;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Slots;
use ConnectByCode\Hub\Suppliers\Custom;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Slots as Shop_Slots;

defined( 'ABSPATH' ) || exit;

class Connections {

	/**
	 * POST /v1/connections {supplier, credentials}
	 * Answers at once; the check runs in the background and GET shows its result.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function save( array $input ): array {
		self::site();

		if ( ! License::is_active() ) {
			throw new Http_Error( 403, 'license', 'Licenca je istekla. Obnovi je pa poveži dobavljača.' );
		}

		$id       = (string) ( $input['supplier'] ?? '' );
		$supplier = Registry::get( $id );

		if ( null === $supplier ) {
			throw new Http_Error( 404, 'supplier', 'Ovaj dobavljač još nije dostupan.' );
		}

		if ( Custom::is( $id ) && null === Store::find( $id ) ) {
			$posted = is_array( $input['credentials'] ?? null ) ? $input['credentials'] : array();
			$reuse  = self::unfinished_same( $posted );

			if ( null !== $reuse ) {
				$id = $reuse;
			}
		}

		// A paused supplier is connected and checked like any other (2.1.3): the pause only keeps its data
		// out of WooCommerce.
		$existing = Store::find( $id );

		if ( ! Slots::room( $id ) ) {
			throw new Http_Error( 403, 'limit', self::limit() );
		}

		$raw         = is_array( $input['credentials'] ?? null ) ? $input['credentials'] : array();
		$filenames   = is_array( $raw['filenames'] ?? null ) ? $raw['filenames'] : array();
		$credentials = array_map(
			static fn ( $value ): string => is_scalar( $value ) ? (string) $value : '',
			$raw
		);
		$credentials['filenames'] = $filenames;

		if ( Custom::is( $id ) && null !== $existing ) {
			$credentials = self::keep_custom_cert( $credentials, $existing );

			// Secrets the browser never gets back stay with their source (2.1.8).
			if ( '' !== trim( (string) ( $credentials['sources'] ?? '' ) ) ) {
				$credentials['sources'] = Custom_Sources::keep( $credentials['sources'], Store::credentials( $existing ) );
			}
		}

		$keeping  = self::keep_files( $id, $credentials, $existing );
		$prepared = $keeping
			? array(
				'credentials' => Store::credentials( $existing ),
				'expires_at'  => (int) $existing['cert_expires_at'],
			)
			: null;

		if ( null === $prepared ) {
			unset( $credentials['filenames'] );

			try {
				$prepared = $supplier->prepare( $credentials );
			} catch ( Supplier_Error $error ) {
				throw new Http_Error( 422, $error->reason, $error->getMessage() );
			}
		}

		$credentials['filenames'] = $filenames;
		$form                     = self::form_snapshot( $credentials, $existing, $keeping );

		// A connected own supplier whose main catalog stays the same file (2.1.8): names only change nothing
		// else; a source with a new address or login, or a new source, is downloaded alone (the others are
		// reused), and other join keys or a removed source rebuild the catalog from the files it has. Every
		// source keeps its id, fields and mappings; nothing is written to WooCommerce here.
		$change = null !== $existing && Custom::is( $id ) && Store::CONNECTED === (string) $existing['status']
			? Custom_Sources::changes( Store::credentials( $existing ), $prepared['credentials'] )
			: null;

		if ( null !== $change ) {
			$connection_id = (int) $existing['id'];

			// The form is written over the stored row as it is after the merge (remember_form() writes the
			// credentials it is given).
			Store::merge_credentials( $connection_id, $prepared['credentials'] );
			Store::remember_form( (array) Store::by_id( $connection_id ), $form );

			foreach ( $change['removed'] as $gone ) {
				wp_delete_file( Files::path( $connection_id, Custom_Sources::file( $gone ) ) );
			}

			if ( array() !== $change['fetch'] ) {
				Custom_Catalog::check_sources( $connection_id, $change['fetch'] );
			} elseif ( $change['rebuild'] ) {
				Custom_Catalog::reuse( $connection_id );
				Catalogs::queue( $connection_id );
			}

			$fresh = (array) Store::by_id( $connection_id );

			return array(
				'ok'         => true,
				'connection' => Store::view( $fresh, Slots::paused( $fresh ) ),
			);
		}

		if ( null !== $existing && Store::same( $existing, $prepared['credentials'] ) ) {
			$connection_id = (int) $existing['id'];

			if ( Store::CONNECTED === (string) $existing['status'] && Catalogs::reusable( $connection_id ) ) {
				Store::remember_form( $existing, $form );
				$existing['error']   = '';
				$existing['message'] = '';

				return array(
					'ok'         => true,
					'connection' => Store::view( $existing, Slots::paused( $existing ) ),
				);
			}

			// The same accepted login asks for no new check: its catalog is prepared once (Catalogs::queue()
			// keeps one refresh), within the supplier's interval. Repeated clicks change nothing.
			if ( Catalogs::busy( $connection_id ) || ( Store::CONNECTED === (string) $existing['status'] && ! Custom::is( $id ) ) ) {
				Store::remember_form( $existing, $form );

				if ( ! Catalogs::busy( $connection_id ) ) {
					Catalogs::queue( $connection_id );
				}

				return array(
					'ok'         => true,
					'connection' => Store::view( $existing, Slots::paused( $existing ) ),
				);
			}

			// The same login while its check waits (the supplier's interval, the license): that check goes on.
			$job = array(
				'connection' => $connection_id,
				'check'      => (string) $existing['check_token'],
			);

			if ( Store::CHECKING === (string) $existing['status'] && ( Queue::pending( 'connection_check', $job ) || Queue::running( 'connection_check', $job ) ) ) {
				Store::remember_form( $existing, $form );

				return array(
					'ok'         => true,
					'connection' => Store::view( $existing, Slots::paused( $existing ) ),
				);
			}
		}

		if ( null !== $existing && Custom::is( $id ) ) {
			$previous = Store::credentials( $existing );

			foreach ( array( 'map', 'probe', 'extra_code', 'sheets_path' ) as $kept ) {
				if ( '' === (string) ( $prepared['credentials'][ $kept ] ?? '' ) && '' !== (string) ( $previous[ $kept ] ?? '' ) ) {
					$prepared['credentials'][ $kept ] = $previous[ $kept ];
				}
			}
		}

		$connection = Store::save( $id, $prepared['credentials'], $prepared['expires_at'], $form );

		return array(
			'ok'         => true,
			'connection' => Store::view( $connection, Slots::paused( $connection ) ),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/sources/{id}/check: one source of a connected own supplier downloaded
	 * again through the call gate, in the background (2.1.8). The other sources are reused; the catalog is
	 * built again from the files, as after any refresh. Nothing is imported here.
	 *
	 * @return array<string, mixed>
	 */
	public static function check_source( string $supplier, string $source ): array {
		self::site();

		if ( ! License::is_active() ) {
			throw new Http_Error( 403, 'license', 'Licenca je istekla. Obnovi je pa provjeri izvor.' );
		}

		$existing = Store::find( $supplier );

		if ( null === $existing || ! Custom::is( $supplier ) ) {
			throw new Http_Error( 404, 'supplier', 'Dobavljač nije povezan.' );
		}

		if ( Store::CONNECTED !== (string) $existing['status'] ) {
			throw new Http_Error( 409, 'checking', 'Najprije provjeri vezu s dobavljačem.' );
		}

		if ( null === Custom_Sources::find( Store::credentials( $existing ), $source ) ) {
			throw new Http_Error( 404, 'source', 'Taj izvor više ne postoji. Osvježi stranicu.' );
		}

		Custom_Catalog::check_sources( (int) $existing['id'], array( $source ) );

		$fresh = (array) Store::by_id( (int) $existing['id'] );

		return array(
			'ok'         => true,
			'connection' => Store::view( $fresh, Slots::paused( $fresh ) ),
		);
	}

	/**
	 * GET /v1/connections/{supplier}
	 *
	 * @return array<string, mixed>
	 */
	public static function show( string $supplier ): array {
		self::site();

		$connection = Store::find( $supplier );

		if ( null === $connection ) {
			throw new Http_Error( 404, 'connection' );
		}

		$answer = array(
			'ok'         => true,
			'connection' => Store::view( $connection, Slots::paused( $connection ) ),
			'catalog'    => Catalogs::view( (int) $connection['id'] ),
			'schedule'   => Schedule::view( $connection ),
			'form'       => Store::form( $connection ),
		);

		Connection_Check::abandon( $connection );

		return $answer;
	}

	/**
	 * POST /v1/connections/{supplier}/keys {sku, name, price, category, brand, stock}
	 * The shop confirms which columns are which. The catalog download starts after that.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public static function keys( string $supplier, array $input ): array {
		self::site();

		if ( ! Custom::is( $supplier ) ) {
			throw new Http_Error( 404, 'supplier', 'Ovaj dobavljač nema odabir ključeva.' );
		}

		$connection = Store::find( $supplier );

		if ( null === $connection || Store::CONNECTED !== $connection['status'] ) {
			throw new Http_Error( 409, 'not_connected', 'Veza s dobavljačem nije aktivna. Poveži ga ponovo.' );
		}

		$id          = (int) $connection['id'];
		$credentials = Store::credentials( $connection );
		$probe       = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$known       = is_array( $probe ) && is_array( $probe['keys'] ?? null ) ? array_fill_keys( $probe['keys'], true ) : array();
		$saved       = json_decode( (string) ( $credentials['map'] ?? '' ), true );
		$saved       = is_array( $saved ) ? $saved : array();
		$map         = array();

		// Every source field the connection learned is a choice too (the categories of a price list, 2.1.8).
		foreach ( Db::lists( 'SELECT field_key FROM {catalog_fields} WHERE connection_id = ?', array( $id ) ) as [ $field ] ) {
			$known[ (string) $field ] = true;
		}

		// A role not sent keeps its saved column: the Kategorije tab changes only the categories. SKU, name
		// and price come from the Polja mapping, the identity from the first save (Custom_Catalog::identity()),
		// so a catalog already built under temporary ids is never keyed again from here (2.1.8).
		foreach ( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ) as $role ) {
			$given = array_key_exists( $role, $input ) && in_array( $role, array( 'category', 'brand', 'stock' ), true );
			$key   = $given ? self::field_key( (string) $input[ $role ] ) : (string) ( $saved[ $role ] ?? '' );

			if ( $given && '' !== $key && ! isset( $known[ $key ] ) ) {
				throw new Http_Error( 422, 'keys', 'Odabrani ključ nije u katalogu.' );
			}

			$map[ $role ] = $key;
		}

		Store::merge_credentials( $id, array( 'map' => (string) wp_json_encode( $map ) ) );

		// The files already downloaded are read again: a new choice of columns asks the supplier nothing.
		if ( array() !== $saved ) {
			Custom_Catalog::reuse( $id );
		}

		Catalogs::queue( $id );

		return array(
			'ok'         => true,
			'connection' => Store::view( (array) Store::by_id( (int) $connection['id'] ), Slots::paused( $connection ) ),
		);
	}

	/** A column's key, or a source field id (f + 12 hex) as the registry keeps it. */
	private static function field_key( string $key ): string {
		$key = trim( $key );

		return 1 === preg_match( '/^f[0-9a-f]{12}$/', $key ) ? $key : Custom_File::key( $key );
	}

	/**
	 * The hub answered only a shop it knew: one with a license key.
	 *
	 * @throws Http_Error Without a license.
	 */
	private static function site(): void {
		if ( ! License::has_license() ) {
			throw new Http_Error( 401, 'token' );
		}
	}

	/**
	 * A new certificate file was not sent, so the stored bundle stays.
	 * A passphrase on its own cannot open that bundle.
	 *
	 * @param array<string, mixed>      $credentials
	 * @param array<string, mixed>|null $existing
	 */
	private static function keep_files( string $supplier, array $credentials, ?array $existing ): bool {
		if ( 'msan' !== $supplier || null === $existing || '' === ( Store::credentials( $existing )['cert'] ?? '' ) ) {
			return false;
		}

		foreach ( array( 'p12', 'client_file', 'key_file', 'ca_file' ) as $name ) {
			if ( '' !== trim( (string) ( $credentials[ $name ] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed>      $credentials
	 * @param array<string, mixed>|null $existing
	 * @return array<string, string>
	 */
	private static function form_snapshot( array $credentials, ?array $existing, bool $keeping ): array {
		$previous  = null !== $existing ? Store::form( $existing ) : array();
		$form      = array();
		$filenames = is_array( $credentials['filenames'] ?? null ) ? $credentials['filenames'] : array();

		foreach ( $credentials as $key => $value ) {
			if ( ! is_string( $value ) || strlen( $value ) > 2000 || str_contains( $value, 'BEGIN ' ) || in_array( $key, array( 'p12', 'client_file', 'key_file', 'ca_file', 'cert', 'key', 'ca', 'filenames', 'sources' ), true ) ) {
				continue;
			}

			$form[ $key ] = $value;
		}

		$fresh = false;

		foreach ( $filenames as $key => $name ) {
			$name = trim( (string) $name );

			if ( '' !== $name && strlen( $name ) <= 255 ) {
				$form[ 'file_' . (string) $key ] = $name;
				$fresh                            = true;
			}
		}

		if ( ! $fresh ) {
			foreach ( $previous as $key => $value ) {
				if ( str_starts_with( $key, 'file_' ) && '' === ( $form[ $key ] ?? '' ) ) {
					$form[ $key ] = $value;
				}
			}
		}

		if ( $keeping ) {
			$form['passphrase'] = (string) ( $previous['passphrase'] ?? '' );

			if ( '' !== ( $previous['cert_mode'] ?? '' ) ) {
				$form['cert_mode'] = $previous['cert_mode'];
			}
		}

		return $form;
	}

	/**
	 * Keeps the stored client certificate when the shop saves the connection again without a new file.
	 *
	 * @param array<string, string> $credentials
	 * @param array<string, mixed>  $existing
	 * @return array<string, string>
	 */
	private static function keep_custom_cert( array $credentials, array $existing ): array {
		if ( 'cert' !== ( $credentials['mode'] ?? '' ) ) {
			return $credentials;
		}

		if ( '' !== trim( (string) ( $credentials['p12'] ?? '' ) ) || '' !== trim( (string) ( $credentials['client_file'] ?? '' ) ) ) {
			return $credentials;
		}

		$old = Store::credentials( $existing );

		if ( '' === ( $old['cert'] ?? '' ) || '' === ( $old['key'] ?? '' ) ) {
			return $credentials;
		}

		$credentials['cert'] = $old['cert'];
		$credentials['key']  = $old['key'];
		$credentials['ca']   = (string) ( $old['ca'] ?? '' );

		return $credentials;
	}

	/**
	 * An unfinished custom connection with the same catalog. The newest one.
	 * A saved supplier (configured_at set) and a manually paused connection stay as they are.
	 *
	 * @param array<string, mixed> $posted
	 */
	private static function unfinished_same( array $posted ): ?string {
		$list = json_decode( is_scalar( $posted['sources'] ?? null ) ? (string) $posted['sources'] : '', true );

		// A list of sources (2.1.8): its first is the catalog; the form's own fields show the source being edited.
		if ( is_array( $list ) && is_array( $list[0] ?? null ) ) {
			$posted = array(
				'url'          => $list[0]['url'] ?? '',
				'mode'         => $list[0]['mode'] ?? '',
				'host'         => $list[0]['host'] ?? '',
				'catalog_path' => $list[0]['path'] ?? '',
			);
		}

		$url = is_scalar( $posted['url'] ?? null ) ? (string) $posted['url'] : '';

		if ( '' !== trim( $url ) ) {
			return self::unfinished_url( $url );
		}

		if ( 'ftp' !== (string) ( $posted['mode'] ?? '' ) ) {
			return null;
		}

		$host = strtolower( trim( is_scalar( $posted['host'] ?? null ) ? (string) $posted['host'] : '' ) );
		$path = trim( is_scalar( $posted['catalog_path'] ?? null ) ? (string) $posted['catalog_path'] : '' );

		if ( '' === $host || '' === $path ) {
			return null;
		}

		$found = '';

		foreach ( Store::all() as $connection ) {
			$supplier = (string) $connection['supplier'];

			if ( ! Custom::is( $supplier ) || null !== ( $connection['configured_at'] ?? null ) || (int) $connection['paused'] ) {
				continue;
			}

			$stored = Store::credentials( $connection );

			if ( strtolower( (string) ( $stored['host'] ?? '' ) ) !== $host || (string) ( $stored['catalog_path'] ?? '' ) !== $path ) {
				continue;
			}

			$found = $supplier;
		}

		return '' === $found ? null : $found;
	}

	/**
	 * An unfinished custom connection with the same catalog address. The newest one.
	 * A saved supplier (configured_at set) and a manually paused connection stay as they are.
	 */
	private static function unfinished_url( string $url ): ?string {
		$wanted = self::catalog_url( $url );

		if ( '' === $wanted ) {
			return null;
		}

		$found = '';

		foreach ( Store::all() as $connection ) {
			$supplier = (string) $connection['supplier'];

			if ( ! Custom::is( $supplier ) || null !== ( $connection['configured_at'] ?? null ) || (int) $connection['paused'] ) {
				continue;
			}

			if ( self::catalog_url( (string) ( Store::credentials( $connection )['url'] ?? '' ) ) !== $wanted ) {
				continue;
			}

			$found = $supplier;
		}

		return '' === $found ? null : $found;
	}

	/**
	 * Scheme and host in lower case, no trailing slash. The query string stays.
	 */
	private static function catalog_url( string $url ): string {
		$parts = wp_parse_url( trim( $url ) );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}

		$path  = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';
		$port  = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		return strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] ) . $port . $path . $query;
	}

	private static function limit(): string {
		return sprintf( 'Tvoj plan dopušta %d dobavljača. Za ovog pauziraj ili obriši jednog od ostalih.', Shop_Slots::limit() );
	}
}
