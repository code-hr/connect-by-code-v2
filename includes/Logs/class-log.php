<?php
/**
 * The shop's log: what the server did with each supplier (checks, catalogs, price and stock), and what
 * happened in the shop (suppliers saved, imports, the license). Server events arrive with the
 * quarter-hourly check and keep the time they happened.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Logs;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Import\Schema;
use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Log {

	public const PER_PAGE = 50;

	private const KEEP_DAYS = 30;

	private const MAX_ROWS = 5000;

	/** Id of the last server event the shop has. */
	private const AFTER = 'cbc_log_after';

	/** Server pages read in one go. */
	private const PAGES = 5;

	/** Same option the supplier list caches the server's suppliers in. */
	private const SUPPLIERS = 'cbc_hub_suppliers';

	/** Server news that is not a write into the shop. Errors of those parts stay visible; since 2.1.3 an
	 * accepted check and a read catalog are listed too (the merchant sees a connection get ready). */
	private const QUIET = array( 'offers.ok' );

	/**
	 * @return array<string, string> Event => title.
	 */
	public static function titles(): array {
		$parts = Alerts::parts();

		return array(
			'connection.ok'    => __( 'Veza provjerena', 'connect-by-code' ),
			'connection.plain' => __( 'Nešifrirana veza', 'connect-by-code' ),
			'connection.check' => __( 'Provjera veze', 'connect-by-code' ),
			'connection.partial' => __( 'Dio veze nije dostupan', 'connect-by-code' ),
			'connection.error' => $parts['connection'][0],
			'catalog.ok'       => __( 'Katalog osvježen', 'connect-by-code' ),
			'catalog.error'    => $parts['catalog'][0],
			'catalog.accepted' => __( 'Smanjenje kataloga potvrđeno', 'connect-by-code' ),
			'catalog.queued'   => __( 'Katalog zakazan', 'connect-by-code' ),
			'offers.ok'        => $parts['offers'][1],
			'offers.error'     => $parts['offers'][0],
			'supplier.added'   => __( 'Dobavljač dodan', 'connect-by-code' ),
			'supplier.saved'   => __( 'Odabir spremljen', 'connect-by-code' ),
			'supplier.login'   => __( 'Novi pristupni podaci', 'connect-by-code' ),
			'supplier.paused'  => __( 'Dobavljač pauziran', 'connect-by-code' ),
			'supplier.resumed' => __( 'Dobavljač opet radi', 'connect-by-code' ),
			'supplier.deleted' => __( 'Dobavljač obrisan', 'connect-by-code' ),
			'import.full'      => __( 'Uvoz', 'connect-by-code' ),
			'import.changes'   => __( 'Ažuriranje', 'connect-by-code' ),
			'import.error'     => $parts['import'][0],
			'import.wait'      => __( 'Uvoz čeka katalog', 'connect-by-code' ),
			'import.sku'       => __( 'SKU nije promijenjen', 'connect-by-code' ),
			'images.ok'        => $parts['images'][1],
			'images.error'     => $parts['images'][0],
			'license.ok'       => __( 'Licenca je aktivna', 'connect-by-code' ),
			'license.plan'     => __( 'Plan promijenjen', 'connect-by-code' ),
			'license.off'      => __( 'Licenca uklonjena', 'connect-by-code' ),
			'license.error'    => $parts['license'][0],
			'migration.ok'     => __( 'Prijenos sa starog poslužitelja', 'connect-by-code' ),
			'migration.error'  => $parts['migration'][0],
		);
	}

	/**
	 * Filters of the log page, without "all" and errors.
	 *
	 * @return array<string, string> Type => label.
	 */
	public static function types(): array {
		return array(
			'connection' => __( 'Veza', 'connect-by-code' ),
			'catalog'    => __( 'Katalog', 'connect-by-code' ),
			'supplier'   => __( 'Dobavljač', 'connect-by-code' ),
			'import'     => __( 'Sinkronizacija', 'connect-by-code' ),
			'license'    => __( 'Licenca', 'connect-by-code' ),
			'migration'  => __( 'Prijenos', 'connect-by-code' ),
		);
	}

	/**
	 * Price and stock count as catalog news, photos as sync news.
	 */
	public static function type( string $event ): string {
		$part = strtok( $event, '.' );

		return array( 'offers' => 'catalog', 'images' => 'import' )[ $part ] ?? (string) $part;
	}

	public static function is_error( string $event ): bool {
		return str_ends_with( $event, '.error' );
	}

	/**
	 * @param int      $time    When it happened; now by default.
	 * @param int      $hub_id  The server's event id. A row it already gave stays as it is.
	 * @param int|null $seconds How long a shop sync ran; null when it does not apply.
	 */
	public static function add( string $event, string $supplier = '', string $message = '', int $time = 0, int $hub_id = 0, ?int $seconds = null ): void {
		global $wpdb;

		if ( ! isset( self::titles()[ $event ] ) ) {
			return;
		}

		$time     = $time > 0 ? $time : time();
		$supplier = sanitize_key( $supplier );
		$message  = mb_substr( trim( wp_strip_all_tags( $message ) ), 0, 500 );
		$table    = Schema::logs();
		$seconds  = null === $seconds ? null : max( 0, $seconds );

		$added = (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (created_at, supplier, event, message, hub_id, seconds) VALUES (%s, %s, %s, %s, " . ( $hub_id > 0 ? '%d' : 'NULL' ) . ', ' . ( null !== $seconds ? '%d' : 'NULL' ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				array_merge(
					array( gmdate( 'Y-m-d H:i:s', $time ), $supplier, $event, $message ),
					$hub_id > 0 ? array( $hub_id ) : array(),
					null !== $seconds ? array( $seconds ) : array()
				)
			)
		);

		if ( $added > 0 ) {
			Alerts::note( $event, $supplier, $message, $time );
		}
	}

	/**
	 * Reads the server's events since the last one the shop has.
	 */
	public static function pull( int $timeout = 10 ): void {
		if ( ! License::has_license() ) {
			return;
		}

		$after = (int) get_option( self::AFTER, 0 );

		for ( $page = 0; $page < self::PAGES; $page++ ) {
			$body = Hub_Client::request( 'GET', '/v1/site/events?after=' . $after, null, $timeout );

			if ( is_wp_error( $body ) ) {
				return;
			}

			foreach ( (array) ( $body['events'] ?? array() ) as $event ) {
				if ( ! is_array( $event ) || (int) ( $event['id'] ?? 0 ) <= $after ) {
					continue;
				}

				$after = (int) $event['id'];
				$name  = (string) ( $event['event'] ?? '' );

				if ( in_array( strtok( $name, '.' ), array( 'connection', 'catalog', 'offers' ), true ) ) {
					self::add( $name, (string) ( $event['supplier'] ?? '' ), self::server_message( $event ), (int) ( $event['time'] ?? 0 ), $after );
				}
			}

			update_option( self::AFTER, $after, false );

			if ( empty( $body['more'] ) ) {
				return;
			}
		}
	}

	/**
	 * @param array{type?: string, supplier?: string, s?: string, page?: int} $args
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;

		$table  = Schema::logs();
		$where  = self::where( $args );
		$total  = (int) $wpdb->get_var( self::prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where[0]}", $where[1] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in prepare().
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page   = min( max( 1, (int) ( $args['page'] ?? 1 ) ), $pages );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$rows   = $wpdb->get_results( self::prepare( "SELECT * FROM {$table} WHERE {$where[0]} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( $where[1], array( self::PER_PAGE, $offset ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in prepare().

		return array(
			'rows'  => array_map( array( self::class, 'view' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
			'page'  => $page,
			'pages' => $pages,
		);
	}

	/**
	 * Rows per filter for the same supplier and search.
	 *
	 * @param array{supplier?: string, s?: string} $args
	 * @return array<string, int> '' for all, error, and each type.
	 */
	public static function counts( array $args ): array {
		global $wpdb;

		$table  = Schema::logs();
		$where  = self::where( array_intersect_key( $args, array_flip( array( 'supplier', 's' ) ) ) );
		$counts = array_fill_keys( array_merge( array( '', 'error' ), array_keys( self::types() ) ), 0 );
		$rows   = $wpdb->get_results( self::prepare( "SELECT event, COUNT(*) AS total FROM {$table} WHERE {$where[0]} GROUP BY event", $where[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared in prepare().

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$total = (int) $row['total'];
			$type  = self::type( (string) $row['event'] );

			$counts[''] += $total;

			if ( self::is_error( (string) $row['event'] ) ) {
				$counts['error'] += $total;
			}

			if ( isset( $counts[ $type ] ) ) {
				$counts[ $type ] += $total;
			}
		}

		return $counts;
	}

	/**
	 * For the cards above the log.
	 *
	 * @return array{today: int, errors: int, import: array<string, mixed>|null}
	 */
	public static function summary(): array {
		global $wpdb;

		$table   = Schema::logs();
		$today   = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		$import = $wpdb->get_row( "SELECT * FROM {$table} WHERE event IN ('import.full', 'import.changes') ORDER BY created_at DESC, id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		return array(
			'today'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND " . self::visible(), gmdate( 'Y-m-d H:i:s', $today ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, event list is fixed.
			'errors'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE event LIKE %s AND created_at >= %s", '%.error', gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
			'import'  => is_array( $import ) ? self::view( $import ) : null,
		);
	}

	/**
	 * Completed shop imports in the last N days (UTC, same clock as add()).
	 */
	public static function imports_since( int $days = 30 ): int {
		global $wpdb;

		$table = Schema::logs();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event IN ('import.full', 'import.changes') AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
				gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS )
			)
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function recent( int $limit ): array {
		global $wpdb;

		$table = Schema::logs();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . self::visible() . ' ORDER BY created_at DESC, id DESC LIMIT %d', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema, event list is fixed.

		return array_map( array( self::class, 'view' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Suppliers that appear in the log, for its filter.
	 *
	 * @return array<string, string> Supplier => label.
	 */
	public static function suppliers(): array {
		global $wpdb;

		$table = Schema::logs();
		$list  = array();

		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT supplier FROM {$table} WHERE supplier <> ''" ) as $supplier ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
			$list[ (string) $supplier ] = self::label( (string) $supplier );
		}

		asort( $list );

		return $list;
	}

	/**
	 * Deletes every row. The server cursor stays so old events do not come back.
	 */
	public static function clear(): void {
		global $wpdb;

		$wpdb->query( 'DELETE FROM ' . Schema::logs() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * Keeps 30 days and at most 5000 rows.
	 */
	public static function purge(): void {
		global $wpdb;

		$table = Schema::logs();

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		$last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_ROWS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

		if ( $last > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $last ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.
		}
	}

	/**
	 * The supplier's name as the shop saved it, or as the server lists it.
	 */
	public static function label( string $supplier ): string {
		$source = Sources::get( $supplier );

		if ( null !== $source && '' !== (string) $source['label'] ) {
			return (string) $source['label'];
		}

		foreach ( (array) get_transient( self::SUPPLIERS ) as $listed ) {
			if ( is_array( $listed ) && $supplier === ( $listed['id'] ?? '' ) && '' !== (string) ( $listed['label'] ?? '' ) ) {
				return (string) $listed['label'];
			}
		}

		return ucfirst( $supplier );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function view( array $row ): array {
		$event    = (string) $row['event'];
		$supplier = (string) $row['supplier'];
		$type     = self::type( $event );

		$seconds = array_key_exists( 'seconds', $row ) && null !== $row['seconds'] && '' !== $row['seconds']
			? max( 0, (int) $row['seconds'] )
			: null;

		return array(
			'id'         => (int) $row['id'],
			'time'       => (int) strtotime( $row['created_at'] . ' UTC' ),
			'seconds'    => $seconds,
			'supplier'   => $supplier,
			'label'      => '' !== $supplier ? self::label( $supplier ) : '',
			'event'      => $event,
			'type'       => $type,
			'type_label' => 'import.full' === $event ? __( 'Uvoz', 'connect-by-code' ) : ( self::types()[ $type ] ?? '' ),
			'title'      => self::titles()[ $event ] ?? $event,
			'message'    => (string) $row['message'],
			'is_error'   => self::is_error( $event ),
		);
	}

	/**
	 * @param array<string, mixed> $event
	 */
	private static function server_message( array $event ): string {
		$data = is_array( $event['data'] ?? null ) ? $event['data'] : array();

		switch ( $event['event'] ) {
			case 'connection.ok':
				return __( 'Dobavljač je prihvatio pristupne podatke.', 'connect-by-code' );
			case 'catalog.ok':
				return sprintf(
					/* translators: 1: products, 2: categories */
					__( 'Artikala u katalogu: %1$s, kategorija: %2$s.', 'connect-by-code' ),
					number_format_i18n( (int) ( $data['products'] ?? 0 ) ),
					number_format_i18n( (int) ( $data['categories'] ?? 0 ) )
				);
			case 'offers.ok':
				return __( 'Server opet preuzima cjenik i zalihe od dobavljača.', 'connect-by-code' );
		}

		return (string) ( $event['message'] ?? '' );
	}

	/**
	 * Events the shop stores for itself, and does not list for the merchant.
	 */
	private static function visible(): string {
		return "event NOT IN ('" . implode( "','", self::QUIET ) . "')";
	}

	/**
	 * @param array{type?: string, supplier?: string, s?: string} $args
	 * @return array{0: string, 1: list<string>} SQL with placeholders and its values.
	 */
	private static function where( array $args ): array {
		global $wpdb;

		$sql    = array( self::visible() );
		$values = array();
		$type   = (string) ( $args['type'] ?? '' );

		if ( 'error' === $type ) {
			$sql[]    = 'event LIKE %s';
			$values[] = '%.error';
		} elseif ( 'catalog' === $type ) {
			$sql[]    = '( event LIKE %s OR event LIKE %s )';
			$values[] = 'catalog.%';
			$values[] = 'offers.%';
		} elseif ( 'import' === $type ) {
			$sql[]    = '( event LIKE %s OR event LIKE %s )';
			$values[] = 'import.%';
			$values[] = 'images.%';
		} elseif ( isset( self::types()[ $type ] ) ) {
			$sql[]    = 'event LIKE %s';
			$values[] = $type . '.%';
		}

		if ( '' !== (string) ( $args['supplier'] ?? '' ) ) {
			$sql[]    = 'supplier = %s';
			$values[] = (string) $args['supplier'];
		}

		$search = trim( (string) ( $args['s'] ?? '' ) );

		if ( '' !== $search ) {
			$events = array_keys( array_filter( self::titles(), static fn ( string $title ): bool => false !== mb_stripos( $title, $search ) ) );
			$match  = array( 'message LIKE %s' );

			$values[] = '%' . $wpdb->esc_like( $search ) . '%';

			foreach ( $events as $event ) {
				$match[]  = 'event = %s';
				$values[] = $event;
			}

			$sql[] = '( ' . implode( ' OR ', $match ) . ' )';
		}

		return array( implode( ' AND ', $sql ), $values );
	}

	/**
	 * @param list<int|string> $values
	 */
	private static function prepare( string $sql, array $values ): string {
		global $wpdb;

		return array() === $values ? $sql : (string) $wpdb->prepare( $sql, $values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders built in where().
	}
}
