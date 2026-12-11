<?php
/**
 * Fetches a supplier's sources and stages them: transport → reader → normalizer → staging.
 *
 * Guard: a failed or empty response, a parse error, a record count under half of the last good
 * run, or another source than the main one whose skus the main source has (its join) fall under
 * half of the last good share, or to none, stops the source with a log entry and marks it blocked. Staging never deletes, and step 3
 * does not apply a blocked source, so the shop's catalog is never removed or hidden.
 *
 * With a time budget a large feed is staged over several tasks: the downloaded file stays in the
 * temp folder and the next task skips the records already staged (parsing only) and goes on. A file
 * lost between tasks is downloaded again; lost MAX_LOST times in a row, the fetch counts as failed.
 * Records of one sku that are far apart in the feed and fall into different tasks are not merged.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Reader\Xml;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Sources;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Fetcher {

	/** A source whose count falls below this share of the last good count is stopped. */
	public const MIN_SHARE = 0.5;

	/** Downloads lost between tasks in a row before the fetch counts as failed. */
	public const MAX_LOST = 3;

	/** Records between two budget checks. */
	private const CHECK = 200;

	private Budget $budget;

	/**
	 * @param Profile               $profile The supplier.
	 * @param string                $only    One source id, or every source.
	 * @param bool                  $force   Ignore min_interval and the cached ETag.
	 * @param array<string, string> $files   Local files instead of a source's transport (WP-CLI).
	 * @param Budget|null           $budget  Time and memory of this task; unlimited when null.
	 * @return array<int, array> One result per source; status partial: continue in the next task.
	 */
	public function run( Profile $profile, string $only = '', bool $force = false, array $files = array(), ?Budget $budget = null ): array {
		$state        = Profiles::state( $profile->id );
		$results      = array();
		$this->budget = $budget ?? Budget::unlimited();

		foreach ( $profile->sources as $source ) {
			if ( '' !== $only && $source['id'] !== $only ) {
				continue;
			}

			$results[] = $this->source( $profile, $source, $state, $force, $files[ $source['id'] ] ?? '' );

			Profiles::save_state( $profile->id, $state );

			if ( 'partial' === end( $results )['status'] ) {
				break;
			}
		}

		return $results;
	}

	private function source( Profile $profile, array $source, array &$state, bool $force, string $file ): array {
		$started = microtime( true );
		$own     = (array) ( $state['sources'][ $source['id'] ] ?? array() );
		$result  = array(
			'source'  => $source['id'],
			'status'  => 'ok',
			'message' => '',
			'records' => 0,
			'skipped' => 0,
		);

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}

		$resume = $state['resume'][ $source['id'] ] ?? null;
		$lost   = 0;

		unset( $state['resume'][ $source['id'] ] );

		if ( $resume && ! is_readable( (string) $resume['file'] ) ) {
			$lost   = (int) $resume['lost'] + 1;
			$resume = null;

			if ( $lost >= self::MAX_LOST ) {
				$result = $this->stop( $profile->id, $source, $own, $result, 'file_lost', __( 'Privremena datoteka feeda više puta se izgubila između zadataka.', 'connect-by-code' ) );

				$state['sources'][ $source['id'] ] = $own;

				return $result;
			}
		}

		if ( $resume ) {
			$fetched = new Fetched( Fetched::OK, (string) $resume['file'], (bool) $resume['temporary'] );
		} else {
			$fetched = '' !== $file ? File::open( $file ) : Sources::fetch( $source, $profile, $force ? array() : $own, empty( $own['fetched'] ) ? Sources::FIRST : '', $force );

			if ( Fetched::WAIT === $fetched->status ) {
				return array_merge( $result, array( 'status' => 'skipped', 'message' => $fetched->error ) );
			}

			$own['fetched'] = time();
		}

		try {
			if ( Fetched::NOT_MODIFIED === $fetched->status ) {
				$result = array_merge( $result, array( 'status' => 'not_modified', 'message' => __( 'Feed se nije promijenio od zadnjeg dohvata.', 'connect-by-code' ) ) );
			} elseif ( ! $fetched->ok() ) {
				$result = $this->stop( $profile->id, $source, $own, $result, 'fetch_failed', $fetched->error );
			} else {
				$own['etag']     = $resume ? $own['etag'] ?? '' : $fetched->etag;
				$own['modified'] = $resume ? $own['modified'] ?? '' : $fetched->modified;
				$result          = $this->stage( $profile, $source, $state, $own, $fetched, $result, (array) $resume, $lost );
			}
		} finally {
			if ( 'partial' !== $result['status'] ) {
				$fetched->cleanup();
			}
		}

		$state['sources'][ $source['id'] ] = $own;

		$result['seconds'] = round( microtime( true ) - $started, 2 );
		$result['memory']  = memory_get_peak_usage( true );

		return $result;
	}

	/**
	 * @param array $resume Where an earlier task stopped: file, offset, run, records, skipped, counts.
	 * @param int   $lost   Downloads of this source lost between tasks so far.
	 */
	private function stage( Profile $profile, array $source, array &$state, array &$own, Fetched $fetched, array $result, array $resume, int $lost ): array {
		$catalog    = 'catalog' === $source['role'];
		$run        = (int) ( $resume['run'] ?? ( $catalog ? (int) $state['run'] + 1 : max( 1, (int) $state['run'] ) ) );
		$normalizer = new Normalizer( $source, $profile );
		$main       = Profile::main( $profile->sources );
		$staging    = new Staging( $profile->id, $source['id'], $run, $catalog, $normalizer->mapped(), $main !== $source['id'] && ! empty( $state['sources'][ $main ]['good_count'] ) ? $main : '' );
		$file       = $fetched->file;
		$offset     = (int) ( $resume['offset'] ?? 0 );
		$index      = 0;

		if ( $catalog && ! $resume ) {
			// Taken before reading, so two runs never share a number even when this one fails.
			$state['run'] = $run;
		}

		if ( $resume ) {
			$staging->counts   = $resume['counts'];
			$result['records'] = (int) $resume['records'];
			$result['skipped'] = (int) $resume['skipped'];
		}

		Progress::phase( 'read', (int) ( $own['good_count'] ?? 0 ) );
		Progress::step( $result['records'] );

		try {
			$format = '' !== $source['format'] ? $source['format'] : Readers::sniff( $file );
			$reader = Readers::make( $format );

			foreach ( $reader->records( $file, $source ) as $node ) {
				if ( $index++ < $offset ) {
					continue;
				}

				Progress::step( ++$result['records'] );

				$record = $normalizer->normalize( $node );

				if ( null === $record ) {
					++$result['skipped'];
				} else {
					$staging->add( $record );
				}

				if ( 0 === $index % self::CHECK && $this->budget->over() ) {
					$state['resume'][ $source['id'] ] = array(
						'file'      => $file,
						'temporary' => $fetched->temporary,
						'offset'    => $index,
						'run'       => $run,
						'records'   => $result['records'],
						'skipped'   => $result['skipped'],
						'counts'    => $staging->finish(),
						'lost'      => $lost,
					);

					return array_merge( $result, array( 'status' => 'partial' ) );
				}
			}

			$result = array_merge( $result, $staging->finish() );
		} catch ( \Throwable $e ) {
			$result = array_merge( $result, $staging->counts );

			return $this->stop( $profile->id, $source, $own, $result, 'read_failed', $e->getMessage() );
		}

		if ( $reader instanceof Xml && $reader->converted ) {
			/* translators: %s: source id */
			Log::warning( $profile->id, 'invalid_utf8', sprintf( __( 'Izvor %s nije ispravan UTF-8; neispravni dijelovi pročitani su kao Windows-1250.', 'connect-by-code' ), $source['id'] ) );
		}

		if ( $normalizer->msrp_vat_unknown ) {
			/* translators: %s: source id */
			Log::warning( $profile->id, 'msrp_vat_unknown', sprintf( __( 'Izvor %s mapira preporučenu cijenu, ali ne kaže uključuje li PDV (msrp_vat_included). Preporučena cijena se ne sprema.', 'connect-by-code' ), $source['id'] ) );
		}

		foreach ( $normalizer->ambiguous as $field => $info ) {
			Log::warning(
				$profile->id,
				'ambiguous_decimal',
				/* translators: 1: source id, 2: field, 3: count, 4: examples */
				sprintf( __( 'Izvor %1$s, polje %2$s: %3$d vrijednosti mogu biti i tisuće i decimale (npr. %4$s). Pročitane su kao decimale; u profilu postavite decimal: comma ili dot.', 'connect-by-code' ), $source['id'], $field, $info['count'], implode( ', ', $info['examples'] ) )
			);
		}

		$why = array(
			'number'    => __( 'nije broj', 'connect-by-code' ),
			'unit'      => __( 'nepoznata jedinica', 'connect-by-code' ),
			'no_unit'   => __( 'nema jedinice', 'connect-by-code' ),
			'vat_rate'  => __( 'nema stope PDV-a', 'connect-by-code' ),
			'tag'       => __( 'nije valjana oznaka', 'connect-by-code' ),
			'class'     => __( 'trgovina nema takvu klasu dostave', 'connect-by-code' ),
			'ambiguous' => __( 'odgovara više klasa dostave', 'connect-by-code' ),
			'email'     => __( 'nije valjana e-adresa', 'connect-by-code' ),
			'choice'    => __( 'nije jedna od vrijednosti polja', 'connect-by-code' ),
			'bool'      => __( 'nije da ili ne', 'connect-by-code' ),
		);

		foreach ( $normalizer->skipped as $field => $reasons ) {
			foreach ( $reasons as $reason => $info ) {
				Log::warning(
					$profile->id,
					'skipped_value',
					/* translators: 1: source id, 2: field, 3: count, 4: reason, 5: examples */
					sprintf( __( 'Izvor %1$s, polje %2$s: %3$d vrijednosti nisu upisane (%4$s, npr. %5$s). Postojeći proizvodi zadržavaju prethodnu vrijednost, novi ostaju bez nje.', 'connect-by-code' ), $source['id'], Profile::targets( Targets::is( (string) $field ) )[ $field ]['label'] ?? $field, $info['count'], $why[ $reason ], implode( ', ', $info['examples'] ) )
				);
			}
		}

		$unknown = array(
			'missing'  => __( 'zapis nema ključ', 'connect-by-code' ),
			'empty'    => __( 'prazna vrijednost', 'connect-by-code' ),
			'negative' => __( 'negativna količina bez pravila', 'connect-by-code' ),
			'number'   => __( 'broj bez pravila', 'connect-by-code' ),
			'value'    => __( 'vrijednost bez pravila', 'connect-by-code' ),
		);

		// Unknown stock is never sold: the product is out of stock until the feed says more.
		foreach ( $normalizer->unknown as $reason => $info ) {
			Log::warning(
				$profile->id,
				'unknown_stock',
				/* translators: 1: source id, 2: count, 3: reason, 4: examples */
				sprintf( __( 'Izvor %1$s, zaliha: %2$d zapisa ima nepoznatu vrijednost (%3$s%4$s). Ti proizvodi nisu dostupni za kupnju dok ne stigne poznata vrijednost; vrijednost možeš dodati u pravila zalihe na tabu Mapiranje.', 'connect-by-code' ), $source['id'], $info['count'], $unknown[ $reason ], $info['examples'] ? ', ' . __( 'npr.', 'connect-by-code' ) . ' ' . implode( ', ', $info['examples'] ) : '' ),
				array( 'reason' => $reason, 'count' => $info['count'], 'examples' => $info['examples'] )
			);
		}

		$staged = $result['records'] - $result['skipped'];
		$last   = (int) ( $own['good_count'] ?? 0 );

		if ( 0 === $staged ) {
			return $this->stop( $profile->id, $source, $own, $result, 'empty_feed', __( 'Feed nema nijedan zapis sa šifrom.', 'connect-by-code' ) );
		}

		if ( $last > 0 && $staged < $last * self::MIN_SHARE ) {
			/* translators: 1: previous count, 2: current count */
			return $this->stop( $profile->id, $source, $own, $result, 'count_drop', sprintf( __( 'Broj zapisa pao je s %1$d na %2$d. Uvoz je zaustavljen, katalog se ne mijenja dok se feed ne oporavi.', 'connect-by-code' ), $last, $staged ) );
		}

		if ( isset( $result['joined'] ) ) {
			$share = $result['joined'] / $staged;
			$was   = (float) ( $own['good_join'] ?? 0 );

			if ( 0 === $result['joined'] || $share < $was * self::MIN_SHARE ) {
				/* translators: 1: share now, 2: share of the last good fetch */
				$why = 0 === $result['joined'] ? __( 'Nijedna šifra ovog izvora ne postoji u glavnom izvoru.', 'connect-by-code' ) : sprintf( __( 'Samo %1$d %% šifri ovog izvora postoji u glavnom izvoru (prije %2$d %%).', 'connect-by-code' ), round( 100 * $share ), round( 100 * $was ) );

				return $this->stop( $profile->id, $source, $own, $result, 'join_drop', $why . ' ' . __( 'Uvoz je zaustavljen i cijene se ne pišu; provjeri ključ spajanja na tabu Mapiranje.', 'connect-by-code' ) );
			}

			$own['good_join'] = $share;
		}

		$own['good_count'] = $staged;
		$own['blocked']    = '';

		Alerts::clear( $profile->id, 'blocked' );

		if ( $catalog ) {
			$state['good_run'] = $run;
		}

		if ( $result['skipped'] > 0 ) {
			/* translators: 1: source id, 2: count */
			Log::warning( $profile->id, 'records_without_sku', sprintf( __( 'Izvor %1$s: %2$d zapisa bez šifre je preskočeno.', 'connect-by-code' ), $source['id'], $result['skipped'] ) );
		}

		Log::info(
			$profile->id,
			'fetched',
			/* translators: 1: source id, 2: records, 3: new, 4: changed, 5: unchanged */
			sprintf( __( 'Izvor %1$s: %2$d zapisa, novih %3$d, promijenjenih %4$d, nepromijenjenih %5$d.', 'connect-by-code' ), $source['id'], $staged, $result['new'], $result['content'] + $result['offer'], $result['unchanged'] ),
			array_intersect_key( $result, array_flip( array( 'new', 'content', 'offer', 'unchanged', 'skipped' ) ) )
		);

		return $result;
	}

	/**
	 * Logs, marks the source blocked and leaves staged rows and the catalog as they are.
	 */
	private function stop( string $supplier, array $source, array &$own, array $result, string $event, string $message ): array {
		$message        = Log::mask( $message );
		$own['blocked'] = $event;

		// The next fetch downloads the whole feed: a 304 would keep the source blocked forever.
		unset( $own['etag'], $own['modified'] );

		/* translators: 1: source id, 2: reason */
		Alerts::set( $supplier, 'blocked', sprintf( __( 'Izvor %1$s je blokiran: %2$s', 'connect-by-code' ), $source['id'], $message ) );

		/* translators: 1: source id, 2: reason */
		Log::error( $supplier, $event, sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), $source['id'], $message ) );

		return array_merge(
			$result,
			array(
				'status'  => 'failed',
				'message' => $message,
			)
		);
	}
}
