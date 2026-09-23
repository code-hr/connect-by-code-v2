<?php
/**
 * Append-only JSONL debug trail for sync / HTTP. Not shown in the plugin UI.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Trace {

	private const MAX_BYTES = 2097152;
	private const MAX_AGE   = 7 * DAY_IN_SECONDS;

	/**
	 * @var array{id?: int, slug?: string, type?: string}
	 */
	private static array $job = array();

	private static bool $active    = false;
	private static bool $shutdown = false;

	/**
	 * @param array<string, mixed> $row
	 */
	public static function begin( array $row, string $type ): void {
		self::$job = array(
			'id'   => (int) ( $row['id'] ?? 0 ),
			'slug' => sanitize_key( (string) ( $row['slug'] ?? '' ) ),
			'type' => 'prices' === $type ? 'prices' : 'catalog',
		);
		self::$active = true;
		self::register_shutdown();
	}

	public static function end(): void {
		self::$active = false;
		self::$job    = array();
	}

	/**
	 * @param array<string, mixed> $ctx
	 */
	public static function write( string $event, array $ctx = array() ): void {
		$event = preg_replace( '/[^a-z0-9._-]/', '', strtolower( $event ) );

		if ( ! is_string( $event ) || '' === $event ) {
			return;
		}

		$row = array_merge(
			array(
				'ts'    => gmdate( 'c' ),
				'event' => $event,
			),
			self::$job,
			$ctx
		);
		$row['event'] = $event;

		$line = wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( ! is_string( $line ) || '' === $line ) {
			return;
		}

		$path = self::file_path();

		if ( '' === $path ) {
			return;
		}

		self::rotate( $path );
		@file_put_contents( $path, $line . "\n", FILE_APPEND | LOCK_EX );
	}

	public static function url( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return '';
		}

		$host = (string) ( $parts['host'] ?? '' );
		$path = (string) ( $parts['path'] ?? '' );

		return $host . $path;
	}

	public static function file_age( string $path ): int {
		if ( '' === $path || ! is_readable( $path ) ) {
			return -1;
		}

		$mtime = filemtime( $path );

		return false === $mtime ? -1 : max( 0, time() - (int) $mtime );
	}

	private static function register_shutdown(): void {
		if ( self::$shutdown ) {
			return;
		}

		self::$shutdown = true;

		register_shutdown_function(
			static function (): void {
				if ( ! self::$active ) {
					return;
				}

				$err = error_get_last();

				self::write(
					'php.shutdown',
					array(
						'php_type'  => is_array( $err ) ? (int) ( $err['type'] ?? 0 ) : 0,
						'php_error' => is_array( $err ) ? (string) ( $err['message'] ?? '' ) : '',
					)
				);
			}
		);
	}

	private static function file_path(): string {
		$dir = Http::temp_dir();

		if ( is_wp_error( $dir ) ) {
			return '';
		}

		$dir = trailingslashit( (string) $dir ) . 'debug';

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		$index = $dir . '/index.php';

		if ( ! is_file( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		$deny = $dir . '/.htaccess';

		if ( ! is_file( $deny ) ) {
			@file_put_contents( $deny, "Deny from all\n" );
		}

		return $dir . '/trace.jsonl';
	}

	private static function rotate( string $path ): void {
		if ( ! is_file( $path ) ) {
			return;
		}

		$size = filesize( $path );

		if ( false !== $size && $size >= self::MAX_BYTES ) {
			@rename( $path, dirname( $path ) . '/trace-' . gmdate( 'Ymd-His' ) . '.jsonl' );
		}

		$cutoff = time() - self::MAX_AGE;
		$files  = glob( dirname( $path ) . '/trace*.jsonl' );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			$mtime = filemtime( $file );

			if ( false !== $mtime && $mtime < $cutoff ) {
				@unlink( $file );
			}
		}
	}
}
