<?php
/**
 * Live progress of a cycle or a wizard probe for the admin's bars: the phase and how far it is, in
 * one option per job, written at every phase change and at most once a second in between. A
 * cycle's bar is split by how long each phase usually takes; a phase without a known total fills
 * towards its end without reaching it. A probe shows the part of its current source: the share of
 * the bytes when the server says how many, of the records once their number is known (the first
 * pass counts them); otherwise what arrived or was read, with a moving bar and no percent.
 * Bytes show only once some arrived. Outside a job (WP-CLI fetch or apply) every call does nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Schedule;

use ConnectByCode\Source\Recent;

defined( 'ABSPATH' ) || exit;

class Progress {

	private const OPTION = 'cbc_progress_';

	/** Share of the bar per phase; download and read are split between the sources. */
	private const WEIGHTS = array(
		'offer'   => array( 'download' => 20, 'read' => 30, 'apply' => 45, 'reprice' => 5 ),
		'content' => array( 'download' => 10, 'read' => 15, 'apply' => 70, 'reprice' => 5 ),
	);

	/** @var array{key: string, kind: string, sources: int, source: int, label: string, role: string, phase: string, done: int, total: int, again?: bool, retry?: int, create?: bool}|null */
	private static ?array $job = null;

	private static float $saved = 0.0;

	/** Bytes a download already had before this transfer (it goes on from them). */
	private static int $offset = 0;

	/** The job's lock: every save renews it, so a long download keeps it too. */
	private static ?Lock $lock = null;

	/**
	 * Starts reporting for this task. A job runs as a chain of tasks: each one starts it again.
	 *
	 * @param string $key     Supplier id, or probe_<token>.
	 * @param string $kind    offer, content or probe.
	 * @param int    $sources Sources it fetches.
	 * @param Lock   $lock    The job's lock, renewed on every save.
	 */
	public static function start( string $key, string $kind, int $sources, ?Lock $lock = null ): void {
		self::$lock = $lock;
		$old        = self::get( $key );
		self::$job = ( $old && $old['kind'] === $kind ? $old : array( 'source' => 0, 'label' => '', 'role' => '', 'phase' => '', 'done' => 0, 'total' => 0 ) )
			+ array( 'key' => $key, 'kind' => $kind, 'sources' => max( 1, $sources ) );
	}

	/**
	 * A new phase: download (source index, its label and role), unpack (its ZIP), read, join (a
	 * probe's sources joined), apply or reprice. The next task of the same read keeps how far it is; the same
	 * download started again after some bytes is a new download from the start (again).
	 */
	public static function phase( string $phase, int $total = 0, ?int $source = null, string $label = '', string $role = '' ): void {
		if ( ! self::$job ) {
			return;
		}

		$same = $phase === self::$job['phase'] && ( null === $source || $source === self::$job['source'] );

		if ( $same && 'read' === $phase && max( 0, $total ) === self::$job['total'] ) {
			return;
		}

		self::$offset = 0;
		self::$job    = array_merge( self::$job, array( 'phase' => $phase, 'done' => 0, 'total' => max( 0, $total ), 'again' => $same && 'download' === $phase && ( self::$job['done'] > 0 || ! empty( self::$job['retry'] ) ), 'retry' => 0 ), null === $source ? array() : array( 'source' => $source, 'label' => $label, 'role' => $role ) );

		// The same download again is shown once the transfer says how: from its bytes (from()) or anew.
		if ( $same && 'download' === $phase ) {
			self::$saved = 0.0;

			return;
		}

		self::save();
	}

	/**
	 * A download goes on from the bytes it had (of its total): the bar goes on from there. 0: this
	 * transfer is over.
	 */
	public static function from( int $have, int $total = 0 ): void {
		self::$offset = $have;

		if ( self::$job && $have > 0 ) {
			self::$job = array_merge( self::$job, array( 'done' => $have, 'total' => $total, 'again' => false ) );
			self::save();
		}
	}

	/** Asked for the rest of a download, the server sends all of it: a new download from the start. */
	public static function anew(): void {
		self::$offset = 0;

		if ( self::$job ) {
			self::$job = array_merge( self::$job, array( 'done' => 0, 'again' => true ) );
			self::save();
		}
	}

	/**
	 * The download broke off and is tried again at this time: from the bytes kept, or (none) from
	 * the start.
	 */
	public static function retry( int $at, int $kept ): void {
		if ( self::$job ) {
			self::$job = array_merge( self::$job, array( 'retry' => $at, 'done' => $kept, 'total' => $kept > 0 ? self::$job['total'] : 0 ) );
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
		Recent::beat();
		self::step( (int) $done + self::$offset, $total > 0 ? (int) $total + self::$offset : 0 );

		return 0;
	}

	/** What a source's download is called in the bar. */
	public static function label( array $source ): string {
		if ( '' !== (string) ( $source['name'] ?? '' ) ) {
			return (string) $source['name'];
		}

		return 'catalog' === ( $source['role'] ?? 'catalog' ) ? __( 'katalog', 'connect-by-code' ) : __( 'cjenik', 'connect-by-code' );
	}

	public static function finish( string $key ): void {
		self::$job  = null;
		self::$lock = null;
		delete_option( self::OPTION . $key );
	}

	/**
	 * What the bar shows: the job's progress, or "Pokrećem…" while it has not started; a probe also
	 * says which source (index) and what of it (step: download, read, join) with its numbers (detail).
	 *
	 * @return array{busy: bool, percent: int, phase: string, detail?: string, source?: int, step?: string, again?: bool, retry?: bool}
	 */
	public static function view( string $key ): array {
		$job = self::get( $key );

		if ( ! $job || '' === $job['phase'] ) {
			return array( 'busy' => true, 'percent' => 0, 'phase' => str_starts_with( $key, 'probe_' ) ? __( 'Uspostavljanje veze…', 'connect-by-code' ) : __( 'Pokrećem…', 'connect-by-code' ) );
		}

		if ( 'probe' === $job['kind'] ) {
			return self::probe( $job );
		}

		$weights = self::WEIGHTS[ $job['kind'] ] ?? self::WEIGHTS['offer'];
		$share   = ( $weights['download'] + $weights['read'] ) / $job['sources'];
		// Unpacking a ZIP stands where its reading starts; the bar moves on when the reading does.
		$unpack  = 'unpack' === $job['phase'];
		$fetched = in_array( $job['phase'], array( 'download', 'unpack', 'read' ), true );
		$before  = $fetched ? $share * $job['source'] + ( 'download' !== $job['phase'] ? $weights['download'] / $job['sources'] : 0 ) : $weights['download'] + $weights['read'] + ( 'reprice' === $job['phase'] ? $weights['apply'] : 0 );
		$weight  = $unpack ? 0 : ( $fetched ? $weights[ $job['phase'] ] / $job['sources'] : $weights[ $job['phase'] ] );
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

	/** A probe's view: the source's download (by its name, or katalog / cjenik), its analysis, the join. */
	private static function probe( array $job ): array {
		$named   = '' !== $job['label'];
		$catalog = 'price_stock' !== $job['role'];
		$known   = $job['total'] > 0;
		$percent = $known ? (int) min( 100, floor( 100 * $job['done'] / $job['total'] ) ) : 0;
		$out     = array(
			'busy'    => ! $known,
			'percent' => $percent,
			'source'  => (int) $job['source'],
			'step'    => $job['phase'],
			'detail'  => '',
		);

		switch ( $job['phase'] ) {
			case 'download':
				if ( ! empty( $job['retry'] ) ) {
					$at = wp_date( 'H:i', (int) $job['retry'] );

					return array_merge(
						$out,
						array(
							'retry'  => true,
							'phase'  => __( 'Veza s dobavljačem je prekinuta', 'connect-by-code' ),
							/* translators: 1: bytes kept (of all), 2: time of day */
							'detail' => $job['done'] > 0 ? sprintf( __( '%1$s · nastavak oko %2$s', 'connect-by-code' ), self::bytes_text( $job ), $at ) : sprintf( __( 'Novi pokušaj oko %s', 'connect-by-code' ), $at ), // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
						)
					);
				}

				$out['again'] = ! empty( $job['again'] );
				$out['phase'] = $out['again']
					/* translators: %s: source name */
					? ( $named ? sprintf( __( 'Ponovno preuzimanje izvora %s…', 'connect-by-code' ), $job['label'] ) : ( $catalog ? __( 'Ponovno preuzimanje kataloga…', 'connect-by-code' ) : __( 'Ponovno preuzimanje cjenika…', 'connect-by-code' ) ) )
					/* translators: %s: source name */
					: ( $named ? sprintf( __( 'Preuzimanje izvora %s…', 'connect-by-code' ), $job['label'] ) : ( $catalog ? __( 'Preuzimanje kataloga…', 'connect-by-code' ) : __( 'Preuzimanje cjenika…', 'connect-by-code' ) ) );

				$out['detail'] = self::bytes_text( $job );
				break;
			case 'unpack':
				/* translators: %s: source name */
				$out['phase']  = $named ? sprintf( __( 'Raspakiravanje izvora %s…', 'connect-by-code' ), $job['label'] ) : ( $catalog ? __( 'Raspakiravanje kataloga…', 'connect-by-code' ) : __( 'Raspakiravanje cjenika…', 'connect-by-code' ) );
				$out['detail'] = self::bytes_text( $job );
				break;
			case 'read':
				/* translators: %s: source name */
				$out['phase'] = $named ? sprintf( __( 'Analiza izvora %s…', 'connect-by-code' ), $job['label'] ) : ( $catalog ? __( 'Analiza kataloga…', 'connect-by-code' ) : __( 'Analiza cjenika…', 'connect-by-code' ) );

				if ( $job['done'] > 0 ) {
					/* translators: %s: records read (of all) */
					$out['detail'] = sprintf( _n( '%s zapis', '%s zapisa', $known ? $job['total'] : $job['done'], 'connect-by-code' ), $known ? number_format_i18n( $job['done'] ) . ' / ' . number_format_i18n( $job['total'] ) : number_format_i18n( $job['done'] ) );
				}
				break;
			default:
				$out['busy']  = true;
				$out['phase'] = __( 'Spajanje izvora…', 'connect-by-code' );
		}

		if ( $known && '' !== $out['detail'] && 'join' !== $job['phase'] ) {
			$out['detail'] .= ' · ' . $percent . ' %';
		}

		return $out;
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
			case 'unpack':
				/* translators: 1: what is unpacked (katalog, cjenik), 2: how much */
				return sprintf( __( 'Raspakiravam %1$s: %2$s', 'connect-by-code' ), $job['label'], self::bytes_text( $job ) );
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
		self::$lock?->beat();
		self::$saved = microtime( true );
		update_option( self::OPTION . self::$job['key'], self::$job, false );
	}
}
