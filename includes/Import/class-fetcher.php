<?php
/**
 * Fetches a supplier's sources and stages them: transport → reader → normalizer → staging.
 *
 * Guard: a failed or empty response, a parse error, or a record count under half of the last good
 * run stops the source with a log entry and marks it blocked. Staging never deletes, and step 3
 * does not apply a blocked source, so the shop's catalog is never removed or hidden.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Reader\Xml;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Sources;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Fetcher {

	/** A source whose count falls below this share of the last good count is stopped. */
	public const MIN_SHARE = 0.5;

	/**
	 * @param Profile               $profile The supplier.
	 * @param string                $only    One source id, or every source.
	 * @param bool                  $force   Ignore min_interval and the cached ETag.
	 * @param array<string, string> $files   Local files instead of a source's transport (WP-CLI).
	 * @return array<int, array> One result per source.
	 */
	public function run( Profile $profile, string $only = '', bool $force = false, array $files = array() ): array {
		$state   = Profiles::state( $profile->id );
		$results = array();

		foreach ( $profile->sources as $source ) {
			if ( '' !== $only && $source['id'] !== $only ) {
				continue;
			}

			$results[] = $this->source( $profile, $source, $state, $force, $files[ $source['id'] ] ?? '' );

			Profiles::save_state( $profile->id, $state );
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

		$wait = (int) ( $own['fetched'] ?? 0 ) + $source['min_interval'] - time();

		if ( ! $force && $wait > 0 && '' === $file ) {
			/* translators: %d: seconds */
			return array_merge( $result, array( 'status' => 'skipped', 'message' => sprintf( __( 'min_interval: sljedeći dohvat za %d s', 'connect-by-code' ), $wait ) ) );
		}

		$fetched = '' !== $file ? File::open( $file ) : Sources::make( $source['transport'] )->fetch( $source, $profile, $force ? array() : $own );

		$own['fetched'] = time();

		try {
			if ( Fetched::NOT_MODIFIED === $fetched->status ) {
				$result = array_merge( $result, array( 'status' => 'not_modified', 'message' => __( 'Feed se nije promijenio (304).', 'connect-by-code' ) ) );
			} elseif ( ! $fetched->ok() ) {
				$result = $this->stop( $profile->id, $source, $own, $result, 'fetch_failed', $fetched->error );
			} else {
				$own['etag']     = $fetched->etag;
				$own['modified'] = $fetched->modified;
				$result          = $this->stage( $profile, $source, $state, $own, $fetched->file, $result );
			}
		} finally {
			$fetched->cleanup();
		}

		$state['sources'][ $source['id'] ] = $own;

		$result['seconds'] = round( microtime( true ) - $started, 2 );
		$result['memory']  = memory_get_peak_usage( true );

		return $result;
	}

	private function stage( Profile $profile, array $source, array &$state, array &$own, string $file, array $result ): array {
		$catalog    = 'catalog' === $source['role'];
		$run        = $catalog ? (int) $state['run'] + 1 : max( 1, (int) $state['run'] );
		$normalizer = new Normalizer( $source, $profile );
		$staging    = new Staging( $profile->id, $source['id'], $run, $catalog, $normalizer->mapped() );

		if ( $catalog ) {
			// Taken before reading, so two runs never share a number even when this one fails.
			$state['run'] = $run;
		}

		try {
			$format = '' !== $source['format'] ? $source['format'] : Readers::sniff( $file );
			$reader = Readers::make( $format );

			foreach ( $reader->records( $file, $source ) as $node ) {
				++$result['records'];

				$record = $normalizer->normalize( $node );

				if ( null === $record ) {
					++$result['skipped'];
					continue;
				}

				$staging->add( $record );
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

		$staged = $result['records'] - $result['skipped'];
		$last   = (int) ( $own['good_count'] ?? 0 );

		if ( 0 === $staged ) {
			return $this->stop( $profile->id, $source, $own, $result, 'empty_feed', __( 'Feed nema nijedan zapis sa šifrom.', 'connect-by-code' ) );
		}

		if ( $last > 0 && $staged < $last * self::MIN_SHARE ) {
			/* translators: 1: previous count, 2: current count */
			return $this->stop( $profile->id, $source, $own, $result, 'count_drop', sprintf( __( 'Broj zapisa pao je s %1$d na %2$d. Uvoz je zaustavljen, katalog se ne mijenja dok se feed ne oporavi.', 'connect-by-code' ), $last, $staged ) );
		}

		$own['good_count'] = $staged;
		$own['blocked']    = '';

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
