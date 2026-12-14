<?php
/**
 * Screen Dobavljači: one row per profile with its source, products, warnings, cycles and status;
 * bulk pause, resume and delete (admin-post); run now and progress (AJAX). A thin layer: the work
 * is done by Profiles, Scheduler, Cycle and Withdrawal.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Lifecycle;
use ConnectByCode\Import\Links;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Sweep;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Format;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Supplier_List {

	/** Run buttons: one cycle, or the catalog first and then prices (full). */
	public const RUNS = array( 'full', 'offer', 'content' );

	/** Flags the list shows once after a bulk action. */
	private const DONE = array( 'added', 'paused', 'resumed', 'deleted' );

	public static function register(): void {
		add_action( 'admin_post_cbc_suppliers_pause', array( self::class, 'pause' ) );
		add_action( 'admin_post_cbc_suppliers_delete', array( self::class, 'delete' ) );
		add_action( 'wp_ajax_cbc_run', array( self::class, 'run' ) );
		add_action( 'wp_ajax_cbc_progress', array( self::class, 'progress' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags after a redirect.
		$done  = isset( $_GET['cbc_done'] ) ? sanitize_key( wp_unslash( $_GET['cbc_done'] ) ) : '';
		$count = isset( $_GET['cbc_count'] ) ? absint( $_GET['cbc_count'] ) : 0;
		// phpcs:enable

		$cbc_rows     = self::rows();
		$cbc_can_add  = Profiles::can_add();
		$cbc_removing = array_column( Withdrawal::pending(), 'label' );
		$cbc_done     = in_array( $done, self::DONE, true ) ? array( $done, $count ) : null;
		$cbc_results  = array_filter( array_map( static fn( $row ) => self::result_alert( $row['id'] ), $cbc_rows ) );

		include CBC_PATH . 'templates/suppliers.php';
	}

	/**
	 * @return array[] One row per supplier, in the order they were added.
	 */
	public static function rows(): array {
		$products = Links::counts();
		$alerts   = Alerts::all();
		$rows     = array();

		foreach ( Profiles::all() as $id => $data ) {
			$id = (string) $id;

			$error = '';

			try {
				$profile = Profiles::get( $id );
			} catch ( \InvalidArgumentException $e ) {
				$profile = null;
				$error   = $e->getMessage();
			}

			$warnings = array_column( $alerts[ $id ] ?? array(), 'message' );
			$row      = array(
				'id'       => $id,
				'label'    => (string) ( $data['name'] ?? $id ),
				'logo'     => self::logo( $id ),
				'edit_url' => Admin::url( Admin::SUPPLIER_PAGE, array( 'supplier' => $id ) ),
				'source'   => self::source( (array) ( $data['sources'] ?? array() ) ),
				'products' => $products[ $id ] ?? 0,
				'warnings' => $warnings,
				'error'    => $error,
				'progress' => self::progress_view( $id ),
			);

			$rows[] = null === $profile
				? $row + array(
					'cycles'  => array(),
					'enabled' => false,
					'status'  => self::status( 'error', __( 'Neispravan profil', 'connect-by-code' ), 'is-error', __( 'Profil dobavljača ne može se učitati.', 'connect-by-code' ) ),
				)
				: $row + self::schedule( $profile, $warnings );
		}

		return $rows;
	}

	/**
	 * Cycles (last and next run, interval) and the status of a valid profile.
	 */
	private static function schedule( Profile $profile, array $warnings ): array {
		$settings = Scheduler::settings( $profile );
		// The status is short: each warning's text is shown once, in its alert (summary.php).
		/* translators: %s: number of open warnings */
		$count    = sprintf( __( 'Upozorenja: %s', 'connect-by-code' ), number_format_i18n( count( $warnings ) ) );
		$state    = Scheduler::state( $profile->id );
		$license  = Profiles::licensed( $profile );
		$cycles   = array();

		foreach ( Scheduler::KINDS as $kind ) {
			$next = Scheduler::pending( $profile->id, $kind );

			$cycles[ $kind ] = array(
				// The download the last successful cycle is based on (a state from before it: the cycle's end).
				'last'  => Format::when( (int) ( $state[ $kind ]['fetched'] ?: $state[ $kind ]['last'] ) ),
				/* translators: %s: when the next cycle runs */
				'next'  => $next > 0 ? sprintf( __( 'sljedeće %s', 'connect-by-code' ), Format::when( $next ) ) : '',
				/* translators: %s: interval, e.g. 1 h */
				'every' => sprintf( __( 'svakih %s', 'connect-by-code' ), Format::duration( $settings[ $kind ] ) ),
			);
		}

		if ( '' !== $license ) {
			$status = self::status( 'error', __( 'Izvan plana', 'connect-by-code' ), 'is-error', $license );
		} elseif ( $state['offer']['paused'] || $state['content']['paused'] ) {
			$status = self::status( 'error', __( 'Pauziran zbog grešaka', 'connect-by-code' ), 'is-error', $count );
		} elseif ( ! $settings['enabled'] ) {
			$status = self::status( 'inactive', __( 'Pauziran', 'connect-by-code' ), 'is-inactive', __( 'Raspored je isključen; uvoz se pokreće samo ručno.', 'connect-by-code' ) );
		} elseif ( $warnings ) {
			$status = self::status( 'error', __( 'Upozorenje', 'connect-by-code' ), 'is-warning', $count );
		} else {
			$status = self::status( 'connected', __( 'Aktivan', 'connect-by-code' ), 'is-active', '' );
		}

		return array(
			'cycles'  => $cycles,
			'enabled' => $settings['enabled'],
			'status'  => $status,
		);
	}

	private static function status( string $key, string $label, string $class, string $title ): array {
		return compact( 'key', 'label', 'class', 'title' );
	}

	/**
	 * E.g. "HTTP · XML", one entry per distinct transport and format of the profile's sources.
	 */
	private static function source( array $sources ): string {
		$parts = array();

		foreach ( $sources as $source ) {
			$format  = (string) ( $source['format'] ?? '' );
			$parts[] = strtoupper( (string) ( $source['transport'] ?? 'http' ) ) . ' · ' . ( '' !== $format ? strtoupper( $format ) : __( 'auto', 'connect-by-code' ) );
		}

		return implode( ', ', array_unique( $parts ) );
	}

	/**
	 * The supplier's logo: an own supplier's image (Logo), else the template's from assets/img/suppliers/, or ''.
	 */
	public static function logo( string $id ): string {
		$own = Logo::url( (int) ( Profiles::all()[ $id ]['logo'] ?? 0 ) );

		if ( '' !== $own ) {
			return $own;
		}

		foreach ( array( 'svg', 'webp', 'png' ) as $ext ) {
			if ( is_file( CBC_PATH . "assets/img/suppliers/{$id}.{$ext}" ) ) {
				return CBC_URL . "assets/img/suppliers/{$id}.{$ext}";
			}
		}

		return '';
	}

	/** The supplier's logo as an image, or its initials when it has none: one mark for every card of suppliers. */
	public static function mark( string $id, string $name ): string {
		$logo = self::logo( $id );

		if ( '' !== $logo ) {
			return '<img src="' . esc_url( $logo ) . '" alt="">';
		}

		$words    = preg_split( '/\s+/', trim( $name ) ) ?: array( $name );
		$initials = count( $words ) > 1 ? mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 ) : mb_substr( $name, 0, mb_strlen( $name ) <= 3 ? 3 : 2 );

		return '<span class="monogram" aria-hidden="true">' . esc_html( mb_strtoupper( $initials ) ) . '</span>';
	}

	/**
	 * Cycle::progress() with the texts the progress bar shows.
	 */
	public static function progress_view( string $id ): array {
		$p   = Cycle::progress( $id );
		$bar = $p['running'] ? Progress::view( $id ) : array( 'busy' => false, 'percent' => 0, 'phase' => '' );

		return array(
			'running' => $p['running'],
			'busy'    => $bar['busy'],
			'percent' => $bar['percent'],
			'title'   => $p['running'] ? self::kinds()[ $p['kind'] ] : '',
			'phase'   => $bar['phase'],
		);
	}

	/**
	 * The alert for the supplier's last manual run, if it was not shown yet; shown only once.
	 *
	 * @return array{0: string, 1: string}|null Alert type and text.
	 */
	public static function result_alert( string $id ): ?array {
		$m = Cycle::take_result( $id );

		if ( ! $m ) {
			return null;
		}

		$c = $m['counts'];

		if ( 'done' === $m['status'] && ! empty( $m['partial'] ) ) {
			/* translators: 1: cycle name, 2: created, 3: price/stock changes, 4: content changes, 5: sources not refreshed */
			return array( 'warning', sprintf( __( '%1$s: djelomično gotovo. Kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d. %5$s Ostali podaci su osvježeni; detalji su u upozorenju dobavljača.', 'connect-by-code' ), self::kinds()[ $m['kind'] ], $c['created'] ?? 0, $c['offer'] ?? 0, $c['content'] ?? 0, $m['message'] ) );
		}

		if ( 'done' === $m['status'] && ! empty( $c['failed'] ) ) {
			/* translators: 1: cycle name, 2: created, 3: price/stock changes, 4: content changes, 5: products not written */
			return array( 'warning', sprintf( __( '%1$s: gotovo uz greške. Kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d; %5$d proizvoda nije zapisano (razlog je u logu), pokušavaju se ponovno u sljedećem ciklusu.', 'connect-by-code' ), self::kinds()[ $m['kind'] ], $c['created'] ?? 0, $c['offer'] ?? 0, $c['content'] ?? 0, $c['failed'] ) );
		}

		if ( 'done' === $m['status'] ) {
			/* translators: 1: cycle name, 2: created, 3: price/stock changes, 4: content changes */
			return array( 'success', sprintf( __( '%1$s: gotovo. Kreirano %2$d, cijena/zaliha %3$d, sadržaj %4$d.', 'connect-by-code' ), self::kinds()[ $m['kind'] ], $c['created'] ?? 0, $c['offer'] ?? 0, $c['content'] ?? 0 ) );
		}

		return 'failed' === $m['status']
			/* translators: 1: cycle name, 2: reason */
			? array( 'error', sprintf( __( '%1$s: nije uspjelo. %2$s', 'connect-by-code' ), self::kinds()[ $m['kind'] ], $m['message'] ) )
			/* translators: 1: cycle name, 2: reason */
			: array( 'error', sprintf( __( '%1$s: nije pokrenuto. %2$s', 'connect-by-code' ), self::kinds()[ $m['kind'] ], $m['message'] ) );
	}

	private static function kinds(): array {
		return array(
			'offer'   => __( 'Cijene i zalihe', 'connect-by-code' ),
			'content' => __( 'Sadržaj kataloga', 'connect-by-code' ),
		);
	}

	/**
	 * admin-post: schedule off (cbc_paused=1) or on again, with the failure pause lifted.
	 */
	public static function pause(): void {
		Admin::guard();

		$pause = ! empty( $_POST['cbc_paused'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$ids   = self::posted();

		foreach ( $ids as $id ) {
			try {
				$profile = Profiles::get( $id );
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}

			if ( $pause ) {
				Scheduler::save_settings( $profile, array( 'enabled' => false ) );
			} else {
				Scheduler::resume( $profile );
			}

			// Paused with a rule other than keep: its offers leave its products; resumed, they come back.
			$withhold = $pause && 'keep' !== Settings::for( $id )['paused'];

			if ( $withhold !== in_array( $id, Lifecycle::withheld(), true ) ) {
				Lifecycle::withhold( $id, $withhold );
				Sweep::start( $id );
			}
		}

		self::back( $pause ? 'paused' : 'resumed', count( $ids ) );
	}

	/**
	 * admin-post: removes the suppliers; their products are handled in the background (Withdrawal).
	 */
	public static function delete(): void {
		Admin::guard();

		// One of the removal's actions, or '' for each supplier's own rule.
		$action = sanitize_key( wp_unslash( $_POST['cbc_products'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$ids    = self::posted();

		foreach ( $ids as $id ) {
			Withdrawal::start( $id, $action );
		}

		self::back( 'deleted', count( $ids ) );
	}

	/**
	 * AJAX: queues a manual cycle (full: content, then offer).
	 */
	public static function run(): void {
		Admin::ajax_guard();

		$id   = self::posted_id();
		$kind = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		if ( '' === $id || ! in_array( $kind, self::RUNS, true ) ) {
			Admin::fail( __( 'Nepoznat dobavljač ili vrsta uvoza.', 'connect-by-code' ), 400 );
		}

		$queued = 'full' === $kind ? Cycle::run_now( $id, 'content', 'offer' ) : Cycle::run_now( $id, $kind );

		if ( ! $queued ) {
			Admin::fail( __( 'Uvoz ovog dobavljača je već u tijeku.', 'connect-by-code' ), 409 );
		}

		wp_send_json_success( self::progress_view( $id ) );
	}

	/**
	 * AJAX: progress of the given suppliers.
	 */
	public static function progress(): void {
		Admin::ajax_guard();

		$out = array();

		foreach ( self::posted( 'ids' ) as $id ) {
			$out[ $id ] = self::progress_view( $id );
		}

		wp_send_json_success( $out );
	}

	/**
	 * Posted supplier ids that exist.
	 *
	 * @return string[]
	 */
	private static function posted( string $field = 'cbc_suppliers' ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers check the nonce first.
		$ids = isset( $_POST[ $field ] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $field ] ) ) : array();

		return array_values( array_intersect( array_unique( $ids ), array_map( 'strval', array_keys( Profiles::all() ) ) ) );
	}

	private static function posted_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers check the nonce first.
		$id = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : '';

		return isset( Profiles::all()[ $id ] ) ? $id : '';
	}

	private static function back( string $done, int $count ): void {
		$from = sanitize_key( wp_unslash( $_POST['cbc_back'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$args = array( 'cbc_done' => $done, 'cbc_count' => $count );

		// The supplier page sends its pause and resume back to its tab Raspored; a deleted supplier has no page.
		wp_safe_redirect( 'deleted' !== $done && isset( Profiles::all()[ $from ] ) ? Supplier_Page::url( $from, 'schedule', $args ) : Admin::url( Admin::PAGE, $args ) );
		exit;
	}
}
