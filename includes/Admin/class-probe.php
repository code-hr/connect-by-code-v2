<?php
/**
 * The wizard's draft and its test fetch (also the sample of the supplier page's tabs Povezivanje and
 * Mapiranje). The draft (transient, one per wizard run, bound to the user) holds the profile being
 * built and its variable values, encrypted; "built" lists the sources made with the source form
 * (Source_Edit), whose mapping the probe suggests. The probe runs as an Action Scheduler task and
 * fetches only sources it has no sample of yet (a new or changed one), with a size and time cap;
 * Detector finds their records and fields. Then every kept sample is read again, without calling
 * the supplier: each other source than the main one gets its join key from the values it shares
 * with the main source's skus (join()), and a scan counts the records and collects the categories
 * and the brands (for the categories and the brand margins). The sample itself is not shown.
 * Nothing reaches cbc_feed.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Stock;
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

	/** Rows of the brands' tree (brands and their categories) a scan collects at most. */
	private const MAX_BRANDS = 10000;

	/** Records of another source whose keys are matched against the main source's skus (within SCAN_SECONDS). */
	private const JOIN_RECORDS = 5000;

	/** Share of the smaller sample's distinct values that both share, for a join to be taken. */
	private const JOIN_SHARE = 0.8;

	/** Shared values a join needs at least (fewer only when a sample has fewer). */
	private const JOIN_MIN = 10;

	/** Share of the best key's shared values another key has when the two are too close to choose. */
	private const JOIN_CLOSE = 0.9;

	/** Longest value a key may have. */
	private const JOIN_LENGTH = 64;

	/** Normalized fields a sample product shows (besides its category and number of images). */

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
	 * @param array $extra  More for the draft (the supplier page: supplier, at; the source form: built).
	 * @return string Token of the new draft, with its probe queued.
	 */
	public static function start( array $data, array $values, bool $custom, array $extra = array() ): string {
		$token = strtolower( wp_generate_password( 32, false ) ); // sanitize_key() keeps it as it is.
		$probe = array( 'status' => 'queued', 'message' => '', 'sources' => array() );

		self::queue( $token, $extra + array( 'user' => get_current_user_id(), 'custom' => $custom, 'built' => array(), 'profile' => $data, 'values' => array_map( array( Crypto::class, 'encrypt' ), array_map( 'strval', $values ) ), 'probe' => $probe, 'files' => array() ) );

		return $token;
	}

	/** Stores the draft and queues its probe: what it has no sample of is fetched, the rest read again. */
	public static function queue( string $token, array $draft ): void {
		$draft['probe'] = array_merge( $draft['probe'], array( 'status' => 'queued', 'message' => '' ) );

		self::store( $token, $draft );
		as_enqueue_async_action( self::HOOK, array( $token ), Scheduler::GROUP );
		Scheduler::kick();
	}

	/** Forgets a source's sample, so the next probe fetches it again (its address or access changed). */
	public static function drop_sample( array &$draft, string $id ): void {
		wp_delete_file( (string) ( $draft['files'][ $id ] ?? '' ) );
		unset( $draft['files'][ $id ], $draft['probe']['sources'][ $id ], $draft['errors'][ $id ] );
	}

	/** The probe's key in Progress. */
	public static function progress_key( string $token ): string {
		return 'probe_' . $token;
	}

	/** The draft's profile; a source without a sku (not mapped or joined yet) gets a placeholder. */
	public static function profile( array $draft ): Profile {
		$data = $draft['profile'];

		foreach ( $data['sources'] as &$source ) {
			$source['fields'] = (array) ( $source['fields'] ?? array() ) + array( 'sku' => '-' );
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

		$draft += array( 'built' => array(), 'errors' => array() );
		$found  = $draft['probe']['sources'];

		try {
			$profile = self::profile( $draft );

			Progress::start( self::progress_key( $token ), 'probe', count( $profile->sources ) );

			foreach ( $profile->sources as $index => $source ) {
				$id = $source['id'];

				if ( isset( $found[ $id ] ) && is_readable( (string) ( $draft['files'][ $id ] ?? '' ) ) ) {
					continue;
				}

				Progress::phase( 'download', 0, $index, (string) ( $source['name'] ?? '' ), $source['role'] );

				$fetched = Sources::fetch( $source, $profile, array( 'max_bytes' => self::MAX_BYTES, 'timeout' => self::TIMEOUT ), Sources::PROBE );

				try {
					if ( ! $fetched->ok() ) {
						throw new \RuntimeException( $fetched->error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
					}

					Progress::phase( 'read' );

					$detected = ( new Detector() )->detect( $fetched->file, $source['format'], $source['record'] );
				} catch ( \Throwable $e ) {
					// The source's row says what went wrong with it.
					$fetched->cleanup();
					$draft['errors'][ $id ] = Log::mask( $e->getMessage() );
					/* translators: 1: source name, 2: reason */
					throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), Progress::label( $source ), $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
				}

				$draft['files'][ $id ] = $fetched->file;
				$found[ $id ]          = array_intersect_key( $detected, array_flip( array( 'format', 'record', 'fields', 'suggestion' ) ) ) + array( 'age' => $fetched->age, 'wait' => $fetched->wait );
				unset( $draft['errors'][ $id ] );

				// A source of the form takes what was found, and the suggestion as its mapping: a field of
				// one value another source already fills is not suggested again.
				$others = array_merge( array(), ...array_map( static fn( $s ) => $s['id'] === $id ? array() : array_keys( (array) $s['fields'] ), $draft['profile']['sources'] ) );
				$others = array_merge( $others, array_intersect( array( 'stock', 'in_stock' ), $others ) ? array( 'stock', 'in_stock' ) : array() );

				foreach ( $draft['profile']['sources'] as &$own ) {
					if ( $own['id'] === $id && in_array( $id, $draft['built'], true ) ) {
						$free = array_filter( $detected['suggestion'], static fn( $field ) => 'sku' === $field || ! empty( Profile::targets()[ $field ]['gather'] ) || ! in_array( $field, $others, true ), ARRAY_FILTER_USE_KEY );
						$own  = array_merge( $own, array( 'format' => $detected['format'], 'record' => $detected['record'], 'fields' => $free ) );
					}
				}
				unset( $own );
			}

			$draft['probe']['sources'] = $found;

			Progress::phase( 'join' );

			foreach ( self::join( $draft, $draft['profile']['sources'] ) as $id => $check ) {
				$found[ $id ] = array_merge( $found[ $id ], array( 'join' => $check['key'], 'join_check' => $check ) );

				// A source of the form is joined by the key found, or asks for one.
				foreach ( $draft['profile']['sources'] as &$own ) {
					if ( $own['id'] === $id && in_array( $id, $draft['built'], true ) ) {
						unset( $own['fields']['sku'] );
						$own['fields'] = 'ok' === $check['status'] ? array( 'sku' => $check['path'] ) + $own['fields'] : $own['fields'];
					}
				}
				unset( $own );
			}

			$profile = self::profile( $draft );
			$scans   = array();

			// Every sample read again (the main one first): counts, categories, brands.
			foreach ( $profile->sources as $source ) {
				$id     = $source['id'];
				$file   = (string) $draft['files'][ $id ];
				$source = array_merge( $source, array( 'format' => $found[ $id ]['format'], 'record' => $found[ $id ]['record'] ?? $source['record'] ) );

				$scans[ $id ] = array_merge( $found[ $id ], array( 'role' => $source['role'] ), self::scan( $file, $profile, $source, filesize( $file ) >= self::MAX_BYTES ) );
			}

			self::availability( $scans );
			$draft['probe']['sources']  = $scans;
			$draft['probe']['status']   = 'done';
		} catch ( \Throwable $e ) {
			$draft['probe']['sources'] = $found;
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

			$scans[ $source['id'] ] = self::scan( $file, $profile, $source, filesize( $file ) >= self::MAX_BYTES );
		}

		self::availability( $scans );

		return $scans;
	}

	/**
	 * The scans of a done probe. A sample scanned before the stock values (8.7.4) gets them from its
	 * kept file, in memory only: the draft and its expiry stay as they are, and nothing is fetched.
	 *
	 * @return array<string, array> Scans by source id.
	 * @throws \RuntimeException When such a sample's file is gone: a new fetch is needed.
	 */
	public static function scans( array $draft ): array {
		$found = (array) $draft['probe']['sources'];

		foreach ( (array) $draft['profile']['sources'] as $source ) {
			$id = (string) $source['id'];

			if ( ! isset( $found[ $id ]['fields'] ) || isset( $found[ $id ]['values'] ) ) {
				continue;
			}

			$file = (string) ( $draft['files'][ $id ] ?? '' );

			if ( ! is_readable( $file ) ) {
				throw new \RuntimeException( __( 'Uzorak je nastao prije analize zalihe, a njegova datoteka više nije dostupna. Za provjeru vrijednosti zalihe potreban je novi dohvat (Osvježi uzorak).', 'connect-by-code' ), 410 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			$source  = array_merge( $source, array( 'format' => $found[ $id ]['format'], 'record' => $found[ $id ]['record'] ?? $source['record'] ) );
			$tally   = array();
			$records = 0;
			$until   = microtime( true ) + self::SCAN_SECONDS;
			$cut     = filesize( $file ) >= self::MAX_BYTES;

			try {
				foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
					++$records;
					Stock::tally( $tally, $node->leaves(), (string) ( $source['decimal'] ?? 'auto' ) );

					if ( microtime( true ) > $until ) {
						$cut = true;
						break;
					}
				}
			} catch ( \Throwable $e ) {
				// A cut download ends mid-record; what was read before still counts.
				if ( ! $records ) {
					throw $e;
				}

				$cut = true;
			}

			$found[ $id ]['values'] = self::summaries( $tally, $records );
			$found[ $id ]['cut']    = ! empty( $found[ $id ]['cut'] ) || $cut;
		}

		return $found;
	}

	/**
	 * How each other source joins the main one, from the kept samples: by the key whose values are
	 * skus of the main source. Values decide, never the name alone: a key is taken when the samples
	 * share at least JOIN_MIN of its values and JOIN_SHARE of the smaller sample's, and no other key
	 * with other values comes within JOIN_CLOSE of it; the main sku's name only breaks a tie of keys
	 * with the same values. Values are compared as text (leading zeros count), and a value may
	 * repeat (several rows of one product, e.g. one per image). A source whose sku the profile maps
	 * (to a key of its sample, or with a conversion) keeps it, unless $again; a new source of the
	 * source form (built) is always looked at.
	 *
	 * @param array[] $sources The sources, the main one with the sku spec to match.
	 * @param bool    $again   Look again also where the profile maps a sku (the main sku changed).
	 * @return array<string, array{key: ?int, path: ?string, status: string, matches: int, values: int, paths?: string[]}>
	 *         By source id; key: index into its detected fields when status is ok. status: ok,
	 *         small (a sample has fewer than JOIN_MIN values: too little to be sure), ambiguous
	 *         (two keys, paths, fit nearly as well), few (the samples share too few values) or none
	 *         (no key shares any).
	 */
	public static function join( array $draft, array $sources, bool $again = false ): array {
		$main    = Profile::main( $sources );
		$found   = $draft['probe']['sources'];
		$built   = (array) ( $draft['built'] ?? array() );
		$out     = array();
		$values  = null;
		$sources = array_map( static fn( $s ) => array_merge( $s, array( 'format' => (string) ( $found[ $s['id'] ]['format'] ?? $s['format'] ?? '' ), 'record' => (string) ( $found[ $s['id'] ]['record'] ?? $s['record'] ?? '' ) ) ), $sources );
		$sku     = self::by_id( $sources, $main )['fields']['sku'] ?? null;

		foreach ( $sources as $source ) {
			$fields = (array) ( $found[ $source['id'] ]['fields'] ?? array() );
			$own    = $source['fields']['sku'] ?? null;
			$kept   = null !== $own && ( ! is_string( $own ) || in_array( $own, array_column( $fields, 'path' ), true ) );

			if ( $source['id'] === $main || ! isset( $found[ $source['id'] ] ) || ( ! $again && $kept && ! in_array( $source['id'], $built, true ) ) ) {
				continue;
			}

			$values             ??= self::values( $draft, self::by_id( $sources, $main ) );
			$out[ $source['id'] ] = self::match( $draft, $source, $fields, $values, is_string( $sku ) ? $sku : '' );
		}

		return $out;
	}

	/** One sentence on a join check, for the source list and the mapping. */
	public static function join_text( array $check ): string {
		if ( 'ok' === $check['status'] ) {
			/* translators: 1: key, 2: shared values, 3: values of the source */
			return sprintf( __( 'Spojeno preko ključa %1$s: %2$d od %3$d vrijednosti su šifre glavnog izvora.', 'connect-by-code' ), self::bare( (string) $check['path'] ), $check['matches'], $check['values'] );
		}

		if ( 'small' === $check['status'] ) {
			/* translators: 1: shared values, 2: values needed */
			return sprintf( __( 'Uzorak je premalen za automatsku potvrdu spajanja (zajedničkih vrijednosti: %1$d, potrebno barem %2$d). To ne znači da je izvor neispravan: odaberi ključ koji je šifra proizvoda u ovom izvoru.', 'connect-by-code' ), $check['matches'], self::JOIN_MIN );
		}

		if ( 'ambiguous' === $check['status'] ) {
			/* translators: %s: keys, comma-separated */
			return sprintf( __( 'Više ključeva podjednako odgovara šiframa glavnog izvora (%s). Odaberi koji je šifra proizvoda u ovom izvoru.', 'connect-by-code' ), implode( ', ', array_map( array( self::class, 'bare' ), $check['paths'] ) ) );
		}

		if ( 'few' === $check['status'] ) {
			/* translators: %d: shared values */
			return sprintf( __( 'Uzorci dijele premalo proizvoda (%d) da bi se ključ spajanja odredio pouzdano. Odaberi ključ koji je šifra proizvoda u ovom izvoru.', 'connect-by-code' ), $check['matches'] );
		}

		return __( 'Nijedan ključ ovog izvora nema vrijednosti koje su šifre glavnog izvora: izvori se ne podudaraju. Provjeri izvor ili odaberi ključ ručno.', 'connect-by-code' );
	}

	private static function bare( string $path ): string {
		return (string) preg_replace( '#(^|/)@#', '$1', $path );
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
	 * The key of a source whose values are skus of the main source.
	 *
	 * @param array[]             $fields Its detected fields.
	 * @param array<string, true> $skus   The main source's skus.
	 * @param string              $name   Path of the main sku: breaks a tie.
	 */
	private static function match( array $draft, array $source, array $fields, array $skus, string $name ): array {
		$file  = (string) ( $draft['files'][ $source['id'] ] ?? '' );
		$out   = array( 'key' => null, 'path' => null, 'status' => 'none', 'matches' => 0, 'values' => 0 );
		$seen  = array();
		$tried = array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) && in_array( $f['kind'], array( 'text', 'int', 'ean' ), true ) && $f['fill'] >= 50 );
		$until = microtime( true ) + self::SCAN_SECONDS;

		if ( ! $skus || ! $tried || ! is_readable( $file ) ) {
			return $out;
		}

		try {
			foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $n => $node ) {
				foreach ( $tried as $i => $field ) {
					$value = trim( (string) ( $node->values( $field['path'] )[0] ?? '' ) );

					if ( '' !== $value && mb_strlen( $value ) <= self::JOIN_LENGTH ) {
						$seen[ $i ][ $value ] = true;
					}
				}

				if ( $n + 1 >= self::JOIN_RECORDS || microtime( true ) > $until ) {
					break;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		$ranked = array();

		foreach ( $seen as $i => $list ) {
			$shared = array_intersect_key( $list, $skus );

			if ( $shared ) {
				$ranked[] = array( count( $shared ), $fields[ $i ]['path'] === $name ? 1 : 0, -count( $list ), $i, $shared );
			}
		}

		if ( ! $ranked ) {
			return $out;
		}

		rsort( $ranked );

		[ $hits, , $size, $i, $shared ] = $ranked[0];

		$out  = array( 'key' => null, 'path' => $fields[ $i ]['path'], 'status' => 'few', 'matches' => $hits, 'values' => -$size );
		$sure = static fn( $r ) => $r[0] >= self::JOIN_SHARE * min( -$r[2], count( $skus ) );

		if ( min( -$size, count( $skus ) ) < self::JOIN_MIN ) {
			$out['status'] = 'small';
		} elseif ( $hits >= self::JOIN_MIN && $sure( $ranked[0] ) ) {
			// Another key nearly as good with other values: the name alone does not decide.
			foreach ( array_slice( $ranked, 1 ) as $other ) {
				if ( $other[0] >= self::JOIN_CLOSE * $hits && $sure( $other ) && array_keys( $other[4] ) !== array_keys( $shared ) ) {
					$out['status'] = 'ambiguous';
					$out['paths']  = array( $out['path'], $fields[ $other[3] ]['path'] );
					break;
				}
			}

			if ( 'few' === $out['status'] ) {
				$out['status'] = 'ok';
				$out['key']    = (int) $i;
			}
		}

		return $out;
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
	 * Counts the records (within SCAN_SECONDS) and collects the category tree and the brands' tree
	 * (Categories::brands(): a brand on top, the categories of its products under it; only the brand
	 * when the categories come from another source).
	 *
	 * @param bool $cut The download was cut at MAX_BYTES.
	 * The values of the keys (Stock::summary()), for the stock of the mapping: a key of text with too
	 * many different values (a name) is left out.
	 *
	 * @return array{records: int, cut: bool, categories: array, brands: array<string, array{path: string[], count: int, category: string}>, values: array<string, array>}
	 */
	public static function scan( string $file, Profile $profile, array $source, bool $cut = false ): array {
		// _stocked (in-stock skus) and _leaf (sku → its category) are for availability().
		$out   = array( 'records' => 0, 'cut' => $cut, 'categories' => array(), 'brands' => array(), 'values' => array(), '_stocked' => array(), '_leaf' => array() );
		$tally = array();
		$norm  = new Normalizer( $source, $profile );
		$until = microtime( true ) + self::SCAN_SECONDS;

		try {
			foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
				Progress::step( ++$out['records'] );
				$row  = $norm->normalize( $node );
				Stock::tally( $tally, $node->leaves(), (string) ( $source['decimal'] ?? 'auto' ) );
				$path = (array) ( $row['category_path'] ?? array() );

				$sku   = (string) ( $row['sku'] ?? '' );
				$brand = (string) ( $row['brand'] ?? '' );

				Categories::count( $out['brands'], Categories::branded( $out['brands'], $brand, $path ), false, self::MAX_BRANDS );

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

		$out['values'] = self::summaries( $tally, $out['records'] );

		ksort( $out['categories'] );
		ksort( $out['brands'] );
		$out['brands'] = Categories::by_brand( $out['brands'] );

		return $out;
	}

	/**
	 * Stock::summary() of each key; a key of text with too many different values (a name) is left out.
	 *
	 * @return array<string, array>
	 */
	private static function summaries( array $tally, int $records ): array {
		$out = array();

		foreach ( $tally as $path => $t ) {
			$summary = Stock::summary( $t, $records );

			if ( $summary['values'] || $summary['numbers'] ) {
				$out[ $path ] = $summary;
			}
		}

		return $out;
	}
}
