<?php
/**
 * The wizard's draft and its test fetch. The draft (transient, one per wizard run, bound to the user)
 * holds the profile being built and its variable values, encrypted. The probe runs as an Action
 * Scheduler task: each source is fetched with a size and time cap, Detector finds the records and
 * fields, and a scan counts the records, keeps the first three normalized and collects categories.
 * Nothing reaches cbc_feed. A custom source keeps its sample file for the mapping preview.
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
	 * @return string Token of the new draft, with its probe queued.
	 */
	public static function start( array $data, array $values, bool $custom ): string {
		$token = strtolower( wp_generate_password( 32, false ) ); // sanitize_key() keeps it as it is.

		$values = array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) );
		$probe  = array( 'status' => 'queued', 'message' => '', 'sources' => array() );

		self::store( $token, array( 'user' => get_current_user_id(), 'custom' => $custom, 'profile' => $data, 'values' => $values, 'probe' => $probe, 'files' => array() ) );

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

				$fetched = Sources::fetch( $source, $profile, array( 'max_bytes' => self::MAX_BYTES, 'timeout' => self::TIMEOUT ), false );

				if ( ! $fetched->ok() ) {
					/* translators: 1: source id, 2: reason */
					throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), $source['id'], $fetched->error ) );
				}

				Progress::phase( 'read' );

				$found  = ( new Detector() )->detect( $fetched->file, $source['format'], $source['record'] );
				$source = array_merge( $source, array( 'format' => $found['format'], 'record' => $found['record'] ) );

				if ( $draft['custom'] ) {
					$source['fields']                = $found['suggestion'] + array( 'sku' => '-' );
					$draft['files'][ $source['id'] ] = $fetched->file;
					$draft['profile']['sources'][0]  = array_merge( $draft['profile']['sources'][0], array( 'format' => $found['format'], 'record' => $found['record'] ) );
				}

				$draft['probe']['sources'][ $source['id'] ] = array_intersect_key( $found, array_flip( array( 'format', 'fields', 'suggestion' ) ) )
					+ array( 'role' => $source['role'], 'age' => $fetched->age ) + self::scan( $fetched->file, $profile, $source, filesize( $fetched->file ) >= self::MAX_BYTES );

				if ( ! $draft['custom'] ) {
					$fetched->cleanup();
				}
			}

			self::availability( $draft['probe']['sources'] );
			$draft['probe']['status'] = 'done';
		} catch ( \Throwable $e ) {
			$draft['probe']['status']  = 'failed';
			$draft['probe']['message'] = Log::mask( $e->getMessage() );
		}

		Progress::finish( self::progress_key( $token ) );

		set_transient( self::DRAFT . $token, $draft, DAY_IN_SECONDS );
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

	/**
	 * Counts the records (within SCAN_SECONDS), keeps the first three normalized and the category tree.
	 *
	 * @param bool $cut The download was cut at MAX_BYTES.
	 * @return array{records: int, cut: bool, sample: array[], categories: array}
	 */
	public static function scan( string $file, Profile $profile, array $source, bool $cut = false ): array {
		// _stocked (in-stock skus) and _leaf (sku → its category) are for availability() only.
		$out   = array( 'records' => 0, 'cut' => $cut, 'sample' => array(), 'categories' => array(), '_stocked' => array(), '_leaf' => array() );
		$norm  = new Normalizer( $source, $profile );
		$until = microtime( true ) + self::SCAN_SECONDS;

		try {
			foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
				Progress::step( ++$out['records'] );
				$row  = $norm->normalize( $node );
				$path = (array) ( $row['category_path'] ?? array() );

				if ( $row && count( $out['sample'] ) < 3 ) {
					$out['sample'][] = array_intersect_key( $row, array_flip( array( 'sku', 'name', 'cost', 'stock', 'in_stock' ) ) ) + array( 'category' => implode( Rules::SEPARATOR, $path ) );
				}

				Categories::count( $out['categories'], $path, Categories::available( $row ), self::MAX_CATEGORIES );
				$sku = (string) ( $row['sku'] ?? '' );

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
