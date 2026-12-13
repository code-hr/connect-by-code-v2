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
 * Fetching and processing are apart: each source remembers the mapping it was staged with. A source
 * whose mapping changed since is read again from its last valid download (Recent) while the
 * supplier may not be called yet or answers "not modified", and a cycle reads every such source of
 * the supplier locally, also one it does not fetch. The time of the last real fetch stays as it was.
 *
 * A linked source (Profile::links()) is staged as an index of its own (Staging::index()), records
 * it no longer has go once it was read in full; whenever a source of a chain is staged, Resolver
 * adds the linked values to the products again (run after the sources: Cycle, WP-CLI).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Import;

use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Profile\Targets;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Reader\Xml;
use ConnectByCode\Schedule\Lock_Lost;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Source\Archive;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Per_Item;
use ConnectByCode\Source\Recent;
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
	 * @param bool                  $force   Ignore the cached ETag and the kept download (min_interval holds).
	 * @param array<string, string> $files   Local files instead of a source's transport (WP-CLI).
	 * @param Budget|null           $budget  Time and memory of this task; unlimited when null.
	 * @param bool                  $local   Never call the supplier: only a stale source is read again from its kept download.
	 * @return array<int, array> One result per source; status partial: continue in the next task.
	 */
	public function run( Profile $profile, string $only = '', bool $force = false, array $files = array(), ?Budget $budget = null, bool $local = false ): array {
		$state        = Profiles::state( $profile->id );
		$results      = array();
		$this->budget = $budget ?? Budget::unlimited();

		foreach ( $profile->sources as $source ) {
			if ( '' !== $only && $source['id'] !== $only ) {
				continue;
			}

			$results[] = $this->source( $profile, $source, $state, $force, $files[ $source['id'] ] ?? '', $local );

			Profiles::save_state( $profile->id, $state );
			self::settle( $profile, $state );

			if ( 'partial' === end( $results )['status'] ) {
				break;
			}
		}

		if ( ! self::stale( $profile ) ) {
			Alerts::clear( $profile->id, 'mapping' );
		}

		Faults::alert( $profile );

		return $results;
	}

	/**
	 * What of a source decides how its records are read (not how it is fetched): a change means the
	 * staged rows are no longer what the source says.
	 */
	public static function mapping( array $source ): string {
		// The server key, a ZIP's file not chosen, and links and a tree a source has not do not change how records are read.
		return md5( (string) wp_json_encode( array_diff_key( $source, array_flip( array( 'name', 'transport', 'url', 'auth', 'cert', 'host_key', 'min_interval', 'timeout' ) ), array_filter( array( 'entry' => $source['entry'] ?? '', 'link' => $source['link'] ?? array(), 'capture' => $source['capture'] ?? array(), 'tree' => $source['tree'] ?? array() ), static fn( $v ) => '' === $v || array() === $v ) ) ) );
	}

	/**
	 * @return string[] Ids of the supplier's sources staged with another mapping than they have now
	 *                  (or before the mapping was remembered).
	 */
	public static function stale( Profile $profile ): array {
		$state = Profiles::state( $profile->id );

		return array_values(
			array_map(
				static fn( $s ) => $s['id'],
				array_filter( $profile->sources, static fn( $s ) => ( $state['sources'][ $s['id'] ]['mapping'] ?? '' ) !== self::mapping( $s ) )
			)
		);
	}

	/**
	 * Reads that died (a fatal error, a killed process, a restart) are undone: every source still
	 * marked as being written whose read nobody continues ($live: the sources a cycle or a local
	 * pass goes on reading) gets back its last valid rows, and its cursor goes. Then settle().
	 * Only under the supplier's lock (Cycle), so no read of it is running meanwhile.
	 *
	 * @param string[] $live Source ids whose read is under way and goes on.
	 */
	public static function recover( Profile $profile, array $live ): void {
		$state = Profiles::state( $profile->id );
		$dead  = array();

		foreach ( $profile->sources as $source ) {
			$id = $source['id'];

			if ( ! empty( $state['sources'][ $id ]['writing'] ) && ! in_array( $id, $live, true ) ) {
				$dead[] = $id;
			}
		}

		foreach ( $dead as $id ) {
			$resume = (array) ( $state['resume'][ $id ] ?? array() );

			Staging::rollback( self::target( $profile, $profile->source_by_id( $id ) ) );

			foreach ( array( 'file' => 'temporary', 'archive' => 'archived' ) as $file => $temporary ) {
				if ( ! empty( $resume[ $temporary ] ) && '' !== (string) ( $resume[ $file ] ?? '' ) ) {
					wp_delete_file( (string) $resume[ $file ] );
				}
			}

			unset( $state['sources'][ $id ]['writing'], $state['resume'][ $id ] );
			/* translators: %s: source id */
			Log::warning( $profile->id, 'read_undone', sprintf( __( 'Izvor %s: obrada je prekinuta prije kraja (greška PHP-a, prekinut proces ili ponovno pokretanje poslužitelja); vraćeni su posljednji valjani podaci, izvor se čita ponovno u sljedećem ciklusu.', 'connect-by-code' ), $id ) );
		}

		if ( $dead ) {
			Profiles::save_state( $profile->id, $state );
		}

		self::settle( $profile, $state );
	}

	/**
	 * What follows a read once its state recorded it as done (the commit): its undo set goes and a
	 * linked source's index keeps only the rows of that read. Done again after a stop in between.
	 */
	public static function settle( Profile $profile, array &$state ): void {
		$done = false;

		foreach ( $profile->sources as $source ) {
			$own = (array) ( $state['sources'][ $source['id'] ] ?? array() );

			if ( empty( $own['settle'] ) || ! empty( $own['writing'] ) ) {
				continue;
			}

			Staging::commit( self::target( $profile, $source ) );

			// A linked source's index keeps only what its last full read has (in parts of a few thousand rows).
			if ( $source['link'] ) {
				while ( Staging::prune( Staging::index( $profile->id, $source['id'] ), (int) ( $own['index_run'] ?? 0 ), 5000 ) >= 5000 ) {
					continue;
				}
			}

			unset( $state['sources'][ $source['id'] ]['settle'] );
			$done = true;
		}

		if ( $done ) {
			Profiles::save_state( $profile->id, $state );
		}
	}

	private function source( Profile $profile, array $source, array &$state, bool $force, string $file, bool $local ): array {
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

		// A read that stopped before it kept a cursor (it died) is undone before anything else.
		if ( ! $resume && ! empty( $own['writing'] ) ) {
			Staging::rollback( self::target( $profile, $source ) );
			unset( $own['writing'] );
		}

		// The cursor goes on only in the very file it was taken from.
		if ( $resume && ( ! is_readable( (string) $resume['file'] ) || Readers::fingerprint( (string) $resume['file'], (int) ( $resume['from']['offset'] ?? 0 ) ) !== ( $resume['print'] ?? '' ) ) ) {
			$lost = (int) $resume['lost'] + 1;

			// What the broken read wrote goes back before anything else is read.
			Staging::rollback( self::target( $profile, $source ) );
			unset( $own['writing'] );
			$resume = null;

			if ( $lost >= self::MAX_LOST ) {
				$result = $this->stop( $profile->id, $source, $own, $result, 'file_lost', __( 'Privremena datoteka feeda više puta se izgubila između zadataka.', 'connect-by-code' ) );

				$state['sources'][ $source['id'] ] = $own;

				return $result;
			}
		}

		$stale = ( $own['mapping'] ?? '' ) !== self::mapping( $source );
		// When the data was downloaded from the supplier (a kept download keeps its time; an operator's file is none).
		$at = (int) ( $resume['at'] ?? 0 );

		if ( $resume ) {
			$fetched = new Fetched( Fetched::OK, (string) $resume['file'], (bool) $resume['temporary'] );

			if ( '' !== (string) ( $resume['archive'] ?? '' ) ) {
				$fetched->archive = new Fetched( Fetched::OK, (string) $resume['archive'], (bool) $resume['archived'] );
			}
		} else {
			$asked = 0;

			if ( '' !== $file ) {
				$fetched = File::open( $file );
			} elseif ( Per_Item::is( $source ) ) {
				// One product at a time: the products due are asked (not in a local pass), then every kept answer is read.
				if ( ! $local ) {
					$run   = Per_Item::fetch( $source, $profile, $this->budget );
					$asked = $run['asked'];

					if ( '' !== $run['error'] ) {
						Log::warning( $profile->id, 'items_stopped', $source['id'] . ': ' . $run['error'] );
					}
				}

				// No answer kept yet (no product linked, or none asked): nothing to read, nothing failed.
				if ( ! Per_Item::counts( $profile->id, $source['id'] )[1] ) {
					return array_merge( $result, array( 'status' => 'skipped', 'message' => '' !== ( $run['error'] ?? '' ) ? $run['error'] : __( 'Podaci po proizvodu još nisu dohvaćeni: dohvaćaju se za povezane proizvode u ciklusu sadržaja.', 'connect-by-code' ) ) );
				}

				if ( ! $stale && Per_Item::version( $profile->id, $source['id'] ) === ( $own['items'] ?? '' ) ) {
					return array_merge( $result, $local || '' !== ( $run['error'] ?? '' ) ? array( 'status' => 'skipped', 'message' => (string) ( $run['error'] ?? '' ) ) : array( 'status' => 'not_modified', 'message' => __( 'Nema novih podataka proizvoda.', 'connect-by-code' ) ) );
				}

				$fetched = Per_Item::local( $source, $profile );
			} elseif ( $local && 'file' !== $source['transport'] ) {
				if ( ! $stale ) {
					return array_merge( $result, array( 'status' => 'skipped' ) );
				}

				$fetched = new Fetched( Fetched::WAIT );
			} else {
				$fetched = Sources::fetch( $source, $profile, $force ? array() : $own, empty( $own['fetched'] ) ? Sources::FIRST : '', $force );
			}

			// The supplier may not be called (or did not change) but the mapping did: its last valid download is read again.
			$again = $stale && '' === $file && ! Per_Item::is( $source ) && in_array( $fetched->status, array( Fetched::WAIT, Fetched::NOT_MODIFIED ), true );

			if ( $again ) {
				$fetched = Recent::kept( Recent::key( $source, $profile ), 0 ) ?? $this->unread( $profile->id, $source, $fetched );
			}

			if ( Fetched::WAIT === $fetched->status ) {
				return array_merge( $result, array( 'status' => 'skipped', 'message' => $fetched->error ) );
			}

			// Reading the last download again moves no fetch time; a source new to the supplier gets its copy's real one.
			$at = '' === $file && ( ! $again || empty( $own['fetched'] ) ) ? time() - $fetched->age : 0;
			// A source read one product at a time is downloaded when its run asked for products; its kept answers are no download.
			$at = Per_Item::is( $source ) && '' === $file ? ( $asked ? time() : 0 ) : $at;

			// A ZIP: the source's file of it is read, the archive kept (a broken one fails the source, nothing replaced).
			$fetched = Archive::open( $fetched, $source );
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

				if ( 'partial' === $result['status'] ) {
					$state['resume'][ $source['id'] ]['at'] = $at;
				}

				if ( 'ok' === $result['status'] ) {
					$own['mapping'] = self::mapping( $source );

					if ( Per_Item::is( $source ) ) {
						$own['items'] = Per_Item::version( $profile->id, $source['id'] );
					}

					// The last valid download of a supplier's source, read again when the mapping changes (one read a product at a time keeps its answers).
					if ( '' === $file && ! $fetched->age && 'file' !== $source['transport'] && ! Per_Item::is( $source ) ) {
						Recent::keep( Recent::key( $source, $profile ), $fetched );
					}

					if ( '' !== $file ) {
						/* translators: 1: source id, 2: file name */
						Log::info( $profile->id, 'read_file', sprintf( __( 'Izvor %1$s obrađen je iz datoteke %2$s koju je dao operater; to nije dohvat od dobavljača, vrijeme zadnjeg dohvata i ograničenje poziva ostaju.', 'connect-by-code' ), $source['id'], wp_basename( $file ) ) );
					} elseif ( $fetched->age && $stale ) {
						/* translators: 1: source id, 2: date and time of the download */
						Log::info( $profile->id, 'read_kept', sprintf( __( 'Izvor %1$s ponovno je obrađen prema novom mapiranju iz lokalne kopije dohvaćene %2$s, bez poziva dobavljaču.', 'connect-by-code' ), $source['id'], wp_date( 'j.n.Y. H:i', time() - $fetched->age ) ) );
					} elseif ( $fetched->age ) {
						/* translators: 1: source id, 2: date and time of the download */
						Log::info( $profile->id, 'read_kept', sprintf( __( 'Izvor %1$s obrađen je iz preuzimanja iste adrese dohvaćenog %2$s za drugi izvor, bez novog poziva dobavljaču.', 'connect-by-code' ), $source['id'], wp_date( 'j.n.Y. H:i', time() - $fetched->age ) ) );
					}
				}
			}
		} finally {
			if ( 'partial' !== $result['status'] ) {
				$fetched->cleanup();
			}
		}

		// The last successful download from the supplier (staged without error, or unchanged): the
		// schedule counts from it (Scheduler::due()); a failed call counts only as a call (Recent).
		if ( $at && in_array( $result['status'], array( 'ok', 'not_modified' ), true ) ) {
			$own['fetched'] = max( (int) ( $own['fetched'] ?? 0 ), $at );
		}

		$state['sources'][ $source['id'] ] = $own;

		$result['seconds'] = round( microtime( true ) - $started, 2 );
		$result['memory']  = memory_get_peak_usage( true );

		return $result;
	}

	/**
	 * @param array $resume Where an earlier task stopped: file, its reader's cursor (from) bound to it (print), run, records, skipped, counts.
	 * @param int   $lost   Downloads of this source lost between tasks so far.
	 */
	private function stage( Profile $profile, array $source, array &$state, array &$own, Fetched $fetched, array $result, array $resume, int $lost ): array {
		$linked     = (bool) $source['link'];
		$catalog    = 'catalog' === $source['role'] && ! $linked;
		$run        = (int) ( $resume['run'] ?? ( $linked ? (int) ( $own['index_run'] ?? 0 ) + 1 : ( $catalog ? (int) $state['run'] + 1 : max( 1, (int) $state['run'] ) ) ) );
		$normalizer = new Normalizer( $source, $profile );
		$main       = Profile::main( $profile->sources );
		// What a row keeps: every source's fields, a linked one's as it gives them (a tree: category_label too).
		$all        = array_merge( ...array_map( static fn( $s ) => $s['link'] ? Resolver::fields( $s ) : ( new Normalizer( $s, $profile ) )->mapped(), $profile->sources ) );
		$staging    = $linked
			? new Staging( self::target( $profile, $source ), $source['id'], $run, true, $normalizer->mapped(), '', array(), true, $normalizer->ruled() )
			: new Staging( $profile->id, $source['id'], $run, $catalog, $normalizer->mapped(), $main !== $source['id'] && ! empty( $state['sources'][ $main ]['good_count'] ) ? $main : '', $all, false, $normalizer->ruled() );
		$file       = $fetched->file;

		$staging->guard = true;

		// Marked before the first row changes, durably: a read that dies is undone by the next task (recover()).
		if ( ! $resume ) {
			Staging::commit( self::target( $profile, $source ) );

			$own['writing']                    = $run;
			$state['sources'][ $source['id'] ] = $own;
			Profiles::save_state( $profile->id, $state );
		}

		// Whatever stops this read below leaves the rows as they were before it.
		$undo = static function ( array $failed ) use ( $profile, $source, &$own ): array {
			Staging::rollback( self::target( $profile, $source ) );
			unset( $own['writing'] );

			return $failed;
		};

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

			// An HTML page or a message instead of the feed fails the source (blocked; nothing is withdrawn, the kept copy stays).
			if ( ! $resume ) {
				Readers::check( $file, $format );
			}

			foreach ( $reader->records( $file, $source, (array) ( $resume['from'] ?? array() ) ) as $cursor => $node ) {
				Progress::step( ++$result['records'] );

				$record = $normalizer->normalize( $node );

				if ( null === $record ) {
					++$result['skipped'];
				} else {
					$staging->add( $record );
				}

				if ( 0 === $result['records'] % self::CHECK && $this->budget->over() ) {
					$state['resume'][ $source['id'] ] = array(
						'file'      => $file,
						'temporary' => $fetched->temporary,
						'archive'   => $fetched->archive ? $fetched->archive->file : '',
						'archived'  => $fetched->archive && $fetched->archive->temporary,
						'from'      => $cursor,
						'print'     => Readers::fingerprint( $file, (int) $cursor['offset'] ),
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
		} catch ( Lock_Lost $e ) {
			// Another job holds the supplier now: nothing undone or saved here; it recovers this read.
			throw $e;
		} catch ( \Throwable $e ) {
			$result = array_merge( $result, $staging->counts );

			return $undo( $this->stop( $profile->id, $source, $own, $result, 'read_failed', $e->getMessage() ) );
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
			'currency'  => __( 'nije troslovna oznaka valute', 'connect-by-code' ),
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
			// No record at all says why (another path, a message, an empty source); records without a sku are another case.
			return $undo( $this->stop( $profile->id, $source, $own, $result, 'empty_feed', 0 === $result['records'] ? Readers::nothing( $file, $format, (string) $source['record'] ) : __( 'Feed nema nijedan zapis sa šifrom.', 'connect-by-code' ) ) );
		}

		if ( $last > 0 && $staged < $last * self::MIN_SHARE ) {
			/* translators: 1: previous count, 2: current count */
			return $undo( $this->stop( $profile->id, $source, $own, $result, 'count_drop', sprintf( __( 'Broj zapisa pao je s %1$d na %2$d. Podaci ovog izvora ne mijenjaju se dok se feed ne oporavi.', 'connect-by-code' ), $last, $staged ) ) );
		}

		if ( isset( $result['joined'] ) ) {
			$share = $result['joined'] / $staged;
			$was   = (float) ( $own['good_join'] ?? 0 );

			if ( 0 === $result['joined'] || $share < $was * self::MIN_SHARE ) {
				/* translators: 1: share now, 2: share of the last good fetch */
				$why = 0 === $result['joined'] ? __( 'Nijedna šifra ovog izvora ne postoji u glavnom izvoru.', 'connect-by-code' ) : sprintf( __( 'Samo %1$d %% šifri ovog izvora postoji u glavnom izvoru (prije %2$d %%).', 'connect-by-code' ), round( 100 * $share ), round( 100 * $was ) );

				return $undo( $this->stop( $profile->id, $source, $own, $result, 'join_drop', $why . ' ' . __( 'Podaci ovog izvora ne mijenjaju se; provjeri ključ spajanja na tabu Mapiranje.', 'connect-by-code' ) ) );
			}

			$own['good_join'] = $share;
		}

		// Done: committed with the state that records it (run()); its undo set and the index's old rows go after that (settle()).
		$own['good_count'] = $staged;
		$own['blocked']    = '';
		$own['settle']     = true;
		unset( $own['error'], $own['failed'], $own['writing'] );

		if ( $linked ) {
			$own['index_run'] = $run;
		}

		// The products take the linked values again (Resolver), from this source or through it.
		if ( $linked || $source['capture'] ) {
			Resolver::again( $state );
		}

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

	/** Where a source's rows are staged: the supplier's products, or a linked source's own index. */
	private static function target( Profile $profile, array $source ): string {
		return $source['link'] ? Staging::index( $profile->id, $source['id'] ) : $profile->id;
	}

	/**
	 * A stale source with no kept download: why its new mapping waits for the next fetch.
	 */
	private function unread( string $supplier, array $source, Fetched $fetched ): Fetched {
		/* translators: 1: source id, 2: why it was not fetched now */
		$message = sprintf( __( 'Mapiranje izvora %1$s je promijenjeno, a lokalna kopija zadnjeg dohvata ne postoji; nove vrijednosti upisuju se nakon sljedećeg dohvata. %2$s', 'connect-by-code' ), $source['id'], Fetched::WAIT === $fetched->status ? $fetched->error : '' );

		Alerts::set( $supplier, 'mapping', trim( $message ) );
		Log::warning( $supplier, 'stale_mapping', trim( $message ) );

		return Fetched::NOT_MODIFIED === $fetched->status ? $fetched : new Fetched( Fetched::WAIT, '', false, trim( $message ) );
	}

	/**
	 * Logs, marks the source blocked and leaves staged rows and the catalog as they are.
	 */
	private function stop( string $supplier, array $source, array &$own, array $result, string $event, string $message ): array {
		$message        = Log::mask( $message );
		$own['blocked'] = $event;
		$own['error']   = $message;
		$own['failed']  = (int) ( $own['failed'] ?? 0 ) ?: time();

		// The next fetch downloads the whole feed: a 304 would keep the source blocked forever.
		unset( $own['etag'], $own['modified'] );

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
