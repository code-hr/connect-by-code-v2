<?php
/**
 * A source read one product at a time (per_item): its address with the product's sku in the query
 * (MICROLINE ItemData: itemKey={sku}). Generic, for any supplier whose HTTP(S) or certificate
 * source answers for one product; no supplier's own code.
 *
 *   per_item  { query: {name: template}, file, batch, pause, refresh }
 *             query  added to the address (its own query stays); {sku} is the product's sku, any
 *                    other {var} the profile's; URL-encoded (RFC 3986)
 *             file   replaces the last part of the address's path (ItemData.ashx beside
 *                    PriceList.ashx); '' keeps it
 *             batch  most requests per cycle; pause seconds between two; refresh seconds before a
 *                    product is asked again (the plugin's policy: the supplier confirmed none)
 *             except endings of skus never asked (the plugin's own suffix, MICROLINE's #kit: no
 *                    key of the supplier)
 *
 * The products asked for are the supplier's linked ones (cbc_links): never asked yet first, then
 * the oldest. Each valid answer is kept locally (one file per sku, private folder); a failed or
 * invalid one keeps the last. The answer's identity is the sku asked for, whatever it holds: the
 * answers make one file (XML <cbc-items><cbc-item cbc_sku="…">, JSON {"cbc_items": [{"cbc_sku": …}]})
 * read like any source (Profile forces its record and sku), so a cycle stages every product kept,
 * and a run that stops goes on later without asking again what it has.
 *
 * Every request is a call of the supplier (Recent on the source's address without the product: the
 * longer of its min_interval and pause between two, and every caller's wait). A run asks only within
 * one task (MAX_RUN), never holding the price and stock cycle. A Retry-After stops the run and holds
 * every caller off as long as the supplier says. An answer whose own sku (per_item key, else the main
 * source's identifier path) is another product's is refused; one without a sku is the product asked.
 * Nothing of it is ever logged with the address (it may hold access data).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Database\Schema;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Array_Node;
use ConnectByCode\Reader\Xml_Node;
use ConnectByCode\Support\Budget;

defined( 'ABSPATH' ) || exit;

class Per_Item {

	/** The plugin's policy when the source says none (the supplier's limits are not known). */
	public const BATCH   = 200;
	public const PAUSE   = 2;
	public const REFRESH = 30 * DAY_IN_SECONDS;

	/** Longest a run asks in a content cycle (seconds), and the longest wait for the next call within it. */
	private const MAX_RUN  = 30;
	private const WAIT_MAX = 10;

	/** One product's answer: a larger one is refused (a broken server cannot fill the disk). */
	private const MAX_BYTES = 16 * 1024 * 1024;

	/** The record and the sku of the combined file (Profile forces them). */
	public const RECORD = array(
		'xml'  => '/cbc-items/cbc-item',
		'json' => 'cbc_items',
	);
	public const SKU    = array(
		'xml'  => '@cbc_sku',
		'json' => 'cbc_sku',
	);

	public static function is( array $source ): bool {
		return ! empty( $source['per_item'] );
	}

	/**
	 * The source's per_item, checked: query (at least one value with {sku}), file, batch, pause,
	 * refresh. Null when it has none.
	 *
	 * @throws \InvalidArgumentException When it is not valid.
	 */
	public static function spec( $spec ): ?array {
		if ( empty( $spec ) ) {
			return null;
		}

		$query = is_array( $spec['query'] ?? null ) ? $spec['query'] : array();
		$file  = (string) ( $spec['file'] ?? '' );

		if ( ! $query || array_is_list( $query ) || ! array_filter( $query, static fn( $v ) => is_string( $v ) && str_contains( $v, '{sku}' ) ) || array_filter( $query, static fn( $v, $k ) => ! is_scalar( $v ) || '' === trim( (string) $k ), ARRAY_FILTER_USE_BOTH ) || preg_match( '#[/?\#\s]#', $file ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Dohvat po proizvodu: parametri adrese moraju sadržavati {sku}, a naziv datoteke ne smije sadržavati / ? # ni razmake.', 'connect-by-code' ) );
		}

		return array(
			'query'   => array_map( 'strval', $query ),
			'file'    => $file,
			'batch'   => max( 1, min( 5000, (int) ( $spec['batch'] ?? self::BATCH ) ) ),
			'pause'   => max( 0, min( 60, (int) ( $spec['pause'] ?? self::PAUSE ) ) ),
			'refresh' => max( HOUR_IN_SECONDS, min( 365 * DAY_IN_SECONDS, (int) ( $spec['refresh'] ?? self::REFRESH ) ) ),
			// The answer's own sku (a path of it); '' the main source's identifier path.
			'key'     => trim( (string) ( $spec['key'] ?? '' ) ),
			'except'  => array_values( array_filter( array_map( 'strval', (array) ( $spec['except'] ?? array() ) ), 'strlen' ) ),
		);
	}

	/** The address of one product's answer (or, without a sku, the source's own for its call). */
	public static function url( array $source, Profile $profile, ?string $sku ): string {
		$spec  = $source['per_item'];
		$url   = $profile->expand( $source['url'], true );
		$parts = wp_parse_url( $url );
		$path  = (string) ( $parts['path'] ?? '/' );

		if ( '' !== $spec['file'] ) {
			$path = substr( $path, 0, (int) strrpos( $path, '/' ) ) . '/' . $spec['file'];
		}

		parse_str( (string) ( $parts['query'] ?? '' ), $query );

		if ( null !== $sku ) {
			foreach ( $spec['query'] as $name => $template ) {
				$query[ $name ] = str_replace( '{sku}', $sku, $profile->expand( $template ) );
			}
		}

		$base = $parts['scheme'] . '://' . ( isset( $parts['user'] ) ? $parts['user'] . ( isset( $parts['pass'] ) ? ':' . $parts['pass'] : '' ) . '@' : '' ) . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		return $base . $path . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Asks the supplier for the products due (never asked, then older than refresh), at most batch,
	 * while the task's budget lasts and never longer than MAX_RUN seconds, so the content cycle never
	 * holds the supplier (and its price and stock cycle) long; the rest waits for the next cycle.
	 * Every request is a call of the supplier: claimed on the source (Recent, its address without the
	 * product) with the longer of min_interval and pause; a wait longer than WAIT_MAX ends the run.
	 *
	 * @return array{asked: int, kept: int, error: string, after: int} Products asked and answers kept;
	 *         an error that stopped the run ('' none); Retry-After seconds.
	 */
	public static function fetch( array $source, Profile $profile, Budget $budget ): array {
		$spec    = $source['per_item'];
		$dir     = self::dir( $profile->id, $source['id'], true );
		$index   = self::index( $dir );
		$due     = array_slice( self::due( $profile->id, $index, $spec ), 0, $spec['batch'] );
		$out     = array( 'asked' => 0, 'kept' => 0, 'error' => '', 'after' => 0 );
		$key     = Recent::key( array_merge( $source, array( 'url' => self::url( $source, $profile, null ) ) ), $profile );
		$gap     = max( (int) $source['min_interval'], $spec['pause'] );
		$until   = time() + self::MAX_RUN;
		$owner   = self::owner_key( $source, $profile );

		foreach ( $due as $sku ) {
			$claim = Recent::claim( $key, $gap );

			if ( null === $claim ) {
				$wait = max( 1, Recent::wait( $key, $gap ) );

				if ( $wait > self::WAIT_MAX || time() + $wait >= $until || $budget->over() ) {
					if ( ! $out['asked'] ) {
						/* translators: 1: time of day, 2: minutes left */
						$out['error'] = sprintf( __( 'Dohvat po proizvodu čeka ograničenje poziva dobavljača: moguć je oko %1$s (za %2$d min).', 'connect-by-code' ), wp_date( 'H:i', time() + $wait ), ceil( $wait / 60 ) );
					}
					break;
				}

				sleep( $wait );
				$claim = Recent::claim( $key, $gap );

				if ( null === $claim ) {
					break;
				}
			}

			$at      = time();
			$one     = array_merge( $source, array( 'url' => self::url( $source, $profile, $sku ), 'per_item' => null ) );
			$fetched = Sources::make( $source['transport'] )->fetch( $one, $profile, array() );

			// A request the transport refused before it went out is no call.
			if ( ! $fetched->called ) {
				Recent::unclaim( $key, $claim );
				$out['error'] = __( 'Dohvat po proizvodu nije moguć: adresa ili postavke izvora nisu valjane.', 'connect-by-code' );
				break;
			}

			$mark        = new Fetched( Fetched::OK );
			$mark->after = $fetched->after;

			Recent::mark( $key, $mark, $at );

			if ( $fetched->after ) {
				$out['error'] = __( 'Dobavljač je zatražio pauzu (Retry-After): dohvat po proizvodu nastavlja se kad istekne.', 'connect-by-code' );
				$out['after'] = $fetched->after;
				break;
			}

			// Kept only when valid and of the product asked for (an answer with another sku is refused); the last valid one stays otherwise.
			if ( $fetched->ok() && self::valid( $fetched->file, (string) $source['format'], $sku, $owner ) ) {
				copy( $fetched->file, $dir . '/' . md5( mb_strtolower( $sku ) ) . '.bin' );
				++$out['kept'];
			}

			$index[ $sku ] = time();
			++$out['asked'];

			if ( $fetched->temporary && is_file( $fetched->file ) ) {
				wp_delete_file( $fetched->file );
			}

			if ( $budget->over() || time() >= $until ) {
				break;
			}
		}

		if ( $due ) {
			self::save( $dir, $index );
		}

		return $out;
	}

	/**
	 * The key of an answer's own sku: the source's key, else the main source's identifier path (the
	 * same supplier names its product the same way); '' none.
	 */
	private static function owner_key( array $source, Profile $profile ): string {
		if ( '' !== $source['per_item']['key'] ) {
			return $source['per_item']['key'];
		}

		$main = $profile->source_by_id( Profile::main( $profile->sources ) );
		$sku  = $main['fields']['sku'] ?? '';
		$sku  = is_array( $sku ) ? ( $sku['path'] ?? '' ) : $sku;

		return is_string( $sku ) && Profile::PATH !== $sku ? $sku : '';
	}

	/**
	 * The kept answers as one file of the source's format, read like any source: by the sku asked
	 * for. A sample (the wizard: an uploaded answer) may be added under sku "sample".
	 */
	public static function local( array $source, Profile $profile, string $sample = '' ): Fetched {
		$dir   = self::dir( $profile->id, $source['id'], false );
		$json  = 'json' === $source['format'];
		$out   = wp_tempnam( 'cbc-items' );
		$file  = fopen( $out, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$first = true;
		$items = array();

		foreach ( array_keys( is_dir( $dir ) ? self::index( $dir ) : array() ) as $sku ) {
			$items[ (string) $sku ] = $dir . '/' . md5( mb_strtolower( (string) $sku ) ) . '.bin';
		}

		if ( '' !== $sample && is_readable( $sample ) ) {
			$items['sample'] = $sample;
		}

		fwrite( $file, $json ? '{"cbc_items":[' : "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<cbc-items>" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		foreach ( $items as $sku => $path ) {
			$body = is_readable( $path ) ? self::body( $path, $json ) : null;

			if ( null === $body ) {
				continue;
			}

			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( $json ) {
				fwrite( $file, ( $first ? '' : ',' ) . wp_json_encode( array( 'cbc_sku' => (string) $sku ) + $body ) );
			} else {
				fwrite( $file, '<cbc-item cbc_sku="' . esc_attr( (string) $sku ) . '">' . $body . '</cbc-item>' );
			}
			// phpcs:enable

			$first = false;
		}

		fwrite( $file, $json ? ']}' : '</cbc-items>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$fetched      = new Fetched( Fetched::OK, $out, true );
		$fetched->age = 1;

		return $fetched;
	}

	/** What the kept answers are now: a change makes the source's staged rows stale (Fetcher). */
	public static function version( string $supplier, string $source ): string {
		$dir = self::dir( $supplier, $source, false );

		return is_file( $dir . '/index.json' ) ? md5( (string) filemtime( $dir . '/index.json' ) . '|' . filesize( $dir . '/index.json' ) ) : '';
	}

	/** Products asked so far and products kept, for the source's status. */
	public static function counts( string $supplier, string $source ): array {
		$dir = self::dir( $supplier, $source, false );

		return array( count( is_dir( $dir ) ? self::index( $dir ) : array() ), count( (array) glob( $dir . '/*.bin' ) ) );
	}

	/** The supplier's kept answers go (Profiles::delete(), a source taken away). */
	public static function forget( string $supplier, string $source = '' ): void {
		foreach ( (array) glob( Certs::dir() . '/items-' . ( '' === $source ? md5( $supplier ) . '-*' : md5( $supplier ) . '-' . md5( $source ) ) ) as $dir ) {
			array_map( 'wp_delete_file', (array) glob( $dir . '/*' ) );
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/** @return string[] The supplier's linked skus due: never asked first, then the oldest past refresh. */
	private static function due( string $supplier, array $index, array $spec ): array {
		global $wpdb;

		$skus  = $wpdb->get_col( $wpdb->prepare( 'SELECT sku FROM ' . Schema::links() . ' WHERE supplier = %s ORDER BY id', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$never = array();
		$old   = array();

		foreach ( $skus as $sku ) {
			if ( array_filter( $spec['except'], static fn( $end ) => str_ends_with( mb_strtolower( (string) $sku ), mb_strtolower( $end ) ) ) ) {
				continue;
			}

			if ( ! isset( $index[ $sku ] ) ) {
				$never[] = (string) $sku;
			} elseif ( $index[ $sku ] < time() - $spec['refresh'] ) {
				$old[ (string) $sku ] = $index[ $sku ];
			}
		}

		asort( $old );

		return array_merge( $never, array_map( 'strval', array_keys( $old ) ) );
	}

	/**
	 * An answer is kept only when it reads as its format (well-formed XML without the network, or a
	 * JSON object) and is of the product asked for: its own sku (owner key), when it has one, is the
	 * sku asked for, compared as WooCommerce compares skus; without one the sku asked for counts.
	 */
	private static function valid( string $file, string $format, string $sku, string $owner ): bool {
		$size = is_file( $file ) ? (int) filesize( $file ) : 0;
		$json = 'json' === $format;
		$body = $size > 0 && $size <= self::MAX_BYTES ? self::body( $file, $json ) : null;

		if ( null === $body ) {
			return false;
		}

		if ( '' === $owner ) {
			return true;
		}

		if ( $json ) {
			$node = new Array_Node( $body );
		} else {
			$doc = new \DOMDocument();
			$doc->loadXML( '<cbc-item>' . $body . '</cbc-item>', LIBXML_NONET );
			$node = new Xml_Node( $doc->documentElement );
		}

		$own  = (string) ( $node->values( $owner )[0] ?? '' );
		$same = static fn( string $v ) => mb_strtolower( rtrim( $v ) );

		return '' === trim( $own ) || $same( $own ) === $same( $sku );
	}

	/**
	 * An answer's product: the root element's children (wrappers of one element taken off) as XML
	 * text, or the JSON object (single wrappers taken off the same way). Null when it is not valid.
	 *
	 * @return string|array|null
	 */
	private static function body( string $file, bool $json ) {
		$text = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( $json ) {
			$data = json_decode( $text, true );

			while ( is_array( $data ) && 1 === count( $data ) && is_array( reset( $data ) ) && ! array_is_list( reset( $data ) ) ) {
				$data = reset( $data );
			}

			return is_array( $data ) && ! array_is_list( $data ) ? $data : null;
		}

		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$ok       = '' !== trim( $text ) && $doc->loadXML( $text, LIBXML_NONET | LIBXML_COMPACT );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $ok || ! $doc->documentElement ) {
			return null;
		}

		$node = $doc->documentElement;

		$elements = static fn( \DOMNode $n ) => array_values( array_filter( iterator_to_array( $n->childNodes ), static fn( $c ) => XML_ELEMENT_NODE === $c->nodeType ) );

		// A single element that holds elements is a wrapper; one that holds none is the product's value.
		while ( 1 === count( $elements( $node ) ) && $elements( $elements( $node )[0] ) ) {
			$node = $elements( $node )[0];
		}

		$out = '';

		foreach ( $elements( $node ) as $child ) {
			$out .= $doc->saveXML( $child );
		}

		// An answer without elements (an error text) is no product.
		return '' === $out ? null : $out;
	}

	private static function dir( string $supplier, string $source, bool $create ): string {
		$dir = Certs::dir( $create ) . '/items-' . md5( $supplier ) . '-' . md5( $source );

		if ( $create && ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		return $dir;
	}

	/** @return array<string, int> sku => when it was asked last. */
	private static function index( string $dir ): array {
		$index = json_decode( (string) ( is_file( $dir . '/index.json' ) ? file_get_contents( $dir . '/index.json' ) : '' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		return is_array( $index ) ? array_map( 'intval', $index ) : array();
	}

	private static function save( string $dir, array $index ): void {
		file_put_contents( $dir . '/index.json.tmp', (string) wp_json_encode( $index ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		rename( $dir . '/index.json.tmp', $dir . '/index.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}
}
