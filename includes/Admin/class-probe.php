<?php
/**
 * The wizard's draft and its probe (also the sample of the supplier page's tabs Povezivanje and
 * Mapiranje). The draft (transient, one per wizard run, bound to the user) holds the profile being
 * built and its variable values, encrypted; "built" lists the sources made with the source form
 * (Source_Edit), whose mapping the probe suggests.
 *
 * The probe is a chain of Action Scheduler tasks, each within its Budget, that carries its work
 * from one task to the next (a temp file) until every source is wholly downloaded and wholly read:
 * a source it has no download of yet is fetched in full (Sources, PROBE: no size or time cap but
 * the transport's own safety limits, which fail); Detector reads all its records (an exact count,
 * every key, a key that first appears on the last record too), and with a known mapping the same
 * pass also scans it: the categories, the brands and the values of every key (for the stock). A
 * source of the form gets its mapping, another source than the main one its join key (join()),
 * then the mapping's example product is found in every source (examples()), and then its scan. A scan is kept by what it was read with (scan_key()), so another step or a
 * mapping that changes none of its fields reads nothing; another mapping (preview(): the wizard's step
 * Mapiranje) or another main sku (join) queues the probe again for only that, from the files it
 * has. Once all of a source was read without error its download is kept (Recent), so the first
 * import starts from it without calling the supplier. Nothing reaches cbc_feed.
 *
 * A task goes on from where the last one stopped: a pass from its reader's cursor (walk()), a
 * download from its last byte where the transport can do that safely (download()). One task of a
 * probe runs at a time (its lock); one the host ended is taken up again while the wizard follows
 * the probe (watch()).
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
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\Http;
use ConnectByCode\Source\Recent;
use ConnectByCode\Source\Sources;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Probe {

	public const HOOK = 'cbc_probe';

	public const DRAFT = 'cbc_wizard_';

	/** A probe before 8.7.7.1 cut its download here: such a file may be a part of the feed. */
	private const OLD_CAP = 50 * 1024 * 1024;

	/** Records read between two checks of the task's budget. */
	private const CHECK = 200;

	/** Attempts at one source's download (a transfer that broke off is tried again, going on from its part). */
	private const TRIES = 3;

	/** Times the probe goes on after its task was ended by the host before it fails. */
	private const REVIVE = 5;

	/** Seconds a queued task may wait to start before background tasks count as not running. */
	private const STALL = 900;

	/** Rows of a category tree: more is not a shop's tree (a clear error, never a part of it). */
	private const MAX_CATEGORIES = 20000;

	/** Rows of the brands' tree (brands and their categories). */
	private const MAX_BRANDS = 100000;

	/** Products of the main source the mapping shows as its example (the most representative one). */
	private const POOL = 1;

	/** Characters of an example value kept, and values of a key (a list, pairs). */
	private const EXAMPLE_LENGTH = 160;

	private const EXAMPLE_VALUES = 20;

	/** Share of the smaller side's distinct values that both share, for a join to be taken. */
	private const JOIN_SHARE = 0.8;

	/** Shared values a join needs at least (fewer only when a source has fewer). */
	private const JOIN_MIN = 10;

	/** Share of the best key's shared values another key has when the two are too close to choose. */
	private const JOIN_CLOSE = 0.9;

	/** Longest value a key may have. */
	private const JOIN_LENGTH = 64;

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

	/**
	 * Stores the draft and queues its probe: what it has no download of is fetched, the rest read
	 * again only where the mapping changed.
	 *
	 * @param array $ask What to read for: scan (sources with another mapping, preview()) or join
	 *                   (sources with another main sku, Wizard::join()); none: the draft's profile.
	 */
	public static function queue( string $token, array $draft, array $ask = array() ): void {
		$draft['probe'] = array_merge( $draft['probe'], array( 'status' => 'queued', 'message' => '', 'ask' => $ask ) );

		// Its expired lock goes too: until the new task takes it, the next poll sees a task waiting.
		Lock::forget( 'probe_' . $token );
		self::store( $token, $draft );
		as_enqueue_async_action( self::HOOK, array( $token ), Scheduler::GROUP );
		Scheduler::kick();
	}

	/** Forgets a source's download, so the next probe fetches it again (its address or access changed). */
	public static function drop_sample( array &$draft, string $id ): void {
		wp_delete_file( (string) ( $draft['files'][ $id ] ?? '' ) );
		Http::forget( (string) ( $draft['downloading'][ $id ] ?? '' ) );
		unset( $draft['files'][ $id ], $draft['probe']['sources'][ $id ], $draft['errors'][ $id ], $draft['fetched'][ $id ], $draft['layout'][ $id ], $draft['downloading'][ $id ], $draft['tries'][ $id ] );
		self::unjoin( $draft, $id );
	}

	/** A source read again: its sets go, and every join check (they read its values or the main skus). */
	private static function unjoin( array &$draft, string $id ): void {
		foreach ( (array) ( $draft['sets'] ?? array() ) as $name => $file ) {
			if ( "scan:{$id}" === $name || str_starts_with( $name, 'sku:' ) ) {
				wp_delete_file( $file );
				unset( $draft['sets'][ $name ] );
			}
		}

		unset( $draft['matches'], $draft['probe']['joined'] );
	}

	/**
	 * What the connection screen shows (partials/connecting.php, admin.js connecting()): the
	 * probe's progress (Progress::view()) and each source's state: wait, download, read, done or
	 * failed, with its text.
	 *
	 * @return array{busy: bool, percent: int, phase: string, detail: string, sources: array[]}
	 */
	public static function view( string $token, array $draft ): array {
		$view = Progress::view( self::progress_key( $token ) ) + array( 'detail' => '' );
		$done = 'done' === $draft['probe']['status'];

		$view['sources'] = array();

		// In the order the probe reads them (Profile: by role).
		foreach ( self::profile( $draft )->sources as $index => $source ) {
			$id    = (string) $source['id'];
			$now   = ! $done && $index === ( $view['source'] ?? null );
			$label = Progress::label( $source );

			if ( isset( $draft['errors'][ $id ] ) ) {
				$state = array( 'failed', __( 'Greška', 'connect-by-code' ) );
			} elseif ( $now && 'download' === $view['step'] ) {
				$state = array( 'download', ! empty( $view['retry'] ) ? __( 'Čeka nastavak', 'connect-by-code' ) : ( empty( $view['again'] ) ? __( 'Preuzimanje…', 'connect-by-code' ) : __( 'Ponovno preuzimanje…', 'connect-by-code' ) ) );
			} elseif ( $now ) {
				$state = array( 'read', __( 'Analiza…', 'connect-by-code' ) );
			} elseif ( ! empty( $draft['probe']['sources'][ $id ]['complete'] ) ) {
				$state = array( 'done', __( 'Završeno', 'connect-by-code' ) );
			} elseif ( is_readable( (string) ( $draft['files'][ $id ] ?? '' ) ) ) {
				$state = array( 'wait', __( 'Čeka analizu', 'connect-by-code' ) );
			} else {
				$state = array( 'wait', __( 'Čeka preuzimanje', 'connect-by-code' ) );
			}

			$view['sources'][] = array(
				'label' => mb_strtoupper( mb_substr( $label, 0, 1 ) ) . mb_substr( $label, 1 ),
				'state' => $state[0],
				'text'  => $state[1],
			);
		}

		return $view;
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

	/**
	 * Files the live drafts still use (Scheduler::sweep() keeps them): downloads, a download's part
	 * and its note and rest, sets, work.
	 *
	 * @return string[]
	 */
	public static function files(): array {
		global $wpdb;

		$out = array();

		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_' . self::DRAFT ) . '%' ) ) as $name ) {
			$draft = get_transient( substr( $name, strlen( '_transient_' ) ) );

			if ( is_array( $draft ) ) {
				$parts = array_values( (array) ( $draft['downloading'] ?? array() ) );
				$out   = array_merge( $out, array_values( (array) $draft['files'] ), array_values( (array) ( $draft['sets'] ?? array() ) ), array( (string) ( $draft['work']['file'] ?? '' ) ), $parts, preg_filter( '/$/', '.part', $parts ), preg_filter( '/$/', '.rest', $parts ) );
			}
		}

		return array_values( array_filter( $out ) );
	}

	public static function forget( string $token, array $draft ): void {
		array_map( 'wp_delete_file', array_merge( array_values( $draft['files'] ), array_values( (array) ( $draft['sets'] ?? array() ) ), array( (string) ( $draft['work']['file'] ?? '' ) ) ) );
		array_map( array( Http::class, 'forget' ), array_values( (array) ( $draft['downloading'] ?? array() ) ) );
		delete_transient( self::DRAFT . $token );
	}

	/**
	 * Action Scheduler hook. Runs without a user, so the draft is read straight from the transient.
	 * One task of a probe at a time (its lock, renewed while it works, a long download too): a
	 * second one leaves at once. Works until its budget is spent, then queues itself again to go on
	 * from there; a download that broke off is tried again when the supplier allows the next call.
	 */
	public static function handle( string $token ): void {
		$lock = new Lock( 'probe_' . $token );

		if ( ! $lock->acquire() ) {
			return;
		}

		$next = null;

		try {
			$draft = get_transient( self::DRAFT . $token );

			if ( ! is_array( $draft ) || 'queued' !== $draft['probe']['status'] ) {
				return;
			}

			$draft += array( 'built' => array(), 'errors' => array(), 'sets' => array(), 'fetched' => array(), 'matches' => array() );
			$budget = new Budget();

			$budget->lock = $lock;
			unset( $draft['probe']['at'] );

			try {
				Progress::start( self::progress_key( $token ), 'probe', count( $draft['profile']['sources'] ), $lock );

				while ( ! self::advance( $draft, $budget, $token ) ) {
					if ( isset( $draft['probe']['at'] ) || $budget->over() ) {
						unset( $draft['probe']['revived'] );
						self::store( $token, $draft );
						$next = (int) ( $draft['probe']['at'] ?? 0 );

						return;
					}
				}

				$draft['probe']['status'] = 'done';
			} catch ( \Throwable $e ) {
				$draft['probe']['status']  = 'failed';
				$draft['probe']['message'] = Log::mask( $e->getMessage() );
			}

			self::end( $token, $draft );
		} finally {
			$lock->release();

			// Queued once the lock is free, so the next task never finds it taken.
			if ( null !== $next ) {
				$next > time() ? as_schedule_single_action( $next, self::HOOK, array( $token ), Scheduler::GROUP ) : as_enqueue_async_action( self::HOOK, array( $token ), Scheduler::GROUP );
			}
		}
	}

	/**
	 * Called while the wizard follows a probe (Wizard::poll()): a probe whose task the host ended
	 * (its lock expired, no task left) goes on from where it got, a few times; background tasks that
	 * never start, or a host that keeps ending them, fail with words instead of an endless wait.
	 */
	public static function watch( string $token, array &$draft ): void {
		$lock = Lock::state( 'probe_' . $token );

		if ( 'queued' !== $draft['probe']['status'] || 'held' === $lock ) {
			return;
		}

		$next = as_next_scheduled_action( self::HOOK, array( $token ), Scheduler::GROUP );

		if ( is_int( $next ) ) {
			if ( $next < time() - self::STALL ) {
				$draft['probe']['status']  = 'failed';
				$draft['probe']['message'] = __( 'Pozadinski zadaci WordPressa ne pokreću se (WP-Cron / Action Scheduler), pa se izvori ne mogu preuzeti i analizirati. Provjeri da WP-Cron nije isključen ili zamoli hosting da ga pokreće.', 'connect-by-code' );
				self::end( $token, $draft );
			}

			return;
		}

		// A task waits (an async action has no date) or runs and is about to take its lock.
		if ( true === $next && 'expired' !== $lock ) {
			return;
		}

		$draft['probe']['revived'] = (int) ( $draft['probe']['revived'] ?? 0 ) + 1;

		if ( $draft['probe']['revived'] > self::REVIVE ) {
			$draft['probe']['status']  = 'failed';
			$draft['probe']['message'] = __( 'Hosting je više puta prekinuo pozadinsku obradu prije kraja (ograničenje vremena izvršavanja ili memorije). Pokušaj ponovno; ako se ponovi, zamoli hosting da poveća ograničenja za PHP.', 'connect-by-code' );
			self::end( $token, $draft );

			return;
		}

		// Its expired lock goes too: until the new task takes it, the next poll sees a task waiting.
		Lock::forget( 'probe_' . $token );
		self::store( $token, $draft );
		as_enqueue_async_action( self::HOOK, array( $token ), Scheduler::GROUP );
		Scheduler::kick();
	}

	/** The probe is over (done or failed): its work file goes, the progress too. */
	private static function end( string $token, array $draft ): void {
		wp_delete_file( (string) ( $draft['work']['file'] ?? '' ) );
		unset( $draft['work'], $draft['probe']['revived'] );
		Progress::finish( self::progress_key( $token ) );
		self::store( $token, $draft );
	}

	/**
	 * One step of the probe: a download, a pass through a source (or the part of it this task's
	 * budget allows), or the end.
	 *
	 * @return bool Everything is done.
	 * @throws \RuntimeException When a source cannot be fetched or read.
	 */
	private static function advance( array &$draft, Budget $budget, string $token ): bool {
		$profile = self::profile( $draft );
		$found   = &$draft['probe']['sources'];

		foreach ( $profile->sources as $index => $source ) {
			$id   = $source['id'];
			$file = (string) ( $draft['files'][ $id ] ?? '' );

			// A sample of a probe before 8.7.7.1 was read only in part, and its download may be cut.
			if ( isset( $found[ $id ] ) && empty( $found[ $id ]['complete'] ) ) {
				if ( ! empty( $found[ $id ]['cut'] ) || ! is_readable( $file ) || filesize( $file ) >= self::OLD_CAP ) {
					self::drop_sample( $draft, $id );
				} else {
					unset( $found[ $id ] );
					self::unjoin( $draft, $id );
				}
			}

			if ( ! is_readable( (string) ( $draft['files'][ $id ] ?? '' ) ) ) {
				self::download( $draft, $profile, $source, $index, $token );

				return false;
			}
		}

		foreach ( $profile->sources as $index => $source ) {
			if ( empty( $found[ $source['id'] ]['complete'] ) ) {
				self::detect( $draft, $profile, $source, $index, $budget );

				return false;
			}
		}

		$ask = (array) ( $draft['probe']['ask'] ?? array() );

		if ( isset( $ask['join'] ) ) {
			if ( ! self::joins( $draft, $ask['join'], true, $budget ) ) {
				return false;
			}

			$draft['probe']['joined'] = array(
				'basis'  => md5( (string) wp_json_encode( $ask['join'] ) ),
				'checks' => self::join( $draft, $ask['join'], true ),
			);

			// The example with the new main sku: its products' records found again.
			return self::examples( $draft, self::identified( $draft, $ask['join'], $draft['probe']['joined']['checks'] ), $budget );
		}

		if ( ! isset( $ask['scan'] ) ) {
			if ( ! self::joins( $draft, $draft['profile']['sources'], false, $budget ) ) {
				return false;
			}

			self::joined( $draft );

			if ( ! self::examples( $draft, self::identified( $draft, $draft['profile']['sources'] ), $budget ) ) {
				return false;
			}
		}

		$profile = isset( $ask['scan'] ) ? Profile::from_array( array_merge( $draft['profile'], array( 'sources' => $ask['scan'] ) ), array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) ) : self::profile( $draft );

		foreach ( $profile->sources as $index => $source ) {
			$source = self::layout( $draft, $source );

			if ( ( $found[ $source['id'] ]['scan'] ?? '' ) !== self::scan_key( $source ) ) {
				Progress::phase( 'read', (int) $found[ $source['id'] ]['records'], $index, (string) ( $source['name'] ?? '' ), $source['role'] );

				$acc  = self::tally_new();
				$norm = new Normalizer( $source, $profile );
				$sets = count( $profile->sources ) > 1;
				$each = static function ( $node ) use ( &$acc, $norm, $source, $sets ): void {
					self::tally( $acc, $norm, $node, $source, $sets );
				};

				if ( self::walk( $draft, 'scan:' . $source['id'] . ':' . self::scan_key( $source ), $source, $budget, $each, $acc ) ) {
					self::scanned( $draft, $source, $acc );
				}

				return false;
			}
		}

		self::availability( $draft, $profile );

		return true;
	}

	/**
	 * Downloads a source in full into its own file, noted in the draft before the transfer, so a
	 * task the host ends in the middle leaves a part the next one goes on from. A transfer that
	 * broke off (Fetched::retry) is tried again up to TRIES times, once the supplier allows another
	 * call (min_interval) and after a short pause: it goes on from its last byte where the transport
	 * can do so safely, otherwise it starts over. Within the limit a kept valid download stands in.
	 *
	 * @throws \RuntimeException When the source cannot be fetched.
	 */
	private static function download( array &$draft, Profile $profile, array $source, int $index, string $token ): void {
		$id = $source['id'];

		Progress::phase( 'download', 0, $index, (string) ( $source['name'] ?? '' ), $source['role'] );
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$into  = (string) ( $draft['downloading'][ $id ] ?? '' );
		$into  = '' !== $into ? $into : wp_tempnam( 'cbc-feed' );
		$tries = (int) ( $draft['tries'][ $id ] ?? 0 ) + 1;

		// Noted before the call: a task ended in the transfer counts as a try and leaves its part.
		$draft['downloading'][ $id ] = $into;
		$draft['tries'][ $id ]       = $tries;
		self::store( $token, $draft );

		$fetched = $tries > self::TRIES ? Fetched::failed( __( 'Preuzimanje je više puta prekinuto (veza s dobavljačem ili hosting).', 'connect-by-code' ) ) : Sources::fetch( $source, $profile, array( 'into' => $into ), Sources::PROBE );
		$wait    = Recent::wait( Recent::key( $source, $profile ), $source['min_interval'] );

		// Not called (the limit holds): no try spent.
		if ( Fetched::WAIT === $fetched->status ) {
			$draft['tries'][ $id ] = --$tries;
		}

		if ( $tries < self::TRIES && ( $fetched->retry || ( Fetched::WAIT === $fetched->status && $tries > 0 ) ) ) {
			$draft['probe']['at'] = time() + max( $wait, 15 * $tries + 5 );
			Progress::retry( $draft['probe']['at'], is_file( $into . '.part' ) ? (int) filesize( $into ) : 0 );

			return;
		}

		if ( $fetched->file !== $into ) {
			Http::forget( $into );
		}

		unset( $draft['downloading'][ $id ], $draft['tries'][ $id ] );

		if ( ! $fetched->ok() ) {
			/* translators: %d: attempts */
			$error                  = $fetched->error . ( $fetched->retry ? ' ' . sprintf( __( '(pokušaja: %d)', 'connect-by-code' ), $tries ) : '' );
			$draft['errors'][ $id ] = Log::mask( $error );

			/* translators: 1: source name, 2: reason */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), Progress::label( $source ), $error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$draft['files'][ $id ]   = $fetched->file;
		$draft['fetched'][ $id ] = array(
			'age'  => $fetched->age,
			'wait' => $fetched->wait,
			// A new download (not the kept one) is kept once all of it was read.
			'keep' => 0 === $fetched->age && 'file' !== $source['transport'],
		);
		unset( $draft['errors'][ $id ] );
	}

	/**
	 * Reads all of a source: Detector, and with a known mapping (not a source of the form) its scan
	 * in the same pass. Done, a source of the form takes what was found, and the suggestion as its
	 * mapping: a field of one value another source already fills is not suggested again.
	 *
	 * @throws \RuntimeException When the file is not a feed of records.
	 */
	private static function detect( array &$draft, Profile $profile, array $source, int $index, Budget $budget ): void {
		$id   = $source['id'];
		$file = (string) $draft['files'][ $id ];

		Progress::phase( 'read', 0, $index, (string) ( $source['name'] ?? '' ), $source['role'] );

		try {
			// Found once per source, not again by every task of its pass.
			$draft['layout'][ $id ] ??= Detector::layout( $file, (string) $source['format'], (string) $source['record'] );
			[ $format, $record ]      = $draft['layout'][ $id ];

			$source = array_merge( $source, compact( 'format', 'record' ) );
			$scan   = ! in_array( $id, (array) $draft['built'], true );
			$acc    = array(
				'detector' => new Detector(),
				'scan'     => self::tally_new(),
			);
			$norm   = $scan ? new Normalizer( $source, $profile ) : null;
			$sets   = count( $profile->sources ) > 1;
			$each   = static function ( $node ) use ( &$acc, $norm, $source, $sets ): void {
				$acc['detector']->add( $node );
				$norm && self::tally( $acc['scan'], $norm, $node, $source, $sets );
			};

			if ( ! self::walk( $draft, 'detect:' . $id, $source, $budget, $each, $acc ) ) {
				return;
			}

			$detected = $acc['detector']->result( $format, $record );

			if ( ! $detected['records'] ) {
				throw new \RuntimeException( __( 'U datoteci nema zapisa proizvoda. Provjeri adresu i format izvora.', 'connect-by-code' ) );
			}
		} catch ( \Throwable $e ) {
			$draft['errors'][ $id ] = Log::mask( $e->getMessage() );
			/* translators: 1: source name, 2: reason */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), Progress::label( $source ), $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$got = (array) ( $draft['fetched'][ $id ] ?? array() );
		unset( $draft['layout'][ $id ] );

		$draft['probe']['sources'][ $id ] = array_intersect_key( $detected, array_flip( array( 'format', 'record', 'records', 'fields', 'suggestion' ) ) ) + array(
			'age'      => (int) ( $got['age'] ?? 0 ),
			'wait'     => (int) ( $got['wait'] ?? 0 ),
			'complete' => true,
		);
		unset( $draft['errors'][ $id ] );

		if ( $scan ) {
			self::scanned( $draft, $source, $acc['scan'] );
		}

		// All of it was read without error: the first import and a later local read start from it.
		if ( ! empty( $got['keep'] ) ) {
			Recent::keep( Recent::key( $source, $profile ), new Fetched( Fetched::OK, $file ), false );
			$draft['fetched'][ $id ]['keep'] = false;
		}

		$others = array_merge( array(), ...array_map( static fn( $s ) => $s['id'] === $id ? array() : array_keys( (array) $s['fields'] ), $draft['profile']['sources'] ) );
		$others = array_merge( $others, array_intersect( array( 'stock', 'in_stock' ), $others ) ? array( 'stock', 'in_stock' ) : array() );

		foreach ( $draft['profile']['sources'] as &$own ) {
			if ( $own['id'] === $id && ! $scan ) {
				$free = array_filter( $detected['suggestion'], static fn( $field ) => 'sku' === $field || ! empty( Profile::targets()[ $field ]['gather'] ) || ! in_array( $field, $others, true ), ARRAY_FILTER_USE_KEY );
				$own  = array_merge( $own, array( 'format' => $format, 'record' => $record, 'fields' => $free ) );
			}
		}
		unset( $own );
	}

	/**
	 * Reads a source's records from where the last task stopped: its reader goes on from the saved
	 * cursor (a byte offset and the parser's state there), so nothing before it is read again, and
	 * the cursor is taken only by the very file it came from (Readers::fingerprint()); another file
	 * starts over. Every CHECK records the budget is checked: spent time saves the work (what $acc
	 * holds, the cursor and the count) for the next task; spent memory is a limit of the host and
	 * fails, since the work cannot get smaller by waiting.
	 *
	 * @param string   $unit What is read (its work is taken up only by the same unit).
	 * @param callable $each Called with each record.
	 * @param mixed    $acc  What the pass gathers; replaced by the saved work when there is one.
	 * @return bool The whole file was read.
	 * @throws \RuntimeException When the file cannot be read or the memory runs out.
	 */
	private static function walk( array &$draft, string $unit, array $source, Budget $budget, callable $each, &$acc ): bool {
		$work = (array) ( $draft['work'] ?? array() );
		$file = (string) $draft['files'][ $source['id'] ];
		$from = array();
		$read = 0;

		if ( $unit === ( $work['unit'] ?? '' ) && is_readable( (string) $work['file'] ) ) {
			$saved = unserialize( (string) file_get_contents( (string) $work['file'] ), array( 'allowed_classes' => array( Detector::class ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temp file.

			if ( is_array( $saved ) && isset( $saved['print'] ) && Readers::fingerprint( $file, (int) ( $saved['from']['offset'] ?? 0 ) ) === $saved['print'] ) {
				[ $from, $read, $acc ] = array( $saved['from'], (int) $saved['read'], $saved['acc'] );
			}
		}

		$total = (int) ( $draft['probe']['sources'][ $source['id'] ]['records'] ?? 0 );

		foreach ( Readers::make( $source['format'] )->records( $file, $source, $from ) as $cursor => $node ) {
			$each( $node );

			if ( 0 === ++$read % self::CHECK ) {
				Progress::step( $read, $total );

				if ( $budget->over() ) {
					if ( $budget->elapsed() < $budget->seconds ) {
						/* translators: %s: source name */
						throw new \RuntimeException( sprintf( __( 'Analiza izvora %s premašuje memoriju koju hosting dopušta (memory_limit). Zamoli hosting da je poveća.', 'connect-by-code' ), Progress::label( $source ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
					}

					require_once ABSPATH . 'wp-admin/includes/file.php';
					$path = (string) ( $work['file'] ?? '' );
					$path = is_writable( $path ) ? $path : wp_tempnam( 'cbc-feed-probe' );

					file_put_contents( $path, serialize( array( 'from' => $cursor, 'read' => $read, 'acc' => $acc, 'print' => Readers::fingerprint( $file, (int) $cursor['offset'] ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- our own temp file.
					$draft['work'] = array(
						'unit' => $unit,
						'file' => $path,
					);

					return false;
				}
			}
		}

		wp_delete_file( (string) ( $work['file'] ?? '' ) );
		unset( $draft['work'] );

		return true;
	}

	/**
	 * What a scan depends on: how the records are read and the fields it counts (sku, category,
	 * brand, stock). Another name, description or image mapping reads nothing again.
	 */
	private static function scan_key( array $source ): string {
		return md5( (string) wp_json_encode( array( array_intersect_key( $source, array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal' ) ) ), array_intersect_key( (array) $source['fields'], array_flip( array( 'sku', 'category_path', 'brand', 'stock', 'in_stock' ) ) ) ) ) );
	}

	/** A source with the format and record path its download was read with. */
	private static function layout( array $draft, array $source ): array {
		$found = $draft['probe']['sources'][ $source['id'] ] ?? array();

		return array_merge( $source, array( 'format' => (string) ( $found['format'] ?? $source['format'] ), 'record' => (string) ( $found['record'] ?? $source['record'] ) ) );
	}

	/**
	 * The scans read with this mapping, when every source has one: nothing to read again (preview()).
	 *
	 * @param array $data The profile with the mapping to show.
	 * @return array<string, array>|null By source id; null: the probe must read again.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 */
	public static function scanned_with( array $draft, array $data ): ?array {
		$profile = Profile::from_array( $data, array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
		$out     = array();

		foreach ( $profile->sources as $source ) {
			$found = $draft['probe']['sources'][ $source['id'] ] ?? array();

			if ( ( $found['scan'] ?? '' ) !== self::scan_key( self::layout( $draft, $source ) ) ) {
				return null;
			}

			$out[ $source['id'] ] = array_intersect_key( $found, array_flip( array( 'records', 'categories', 'brands', 'values' ) ) );
		}

		return $out;
	}

	/**
	 * The probe's sources (scans()) when all of them were read in full.
	 *
	 * @return array<string, array> Scans by source id.
	 * @throws \RuntimeException When a source was read only in part (a probe before 8.7.7.1): the
	 *                           probe must read it again (Wizard::poll() queues it).
	 */
	public static function scans( array $draft ): array {
		$found = (array) $draft['probe']['sources'];

		foreach ( (array) $draft['profile']['sources'] as $source ) {
			if ( isset( $found[ $source['id'] ] ) && empty( $found[ $source['id'] ]['complete'] ) ) {
				throw new \RuntimeException( __( 'Uzorak ovog izvora pročitan je samo djelomično. Izvor se ponovno analizira u cijelosti; pričekaj da završi.', 'connect-by-code' ), 410 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}
		}

		return $found;
	}

	/** Whether any source of the draft was read only in part (a probe before 8.7.7.1). */
	public static function partial( array $draft ): bool {
		foreach ( (array) $draft['probe']['sources'] as $found ) {
			if ( empty( $found['complete'] ) ) {
				return true;
			}
		}

		return false;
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
	 * How each other source joins the main one: by the key whose values are skus of the main
	 * source, over all records of both. Values decide, never the name alone: a key is taken when
	 * the sources share at least JOIN_MIN of its values and JOIN_SHARE of the smaller side's, and no
	 * other key with other values comes within JOIN_CLOSE of it; the main sku's name only breaks a
	 * tie of keys with the same values. Values are compared as text (leading zeros count), and a
	 * value may repeat (several rows of one product, e.g. one per image). A source whose sku the
	 * profile maps (to a key of its download, or with a conversion) keeps it, unless $again; a new
	 * source of the source form (built) is always looked at. The probe works the checks out in its
	 * tasks (joins()); called alone (tests), this reads what it needs at once.
	 *
	 * @param array[] $sources The sources, the main one with the sku spec to match.
	 * @param bool    $again   Look again also where the profile maps a sku (the main sku changed).
	 * @return array<string, array{key: ?int, path: ?string, status: string, matches: int, values: int, paths?: string[]}>
	 *         By source id; key: index into its detected fields when status is ok. status: ok,
	 *         small (a side has fewer than JOIN_MIN values: too little to be sure), ambiguous
	 *         (two keys, paths, fit nearly as well), few (they share too few values) or none
	 *         (no key shares any).
	 */
	public static function join( array $draft, array $sources, bool $again = false ): array {
		$draft += array( 'sets' => array(), 'matches' => array() );
		$before = $draft['sets'];
		$out    = array();

		foreach ( self::needs( $draft, $sources, $again ) as $source ) {
			self::check( $draft, $sources, $source, Budget::unlimited() );
			$out[ $source['id'] ] = $draft['matches'][ self::basis( $draft, $sources ) . ':' . $source['id'] ];
		}

		array_map( 'wp_delete_file', array_diff( $draft['sets'], $before ) );

		return $out;
	}

	/**
	 * The probe's part of join(): every check it needs, as far as the budget allows.
	 *
	 * @return bool All are known.
	 */
	private static function joins( array &$draft, array $sources, bool $again, Budget $budget ): bool {
		foreach ( self::needs( $draft, $sources, $again ) as $source ) {
			if ( ! self::check( $draft, $sources, $source, $budget ) ) {
				return false;
			}
		}

		return true;
	}

	/** The draft's own joins: each other source's key, and a source of the form joined by it. */
	private static function joined( array &$draft ): void {
		foreach ( self::join( $draft, $draft['profile']['sources'] ) as $id => $check ) {
			$draft['probe']['sources'][ $id ] = array_merge( $draft['probe']['sources'][ $id ], array( 'join' => $check['key'], 'join_check' => $check ) );

			foreach ( $draft['profile']['sources'] as &$own ) {
				if ( $own['id'] === $id && in_array( $id, (array) $draft['built'], true ) ) {
					unset( $own['fields']['sku'] );
					$own['fields'] = 'ok' === $check['status'] ? array( 'sku' => $check['path'] ) + $own['fields'] : $own['fields'];
				}
			}
			unset( $own );
		}
	}

	/** @return array[] The sources join() looks at, with the layout of their downloads. */
	private static function needs( array $draft, array $sources, bool $again ): array {
		$found = $draft['probe']['sources'];
		$built = (array) ( $draft['built'] ?? array() );
		$main  = Profile::main( $sources );
		$out   = array();

		foreach ( $sources as $source ) {
			$fields = (array) ( $found[ $source['id'] ]['fields'] ?? array() );
			$own    = $source['fields']['sku'] ?? null;
			$kept   = null !== $own && ( ! is_string( $own ) || in_array( $own, array_column( $fields, 'path' ), true ) );

			if ( $source['id'] !== $main && isset( $found[ $source['id'] ] ) && ( $again || ! $kept || in_array( $source['id'], $built, true ) ) ) {
				$out[] = self::layout( $draft, $source );
			}
		}

		return $out;
	}

	/** What a join check depends on besides its own source: the main source and its sku. */
	private static function basis( array $draft, array $sources ): string {
		$main = self::layout( $draft, self::by_id( $sources, Profile::main( $sources ) ) );

		return md5( (string) wp_json_encode( array( $main['id'], $main['fields']['sku'] ?? null, $main['format'], $main['record'], $main['decimal'] ?? 'auto' ) ) );
	}

	/**
	 * One join check, kept in the draft by its basis: the main source's skus (once per basis), then
	 * the values of the source's keys that could be a sku. Per key only the values shared with the
	 * main skus are kept, and of the others no more than there are skus (past that, the share is
	 * taken of the skus): the memory follows the main source, not the other one.
	 *
	 * @return bool Known (false: the budget ran out, the work is saved).
	 */
	private static function check( array &$draft, array $sources, array $source, Budget $budget ): bool {
		$main  = self::layout( $draft, self::by_id( $sources, Profile::main( $sources ) ) );
		$cache = self::basis( $draft, $sources ) . ':' . $source['id'];

		if ( isset( $draft['matches'][ $cache ] ) ) {
			return true;
		}

		$skus = self::skus( $draft, $sources, $budget );

		if ( null === $skus ) {
			return false;
		}

		$fields = (array) ( $draft['probe']['sources'][ $source['id'] ]['fields'] ?? array() );
		$tried  = array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) && in_array( $f['kind'], array( 'text', 'int', 'ean' ), true ) && $f['fill'] >= 50 );
		$acc    = array(
			'shared' => array(),
			'other'  => array(),
		);
		$cap    = count( $skus );

		if ( $skus && $tried ) {
			$each = static function ( $node ) use ( &$acc, $tried, $skus, $cap ): void {
				foreach ( $tried as $i => $field ) {
					$value = trim( (string) ( $node->values( $field['path'] )[0] ?? '' ) );

					if ( '' === $value || mb_strlen( $value ) > self::JOIN_LENGTH ) {
						continue;
					}

					$hash = self::hash( $value );

					if ( isset( $skus[ $hash ] ) ) {
						$acc['shared'][ $i ][ $hash ] = true;
					} elseif ( isset( $acc['other'][ $i ][ $hash ] ) || count( $acc['other'][ $i ] ?? array() ) <= $cap ) {
						$acc['other'][ $i ][ $hash ] = true;
					}
				}
			};

			Progress::phase( 'join' );

			if ( ! self::walk( $draft, "match:{$cache}", $source, $budget, $each, $acc ) ) {
				return false;
			}
		}

		$draft['matches'][ $cache ] = self::decide( $fields, $acc, $cap, is_string( $main['fields']['sku'] ?? null ) ? $main['fields']['sku'] : '' );

		return true;
	}

	/**
	 * The main source's skus as a set of hashes, read once per basis and kept for later tasks.
	 *
	 * @return array|null Null: the budget ran out (the work is saved).
	 */
	private static function skus( array &$draft, array $sources, Budget $budget ): ?array {
		$main  = self::layout( $draft, self::by_id( $sources, Profile::main( $sources ) ) );
		$basis = self::basis( $draft, $sources );

		if ( ! isset( $draft['sets'][ "sku:{$basis}" ] ) ) {
			$skus = array();

			if ( isset( $main['fields']['sku'] ) ) {
				$norm = self::identity( $draft, $main );
				$each = static function ( $node ) use ( &$skus, $norm ): void {
					$sku = (string) ( $norm->normalize( $node )['sku'] ?? '' );

					if ( '' !== $sku ) {
						$skus[ self::hash( $sku ) ] = true;
					}
				};

				Progress::phase( 'join' );

				if ( ! self::walk( $draft, "sku:{$basis}", $main, $budget, $each, $skus ) ) {
					return null;
				}
			}

			self::put( $draft, "sku:{$basis}", $skus );
		}

		return self::set( $draft, "sku:{$basis}" );
	}

	/** A source's product identifier as the import reads it: its sku spec alone (a rule such as #kit too). */
	private static function identity( array $draft, array $source ): Normalizer {
		return new Normalizer( array_merge( $source, array( 'fields' => array( 'sku' => $source['fields']['sku'] ), 'decimal' => $source['decimal'] ?? 'auto' ) ), self::profile( $draft ) );
	}

	/**
	 * The sources with every other one's identifier as its sku spec, as the mapping shows it: a join
	 * check of this pass ($checks: its key, or none), else the profile's while it is a key of the
	 * download (as needs() keeps it), else the probe's check.
	 *
	 * @param array[] $checks join() of this pass, by source id.
	 */
	private static function identified( array $draft, array $sources, array $checks = array() ): array {
		$main = Profile::main( $sources );

		foreach ( $sources as &$source ) {
			$own   = $source['fields']['sku'] ?? null;
			$kept  = null !== $own && ( ! is_string( $own ) || in_array( $own, array_column( (array) ( $draft['probe']['sources'][ $source['id'] ]['fields'] ?? array() ), 'path' ), true ) );
			$check = $checks[ $source['id'] ] ?? ( $kept ? null : ( $draft['probe']['sources'][ $source['id'] ]['join_check'] ?? null ) );

			if ( $source['id'] !== $main && null !== $check ) {
				unset( $source['fields']['sku'] );
				$source['fields'] = 'ok' === $check['status'] ? array( 'sku' => $check['path'] ) + $source['fields'] : $source['fields'];
			}
		}
		unset( $source );

		return $sources;
	}

	/** What the example depends on: the sources' ids, roles, identifiers, layouts and downloads. */
	private static function example_basis( array $draft, array $sources ): string {
		$parts = array( Profile::main( $sources ) );

		foreach ( $sources as $source ) {
			$source  = self::layout( $draft, $source );
			$file    = (string) ( $draft['files'][ $source['id'] ] ?? '' );
			$parts[] = array( array_intersect_key( $source, array_flip( array( 'id', 'role', 'format', 'record', 'encoding', 'delimiter', 'decimal' ) ) ), $source['fields']['sku'] ?? null, is_readable( $file ) ? array( filesize( $file ), filemtime( $file ) ) : null );
		}

		return md5( (string) wp_json_encode( $parts ) );
	}

	/**
	 * The mapping's example product: one real product of the main source and the records of the same
	 * product in every other source, so all tables show one product, never values of different
	 * records. Read from the downloads in this probe's tasks, once per example_basis(): the main skus
	 * each other source has by its identifier (has:), then the POOL products of the main source with a
	 * sku that are in the most sources and have the most values (pick:), then each other source for the
	 * records of those products by every key that could be its identifier (find:), so another
	 * identifier chosen in the mapping shows its own record without reading again; the chosen key counts with its
	 * rule (e.g. #kit). Repeated records of a product merge as the import merges them (Staging: a list
	 * gathers, another value takes the later one). A product a source does not have stays without a
	 * record there: no value ever comes from another product. Every key of the full analysis stays a
	 * row; a key the product lacks shows "—".
	 *
	 * @param array[] $sources The sources, every other one with its identifier as its sku spec (identified()).
	 * @return bool Done (false: the budget ran out, the work is saved).
	 */
	private static function examples( array &$draft, array $sources, Budget $budget ): bool {
		$basis = self::example_basis( $draft, $sources );

		if ( ( $draft['probe']['example']['basis'] ?? '' ) === $basis ) {
			return true;
		}

		$main   = self::layout( $draft, self::by_id( $sources, Profile::main( $sources ) ) );
		$others = array_values( array_filter( array_map( static fn( $s ) => self::layout( $draft, $s ), $sources ), static fn( $s ) => $s['id'] !== $main['id'] ) );
		$sku    = isset( $main['fields']['sku'] );
		$work   = ( $draft['example']['basis'] ?? '' ) === $basis ? $draft['example'] : array( 'basis' => $basis );

		foreach ( $others as $other ) {
			$name = "has:{$basis}:{$other['id']}";

			if ( ! $sku || ! isset( $other['fields']['sku'] ) || isset( $draft['sets'][ $name ] ) ) {
				continue;
			}

			$skus = self::skus( $draft, $sources, $budget );

			if ( null === $skus ) {
				return false;
			}

			$has  = array();
			$norm = self::identity( $draft, $other );
			$each = static function ( $node ) use ( &$has, $norm, $skus ): void {
				$id = (string) ( $norm->normalize( $node )['sku'] ?? '' );

				if ( '' !== $id && isset( $skus[ self::hash( $id ) ] ) ) {
					$has[ self::hash( $id ) ] = true;
				}
			};

			Progress::phase( 'join' );

			if ( ! self::walk( $draft, $name, $other, $budget, $each, $has ) ) {
				return false;
			}

			self::put( $draft, $name, $has );
		}

		if ( ! isset( $work['pool'] ) ) {
			$has    = array_map( static fn( $o ) => self::set( $draft, "has:{$basis}:{$o['id']}" ), array_filter( $others, static fn( $o ) => $sku && isset( $o['fields']['sku'] ) ) );
			$fields = (array) ( $draft['probe']['sources'][ $main['id'] ]['fields'] ?? array() );
			$norm   = $sku ? self::identity( $draft, $main ) : null;
			$pool   = array();
			$each   = static function ( $node ) use ( &$pool, $has, $fields, $norm ): void {
				$id = $norm ? trim( (string) ( $norm->normalize( $node )['sku'] ?? '' ) ) : '';

				// Without a valid identifier a record is not an example.
				if ( $norm && '' === $id ) {
					return;
				}

				$hash   = '' !== $id ? self::hash( $id ) : 0;
				$filled = count( array_filter( $node->leaves(), static fn( $l ) => '' !== $l['text'] || array_filter( $l['attrs'], 'strlen' ) ) );
				$score  = array( count( array_filter( $has, static fn( $set ) => isset( $set[ $hash ] ) ) ), $filled );
				$same   = '' !== $id ? array_search( $hash, array_column( $pool, 'hash' ), true ) : false;

				if ( false !== $same ? $score <= $pool[ $same ]['score'] : count( $pool ) >= self::POOL && $score <= end( $pool )['score'] ) {
					return;
				}

				if ( false !== $same ) {
					unset( $pool[ $same ] );
				}

				$pool[] = array(
					'score'  => $score,
					'sku'    => $id,
					'hash'   => $hash,
					'values' => self::values_of( $node, $fields ),
				);

				usort( $pool, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
				$pool = array_slice( $pool, 0, self::POOL );
			};

			Progress::phase( 'join' );

			if ( ! self::walk( $draft, "pick:{$basis}", $main, $budget, $each, $pool ) ) {
				$draft['example'] = $work;

				return false;
			}

			$work['pool']  = $pool;
			$work['found'] = array();
		}

		$want = array();

		foreach ( $work['pool'] as $i => $item ) {
			if ( '' !== $item['sku'] ) {
				$want[ $item['hash'] ] = $i;
			}
		}

		foreach ( $others as $other ) {
			if ( isset( $work['found'][ $other['id'] ] ) ) {
				continue;
			}

			$found = array();

			if ( $want ) {
				$fields = (array) ( $draft['probe']['sources'][ $other['id'] ]['fields'] ?? array() );
				$lists  = array_flip( array_map( static fn( $f ) => is_array( $f['path'] ) ? (string) $f['path']['path'] : $f['path'], array_filter( $fields, static fn( $f ) => ! empty( $f['list'] ) || is_array( $f['path'] ) ) ) );
				$keys   = array_column( array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) ), 'path' );
				$spec   = $other['fields']['sku'] ?? null;
				$own    = is_string( $spec ) ? $spec : ( is_array( $spec ) && is_string( $spec['path'] ?? null ) ? $spec['path'] : '' );
				$norm   = '' !== $own ? self::identity( $draft, $other ) : null;
				$each   = static function ( $node ) use ( &$found, $want, $keys, $own, $norm, $fields, $lists ): void {
					$hits = array();

					foreach ( $keys as $path ) {
						$value = $path === $own ? (string) ( $norm->normalize( $node )['sku'] ?? '' ) : (string) ( $node->values( $path )[0] ?? '' );

						if ( '' !== $value && mb_strlen( $value ) <= self::JOIN_LENGTH && isset( $want[ self::hash( $value ) ] ) ) {
							$hits[ $path ] = $want[ self::hash( $value ) ];
						}
					}

					if ( ! $hits ) {
						return;
					}

					$values = self::values_of( $node, $fields );

					foreach ( $hits as $path => $i ) {
						foreach ( $values as $label => $list ) {
							$found[ $i ][ $path ][ $label ] = isset( $lists[ $label ] ) ? array_slice( array_values( array_unique( array_merge( $found[ $i ][ $path ][ $label ] ?? array(), $list ) ) ), 0, self::EXAMPLE_VALUES ) : $list;
						}
					}
				};

				Progress::phase( 'join' );

				if ( ! self::walk( $draft, "find:{$basis}:{$other['id']}", $other, $budget, $each, $found ) ) {
					$draft['example'] = $work;

					return false;
				}
			}

			$work['found'][ $other['id'] ] = $found;
		}

		$draft['probe']['example'] = array(
			'basis' => $basis,
			'pool'  => array_map(
				static fn( $i, $item ) => array(
					'sku'   => $item['sku'],
					'main'  => $item['values'],
					'found' => array_map( static fn( $found ) => (object) ( $found[ $i ] ?? array() ), $work['found'] ),
				),
				array_keys( $work['pool'] ),
				$work['pool']
			),
		);

		foreach ( $others as $other ) {
			wp_delete_file( (string) ( $draft['sets'][ "has:{$basis}:{$other['id']}" ] ?? '' ) );
			unset( $draft['sets'][ "has:{$basis}:{$other['id']}" ] );
		}

		unset( $draft['example'] );

		return true;
	}

	/**
	 * A record's values of every detected key, as the mapping shows them: whitespace folded, cut at
	 * EXAMPLE_LENGTH; pairs as "name: value". By the key's label (a pairs key: its element's path).
	 *
	 * @param array[] $fields Detected fields.
	 * @return array<string, string[]>
	 */
	private static function values_of( $node, array $fields ): array {
		$out = array();

		foreach ( $fields as $field ) {
			$path = $field['path'];

			if ( is_array( $path ) ) {
				$pairs  = $node->pairs( (string) $path['path'], (string) $path['name'], (string) ( $path['value'] ?? '.' ) );
				$values = array_map( static fn( $n, $v ) => $n . ': ' . $v, array_keys( $pairs ), $pairs );
				$path   = (string) $path['path'];
			} else {
				$values = $node->values( $path );
			}

			$values = array_slice( array_values( array_unique( $values ) ), 0, self::EXAMPLE_VALUES );

			if ( $values ) {
				$out[ $path ] = array_map( static fn( $v ) => mb_strimwidth( (string) preg_replace( '/\s+/u', ' ', (string) $v ), 0, self::EXAMPLE_LENGTH, '…' ), $values );
			}
		}

		return $out;
	}

	/**
	 * The key of a source whose values are skus of the main source (join()).
	 *
	 * @param array[] $fields Its detected fields.
	 * @param array   $acc    Per key index: shared (values that are skus), other (the rest).
	 * @param int     $skus   The main source's skus.
	 * @param string  $name   Path of the main sku: breaks a tie.
	 */
	private static function decide( array $fields, array $acc, int $skus, string $name ): array {
		$out    = array( 'key' => null, 'path' => null, 'status' => 'none', 'matches' => 0, 'values' => 0 );
		$ranked = array();

		foreach ( $acc['shared'] as $i => $shared ) {
			$ranked[] = array( count( $shared ), $fields[ $i ]['path'] === $name ? 1 : 0, -( count( $shared ) + count( $acc['other'][ $i ] ?? array() ) ), $i, $shared );
		}

		if ( ! $ranked ) {
			return $out;
		}

		rsort( $ranked );

		[ $hits, , $size, $i, $shared ] = $ranked[0];

		$out  = array( 'key' => null, 'path' => $fields[ $i ]['path'], 'status' => 'few', 'matches' => $hits, 'values' => -$size );
		$sure = static fn( $r ) => $r[0] >= self::JOIN_SHARE * min( -$r[2], $skus );

		if ( min( -$size, $skus ) < self::JOIN_MIN ) {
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

	/** A value as a number for the sets: a small key (8 bytes) whatever its length. */
	private static function hash( string $value ): int {
		return (int) unpack( 'J', md5( $value, true ) )[1];
	}

	/** Stores a set of a probe (skus of a source and their categories) for its later tasks. */
	private static function put( array &$draft, string $name, array $data ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = (string) ( $draft['sets'][ $name ] ?? '' );
		$file = is_writable( $file ) ? $file : wp_tempnam( 'cbc-feed-probe' );

		file_put_contents( $file, serialize( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- our own temp file.
		$draft['sets'][ $name ] = $file;
	}

	private static function set( array $draft, string $name ): array {
		$file = (string) ( $draft['sets'][ $name ] ?? '' );
		$data = is_readable( $file ) ? unserialize( (string) file_get_contents( $file ), array( 'allowed_classes' => false ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temp file.

		return is_array( $data ) ? $data : array();
	}

	/**
	 * In stock per category when stock comes from another source than the categories (MSAN: the
	 * catalog has them, the price list has the stock): matched by sku.
	 */
	private static function availability( array &$draft, Profile $profile ): void {
		if ( count( $profile->sources ) < 2 ) {
			return;
		}

		$sets    = array();
		$stocked = array();

		foreach ( $profile->sources as $source ) {
			$sets[ $source['id'] ] = self::set( $draft, 'scan:' . $source['id'] );
			$stocked              += (array) ( $sets[ $source['id'] ]['stocked'] ?? array() );
		}

		foreach ( $sets as $id => $set ) {
			if ( empty( $set['keys'] ) ) {
				continue;
			}

			$keys  = array_flip( $set['keys'] );
			$nodes = array_map( static fn( $n ) => array_merge( $n, array( 'available' => 0 ) ), $draft['probe']['sources'][ $id ]['categories'] );

			foreach ( $set['sku'] as $hash => $leaf ) {
				if ( $leaf >= 0 && isset( $stocked[ $hash ] ) ) {
					$path = $nodes[ $keys[ $leaf ] ]['path'];

					for ( $depth = 1; $depth <= count( $path ); $depth++ ) {
						++$nodes[ Rules::key( array_slice( $path, 0, $depth ) ) ]['available'];
					}
				}
			}

			$draft['probe']['sources'][ $id ]['categories'] = $nodes;
		}
	}

	/**
	 * Counts the records and collects the category tree and the brands' tree (Categories::brands():
	 * a brand on top, the categories of its products under it; only the brand when the categories
	 * come from another source) and the values of the keys (Stock::summary(), for the stock of the
	 * mapping: a key of text with too many different values, a name, is left out). One pass of the
	 * whole file (tests; the probe reads in tasks, tally()).
	 *
	 * @return array{records: int, categories: array, brands: array<string, array{path: string[], count: int, category: string}>, values: array<string, array>}
	 */
	public static function scan( string $file, Profile $profile, array $source ): array {
		$acc  = self::tally_new();
		$norm = new Normalizer( $source, $profile );

		foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
			self::tally( $acc, $norm, $node, $source, false );
		}

		return self::tally_end( $acc )[0];
	}

	private static function tally_new(): array {
		return array(
			'records'    => 0,
			'categories' => array(),
			'brands'     => array(),
			'tally'      => array(),
			'sku'        => array(),
			'stocked'    => array(),
			'keys'       => array(),
		);
	}

	/**
	 * Adds one record to a scan.
	 *
	 * @param bool $sets Keep its sku, its category and whether it is in stock (availability()).
	 * @throws \RuntimeException When the trees grow past what a shop's tree can be.
	 */
	private static function tally( array &$acc, Normalizer $norm, $node, array $source, bool $sets ): void {
		++$acc['records'];

		// A record without a sku counts, and its keys' values too; it has no category or brand.
		$row       = (array) $norm->normalize( $node );
		$path      = (array) ( $row['category_path'] ?? array() );
		$sku       = (string) ( $row['sku'] ?? '' );
		$available = Categories::available( $row );

		Stock::tally( $acc['tally'], $node->leaves(), (string) ( $source['decimal'] ?? 'auto' ) );
		Categories::count( $acc['brands'], Categories::branded( $acc['brands'], (string) ( $row['brand'] ?? '' ), $path ), false );
		Categories::count( $acc['categories'], $path, $available );

		if ( count( $acc['categories'] ) > self::MAX_CATEGORIES || count( $acc['brands'] ) > self::MAX_BRANDS ) {
			/* translators: 1: source name, 2: categories, 3: rows of the brands' tree */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s ima više od %2$d kategorija ili %3$d brendova po kategorijama. To nije stablo kategorija trgovine: provjeri ključeve odabrane za kategoriju i brend.', 'connect-by-code' ), Progress::label( $source ), self::MAX_CATEGORIES, self::MAX_BRANDS ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( $sets && '' !== $sku ) {
			$hash               = self::hash( $sku );
			$acc['sku'][ $hash ] = $path ? ( $acc['keys'][ Rules::key( $path ) ] ??= count( $acc['keys'] ) ) : -1;

			if ( $available ) {
				$acc['stocked'][ $hash ] = true;
			}
		}
	}

	/** @return array{0: array, 1: array} The scan, and its sets (sku, stocked, keys). */
	private static function tally_end( array $acc ): array {
		ksort( $acc['categories'] );
		ksort( $acc['brands'] );

		$scan = array(
			'records'    => $acc['records'],
			'categories' => $acc['categories'],
			'brands'     => Categories::by_brand( $acc['brands'] ),
			'values'     => self::summaries( $acc['tally'], $acc['records'] ),
		);

		return array( $scan, array_intersect_key( $acc, array_flip( array( 'sku', 'stocked', 'keys' ) ) ) );
	}

	/** Stores a source's scan read with its mapping, and its sets. */
	private static function scanned( array &$draft, array $source, array $acc ): void {
		[ $scan, $sets ] = self::tally_end( $acc );

		$draft['probe']['sources'][ $source['id'] ] = array_merge( $draft['probe']['sources'][ $source['id'] ], $scan, array( 'scan' => self::scan_key( $source ) ) );
		self::put( $draft, 'scan:' . $source['id'], $sets );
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
