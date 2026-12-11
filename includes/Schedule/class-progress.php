<?php
/**
 * Live progress of a cycle or a wizard probe for the admin's bars: the phase and how far it is, in
 * one option per job, written at every phase change and at most once a second in between. A
 * cycle's bar is split by how long each phase usually takes; a phase without a known total fills
 * towards its end without reaching it. A probe says only what it does and how many sources are
 * done (its moving bar, no percent): a supplier may take long before the first byte, and a sample
 * is cut, so a size or a share would mislead. Bytes show only once some arrived. Outside a job
 * (WP-CLI fetch or apply) every call does nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

defined( 'ABSPATH' ) || exit;

class Progress {

	private const OPTION = 'cbc_progress_';

	/** Share of the bar per phase; download and read are split between the sources. */
	private const WEIGHTS = array(
		'offer'   => array( 'download' => 20, 'read' => 30, 'apply' => 45, 'reprice' => 5 ),
		'content' => array( 'download' => 10, 'read' => 15, 'apply' => 70, 'reprice' => 5 ),
	);

	/** @var array{key: string, kind: string, sources: int, source: int, label: string, role: string, phase: string, done: int, total: int, create?: bool}|null */
	private static ?array $job = null;

	private static float $saved = 0.0;

	/**
	 * Starts reporting for this task. A job runs as a chain of tasks: each one starts it again.
	 *
	 * @param string $key     Supplier id, or probe_<token>.
	 * @param string $kind    offer, content or probe.
	 * @param int    $sources Sources it fetches.
	 */
	public static function start( string $key, string $kind, int $sources ): void {
		$old       = self::get( $key );
		self::$job = ( $old && $old['kind'] === $kind ? $old : array( 'source' => 0, 'label' => '', 'role' => '', 'phase' => '', 'done' => 0, 'total' => 0 ) )
			+ array( 'key' => $key, 'kind' => $kind, 'sources' => max( 1, $sources ) );
	}

	/**
	 * A new phase: download (source index, its label and role), read, join (a probe's sources
	 * joined), apply or reprice.
	 */
	public static function phase( string $phase, int $total = 0, ?int $source = null, string $label = '', string $role = '' ): void {
		if ( self::$job ) {
			self::$job = array_merge( self::$job, array( 'phase' => $phase, 'done' => 0, 'total' => max( 0, $total ) ), null === $source ? array() : array( 'source' => $source, 'label' => $label, 'role' => $role ) );
			self::save();
		}
	}

	/**
	 * How far the phase is: bytes or rows done, and the total when it became known.
	 */
	public static function step( int $done, int $total = 0 ): void {
		if ( self::$job ) {
			self::$job['done']  = $done;
			self::$job['total'] = $total > 0 ? $total : self::$job['total'];

			if ( microtime( true ) - self::$saved >= 1 ) {
				self::save();
			}
		}
	}

	/**
	 * Products are being created in this job (the first import, or new ones in the feed).
	 */
	public static function creating(): void {
		if ( self::$job && empty( self::$job['create'] ) ) {
			self::$job['create'] = true;
			self::save();
		}
	}

	/**
	 * How far a walk through a supplier's rows (cbc_feed or cbc_links, by id) is.
	 */
	public static function rows( string $table, string $supplier, int $cursor ): void {
		global $wpdb;

		if ( self::$job ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
			$row = (array) $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, COALESCE(SUM(id <= %d), 0) AS done FROM {$table} WHERE supplier = %s", $cursor, $supplier ), ARRAY_A );
			self::step( (int) $row['done'], (int) $row['total'] );
		}
	}

	/**
	 * cURL's transfer callback for every transport (Http and Cert through the WP HTTP API, Ftp itself).
	 *
	 * @return int 0: go on.
	 */
	public static function bytes( $handle, $total, $done ): int {
		self::step( (int) $done, (int) $total );

		return 0;
	}

	/** Sets the transfer callback on a WP HTTP API request (http_api_curl). */
	public static function curl( $handle ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- the WP HTTP API reports no progress.
		curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
		curl_setopt( $handle, CURLOPT_XFERINFOFUNCTION, array( self::class, 'bytes' ) );
		// phpcs:enable
	}

	/** What a source's download is called in the bar. */
	public static function label( array $source ): string {
		if ( '' !== (string) ( $source['name'] ?? '' ) ) {
			return (string) $source['name'];
		}

		return 'catalog' === ( $source['role'] ?? 'catalog' ) ? __( 'katalog', 'connect-by-code' ) : __( 'cjenik', 'connect-by-code' );
	}

	public static function finish( string $key ): void {
		self::$job = null;
		delete_option( self::OPTION . $key );
	}

	/**
	 * What the bar shows: the job's progress, or "Pokrećem…" while it has not started. A probe is
	 * always busy, with the sources done of all (count).
	 *
	 * @return array{busy: bool, percent: int, phase: string, count?: string}
	 */
	public static function view( string $key ): array {
		$job = self::get( $key );

		if ( ! $job || '' === $job['phase'] ) {
			return array( 'busy' => true, 'percent' => 0, 'phase' => str_starts_with( $key, 'probe_' ) ? __( 'Uspostavljanje veze…', 'connect-by-code' ) : __( 'Pokrećem…', 'connect-by-code' ) );
		}

		if ( 'probe' === $job['kind'] ) {
			$done = in_array( $job['phase'], array( 'download', 'read' ), true ) ? $job['source'] : $job['sources'];

			return array( 'busy' => true, 'percent' => 0, 'phase' => self::probe( $job ), 'count' => $done . '/' . $job['sources'] );
		}

		$weights = self::WEIGHTS[ $job['kind'] ] ?? self::WEIGHTS['offer'];
		$share   = ( $weights['download'] + $weights['read'] ) / $job['sources'];
		$fetched = 'download' === $job['phase'] || 'read' === $job['phase'];
		$before  = $fetched ? $share * $job['source'] + ( 'read' === $job['phase'] ? $weights['download'] / $job['sources'] : 0 ) : $weights['download'] + $weights['read'] + ( 'reprice' === $job['phase'] ? $weights['apply'] : 0 );
		$weight  = $fetched ? $weights[ $job['phase'] ] / $job['sources'] : $weights[ $job['phase'] ];
		$part    = $job['total'] > 0 ? min( 1, $job['done'] / $job['total'] ) : $job['done'] / ( $job['done'] + ( 'download' === $job['phase'] ? 5000000 : 2000 ) );

		return array(
			'busy'    => false,
			'percent' => (int) min( 99, floor( $before + $weight * $part ) ),
			'phase'   => self::text( $job ),
		);
	}

	/** Bytes received (of all, when the server says), or '' before the first byte. */
	private static function bytes_text( array $job ): string {
		$size = static fn( int $bytes ) => size_format( $bytes, $bytes < MB_IN_BYTES ? 0 : 1 );

		if ( $job['done'] <= 0 ) {
			return '';
		}

		return $job['total'] > 0 ? $size( $job['done'] ) . ' / ' . $size( $job['total'] ) : $size( $job['done'] );
	}

	/** What a probe does: the connection, a source's download (by its name, or katalog / cjenik), the analysis, the join. */
	private static function probe( array $job ): string {
		switch ( $job['phase'] ) {
			case 'download':
				/* translators: %s: source name */
				$what  = '' !== $job['label'] ? sprintf( __( 'Dohvaćanje podataka: %s…', 'connect-by-code' ), $job['label'] ) : ( 'price_stock' === $job['role'] ? __( 'Dohvaćanje cjenika…', 'connect-by-code' ) : __( 'Dohvaćanje kataloga…', 'connect-by-code' ) );
				$bytes = self::bytes_text( $job );

				return '' === $bytes ? $what : $what . ' ' . $bytes;
			case 'read':
				return __( 'Analiza podataka…', 'connect-by-code' );
			default:
				return __( 'Povezivanje izvora…', 'connect-by-code' );
		}
	}

	private static function text( array $job ): string {
		$count = static fn( int $n ) => number_format_i18n( $n );
		$of    = static fn( string $done, int $total, string $all ) => $total > 0 ? $done . ' / ' . $all : $done;

		switch ( $job['phase'] ) {
			case 'download':
				$bytes = self::bytes_text( $job );

				if ( '' === $bytes ) {
					/* translators: %s: what is downloaded (katalog, cjenik) */
					return sprintf( __( 'Preuzimam %s…', 'connect-by-code' ), $job['label'] );
				}

				/* translators: 1: what is downloaded (katalog, cjenik), 2: how much */
				return sprintf( __( 'Preuzimam %1$s: %2$s', 'connect-by-code' ), $job['label'], $bytes );
			case 'read':
				/* translators: %s: records read (of all) */
				return sprintf( __( 'Čitam zapise: %s', 'connect-by-code' ), $of( $count( $job['done'] ), $job['total'], $count( $job['total'] ) ) );
			case 'apply':
				$done = $of( $count( $job['done'] ), $job['total'], $count( $job['total'] ) );

				if ( 'content' === $job['kind'] ) {
					/* translators: %s: rows done (of all) */
					return sprintf( __( 'Upisujem proizvode: %s', 'connect-by-code' ), $done );
				}

				return empty( $job['create'] )
					/* translators: %s: rows done (of all) */
					? sprintf( __( 'Upisujem cijene i zalihe: %s', 'connect-by-code' ), $done )
					/* translators: %s: rows done (of all) */
					: sprintf( __( 'Upisujem proizvode i cijene: %s', 'connect-by-code' ), $done );
			default:
				/* translators: %s: products done (of all) */
				return sprintf( __( 'Kategorije i cijene: %s', 'connect-by-code' ), $of( $count( $job['done'] ), $job['total'], $count( $job['total'] ) ) );
		}
	}

	private static function get( string $key ): ?array {
		$job = get_option( self::OPTION . $key );

		return is_array( $job ) ? $job : null;
	}

	private static function save(): void {
		self::$saved = microtime( true );
		update_option( self::OPTION . self::$job['key'], self::$job, false );
	}
}
