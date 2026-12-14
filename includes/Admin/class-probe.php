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
 * A ZIP download stays in the draft (archives) and the source's file of it is unpacked (Archive):
 * another file of it is read without a new download (rechoose()), and the sources of one address
 * (files of one ZIP) share one download. An archive with several data files lists them (entries)
 * for the source list's choice.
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
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Import\Tree;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Reader\Readers;
use ConnectByCode\Reader\Xml_Node;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Archive;
use ConnectByCode\Source\Fetched;
use ConnectByCode\Source\Http;
use ConnectByCode\Source\Per_Item;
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

	/** Distinct values of one key of a source a link is looked for (linking()); a key with more is left out. */
	private const LINK_VALUES = 200000;

	/** Candidate links kept per source, best first. */
	private const LINK_PAIRS = 200;

	/** Seconds a link's preview may read the downloads (link_preview()): longer is an error, never a part. */
	private const PREVIEW = 20;

	/** Records of each kind a link's preview shows. */
	private const PREVIEW_SHOW = 5;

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
		wp_delete_file( (string) ( $draft['archives'][ $id ] ?? '' ) );
		Http::forget( (string) ( $draft['downloading'][ $id ] ?? '' ) );
		unset( $draft['archives'][ $id ], $draft['fetched'][ $id ], $draft['downloading'][ $id ], $draft['tries'][ $id ], $draft['host_keys'][ $id ] );
		self::rechoose( $draft, $id );
	}

	/** A source reads another file of its ZIP download: what was read of it goes, the archive stays (no new download). */
	public static function rechoose( array &$draft, string $id ): void {
		wp_delete_file( (string) ( $draft['files'][ $id ] ?? '' ) );
		unset( $draft['files'][ $id ], $draft['probe']['sources'][ $id ], $draft['errors'][ $id ], $draft['layout'][ $id ], $draft['entries'][ $id ] );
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
			} elseif ( $now && 'unpack' === $view['step'] ) {
				$state = array( 'download', __( 'Raspakiravanje…', 'connect-by-code' ) );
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
	 * Files the live drafts still use (Scheduler::sweep() keeps them): downloads (ZIP archives and
	 * their files unpacked), a download's part and its note and rest, sets, work.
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
				$out   = array_merge( $out, array_values( (array) $draft['files'] ), array_values( (array) ( $draft['archives'] ?? array() ) ), array_values( (array) ( $draft['sets'] ?? array() ) ), array( (string) ( $draft['work']['file'] ?? '' ) ), $parts, preg_filter( '/$/', '.part', $parts ), preg_filter( '/$/', '.rest', $parts ) );
			}
		}

		return array_values( array_filter( $out ) );
	}

	public static function forget( string $token, array $draft ): void {
		array_map( 'wp_delete_file', array_merge( array_values( $draft['files'] ), array_values( (array) ( $draft['archives'] ?? array() ) ), array_values( (array) ( $draft['sets'] ?? array() ) ), array( (string) ( $draft['work']['file'] ?? '' ) ) ) );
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
			// A template lists a switched-off group with the others: nothing reads or fetches it (Profile::settle()).
			$draft['profile'] = Profile::settle( (array) ( $draft['profile'] ?? array() ) );
			$budget           = new Budget();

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
				try {
					if ( is_readable( (string) ( $draft['archives'][ $id ] ?? '' ) ) ) {
						self::unpack( $draft, $source, $index );
					} else {
						self::download( $draft, $profile, $source, $index, $token );
					}
				} catch ( \RuntimeException $e ) {
					self::skip( $draft, $profile, $source, $e );
				}

				return false;
			}
		}

		foreach ( $profile->sources as $index => $source ) {
			if ( empty( $found[ $source['id'] ]['complete'] ) ) {
				try {
					self::detect( $draft, $profile, $source, $index, $budget );
				} catch ( \RuntimeException $e ) {
					self::skip( $draft, $profile, $source, $e );
				}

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

			if ( ! self::linking( $draft, $ask['join'], $draft['probe']['joined']['checks'], $budget ) ) {
				return false;
			}

			// The example with the new main sku or links: its products' records found again.
			return self::examples( $draft, self::identified( $draft, $ask['join'], $draft['probe']['joined']['checks'] ), $budget );
		}

		if ( ! isset( $ask['scan'] ) ) {
			if ( ! self::joins( $draft, $draft['profile']['sources'], false, $budget ) ) {
				return false;
			}

			self::joined( $draft );

			if ( ! self::linking( $draft, $draft['profile']['sources'], array(), $budget ) ) {
				return false;
			}

			self::linked( $draft );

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
	 * A source of an optional group (Profile::settle()) that cannot be fetched or read: the group is
	 * turned off with what it read, and the probe goes on with the rest; the warning (skipped: group
	 * => its label and the reason) says the group's data are not connected. Any other source fails
	 * the probe, as does a server key that waits for the user's confirmation (Source_Edit::trust()).
	 *
	 * @throws \RuntimeException When the source is not of an optional group.
	 */
	private static function skip( array &$draft, Profile $profile, array $source, \RuntimeException $e ): void {
		$group = (string) $source['group'];

		if ( '' === $group || empty( $profile->groups[ $group ]['optional'] ) || isset( $draft['host_keys'][ $source['id'] ] ) ) {
			throw $e;
		}

		$draft['probe']['skipped'][ $group ] = array(
			'label'  => $profile->groups[ $group ]['label'],
			'source' => Progress::label( $source ),
			'reason' => (string) ( $draft['errors'][ $source['id'] ] ?? Log::mask( $e->getMessage() ) ),
		);

		foreach ( $profile->sources as $own ) {
			if ( $own['group'] === $group ) {
				self::drop_sample( $draft, $own['id'] );
			}
		}

		$draft['profile'] = Profile::settle( $draft['profile'], array( $group => false ) );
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

		$shared = self::shared( $draft, $profile, $source );
		$local  = (string) ( $draft['local'][ $id ] ?? '' );

		if ( Per_Item::is( $source ) ) {
			// Read one product at a time: never a call in the wizard; the answers kept, and an uploaded answer as an example (sku "sample").
			$fetched         = Per_Item::local( $source, $profile, '' !== $local && 'kept' !== $local ? $local : '' );
			$fetched->called = false;
		} elseif ( 'kept' === $local ) {
			// The user's choice: the kept copy of this address and access whatever the wait, with its own age; no call.
			$fetched = Recent::kept( Recent::key( $source, $profile ) ) ?? Fetched::refused( __( 'za ovu adresu i prijavu nema zadržane lokalne kopije (čuva se dan nakon zadnjeg potpuno pročitanog preuzimanja). Odaberi „Preuzmi od dobavljača” ili učitaj datoteku.', 'connect-by-code' ) );
			$fetched->called = false;
		} elseif ( '' !== $local ) {
			// An uploaded file (Source_Edit::local()): the operator's, not a fetch; read once, then the draft has it.
			$fetched         = is_readable( $local ) ? new Fetched( Fetched::OK, $local, true ) : Fetched::refused( __( 'učitana datoteka više nije dostupna. Učitaj je ponovno.', 'connect-by-code' ) );
			$fetched->called = false;
			$local           = 'file';
		} elseif ( '' !== $shared && copy( $shared, $into ) ) {
			// Another source of the same address (another file of its ZIP) brought the download: no second call.
			$fetched         = new Fetched( Fetched::OK, $into, true );
			$fetched->called = false;
			$fetched->age    = max( 0, time() - (int) filemtime( $shared ) );
		} else {
			$fetched = $tries > self::TRIES ? Fetched::failed( __( 'Preuzimanje je više puta prekinuto (veza s dobavljačem ili hosting).', 'connect-by-code' ) ) : Sources::fetch( $source, $profile, array( 'into' => $into ), Sources::PROBE );
		}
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

		unset( $draft['downloading'][ $id ], $draft['tries'][ $id ], $draft['host_keys'][ $id ] );

		// An SFTP server's fingerprint waits for the user's confirmation (Source_Edit::trust()).
		if ( '' !== $fetched->host_key ) {
			$draft['host_keys'][ $id ] = $fetched->host_key;
		}

		if ( ! $fetched->ok() ) {
			/* translators: %d: attempts */
			$error                  = $fetched->error . ( $fetched->retry ? ' ' . sprintf( __( '(pokušaja: %d)', 'connect-by-code' ), $tries ) : '' );
			$draft['errors'][ $id ] = Log::mask( $error );

			/* translators: 1: source name, 2: reason */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), Progress::label( $source ), $error ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$draft['fetched'][ $id ] = array(
			'age'   => $fetched->age,
			'wait'  => $fetched->wait,
			// A new download (not the kept one, nor another source's, nor the user's local data) is kept once all of it was read.
			'keep'  => 0 === $fetched->age && 'file' !== $source['transport'] && '' === $shared && '' === $local,
			// Local data the user chose (kept, file): no call, no fetch.
			'local' => $local,
		);

		if ( 'file' === $local ) {
			$draft['local'][ $id ] = 'file';
		}
		unset( $draft['errors'][ $id ] );

		// The draft deletes its files: one it did not make (an operator's local file) is copied first, never taken.
		if ( ! $fetched->temporary && ! copy( $fetched->file, $into ) ) {
			/* translators: %s: source name */
			throw new \RuntimeException( sprintf( __( 'Izvor %s: datoteka se ne može kopirati u privremenu mapu.', 'connect-by-code' ), Progress::label( $source ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$fetched->file = $fetched->temporary ? $fetched->file : $into;

		if ( Archive::is( $fetched->file ) ) {
			$draft['archives'][ $id ] = $fetched->file;
			self::unpack( $draft, $source, $index );
		} else {
			$draft['files'][ $id ] = $fetched->file;
		}
	}

	/** The download of another source of the draft with the same address and access (Recent::key()), or ''. */
	private static function shared( array $draft, Profile $profile, array $source ): string {
		foreach ( $profile->sources as $other ) {
			$file = (string) ( $draft['archives'][ $other['id'] ] ?? $draft['files'][ $other['id'] ] ?? '' );

			if ( $other['id'] !== $source['id'] && '' !== $file && is_readable( $file ) && Recent::key( $other, $profile ) === Recent::key( $source, $profile ) ) {
				return $file;
			}
		}

		return '';
	}

	/**
	 * The source's file of its ZIP download (Archive) into a temp file of its own. The names of an
	 * archive's several data files stay in the draft for the source list's choice (entries); a
	 * broken or unsafe archive goes, so the next test downloads it again.
	 *
	 * @throws \RuntimeException When the file cannot be unpacked, or has to be chosen first.
	 */
	private static function unpack( array &$draft, array $source, int $index ): void {
		$id      = $source['id'];
		$archive = (string) $draft['archives'][ $id ];

		Progress::phase( 'unpack', 0, $index, (string) ( $source['name'] ?? '' ), $source['role'] );
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$into = wp_tempnam( 'cbc-feed' );
		unset( $draft['entries'][ $id ] );

		try {
			$files = Archive::files( $archive );

			if ( count( $files ) > 1 ) {
				$draft['entries'][ $id ] = array_map( 'strval', array_keys( $files ) );
			}

			Archive::unpack( $archive, Archive::pick( $files, (string) ( $source['entry'] ?? '' ) ), $into );
		} catch ( \RuntimeException $e ) {
			wp_delete_file( $into );

			if ( Archive::CHOOSE !== $e->getCode() ) {
				wp_delete_file( $archive );
				unset( $draft['archives'][ $id ] );
			}

			$draft['errors'][ $id ] = Log::mask( $e->getMessage() );

			/* translators: 1: source name, 2: reason */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s: %2$s', 'connect-by-code' ), Progress::label( $source ), $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$draft['files'][ $id ] = $into;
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
			// Found once per source, not again by every task of its pass; an HTML page or a message is no feed.
			if ( ! isset( $draft['layout'][ $id ] ) ) {
				Readers::check( $file, '' !== (string) $source['format'] ? (string) $source['format'] : Readers::sniff( $file ) );
				$draft['layout'][ $id ] = Detector::layout( $file, (string) $source['format'], (string) $source['record'] );
			}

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

			// A source read one product at a time has no answers before its first content cycle: its mapping stands as set.
			if ( ! $detected['records'] && ! Per_Item::is( $source ) ) {
				throw new \RuntimeException( Readers::nothing( $file, $format, $record ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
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
			'local'    => (string) ( $got['local'] ?? '' ),
			'complete' => true,
		);
		unset( $draft['errors'][ $id ] );

		if ( $scan ) {
			self::scanned( $draft, $source, $acc['scan'] );
		}

		// All of it was read without error: the first import and a later local read start from it, as old as the download.
		if ( ! empty( $got['keep'] ) ) {
			$copy      = new Fetched( Fetched::OK, (string) ( $draft['archives'][ $id ] ?? $file ) );
			$copy->age = max( 0, time() - (int) filemtime( $copy->file ) );
			Recent::keep( Recent::key( $source, $profile ), $copy, false );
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
		return md5( (string) wp_json_encode( array( array_intersect_key( $source, array_flip( array( 'format', 'record', 'encoding', 'delimiter', 'decimal' ) ) ), array_intersect_key( (array) $source['fields'], array_flip( array( 'sku', 'category_path', 'brand', 'stock', 'in_stock', 'currency' ) ) ) ) ) );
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

			$out[ $source['id'] ] = array_intersect_key( $found, array_flip( array( 'records', 'categories', 'brands', 'currencies', 'values' ) ) );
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

			// A linked source's identifier is a value of another source, not a sku of the main one.
			if ( $source['id'] !== $main && empty( $source['link'] ) && isset( $found[ $source['id'] ] ) && ( $again || ! $kept || in_array( $source['id'], $built, true ) ) ) {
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
		return new Normalizer( array_merge( $source, array( 'fields' => array( 'sku' => $source['fields']['sku'] ), 'own' => null, 'decimal' => $source['decimal'] ?? 'auto' ) ), self::profile( $draft ) );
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

			if ( $source['id'] !== $main && empty( $source['link'] ) && null !== $check ) {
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
			$parts[] = array( array_intersect_key( $source, array_flip( array( 'id', 'role', 'format', 'record', 'encoding', 'delimiter', 'decimal', 'link', 'tree' ) ) ), $source['fields']['sku'] ?? null, is_readable( $file ) ? array( filesize( $file ), filemtime( $file ) ) : null );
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
		$others = self::parents_first( array_values( array_filter( array_map( static fn( $s ) => self::layout( $draft, $s ), $sources ), static fn( $s ) => $s['id'] !== $main['id'] ) ) );
		$sku    = isset( $main['fields']['sku'] );
		$work   = ( $draft['example']['basis'] ?? '' ) === $basis ? $draft['example'] : array( 'basis' => $basis );

		foreach ( $others as $other ) {
			$name = "has:{$basis}:{$other['id']}";

			if ( ! $sku || ! isset( $other['fields']['sku'] ) || ! empty( $other['link'] ) || isset( $draft['sets'][ $name ] ) ) {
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
			$has    = array_map( static fn( $o ) => self::set( $draft, "has:{$basis}:{$o['id']}" ), array_filter( $others, static fn( $o ) => $sku && isset( $o['fields']['sku'] ) && empty( $o['link'] ) ) );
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
			// A linked source: its records of the example are those its parent's record names (a chain level by level).
			$look = empty( $other['link'] ) ? $want : self::named( $work, $main, $sources, $other );

			if ( $look ) {
				$fields = (array) ( $draft['probe']['sources'][ $other['id'] ]['fields'] ?? array() );
				$lists  = array_flip( array_map( static fn( $f ) => is_array( $f['path'] ) ? (string) $f['path']['path'] : $f['path'], array_filter( $fields, static fn( $f ) => ! empty( $f['list'] ) || is_array( $f['path'] ) ) ) );

				// A key mapped to a list (a gallery) gathers the records of one product, as the import does (Resolver).
				foreach ( (array) $other['fields'] as $target => $spec ) {
					if ( ! empty( Profile::targets( true )[ $target ]['gather'] ) ) {
						foreach ( array_filter( (array) ( is_array( $spec ) && isset( $spec['path'] ) ? $spec['path'] : $spec ), 'is_string' ) as $path ) {
							$lists[ $path ] = true;
						}
					}
				}
				$keys   = array_column( array_filter( $fields, static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) ), 'path' );
				$spec   = $other['fields']['sku'] ?? null;
				$own    = is_string( $spec ) ? $spec : ( is_array( $spec ) && is_string( $spec['path'] ?? null ) ? $spec['path'] : '' );
				$norm   = '' !== $own && Profile::PATH !== $own ? self::identity( $draft, $other ) : null;
				$by     = array();

				// A tree found by its full path: each record's path key, as the import stages it (a path two records have finds neither).
				if ( Profile::PATH === $own && ! empty( $other['tree'] ) ) {
					$built = self::tree_of( $draft, $sources, $other );

					foreach ( $built['paths'] as $nid => $levels ) {
						if ( ! isset( $built['same'][ $nid ] ) && '' !== Profile::path_key( $levels ) ) {
							$by[ (string) $nid ] = Profile::path_key( $levels );
						}
					}
				}

				$each   = static function ( $node ) use ( &$found, $look, $keys, $own, $norm, $fields, $lists, $by, $other ): void {
					$hits = array();

					if ( $by ) {
						$path = $by[ Normalizer::plain( (string) ( $node->values( $other['tree']['id'] )[0] ?? '' ) ) ] ?? '';

						if ( '' !== $path && isset( $look[ self::hash( $path ) ] ) ) {
							$hits[ Profile::PATH ] = $look[ self::hash( $path ) ];
						}
					}

					foreach ( $keys as $path ) {
						$value = $path === $own ? (string) ( $norm->normalize( $node )['sku'] ?? '' ) : (string) ( $node->values( $path )[0] ?? '' );

						if ( '' !== $value && mb_strlen( $value ) <= self::JOIN_LENGTH && isset( $look[ self::hash( $value ) ] ) ) {
							$hits[ $path ] = $look[ self::hash( $value ) ];
						}
					}

					if ( ! $hits ) {
						return;
					}

					$values = self::values_of( $node, $fields );

					// Several records of the product: lists gather; a value of one that they give differently is a
					// conflict (#conflict), shown as such and never as the last one, as the import leaves it out (Resolver::values()).
					foreach ( $hits as $path => $i ) {
						foreach ( $values as $label => $list ) {
							$had = (array) ( $found[ $i ][ $path ][ $label ] ?? array() );

							if ( isset( $lists[ $label ] ) || ( $had && $list && $had !== $list ) ) {
								$found[ $i ][ $path ][ $label ] = array_slice( array_values( array_unique( array_merge( $had, $list ) ) ), 0, self::EXAMPLE_VALUES );
							} elseif ( ! $had ) {
								$found[ $i ][ $path ][ $label ] = $list;
							}

							if ( ! isset( $lists[ $label ] ) && $had && $list && $had !== $list ) {
								$found[ $i ][ $path ]['#conflict'][ $label ] = true;
							}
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
	 * The values the example's records of a linked source's parent have at its key, as find:
	 * looks for them (hash => pool index): the main source's from the pool, another's from what
	 * was found of it (sources come parents first). A tree's full path is looked for by the path
	 * the parent's keys make (Profile::path_key()).
	 */
	private static function named( array $work, array $main, array $sources, array $source ): array {
		$link   = $source['link'];
		$parent = self::by_id( $sources, $link['source'] );
		$spec   = $parent['fields']['sku'] ?? null;
		$path   = is_string( $spec ) ? $spec : ( is_array( $spec ) && is_string( $spec['path'] ?? null ) ? $spec['path'] : '' );
		$want   = array();

		foreach ( $work['pool'] as $i => $item ) {
			$of = static fn( string $key ) => $parent['id'] === $main['id'] ? (array) ( $item['values'][ $key ] ?? array() ) : (array) ( $work['found'][ $parent['id'] ][ $i ][ $path ][ $key ] ?? array() );

			if ( Profile::PATH === ( $source['fields']['sku'] ?? '' ) ) {
				$key = Profile::path_key( array_merge( array(), ...array_map( $of, array_map( 'strval', (array) $link['to'] ) ) ) );

				if ( '' !== $key ) {
					$want[ self::hash( $key ) ] = $i;
				}

				continue;
			}

			foreach ( $of( (string) $link['to'] ) as $value ) {
				$want[ self::hash( (string) $value ) ] = $i;
			}
		}

		return $want;
	}

	/** @return array[] Sources with each parent before the sources linked to it. */
	private static function parents_first( array $sources ): array {
		$out  = array();
		$left = $sources;

		while ( $left ) {
			$moved = false;

			foreach ( $left as $i => $source ) {
				if ( empty( $source['link'] ) || isset( $out[ $source['link']['source'] ] ) || ! in_array( $source['link']['source'], array_column( $left, 'id' ), true ) ) {
					$out[ $source['id'] ] = $source;
					unset( $left[ $i ] );
					$moved = true;
				}
			}

			if ( ! $moved ) {
				$out += array_column( $left, null, 'id' );
				break;
			}
		}

		return array_values( $out );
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

	/**
	 * Links another source than the main one may have (Profile::links()): for every source that is
	 * linked, or that the main sku does not join (join()), which key of it holds the values of which
	 * key of another source. Values decide, over all records of all sources, never the names: each
	 * such source's keys are read once (their values, compared as the staging compares identifiers:
	 * case aside), then every other source once, counting per pair of keys the shared values, the
	 * records of the other source that have the key and those that find a record (linking pairs,
	 * best first). A link is suggested (check: ok) when one pair shares at least JOIN_MIN values and
	 * JOIN_SHARE of the source's own, and no other pair with other values comes within JOIN_CLOSE;
	 * otherwise the user picks (ambiguous, few, none). Memory follows the linked sources' keys (a key
	 * with more than LINK_VALUES values is left out), never the other sources'. Kept by what it was
	 * read from (link_basis()), so another choice in the mapping reads nothing again.
	 *
	 * @param array[] $sources The sources (the mapping's choice when asked).
	 * @param array[] $checks  join() checks of this pass, by source id (else the probe's).
	 * @return bool Done (false: the budget ran out, the work is saved).
	 */
	private static function linking( array &$draft, array $sources, array $checks, Budget $budget ): bool {
		$main     = Profile::main( $sources );
		$children = array();

		foreach ( $sources as $source ) {
			$check = $checks[ $source['id'] ] ?? ( $draft['probe']['sources'][ $source['id'] ]['join_check'] ?? null );

			if ( $source['id'] !== $main && isset( $draft['probe']['sources'][ $source['id'] ] ) && ( ! empty( $source['link'] ) || ( null !== $check && 'ok' !== $check['status'] ) ) ) {
				$children[] = (string) $source['id'];
			}
		}

		$basis = self::link_basis( $draft, $sources, $children );

		if ( ( $draft['probe']['linking']['basis'] ?? '' ) === $basis ) {
			return true;
		}

		$by    = array_column( array_map( static fn( $s ) => self::layout( $draft, $s ), $sources ), null, 'id' );
		$pairs = array();

		foreach ( $children as $id ) {
			$name = "lkeys:{$basis}:{$id}";

			if ( isset( $draft['sets'][ $name ] ) ) {
				continue;
			}

			$keys = self::link_keys( $draft, $id );
			$acc  = array();
			$each = static function ( $node ) use ( &$acc, $keys ): void {
				foreach ( $keys as $path ) {
					$value = trim( (string) ( $node->values( $path )[0] ?? '' ) );

					if ( '' === $value || mb_strlen( $value ) > self::JOIN_LENGTH || false === ( $acc[ $path ] ?? null ) ) {
						continue;
					}

					$hash                  = self::hash( mb_strtolower( $value ) );
					$acc[ $path ][ $hash ] = ( $acc[ $path ][ $hash ] ?? 0 ) + 1;

					if ( count( $acc[ $path ] ) > self::LINK_VALUES ) {
						$acc[ $path ] = false;
					}
				}
			};

			Progress::phase( 'join' );

			if ( ! self::walk( $draft, $name, $by[ $id ], $budget, $each, $acc ) ) {
				return false;
			}

			self::put( $draft, $name, array_filter( $acc ) );
		}

		$own   = array();
		$index = array();

		foreach ( $children as $id ) {
			$own[ $id ] = self::set( $draft, "lkeys:{$basis}:{$id}" );

			foreach ( $own[ $id ] as $path => $values ) {
				foreach ( array_keys( $values ) as $hash ) {
					$index[ $hash ][] = array( $id, $path );
				}
			}
		}

		foreach ( $children ? $by : array() as $from => $source ) {
			$name = "lfrom:{$basis}:{$from}";

			if ( isset( $draft['sets'][ $name ] ) ) {
				continue;
			}

			$keys = self::link_keys( $draft, (string) $from );
			$acc  = array( 'named' => array(), 'pairs' => array() );
			$each = static function ( $node ) use ( &$acc, $keys, $index, $from ): void {
				foreach ( $keys as $key ) {
					$values = array_filter( Normalizer::keys( $node->values( $key ) ), static fn( $v ) => mb_strlen( $v ) <= self::JOIN_LENGTH );
					$hit    = array();

					if ( ! $values ) {
						continue;
					}

					$acc['named'][ $key ] = ( $acc['named'][ $key ] ?? 0 ) + 1;

					foreach ( $values as $value ) {
						$hash = self::hash( mb_strtolower( $value ) );

						foreach ( $index[ $hash ] ?? array() as [ $id, $path ] ) {
							if ( $id !== $from ) {
								$acc['pairs'][ $id ][ $path ][ $key ]['shared'][ $hash ] = true;
								$hit[ $id ][ $path ] = true;
							}
						}
					}

					foreach ( $hit as $id => $paths ) {
						foreach ( array_keys( $paths ) as $path ) {
							$acc['pairs'][ $id ][ $path ][ $key ]['matched'] = ( $acc['pairs'][ $id ][ $path ][ $key ]['matched'] ?? 0 ) + 1;
						}
					}
				}
			};

			Progress::phase( 'join' );

			if ( ! self::walk( $draft, $name, $source, $budget, $each, $acc ) ) {
				return false;
			}

			self::put( $draft, $name, $acc );
		}

		$sets = array();

		foreach ( $children ? $by : array() as $from => $source ) {
			$acc = self::set( $draft, "lfrom:{$basis}:{$from}" );

			foreach ( (array) ( $acc['pairs'] ?? array() ) as $id => $paths ) {
				foreach ( $paths as $path => $tos ) {
					foreach ( $tos as $to => $pair ) {
						$sets[ $id ][]   = array_keys( $pair['shared'] );
						$pairs[ $id ][] = array(
							'key'     => (string) $path,
							'source'  => (string) $from,
							'to'      => (string) $to,
							'shared'  => count( $pair['shared'] ),
							'values'  => count( $own[ $id ][ $path ] ),
							'one'     => count( $own[ $id ][ $path ] ) === array_sum( $own[ $id ][ $path ] ),
							'named'   => (int) ( $acc['named'][ $to ] ?? 0 ),
							'matched' => (int) ( $pair['matched'] ?? 0 ),
						);
					}
				}
			}
		}

		$out = array(
			'basis'  => $basis,
			'pairs'  => array(),
			'checks' => array(),
		);

		foreach ( $children as $id ) {
			$list  = $pairs[ $id ] ?? array();
			$order = array_keys( $list );

			usort( $order, static fn( $a, $b ) => $list[ $b ]['shared'] <=> $list[ $a ]['shared'] );

			$out['pairs'][ $id ]  = array_values( array_map( static fn( $i ) => $list[ $i ], array_slice( $order, 0, self::LINK_PAIRS ) ) );
			$out['checks'][ $id ] = self::link_decide( $list, $order, (array) ( $sets[ $id ] ?? array() ) );
		}

		foreach ( array_keys( (array) $draft['sets'] ) as $name ) {
			if ( str_starts_with( (string) $name, "lkeys:{$basis}:" ) || str_starts_with( (string) $name, "lfrom:{$basis}:" ) ) {
				wp_delete_file( (string) $draft['sets'][ $name ] );
				unset( $draft['sets'][ $name ] );
			}
		}

		$draft['probe']['linking'] = $out;

		// What the mapping and the source list show of it: each pair's sentence, the check's.
		$labels = array_map( array( Progress::class, 'label' ), $by );

		foreach ( $draft['probe']['sources'] as $id => &$found ) {
			unset( $found['link_pairs'], $found['link_check'] );

			if ( isset( $out['checks'][ $id ] ) ) {
				$found['link_pairs'] = array_map( static fn( $p ) => array_intersect_key( $p, array_flip( array( 'key', 'source', 'to' ) ) ) + array( 'text' => self::link_text( $p, $labels ) ), $out['pairs'][ $id ] );
				$found['link_check'] = $out['checks'][ $id ] + array( 'text' => self::link_text( $out['checks'][ $id ], $labels ) );
			}
		}
		unset( $found );

		return true;
	}

	/**
	 * The link of linking()'s pairs (best first, by $order) that is sure: status ok with its pair,
	 * ambiguous with the close ones, few, small or none.
	 *
	 * @param array[] $pairs All pairs of the source.
	 * @param int[]   $order Their indexes, best first.
	 * @param array[] $sets  Shared values of each pair.
	 */
	private static function link_decide( array $pairs, array $order, array $sets ): array {
		if ( ! $order ) {
			return array( 'status' => 'none' );
		}

		$best = $pairs[ $order[0] ];
		$sure = static fn( $p ) => $p['shared'] >= self::JOIN_MIN && $p['shared'] >= self::JOIN_SHARE * $p['values'];

		if ( $best['values'] < self::JOIN_MIN ) {
			return array( 'status' => 'small' ) + $best;
		}

		if ( ! $sure( $best ) ) {
			return array( 'status' => 'few' ) + $best;
		}

		$close = array();

		foreach ( array_slice( $order, 1 ) as $i ) {
			if ( $pairs[ $i ]['shared'] >= self::JOIN_CLOSE * $best['shared'] && $sure( $pairs[ $i ] ) && $sets[ $i ] !== $sets[ $order[0] ] ) {
				$close[] = $pairs[ $i ];
			}
		}

		return $close ? array( 'status' => 'ambiguous', 'close' => array_slice( $close, 0, 3 ) ) + $best : array( 'status' => 'ok' ) + $best;
	}

	/** What linking() depends on: the linked sources, every source's layout and download. */
	private static function link_basis( array $draft, array $sources, array $children ): string {
		$parts = array( $children );

		foreach ( $sources as $source ) {
			$source  = self::layout( $draft, $source );
			$file    = (string) ( $draft['files'][ $source['id'] ] ?? '' );
			$parts[] = array( $source['id'], $source['format'], $source['record'], is_readable( $file ) ? array( filesize( $file ), filemtime( $file ) ) : null );
		}

		return md5( (string) wp_json_encode( $parts ) );
	}

	/** @return string[] Keys of a source a link may use: one value each, not pairs. */
	private static function link_keys( array $draft, string $id ): array {
		return array_values( array_column( array_filter( (array) ( $draft['probe']['sources'][ $id ]['fields'] ?? array() ), static fn( $f ) => is_string( $f['path'] ) && empty( $f['list'] ) ), 'path' ) );
	}

	/**
	 * A source of the form that the main sku does not join takes the link linking() is sure of, when
	 * it leads to a source joined by the main sku (never a chain the user did not see).
	 */
	private static function linked( array &$draft ): void {
		$checks = (array) ( $draft['probe']['linking']['checks'] ?? array() );

		foreach ( $draft['profile']['sources'] as &$source ) {
			$check  = $checks[ $source['id'] ] ?? null;
			$parent = null === $check || 'ok' !== $check['status'] ? null : self::by_id( $draft['profile']['sources'], $check['source'] );

			if ( $parent && empty( $parent['link'] ) && ! isset( $checks[ $parent['id'] ] ) && empty( $source['link'] ) && in_array( $source['id'], (array) $draft['built'], true ) ) {
				$source['fields'] = array( 'sku' => $check['key'] ) + array_diff_key( (array) $source['fields'], array( 'sku' => 1 ) );
				$source['link']   = array(
					'source' => $check['source'],
					'to'     => $check['to'],
				);
			}
		}
		unset( $source );
	}

	/**
	 * One sentence on a link (a pair of linking(), or its check): what it links, how many values the
	 * sources share, how many records of the other source find one here and the relation.
	 *
	 * @param array                 $pair   key, source, to, shared, values, one, named, matched (status too for a check).
	 * @param array<string, string> $labels Source names by id.
	 */
	public static function link_text( array $pair, array $labels ): string {
		$status = $pair['status'] ?? 'ok';

		if ( 'none' === $status || ! isset( $pair['source'] ) ) {
			return __( 'Nijedan ključ ovog izvora nema vrijednosti koje postoje u drugom izvoru. Provjeri izvor ili odaberi vezu ručno.', 'connect-by-code' );
		}

		$many = $pair['matched'] > $pair['shared'];
		$text = sprintf(
			/* translators: 1: key of this source, 2: other source, 3: its key, 4: shared values, 5: values of this key, 6: records of the other source that find one, 7: its records with the key */
			__( '%1$s = %2$s · %3$s: zajedničkih vrijednosti %4$d od %5$d; zapis ovdje ima %6$d od %7$d zapisa povezanog izvora.', 'connect-by-code' ),
			self::bare( $pair['key'] ),
			$labels[ $pair['source'] ] ?? $pair['source'],
			self::bare( $pair['to'] ),
			$pair['shared'],
			$pair['values'],
			$pair['matched'],
			$pair['named']
		);

		$text .= ' ' . ( $pair['one'] && ! $many ? __( 'Odnos: jedan na jedan.', 'connect-by-code' ) : ( $pair['one'] ? __( 'Odnos: više na jedan (više zapisa povezanog izvora dijeli isti zapis ovog izvora).', 'connect-by-code' ) : ( $many ? __( 'Odnos: više na više; pojedinačne vrijednosti koje se razlikuju ne upisuju se.', 'connect-by-code' ) : __( 'Odnos: jedan na više (više zapisa ovog izvora po vrijednosti; popisi se skupljaju, pojedinačne vrijednosti koje se razlikuju ne upisuju se).', 'connect-by-code' ) ) ) );

		if ( 'ambiguous' === $status ) {
			return $text . ' ' . __( 'Više veza podjednako odgovara; potvrdi odgovarajuću.', 'connect-by-code' );
		}

		if ( in_array( $status, array( 'few', 'small' ), true ) ) {
			return $text . ' ' . __( 'Podudaranje je premalo za automatski prijedlog; potvrdi vezu ručno.', 'connect-by-code' );
		}

		return $text;
	}

	/**
	 * A source's link (as the profile or the mapping has it) with what linking() counted for it.
	 *
	 * @return array|null The pair (status ok), status none when the sources share no value, null when not counted yet.
	 */
	public static function link_check( array $draft, array $source ): ?array {
		$link  = (array) ( $source['link'] ?? array() );
		$spec  = $source['fields']['sku'] ?? null;
		$key   = is_string( $spec ) ? $spec : ( is_array( $spec ) && is_string( $spec['path'] ?? null ) ? $spec['path'] : '' );
		$pairs = $draft['probe']['linking']['pairs'][ $source['id'] ] ?? null;

		if ( ! $link || null === $pairs ) {
			return null;
		}

		foreach ( $pairs as $pair ) {
			if ( $pair['key'] === $key && $pair['source'] === $link['source'] && $pair['to'] === $link['to'] ) {
				return array( 'status' => 'ok' ) + $pair;
			}
		}

		return array( 'status' => 'none' );
	}

	/**
	 * A tree source's records from its download, as Tree::build() takes them: parent id and name by
	 * record id (plain text, as the staging normalizes them), null for an id whose records differ.
	 *
	 * @param float $until Time (microtime) the reading must end by; 0: none.
	 * @throws \RuntimeException When the source has no download, too many records for a tree, or the time ran out.
	 */
	private static function tree_nodes( array $draft, array $source, float $until ): array {
		$source = self::layout( $draft, $source );
		$file   = (string) ( $draft['files'][ $source['id'] ] ?? '' );

		if ( ! is_readable( $file ) ) {
			/* translators: %s: source name */
			throw new \RuntimeException( sprintf( __( 'Izvor %s još nije preuzet i analiziran.', 'connect-by-code' ), Progress::label( $source ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( (int) ( $draft['probe']['sources'][ $source['id'] ]['records'] ?? 0 ) > Tree::MAX_NODES ) {
			/* translators: 1: source name, 2: most records */
			throw new \RuntimeException( sprintf( __( 'Izvor %1$s ima više od %2$s zapisa i ne može biti stablo.', 'connect-by-code' ), Progress::label( $source ), number_format_i18n( Tree::MAX_NODES ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$tree  = $source['tree'];
		$nodes = array();
		$read  = 0;

		foreach ( Readers::make( $source['format'] )->records( $file, $source ) as $node ) {
			self::deadline( $until, ++$read );

			$id  = Normalizer::plain( (string) ( $node->values( $tree['id'] )[0] ?? '' ) );
			$one = array( Normalizer::plain( (string) ( $node->values( $tree['parent'] )[0] ?? '' ) ), Normalizer::plain( (string) ( $node->values( $tree['name'] )[0] ?? '' ) ) );

			if ( '' !== $id ) {
				$nodes[ $id ] = array_key_exists( $id, $nodes ) && $nodes[ $id ] !== $one ? null : $one;
			}
		}

		return $nodes;
	}

	/**
	 * A tree source's full paths from its download (Tree::build()), a linked tree's names standing in
	 * for its empty ones (Tree::fallback_source()), as the import builds them.
	 *
	 * @param array[] $sources The sources (with the link and tree as chosen).
	 */
	private static function tree_of( array $draft, array $sources, array $source, float $until = 0 ): array {
		$fallback = Tree::fallback_source( $sources, $source );
		$names    = array();

		foreach ( $fallback ? self::tree_nodes( $draft, $fallback, $until ) : array() as $id => $node ) {
			$names[ mb_strtolower( (string) $id ) ] = (string) ( $node[1] ?? '' );
		}

		return Tree::build( self::tree_nodes( $draft, $source, $until ), $source['tree'], $names );
	}

	/** Ends a reading of a preview whose time ran out: a clear error, never a part of the result. */
	private static function deadline( float $until, int $read, string $message = '' ): void {
		if ( $until && 0 === $read % self::CHECK && microtime( true ) > $until ) {
			throw new \RuntimeException( '' !== $message ? $message : __( 'Pregled veze traje predugo za ove datoteke. Spremi vezu: rezultat se vidi nakon obrade izvora.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}
	}

	/**
	 * What a preview of the example product reads in a source (rules_preview(), value_preview()):
	 * the source as the import reads it (its defaults, the mapping on screen), the example product,
	 * the source's download and the hashes of the product's identifiers there (its sku, or the
	 * values its link reaches).
	 *
	 * @return array{0: array, 1: array, 2: string, 3: array<string, int>}
	 * @throws \RuntimeException When there is no example, no download or no identifier.
	 */
	private static function example_of( array $draft, array $sources, string $id ): array {
		$sources = self::identified( $draft, $sources );
		$by      = array_column( $sources, null, 'id' );
		$main    = $by[ Profile::main( $sources ) ];
		$source  = self::layout( $draft, array_merge( array( 'decimal' => 'auto' ), self::profile( $draft )->source_by_id( $id ) ?? array(), $by[ $id ] ) );
		$item    = $draft['probe']['example']['pool'][0] ?? null;
		$file    = (string) ( $draft['files'][ $id ] ?? '' );

		if ( ! $item || '' === (string) $item['sku'] ) {
			throw new \RuntimeException( __( 'Primjer proizvoda još nije pronađen: pregled nije moguć dok se izvori ne analiziraju.', 'connect-by-code' ) );
		}

		if ( ! is_readable( $file ) ) {
			/* translators: %s: source name */
			throw new \RuntimeException( sprintf( __( 'Izvor %s nema valjanu lokalnu kopiju: pregled nije moguć dok se izvor ne preuzme i analizira.', 'connect-by-code' ), Progress::label( $source ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( Profile::PATH === ( $source['fields']['sku'] ?? '' ) || ! isset( $source['fields']['sku'] ) ) {
			throw new \RuntimeException( __( 'Ovaj izvor nema identifikator proizvoda za pregled: odaberi ga u mapiranju.', 'connect-by-code' ) );
		}

		$look = empty( $source['link'] )
			? array( self::hash( (string) $item['sku'] ) => 0 )
			: self::named(
				array(
					'pool'  => array( array( 'sku' => $item['sku'], 'values' => (array) $item['main'] ) ),
					'found' => array_map( static fn( $f ) => array( 0 => (array) $f ), (array) $item['found'] ),
				),
				$main,
				$sources,
				$source
			);

		return array( $source, $item, $file, $look );
	}

	/**
	 * Which value of a field's chain the example product gets, as the import chooses it
	 * (Staging::fallback()): each candidate read from its source's download with its own processing
	 * (value_preview()) or rules (rules_preview()); the first with a value wins. A candidate that
	 * cannot be read says why and the chain goes on.
	 *
	 * @param array[] $chain source, path, records, value (as the dialog sends it), in order.
	 * @return array{items: array[], won: int|null} items: label, values, why.
	 */
	public static function chain_preview( array $draft, array $sources, string $target, array $chain ): array {
		$by    = array_column( $sources, null, 'id' );
		$items = array();
		$won   = null;

		foreach ( $chain as $n => $c ) {
			$why = '';

			try {
				$values = $c['records'] ? self::rules_preview( $draft, $sources, $c['source'], $target, $c['path'], $c['records'], $c['value'] )['values'] : self::value_preview( $draft, $sources, $c['source'], $target, $c['path'], $c['value'] )['values'];
			} catch ( \RuntimeException | \InvalidArgumentException $e ) {
				$values = array();
				$why    = $e->getMessage();
			}

			$values  = array_values( array_filter( $values, static fn( $v ) => '' !== trim( (string) $v ) ) );
			$won     = null === $won && $values ? $n : $won;
			$items[] = array(
				'label'  => Progress::label( $by[ $c['source'] ] ) . ' · ' . $c['path'],
				'values' => $values,
				'why'    => $why,
			);
		}

		return array(
			'items' => $items,
			'won'   => $won,
		);
	}

	/**
	 * What a mapping's rules (Record_Rules) give the example product (examples()) before they are
	 * saved: its records in this source (by the source's identifier, or the values its link reaches,
	 * as the example finds them), how many pass the filter, the groups, the records selected and the
	 * field's values, chosen as the import chooses them (Normalizer, Record_Rules). Only that product,
	 * never the catalog; read from the source's download within PREVIEW seconds (longer is a clear
	 * error, never a part); nothing is stored, staged or fetched.
	 *
	 * @param array[] $sources The sources (identified() gives every other one its identifier).
	 * @param array   $rules   Checked rules (Record_Rules::check()).
	 * @param array   $value   The value's processing as the dialog has it (none: the key as it is).
	 * @throws \RuntimeException When there is no example, no download, or the time ran out.
	 */
	public static function rules_preview( array $draft, array $sources, string $id, string $target, string $path, array $rules, array $value = array() ): array {
		$until = microtime( true ) + self::PREVIEW;
		$late  = __( 'Pregled pravila traje predugo za ovu datoteku. Spremi mapiranje: pravila se primjenjuju u lokalnoj obradi izvora.', 'connect-by-code' );

		[ $source, $item, $file, $look ] = self::example_of( $draft, $sources, $id );

		// With the value's processing as the dialog has it (a candidate of a chain), read as the import reads it.
		$keys = array_map( static fn( $f ) => array( 'path' => $f['path'], 'label' => is_string( $f['path'] ) ? $f['path'] : '' ), (array) ( $draft['probe']['sources'][ $id ]['fields'] ?? array() ) );
		$spec = $value ? Field_Map::processed( $target, $path, $value, $keys, (string) ( $source['url_base'] ?? '' ) ) : $path;
		$norm = new Normalizer( array_merge( $source, array( 'fields' => array( 'sku' => $source['fields']['sku'], $target => array_merge( is_array( $spec ) ? $spec : array( 'path' => $spec ), array( 'records' => $rules ) ) ), 'own' => null ) ), self::profile( $draft ) );
		$out  = array( 'sku' => (string) $item['sku'], 'records' => 0, 'passed' => 0 );
		$all  = array();
		$read = 0;

		foreach ( $look ? Readers::make( $source['format'] )->records( $file, $source ) : array() as $node ) {
			self::deadline( $until, ++$read, $late );

			$record = $norm->normalize( $node );

			if ( null === $record || ! isset( $look[ self::hash( (string) $record['sku'] ) ] ) ) {
				continue;
			}

			$cands = (array) ( $record['_rec'][ $id ][ $target ] ?? array() );

			++$out['records'];
			$out['passed'] += count( $cands );
			array_push( $all, ...$cands );
		}

		$run                   = Record_Rules::run( $rules, $all );
		[ $value, $conflict ]  = Record_Rules::result( $rules, $run['kept'], Record_Rules::multi( Profile::targets( true )[ $target ] ?? array() ) );

		return $out + array(
			'grouped'  => ! empty( $rules['group'] ),
			'groups'   => $run['groups'],
			'skipped'  => $run['skipped'],
			'selected' => count( $run['kept'] ),
			'values'   => null === $value ? array() : array_map( static fn( $v ) => is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), is_array( $value ) && array_is_list( $value ) ? $value : array( $value ) ),
			'conflict' => $conflict,
		);
	}

	/**
	 * The sentences of rules_preview() for the mapping: what it is of (the example product only), the
	 * counts, and the values (or why there are none).
	 *
	 * @return array{lines: string[], values: string[], warn: bool}
	 */
	public static function rules_text( array $p ): array {
		/* translators: %s: the example product's sku */
		$lines = array( sprintf( __( 'Pregled za primjer proizvoda (šifra %s): samo zapisi tog proizvoda u ovom izvoru, ne cijeli katalog.', 'connect-by-code' ), $p['sku'] ) );
		/* translators: 1: records of the product, 2: records after the filter */
		$lines[] = sprintf( __( 'Zapisa prije filtriranja: %1$s; nakon filtriranja: %2$s.', 'connect-by-code' ), number_format_i18n( $p['records'] ), number_format_i18n( $p['passed'] ) );

		if ( $p['grouped'] ) {
			/* translators: 1: groups, 2: records left out without a value of a group key */
			$lines[] = sprintf( __( 'Grupa: %1$s; preskočeno bez vrijednosti ključa grupiranja: %2$s.', 'connect-by-code' ), number_format_i18n( $p['groups'] ), number_format_i18n( $p['skipped'] ) );
		}

		/* translators: %s: records selected */
		$lines[] = sprintf( __( 'Odabrano zapisa: %s.', 'connect-by-code' ), number_format_i18n( $p['selected'] ) );

		if ( ! $p['records'] ) {
			$lines[] = __( 'Primjer proizvoda nema zapis u ovom izvoru.', 'connect-by-code' );
		} elseif ( $p['conflict'] ) {
			$lines[] = __( 'Odabrani zapisi daju različite vrijednosti, a polje prima jednu: vrijednost se ne upisuje (nijedna se ne bira nasumično). Suzi filtar ili odaberi jedan zapis.', 'connect-by-code' );
		} elseif ( ! $p['values'] ) {
			$lines[] = __( 'Nijedan zapis ne zadovoljava pravila: valjan prazan rezultat (polje dobiva što daje zapis bez vrijednosti).', 'connect-by-code' );
		}

		return array(
			'lines'  => $lines,
			'values' => $p['values'],
			'warn'   => ! $p['records'] || $p['conflict'] || ! $p['values'],
		);
	}

	/**
	 * What a mapping's value processing makes of the example product's value ("Obrada vrijednosti" in
	 * Postavke mapiranja), read as the import reads it: the product's first record in the source's
	 * download, the same Normalizer with the source's settings (decimal, replace by key, url_base) and
	 * the key's spec with the processing (Field_Map::processed()), so a base or a unit from another key
	 * of the record or from data of the whole feed counts as it does in the import. Never a guess: a
	 * value that cannot be read says why (the product then keeps its value), a product without a
	 * record here says so. Read within PREVIEW seconds; nothing is stored, staged or fetched.
	 *
	 * @param array[] $sources The sources (identified() gives every other one its identifier).
	 * @param array   $value   The processing as the dialog sends it.
	 * @return array{raw: string, values: string[], lines: string[], warn: bool, keys: string[]} keys: data of the whole feed (XML) a base may come from.
	 * @throws \RuntimeException|\InvalidArgumentException When there is no example, no download, no record, the time ran out or the processing is not valid.
	 */
	public static function value_preview( array $draft, array $sources, string $id, string $target, string $path, array $value ): array {
		$until = microtime( true ) + self::PREVIEW;
		$late  = __( 'Pregled traje predugo za ovu datoteku. Spremi mapiranje: obrada se primjenjuje u lokalnoj obradi izvora.', 'connect-by-code' );

		[ $source, $item, $file, $look ] = self::example_of( $draft, $sources, $id );

		$keys    = array_map( static fn( $f ) => array( 'path' => $f['path'], 'label' => is_string( $f['path'] ) ? $f['path'] : (string) ( $f['path']['path'] ?? '' ) ), (array) ( $draft['probe']['sources'][ $id ]['fields'] ?? array() ) );
		$spec    = Field_Map::processed( $target, $path, $value, $keys, (string) ( $source['url_base'] ?? '' ) );
		$type    = Profile::targets( true )[ $target ]['type'] ?? 'text';
		$profile = self::profile( $draft );
		// The product's records are found by the source's own identifier (a processed sku is the field shown).
		$find = new Normalizer( array_merge( $source, array( 'fields' => array( 'sku' => $source['fields']['sku'] ), 'own' => null ) ), $profile );
		$norm = new Normalizer( array_merge( $source, array( 'fields' => 'sku' === $target ? array( 'sku' => $spec ) : array( 'sku' => $source['fields']['sku'], $target => $spec ), 'own' => null ) ), $profile );
		$read = 0;
		$node = null;

		foreach ( $look ? Readers::make( $source['format'] )->records( $file, $source ) : array() as $one ) {
			self::deadline( $until, ++$read, $late );

			$record = $find->normalize( $one );

			if ( null !== $record && isset( $look[ self::hash( (string) $record['sku'] ) ] ) ) {
				$node = $one;
				break;
			}
		}

		if ( null === $node ) {
			/* translators: %s: the example product's sku */
			throw new \RuntimeException( sprintf( __( 'Primjer proizvoda (šifra %s) nema zapis u ovom izvoru: pregled nije moguć.', 'connect-by-code' ), $item['sku'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$out    = (array) $norm->normalize( $node );
		$result = $out[ $target ] ?? null;
		$lines  = array();
		$item   = is_array( $spec ) ? $spec : array( 'path' => $spec );
		$first  = static fn( string $key ) => (string) ( $node->values( $key )[0] ?? '' );

		if ( in_array( $type, array( 'weight', 'dimension' ), true ) && isset( $norm->units[ $target ] ) ) {
			[ $unit, $from, $shop ] = $norm->units[ $target ];
			$where                  = array(
				'value'  => __( 'navedena u vrijednosti', 'connect-by-code' ),
				/* translators: %s: key of the unit */
				'key'    => sprintf( __( 'iz ključa %s', 'connect-by-code' ), (string) ( $item['unit'] ?? '' ) ),
				'source' => __( 'odabrana za vrijednosti bez oznake', 'connect-by-code' ),
				'shop'   => __( 'vrijednost je nema, pa vrijedi jedinica trgovine', 'connect-by-code' ),
			);
			/* translators: 1: source unit, 2: where it comes from, 3: the shop's unit */
			$lines[] = sprintf( __( 'Jedinica izvora: %1$s (%2$s) → WooCommerce: %3$s.', 'connect-by-code' ), $unit, $where[ $from ], $shop );
		}

		if ( in_array( $type, array( 'url', 'urls' ), true ) ) {
			$base = array_key_exists( 'prefix', $item ) ? (string) $item['prefix'] : (string) ( $source['url_base'] ?? '' );

			if ( '' !== $base && ! preg_match( '#^https?://#i', $base ) ) {
				$found   = $first( $base );
				/* translators: 1: key, 2: its value */
				$lines[] = '' === $found ? sprintf( __( 'Ključ osnovne adrese %s nema vrijednost u ovom zapisu.', 'connect-by-code' ), $base ) : sprintf( __( 'Osnovna adresa iz ključa %1$s: %2$s', 'connect-by-code' ), $base, $found );
			}

			if ( null === $result && '' !== $first( $path ) ) {
				$lines[] = __( 'Ni s osnovnom adresom nije puna adresa (http:// ili https://): ne uvozi se.', 'connect-by-code' );
			}
		}

		if ( isset( $norm->skipped[ $target ] ) ) {
			$lines[] = match ( (string) array_key_first( $norm->skipped[ $target ] ) ) {
				'no_unit' => __( 'Vrijednost nema mjernu jedinicu, a postavka je traži: ne upisuje se, proizvod zadržava postojeću vrijednost.', 'connect-by-code' ),
				'unit'    => __( 'Mjerna jedinica nije poznata: vrijednost se ne upisuje, proizvod zadržava postojeću vrijednost.', 'connect-by-code' ),
				default   => __( 'Vrijednost nije valjan broj: ne upisuje se, proizvod zadržava postojeću vrijednost.', 'connect-by-code' ),
			};
		} elseif ( isset( $norm->ambiguous[ $target ] ) ) {
			$lines[] = __( 'Iz vrijednosti se ne vidi je li separator decimalni ili separator tisućica: odaberi decimalni separator.', 'connect-by-code' );
		}

		// The properties by where they go: local attributes, the description's table, global attributes.
		if ( 'attributes' === $target ) {
			$show   = static fn( array $pairs ) => implode( '; ', array_map( static fn( $n, $v ) => $n . ': ' . implode( ', ', (array) $v ), array_keys( $pairs ), $pairs ) );
			$names  = array_map( static fn( $t ) => (string) ( $t['label'] ?? '' ), array_filter( Profile::targets( true ), static fn( $t, $id ) => str_starts_with( (string) $id, 'attr:' ), ARRAY_FILTER_USE_BOTH ) );
			$values = array();

			foreach ( array_filter( $out, static fn( $v, $k ) => in_array( $k, Normalizer::outputs( $spec ), true ) && array() !== $v, ARRAY_FILTER_USE_BOTH ) as $key => $got ) {
				$values[] = match ( $key ) {
					/* translators: %s: properties */
					'attributes' => sprintf( __( 'Atributi proizvoda: %s', 'connect-by-code' ), $show( $got ) ),
					/* translators: %s: properties */
					'specs'      => sprintf( __( 'Tablica u opisu: %s', 'connect-by-code' ), $show( $got ) ),
					/* translators: 1: global attribute, 2: its terms */
					default      => sprintf( __( 'Globalni atribut %1$s: %2$s', 'connect-by-code' ), (string) ( $names[ $key ] ?? $key ), implode( ', ', (array) $got ) ),
				};
			}

			$pairs = $node->pairs( (string) ( $item['path'] ?? '' ), (string) ( $item['name'] ?? '@name' ), (string) ( $item['value'] ?? '.' ) );

			return array(
				'raw'    => isset( $item['name'] ) ? $show( $pairs ) : $first( $path ),
				'values' => $values,
				'lines'  => array(),
				'warn'   => false,
				'keys'   => array(),
			);
		}

		$unit   = in_array( $type, array( 'weight', 'dimension' ), true ) ? ' ' . ( $norm->units[ $target ][2] ?? '' ) : '';
		$values = null === $result || '' === $result || array() === $result ? array() : array_map( static fn( $v ) => ( is_float( $v ) || is_int( $v ) ? wc_format_localized_decimal( (string) $v ) . $unit : (string) $v ), is_array( $result ) ? array_values( $result ) : array( $result ) );
		$raw    = $first( $path ) . ( isset( $item['unit'] ) && '' !== $first( (string) $item['unit'] ) ? ' (' . $first( (string) $item['unit'] ) . ')' : '' );

		return array(
			'raw'    => $raw,
			'values' => $values,
			'lines'  => $lines,
			'warn'   => isset( $norm->skipped[ $target ] ) || isset( $norm->ambiguous[ $target ] ) || ( in_array( $type, array( 'url', 'urls' ), true ) && null === $result && '' !== $first( $path ) ),
			'keys'   => $node instanceof Xml_Node ? $node->above() : array(),
		);
	}

	/**
	 * The levels a record of the linked source gives a tree's full path: every value of the keys, in
	 * order, as the import reads them (Normalizer capture); shown with " > " between the levels.
	 *
	 * @param string[] $keys The link's keys (one whose values are the levels, or several in order).
	 * @return array{0: string, 1: string, 2: bool} Path key (Profile::path_key()), the path shown, whether a level is empty.
	 */
	private static function path_of( $node, array $keys ): array {
		$levels = array();

		foreach ( $keys as $key ) {
			$values = $node->values( $key );
			array_push( $levels, ...( $values ? $values : array( '' ) ) );
		}

		$shown = array_values( array_filter( array_map( static fn( $v ) => Normalizer::plain( (string) $v ), $levels ), 'strlen' ) );

		return array( Profile::path_key( $levels ), implode( ' > ', $shown ), $shown && count( $shown ) < count( $levels ) );
	}

	/**
	 * What a link of a tree, or by a composite key, gives before it is confirmed ("Pregledaj vezu" of
	 * the link component): the tree's paths and faults; how many records of the linked source name
	 * a record of this one, how many find it, how many different values or paths (and paths with an
	 * empty level, left out as the categories leave it out); a few found ones with their path and a
	 * few not found. Read from the downloads, within PREVIEW seconds: longer is a clear error, never
	 * a part of the result. Nothing is stored.
	 *
	 * @param array[] $sources The sources with the link and tree as chosen (Field_Map::link()).
	 * @throws \RuntimeException When a download is missing or the time ran out.
	 */
	public static function link_preview( array $draft, array $sources, string $id ): array {
		$until  = microtime( true ) + self::PREVIEW;
		$by     = array_column( $sources, null, 'id' );
		$source = $by[ $id ];
		$parent = self::layout( $draft, $by[ $source['link']['source'] ] );
		$full   = Profile::PATH === ( $source['fields']['sku'] ?? '' );
		$out    = array( 'tree' => null );
		$paths  = array();
		$index  = array();

		if ( ! empty( $source['tree'] ) ) {
			$built       = self::tree_of( $draft, $sources, $source, $until );
			$paths       = $built['paths'];
			$names       = self::tree_nodes( $draft, $source, $until );
			$out['tree'] = $built['stats'];
			$faults      = array();

			foreach ( $built['errors'] + array_map( static fn() => 'same', $built['same'] ) as $nid => $code ) {
				if ( count( $faults[ $code ] ?? array() ) < self::PREVIEW_SHOW ) {
					$faults[ $code ][] = $nid . ( '' !== (string) ( $names[ $nid ][1] ?? '' ) ? ' (' . $names[ $nid ][1] . ')' : '' );
				}
			}

			$out['faults'] = $faults;
			$out['counts'] = array_count_values( $built['errors'] ) + array( 'same' => count( $built['same'] ) );

			foreach ( $paths as $nid => $path ) {
				$key = $full ? Profile::path_key( $path ) : mb_strtolower( (string) $nid );

				if ( '' !== $key && ! isset( $built['same'][ $nid ] ) ) {
					$index[ $key ] = (string) $nid;
				}
			}
		}

		// The linked source's own paths, when it is a tree too (a translation shows the path it translates).
		$above = ! empty( $parent['tree'] ) ? self::tree_of( $draft, $sources, $parent, $until )['paths'] : array();
		$file  = (string) ( $draft['files'][ $parent['id'] ] ?? '' );

		if ( ! is_readable( $file ) ) {
			/* translators: %s: source name */
			throw new \RuntimeException( sprintf( __( 'Izvor %s još nije preuzet i analiziran.', 'connect-by-code' ), Progress::label( $parent ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$keys  = (array) $source['link']['to'];
		$count = array( 'named' => 0, 'matched' => 0 );
		$seen  = array();
		$gaps  = array();
		$show  = array( 'found' => array(), 'missing' => array() );
		$read  = 0;

		foreach ( Readers::make( $parent['format'] )->records( $file, $parent ) as $node ) {
			self::deadline( $until, ++$read );

			if ( $full ) {
				[ $key, $shown, $gap ] = self::path_of( $node, $keys );
				$pairs                 = '' === $key ? array() : array( $key => $shown );

				if ( $gap ) {
					$gaps[ $key ] = true;
				}
			} else {
				$pairs = array();

				foreach ( Normalizer::keys( $node->values( $keys[0] ) ) as $value ) {
					$pairs[ mb_strtolower( $value ) ] = $value;
				}
			}

			if ( ! $pairs ) {
				continue;
			}

			++$count['named'];
			$hit = false;
			$pid = $above ? Normalizer::plain( (string) ( $node->values( (string) $parent['tree']['id'] )[0] ?? '' ) ) : '';

			foreach ( $pairs as $key => $shown ) {
				$nid  = $index[ $key ] ?? null;
				$hit  = $hit || null !== $nid;
				$from = $full || ! isset( $above[ $pid ] ) ? $shown : implode( ' > ', $above[ $pid ] );

				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = null !== $nid;
					$kind         = null !== $nid ? 'found' : 'missing';

					if ( count( $show[ $kind ] ) < self::PREVIEW_SHOW ) {
						$show[ $kind ][] = array(
							'from' => $from,
							'path' => null !== $nid ? implode( ' > ', $paths[ $nid ] ?? array() ) : '',
						);
					}
				}
			}

			$count['matched'] += $hit ? 1 : 0;
		}

		$out['match'] = $count + array(
			'distinct' => count( $seen ),
			'found'    => count( array_filter( $seen ) ),
			'gaps'     => count( $gaps ),
		);

		return $out + $show;
	}

	/**
	 * The sentences of link_preview() for the link component (admin.js link()): the tree, the match,
	 * then the examples as "linked → here" lines.
	 *
	 * @return array{lines: string[], found: array[], missing: array[], warn: bool}
	 */
	public static function preview_text( array $preview ): array {
		$lines = array();
		$tree  = $preview['tree'];
		$warn  = false;
		$names = array(
			'conflict' => __( 'isti identifikator s različitim podacima', 'connect-by-code' ),
			'missing'  => __( 'roditelj ne postoji', 'connect-by-code' ),
			'cycle'    => __( 'kružni roditelji', 'connect-by-code' ),
			'deep'     => __( 'previše razina', 'connect-by-code' ),
			'unnamed'  => __( 'bez naziva', 'connect-by-code' ),
			'parent'   => __( 'pod zapisom s greškom', 'connect-by-code' ),
			'same'     => __( 'ista puna putanja kao drugi zapis', 'connect-by-code' ),
		);

		if ( $tree ) {
			/* translators: 1: records, 2: records with a full path, 3: roots, 4: most levels */
			$lines[] = sprintf( __( 'Stablo: %1$s zapisa, %2$s s punom putanjom, korijena %3$s, najviše razina %4$s.', 'connect-by-code' ), number_format_i18n( $tree['nodes'] ), number_format_i18n( $tree['paths'] ), number_format_i18n( $tree['roots'] ), number_format_i18n( $tree['levels'] ) );

			if ( $tree['same_name'] ) {
				/* translators: %s: names */
				$lines[] = sprintf( __( 'Isti naziv pod različitim roditeljima: %s (razlikuje ih puna putanja).', 'connect-by-code' ), number_format_i18n( $tree['same_name'] ) );
			}

			if ( $tree['fallback'] ) {
				/* translators: %s: records */
				$lines[] = sprintf( __( 'Bez vlastitog naziva (zadržan naziv iz povezanog stabla): %s.', 'connect-by-code' ), number_format_i18n( $tree['fallback'] ) );
			}

			foreach ( (array) ( $preview['faults'] ?? array() ) as $code => $ids ) {
				$warn    = true;
				$total   = (int) ( $preview['counts'][ $code ] ?? count( $ids ) );
				/* translators: 1: what is wrong, 2: records, 3: some of them */
				$lines[] = sprintf( __( 'Bez putanje (%1$s): %2$s, npr. %3$s. Ti se zapisi ne povezuju.', 'connect-by-code' ), $names[ $code ] ?? $code, number_format_i18n( $total ), implode( ', ', $ids ) );
			}
		}

		$m       = $preview['match'];
		$warn    = $warn || $m['found'] < $m['distinct'];
		/* translators: 1: records that find one, 2: records that name one, 3: values found, 4: different values */
		$lines[] = sprintf( __( 'Podudaranje: %1$s od %2$s zapisa povezanog izvora pronalazi zapis; različitih vrijednosti ili putanja pronađeno %3$s od %4$s.', 'connect-by-code' ), number_format_i18n( $m['matched'] ), number_format_i18n( $m['named'] ), number_format_i18n( $m['found'] ), number_format_i18n( $m['distinct'] ) );

		if ( $m['gaps'] ) {
			/* translators: %s: paths */
			$lines[] = sprintf( __( 'Putanja s praznom razinom: %s (prazna razina se izostavlja, kao u kategorijama).', 'connect-by-code' ), number_format_i18n( $m['gaps'] ) );
		}

		return array(
			'lines'   => $lines,
			'found'   => $preview['found'],
			'missing' => $preview['missing'],
			'warn'    => $warn,
		);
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
			'currencies' => array(),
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

		// The currencies its prices are in (a mapped currency): the wizard asks a rate for another one than the shop's.
		if ( isset( $row['currency'] ) && count( $acc['currencies'] ) < 20 ) {
			$acc['currencies'][ $row['currency'] ] = true;
		}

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
			'currencies' => array_keys( $acc['currencies'] ),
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
