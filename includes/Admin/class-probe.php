<?php
/**
 * The wizard's draft and its test fetch (also the sample of the supplier page's tab Mapiranje). The draft (transient, one per wizard run, bound to the user)
 * holds the profile being built and its variable values, encrypted. The probe runs as an Action
 * Scheduler task: each source is fetched with a size and time cap, Detector finds the records and
 * fields, and a scan counts the records, keeps the first three normalized and collects categories.
 * The first three products of the first source are completed from the other sources (by sku), so
 * the wizard shows one product as it will be imported. Every other source than the main one gets
 * its join key, when its profile does not map one (join()). Nothing reaches cbc_feed. Every source
 * keeps its sample file, so step 3 reads it again (categories, joins) without calling the supplier.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Sources;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Probe {

	public const HOOK = 'cbc_probe';

	/** A larger feed is cut; the scan then shows "at least" so many records. */
	public const MAX_BYTES = 50 * 1024 * 1024;

	private const TIMEOUT = 60;

	private const SCAN_SECONDS = 20;

	private const MAX_CATEGORIES = 2000;

	/** Records of another source whose keys are matched against the main source's skus. */
	private const JOIN_RECORDS = 300;

	/** Share of those values that must be skus of the main source. */
	private const JOIN_SHARE = 0.9;

	/** Normalized fields a sample product shows (besides its category and number of images). */
	private const BRIEF = array( 'sku', 'ean', 'name', 'brand', 'cost', 'msrp', 'stock', 'in_stock' );

	public const DRAFT = 'cbc_wizard_';

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'handle' ) );
	}

	/** The current user's draft, or null. */
	public static function load( string $token ): ?array {
		$draft = '' !== $token ? get_transient( self::DRAFT . $token ) : false;

		return is_array( $draft ) && (int) $draft['user'] === get_current_user_id() ? $draft : null;
	}

	public static function store( string $token, array $draft ): void {
		set_transient( self::DRAFT . $token, $draft, DAY_IN_SECONDS );
	}

	/**
	 * @param array $values Variable values; stored encrypted.
	 * @param array $extra  More for the draft (the supplier page: supplier, at).
	 * @return string Token of the new draft, with its probe queued.
	 */
	public static function start( array $data, array $values, bool $custom, array $extra = array() ): string {
		$token = strtolower( wp_generate_password( 32, false ) ); // sanitize_key() keeps it as it is.

		$values = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );
		$probe  = array( 'status' => 'queued', 'message' => '', 'sources' => array(), 'products' => array() );

		self::store( $token, $extra + array( 'user' => get_current_user_id(), 'custom' => $custom, 'profile' => $data, 'values' => $values, 'probe' => $probe, 'files' => array() ) );

		as_enqueue_async_action( self::HOOK, array( $token ), Scheduler::GROUP );
		Scheduler::kick();

		return $token;
	}

	/** The probe's key in Progress. */
	public static function progress_key( string $token ): string {
		return 'probe_' . $token;
	}

	/** The draft's profile; a custom source not mapped yet gets a placeholder sku. */
	public static function profile( array $draft ): Profile {
		$data = $draft['profile'];

		foreach ( $data['sources'] as &$source ) {
			$source['fields'] = $source['fields'] ? $source['fields'] : array( 'sku' => '-' );
		}

		return Profile::from_array( $data, array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
	}

	public static function forget( string $token, array $draft ): void {
		array_map( 'wp_delete_file', $draft['files'] );
		delete_transient( self::DRAFT . $token );
	}

	/** Action Scheduler hook. Runs without a user, so the draft is read straight from the transient. */
	public static function handle( string $token ): void {
		$draft = get_transient( self::DRAFT . $token );

		if ( ! is_array( $draft ) || 'queued' !== $draft['probe']['status'] ) {
			return;
		}

		try {
			$profile = self::profile( $draft );

			Progress::start( self::progress_key( $token ), 'probe', count( $profile->sources ) );

			foreach ( $profile->sources as $index => $source ) {
				Progress::phase( 'download', 0, $index, Progress::label( $source ) );

				$fetched = Sources::fetch( $source, $profile, array( 'max_bytes' => self::MAX_BYTES, 'timeout' => self::TIMEOUT ), Sources::PROBE );

				if ( ! $fetched->ok() ) {
					/* translators: 1: source id, 2: reason */
					throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), $source['id'], $fetched->error ) );
				}

				Progress::phase( 'read' );

				$found  = ( new Detector() )->detect( $fetched->file, $source['format'], $source['record'] );
				$source = array_merge( $source, array( 'format' => $found['format'], 'record' => $found['record'] ) );

				$draft['files'][ $source['id'] ] = $fetched->file;

				if ( $draft['custom'] ) {
					$source['fields']               = $found['suggestion'] + array( 'sku' => '-' );
					$draft['profile']['sources'][0] = array_merge( $draft['profile']['sources'][0], array( 'format' => $found['format'], 'record' => $found['record'] ) );
				}

				$draft['probe']['sources'][ $source['id'] ] = array_intersect_key( $found, array_flip( array( 'format', 'fields', 'suggestion' ) ) )
					+ array( 'role' => $source['role'], 'age' => $fetched->age, 'wait' => $fetched->wait )
					+ self::scan( $fetched->file, $profile, $source, filesize( $fetched->file ) >= self::MAX_BYTES, self::wanted( $draft['probe']['sources'] ) );
			}

			self::availability( $draft['probe']['sources'] );
			$draft['probe']['products'] = self::products( $draft['probe']['sources'] );

			foreach ( self::join( $draft, $profile->sources ) as $id => $key ) {
				$draft['probe']['sources'][ $id ]['join'] = $key;
			}

			$draft['probe']['status'] = 'done';
		} catch ( \Throwable $e ) {
			$draft['probe']['status']  = 'failed';
			$draft['probe']['message'] = Log::mask( $e->getMessage() );
		}

		Progress::finish( self::progress_key( $token ) );

		set_transient( self::DRAFT . $token, $draft, DAY_IN_SECONDS );
	}

	/**
	 * The kept samples read again with other field mappings (step 3): no call to the supplier.
	 *
	 * @param array $data The profile with the mapping to try.
	 * @return array<string, array> Scans by source id: records, cut, sample, categories.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 * @throws \RuntimeException When a sample is gone.
	 */
	public static function sample( array $draft, array $data ): array {
		$profile = Profile::from_array( $data, array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
		$scans   = array();

		foreach ( $profile->sources as $source ) {
			$file = (string) ( $draft['files'][ $source['id'] ] ?? '' );

			if ( ! is_readable( $file ) ) {
				throw new \RuntimeException( __( 'Uzorak više nije dostupan. Vrati se na prvi korak.', 'connect-by-code' ), 410 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$scans[ $source['id'] ] = array_diff_key( self::scan( $file, $profile, $source, filesize( $file ) >= self::MAX_BYTES ), array( '_matched' => 1 ) );
		}

		self::availability( $scans );

		return $scans;
	}

	/**
	 * The key that joins each other source to the main one, from the kept samples: a key with the
	 * same name as the main source's sku, or else one whose values are (at least JOIN_SHARE of them)
	 * skus of the main source; only keys of short, nearly unique values count. A source whose sku
	 * the profile already maps (to a key of its sample, or with a conversion) keeps it, unless $again.
	 *
	 * @param array[] $sources The sources, the main one with the sku spec to match.
	 * @param bool    $again   Look again also where the profile maps a sku (the main sku changed).
	 * @return array<string, int|null> Index into each other source's detected fields, or null.
	 */
	public static function join( array $draft, array $sources, bool $again = false ): array {
		$main    = Profile::main( $sources );
		$found   = $draft['probe']['sources'];
		$out     = array();
		$values  = null;
		$sources = array_map( static fn( $s ) => array_merge( $s, array( 'format' => (string) ( $found[ $s['id'] ]['format'] ?? $s['format'] ?? '' ) ) ), $sources );

		foreach ( $sources as $source ) {
			$fields = (array) ( $found[ $source['id'] ]['fields'] ?? array() );
			$paths  = array_column( $fields, 'path' );
			$own    = $source['fields']['sku'] ?? null;

			if ( $source['id'] === $main || ( ! $again && null !== $own && ( ! is_string( $own ) || in_array( $own, $paths, true ) ) ) ) {
				continue;
			}

			$sku  = self::by_id( $sources, $main )['fields']['sku'] ?? null;
			$same = is_string( $sku ) ? array_search( $sku, $paths, true ) : false;

			if ( false !== $same ) {
				$out[ $source['id'] ] = (int) $same;
				continue;
			}

			$values ??= self::values( $draft, self::by_id( $sources, $main ) );
			$out[ $source['id'] ] = self::match( $draft, $source, $fields, $values );
		}

		return $out;
	}

	private static function by_id( array $sources, string $id ): array {
		foreach ( $sources as $source ) {
			if ( $source['id'] === $id ) {
				return $source;
			}
		}

		return array();
	}

	/**
	 * The main source's skus in its sample (within SCAN_SECONDS).
	 *
	 * @return array<string, true>
	 */
	private static function values( array $draft, array $main ): array {
		$file   = (string) ( $draft['files'][ $main['id'] ] ?? '' );
		$values = array();

		if ( ! is_readable( $file ) || ! isset( $main['fields']['sku'] ) ) {
			return $values;
		}

		$norm  = new Normalizer( array_merge( $main, array( 'fields' => array( 'sku' => $main['fields']['sku'] ), 'decimal' => $main['decimal'] ?? 'auto' ) ), self::profile( $draft ) );
		$until = microtime( true ) + self::SCAN_SECONDS;

		try {
			foreach ( Readers::make( $main['format'] )->records( $file, $main ) as $node ) {
				$sku = (string) ( $norm->normalize( $node )['sku'] ?? '' );

				if ( '' !== $sku ) {
					$values[ $sku ] = true;
				}

				if ( microtime( true ) > $until ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			// A cut sample ends mid-record; the skus read before still count.
			unset( $e );
		}

		return $values;
	}

	/**
	 * The key of a source whose values are skus of the main source, or null.
	 *
	 * @param array[]             $fields Its detected fields.
	 * @param array<string, true> $skus   The main source's skus.
	 */
	private static function match( array $draft, array $source, array $fields, array $skus ): ?int {
		$file  = (string) ( $draft['files'][ $source['id'] ] ?? '' );
		$seen  = array();
		$tried = array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && ! $f['list'] && in_array( $f['kind'], array( 'text', 'int', 'ean' ), true ) && $f['fill'] >= 90 );

		if ( ! $skus || ! $tried || ! is_readable( $file ) ) {
			return null;
		}

		try {
			foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $n => $node ) {
				foreach ( $tried as $i => $field ) {
					$seen[ $i ][] = trim( (string) ( $node->values( $field['path'] )[0] ?? '' ) );
				}

				if ( $n + 1 >= self::JOIN_RECORDS ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		$best = null;
		$top  = self::JOIN_SHARE;

		foreach ( $seen as $i => $list ) {
			$list = array_filter( $list, 'strlen' );

			// A key is short and nearly unique: a name or a price never is.
			if ( ! $list || max( array_map( 'mb_strlen', $list ) ) > 40 || count( array_unique( $list ) ) < 0.95 * count( $list ) ) {
				continue;
			}

			$share = count( array_filter( $list, static fn( $v ) => isset( $skus[ $v ] ) ) ) / count( $list );

			if ( $share >= $top ) {
				$best = (int) $i;
				$top  = $share;
			}
		}

		return $best;
	}

	/**
	 * Skus of the first source's sample, which the other sources look up.
	 *
	 * @param array $scans Scans so far, by source id.
	 * @return array<string, int>
	 */
	private static function wanted( array $scans ): array {
		return $scans ? array_flip( array_filter( array_map( 'strval', array_column( reset( $scans )['sample'], 'sku' ) ), 'strlen' ) ) : array();
	}

	/**
	 * The first source's sample completed with what the other sources give for the same sku; drops
	 * the scans' matches.
	 *
	 * @param array $scans Scans by source id.
	 * @return array[]
	 */
	private static function products( array &$scans ): array {
		$products = null;

		foreach ( $scans as &$scan ) {
			if ( null === $products ) {
				$products = array_map( array( self::class, 'filled' ), $scan['sample'] );
			} else {
				foreach ( $products as &$row ) {
					$row += self::filled( (array) ( $scan['_matched'][ (string) ( $row['sku'] ?? '' ) ] ?? array() ) );
				}
				unset( $row );
			}

			unset( $scan['_matched'] );
		}

		return (array) $products;
	}

	/** A sample row without its empty values, so another source can fill them. */
	private static function filled( array $row ): array {
		return array_filter( $row, static fn( $v, $k ) => null !== $v && '' !== $v && ! ( 'images' === $k && 0 === $v ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * In stock per category when stock comes from another source than the categories (MSAN: the
	 * catalog has them, the price list has the stock): matched by sku. Drops the scans' sku lists.
	 *
	 * @param array $scans Scans by source id.
	 */
	private static function availability( array &$scans ): void {
		$stocked = array();

		foreach ( $scans as $scan ) {
			$stocked += array_flip( $scan['_stocked'] );
		}

		foreach ( $scans as &$scan ) {
			if ( count( $scans ) > 1 && $scan['_leaf'] ) {
				$nodes = array_map( static fn( $n ) => array_merge( $n, array( 'available' => 0 ) ), $scan['categories'] );

				foreach ( $scan['_leaf'] as $sku => $key ) {
					if ( isset( $stocked[ (string) $sku ] ) ) {
						$path = $nodes[ $key ]['path'];

						for ( $depth = 1; $depth <= count( $path ); $depth++ ) {
							++$nodes[ Rules::key( array_slice( $path, 0, $depth ) ) ]['available'];
						}
					}
				}

				$scan['categories'] = $nodes;
			}

			unset( $scan['_stocked'], $scan['_leaf'] );
		}
	}

	/** A normalized row as the wizard shows it. */
	private static function brief( array $row ): array {
		return array_intersect_key( $row, array_flip( self::BRIEF ) ) + array( 'category' => implode( Rules::SEPARATOR, (array) ( $row['category_path'] ?? array() ) ), 'images' => count( (array) ( $row['images'] ?? array() ) ) );
	}

	/**
	 * Counts the records (within SCAN_SECONDS), keeps the first three normalized and the category tree.
	 *
	 * @param bool  $cut  The download was cut at MAX_BYTES.
	 * @param array $want Skus (as keys) whose rows the scan also keeps, for products().
	 * @return array{records: int, cut: bool, sample: array[], categories: array}
	 */
	public static function scan( string $file, Profile $profile, array $source, bool $cut = false, array $want = array() ): array {
		// _stocked (in-stock skus) and _leaf (sku → its category) are for availability(), _matched for products().
		$out   = array( 'records' => 0, 'cut' => $cut, 'sample' => array(), 'categories' => array(), '_stocked' => array(), '_leaf' => array(), '_matched' => array() );
		$norm  = new Normalizer( $source, $profile );
		$until = microtime( true ) + self::SCAN_SECONDS;

		try {
			foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
				Progress::step( ++$out['records'] );
				$row  = $norm->normalize( $node );
				$path = (array) ( $row['category_path'] ?? array() );

				$sku  = (string) ( $row['sku'] ?? '' );

				if ( $row && count( $out['sample'] ) < 3 ) {
					$out['sample'][] = self::brief( $row );
				}

				if ( isset( $want[ $sku ] ) ) {
					$out['_matched'][ $sku ] = self::brief( $row );
				}

				Categories::count( $out['categories'], $path, Categories::available( $row ), self::MAX_CATEGORIES );

				if ( '' !== $sku && Categories::available( $row ) ) {
					$out['_stocked'][] = $sku;
				}

				if ( '' !== $sku && $path && isset( $out['categories'][ Rules::key( $path ) ] ) ) {
					$out['_leaf'][ $sku ] = Rules::key( $path );
				}

				if ( microtime( true ) > $until ) {
					$out['cut'] = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			// A cut download ends mid-record; what was read before still counts.
			if ( ! $out['records'] ) {
				throw $e;
			}

			$out['cut'] = true;
		}

		ksort( $out['categories'] );

		return $out;
	}
}
