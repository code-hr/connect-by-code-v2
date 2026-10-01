<?php
/**
 * Minimal cURL wrapper for connection tests.
 *
 * Downloads go to a temp file so large supplier feeds never sit in memory.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Http {

	public const DEFAULT_TIMEOUT = 60;

	/**
	 * One admin-ajax slice. Work that finishes sooner stays in that same request.
	 */
	public const SLICE_SECONDS = 12;

	/** @var float */
	private static $deadline = 0.0;

	public static function begin_budget( int $seconds = self::SLICE_SECONDS ): void {
		self::$deadline = microtime( true ) + max( 8, $seconds );
	}

	public static function budgeting(): bool {
		return self::$deadline > 0.0;
	}

	public static function over_budget(): bool {
		return self::$deadline > 0.0 && microtime( true ) >= self::$deadline;
	}

	public static function is_paused( \WP_Error $error ): bool {
		return in_array( $error->get_error_code(), array( 'cbc_http_paused', 'cbc_work_paused' ), true );
	}

	/**
	 * Catalog and trace files. Outside the web root when the host allows it.
	 *
	 * @return string|\WP_Error
	 */
	public static function temp_dir() {
		$private = self::private_dir();

		if ( is_string( $private ) ) {
			return $private;
		}

		$uploads = wp_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return new \WP_Error( 'cbc_http_uploads', (string) $uploads['error'] );
		}

		$dir = trailingslashit( $uploads['basedir'] ) . 'connect-by-code';

		return self::prepare_dir( $dir );
	}

	/**
	 * @return string|null
	 */
	private static function private_dir(): ?string {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}

		$dir = self::prepare_dir( dirname( ABSPATH ) . '/cbc-private/connect-by-code' );

		if ( is_wp_error( $dir ) || ! is_writable( $dir ) ) {
			return null;
		}

		return $dir;
	}

	/**
	 * @return string|\WP_Error
	 */
	private static function prepare_dir( string $dir ) {
		if ( ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'cbc_http_uploads', __( 'Radna mapa nije stvorena.', 'connect-by-code' ) );
		}

		$index = $dir . '/index.php';

		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		$htaccess = $dir . '/.htaccess';

		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Deny from all\n" );
		}

		return $dir;
	}

	/**
	 * Fetch a URL and return the body as a string.
	 *
	 * @param array<string, mixed> $args timeout, headers, body, curl.
	 * @return string|\WP_Error
	 */
	public static function get( string $url, array $args = array() ) {
		$path = self::download( $url, $args );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$body = (string) file_get_contents( $path );
		wp_delete_file( $path );

		return $body;
	}

	/**
	 * Fetch a URL straight into a file.
	 *
	 * @param array<string, mixed> $args timeout, headers, body, curl, dest, abort_when, fail_when, progress.
	 * @return string|\WP_Error Path to the downloaded file.
	 */
	public static function download( string $url, array $args = array() ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return new \WP_Error( 'cbc_http_curl', __( 'PHP cURL ekstenzija nije dostupna.', 'connect-by-code' ) );
		}

		$dir = self::temp_dir();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$path = (string) ( $args['dest'] ?? '' );

		if ( '' === $path ) {
			$path = $dir . '/cbc-dl-' . wp_generate_password( 12, false, false ) . '.tmp';
		} elseif ( ! str_ends_with( $path, '.part' ) ) {
			// Never truncate an existing catalog file. Write beside it, caller publishes on success.
			$path = $path . '.part';
		}

		$abort_needles = array_values( array_filter( array_map( 'strval', (array) ( $args['abort_when'] ?? array() ) ) ) );
		$fail_needles  = array_values( array_filter( array_map( 'strval', (array) ( $args['fail_when'] ?? array() ) ) ) );
		$progress      = $args['progress'] ?? null;
		// A paused GET would continue with a new HTTP request. ALSO and MSAN allow
		// about one catalog call an hour, so the time budget never slices a download.
		// Indexing the file already on disk is what gets cut into 12s steps.
		$slice = false;
		$norange_file  = $path . '.norange';
		$stall_file    = $path . '.stall';
		$start_bytes   = 0;

		if ( $slice && ! is_file( $norange_file ) && is_file( $path ) && filesize( $path ) > 0 && filemtime( $path ) > time() - 30 * MINUTE_IN_SECONDS ) {
			$start_bytes = (int) filesize( $path );
		}

		$handle = fopen( $path, $start_bytes > 0 ? 'ab' : 'wb' );

		if ( ! $handle ) {
			return new \WP_Error( 'cbc_http_temp', __( 'Privremena datoteka nije stvorena.', 'connect-by-code' ) );
		}

		$curl = curl_init( $url );

		if ( false === $curl ) {
			fclose( $handle );
			wp_delete_file( $path );

			return new \WP_Error( 'cbc_http_curl', __( 'cURL sesija nije stvorena.', 'connect-by-code' ) );
		}

		$headers = array();

		foreach ( (array) ( $args['headers'] ?? array() ) as $name => $value ) {
			$headers[] = $name . ': ' . $value;
		}

		if ( $start_bytes > 0 ) {
			$headers[] = 'Range: bytes=' . $start_bytes . '-';
		} else {
			wp_delete_file( $stall_file );
		}

		$status         = 0;
		$total          = 0;
		$bytes          = $start_bytes;
		$abort_found    = false;
		$fail_found     = false;
		$paused         = false;
		$range_rejected = false;
		$range_done     = false;
		$have_range     = false;
		$allow_pause    = $slice && ! is_file( $norange_file );
		$use_write      = $abort_needles || $fail_needles || is_callable( $progress ) || $slice;

		$options = array(
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_MAXREDIRS      => 3,
			CURLOPT_CONNECTTIMEOUT => 20,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_HEADERFUNCTION => static function ( $ch, string $header ) use ( $handle, $start_bytes, $norange_file, &$status, &$total, &$bytes, &$range_rejected, &$range_done, &$allow_pause, &$have_range ): int {
				if ( preg_match( '/^HTTP\/\d+(?:\.\d+)?\s+(\d+)/', $header, $m ) ) {
					$status = (int) $m[1];

					if ( $start_bytes > 0 && 200 === $status ) {
						$range_rejected = true;
						$allow_pause    = false;
						$bytes          = 0;
						ftruncate( $handle, 0 );
						rewind( $handle );
						file_put_contents( $norange_file, '1' );
					}

					if ( $start_bytes > 0 && 416 === $status ) {
						$range_done  = true;
						$allow_pause = false;
					}
				}

				if ( preg_match( '/^Content-Range:\s*bytes\s+\d+-\d+\/(\d+)/i', $header, $m ) ) {
					$total      = (int) $m[1];
					$have_range = true;
				} elseif ( ! $have_range && preg_match( '/^Content-Length:\s*(\d+)/i', $header, $m ) ) {
					$length = (int) $m[1];
					$total  = ( $start_bytes > 0 && ! $range_rejected ) ? $start_bytes + $length : $length;
				}

				return strlen( $header );
			},
		);

		$timeout = max( 5, (int) ( $args['timeout'] ?? self::DEFAULT_TIMEOUT ) );

		$options[ CURLOPT_TIMEOUT ] = $timeout;

		if ( $use_write ) {
			$abort_tail  = '';
			$keep        = 1;
			$last_tick   = 0;
			$scan        = array_merge( $abort_needles, $fail_needles );

			foreach ( $scan as $needle ) {
				$keep = max( $keep, strlen( $needle ) );
			}

			$options[ CURLOPT_WRITEFUNCTION ] = static function ( $ch, string $chunk ) use ( $handle, $abort_needles, $fail_needles, $keep, $progress, &$abort_found, &$fail_found, &$abort_tail, &$bytes, &$total, &$last_tick, &$paused, &$allow_pause, &$range_done ): int {
				if ( $range_done ) {
					return strlen( $chunk );
				}

				if ( $allow_pause && self::over_budget() ) {
					$paused = true;

					return 0;
				}

				$written = fwrite( $handle, $chunk );

				if ( false === $written ) {
					return 0;
				}

				$bytes += strlen( $chunk );

				if ( is_callable( $progress ) ) {
					$now = (int) floor( microtime( true ) * 1000 );

					if ( 0 === $last_tick || ( $now - $last_tick ) >= 1000 ) {
						$last_tick = $now;
						$progress( $bytes, $total );
					}
				}

				if ( $abort_found || $fail_found ) {
					return 0;
				}

				$hay = $abort_tail . $chunk;

				foreach ( $fail_needles as $needle ) {
					if ( '' !== $needle && false !== stripos( $hay, $needle ) ) {
						$fail_found = true;

						return 0;
					}
				}

				foreach ( $abort_needles as $needle ) {
					if ( '' !== $needle && false !== stripos( $hay, $needle ) ) {
						$abort_found = true;

						return 0;
					}
				}

				$abort_tail = substr( $hay, 1 - $keep );

				return strlen( $chunk );
			};
		} else {
			$options[ CURLOPT_FILE ] = $handle;
		}

		$body = (string) ( $args['body'] ?? '' );

		if ( '' !== $body ) {
			$options[ CURLOPT_POST ]       = true;
			$options[ CURLOPT_POSTFIELDS ] = $body;
		}

		// Per-request SSL options (MSAN mTLS).
		foreach ( (array) ( $args['curl'] ?? array() ) as $option => $value ) {
			$options[ (int) $option ] = $value;
		}

		curl_setopt_array( $curl, $options );

		$safe    = Trace::url( $url );
		$t0      = microtime( true );

		Trace::write(
			'http.start',
			array(
				'url'     => $safe,
				'timeout' => $timeout,
				'dest'    => basename( $path ),
			)
		);

		$ok    = curl_exec( $curl );
		$error = curl_error( $curl );
		$errno = curl_errno( $curl );

		curl_close( $curl );
		fclose( $handle );

		$http_ctx = array(
			'url'        => $safe,
			'status'     => $status,
			'bytes'      => $bytes > 0 ? $bytes : (int) ( is_file( $path ) ? filesize( $path ) : 0 ),
			'elapsed_ms' => (int) round( ( microtime( true ) - $t0 ) * 1000 ),
			'timeout'    => $timeout,
			'dest'       => basename( $path ),
		);

		if ( is_callable( $progress ) && $bytes > 0 ) {
			$progress( $bytes, $total );
		}

		if ( $paused ) {
			if ( $bytes <= $start_bytes ) {
				$stalls = ( is_file( $stall_file ) ? (int) file_get_contents( $stall_file ) : 0 ) + 1;
				file_put_contents( $stall_file, (string) $stalls );

				if ( $stalls >= 3 ) {
					wp_delete_file( $path );
					wp_delete_file( $stall_file );
					$http_ctx['error'] = 'stall';
					Trace::write( 'http.fail', $http_ctx );

					return new \WP_Error( 'cbc_http_curl', __( 'Preuzimanje kataloga nije napredovalo. Pokušaj ponovo.', 'connect-by-code' ) );
				}
			} else {
				wp_delete_file( $stall_file );
			}

			$http_ctx['error'] = 'paused';
			Trace::write( 'http.pause', $http_ctx );

			return new \WP_Error(
				'cbc_http_paused',
				'',
				array(
					'path'  => $path,
					'bytes' => $bytes,
					'total' => $total,
				)
			);
		}

		if ( $range_done && is_file( $path ) && filesize( $path ) > 0 ) {
			wp_delete_file( $stall_file );
			wp_delete_file( $norange_file );
			Trace::write( 'http.ok', $http_ctx );

			return $path;
		}

		if ( false === $ok && ! $abort_found && ! $fail_found ) {
			wp_delete_file( $path );
			$http_ctx['errno'] = $errno;
			$http_ctx['error'] = $error;
			Trace::write( 'http.fail', $http_ctx );

			return new \WP_Error(
				'cbc_http_curl',
				sprintf(
					/* translators: 1: cURL error number, 2: cURL error message */
					__( 'Veza nije uspostavljena (cURL %1$d): %2$s', 'connect-by-code' ),
					$errno,
					$error
				)
			);
		}

		if ( $fail_found ) {
			wp_delete_file( $path );
			$http_ctx['error'] = 'rejected';
			Trace::write( 'http.fail', $http_ctx );

			return new \WP_Error(
				'cbc_http_rejected',
				__( 'Prijava nije uspjela. Provjeri podatke za povezivanje.', 'connect-by-code' )
			);
		}

		if ( $status >= 400 ) {
			wp_delete_file( $path );
			$http_ctx['error'] = 'http_status';
			Trace::write( 'http.fail', $http_ctx );

			return new \WP_Error(
				'cbc_http_status',
				self::status_message( $status ),
				array( 'status' => $status )
			);
		}

		if ( ! is_file( $path ) || filesize( $path ) === 0 ) {
			wp_delete_file( $path );
			$http_ctx['error'] = 'empty';
			Trace::write( 'http.fail', $http_ctx );

			return new \WP_Error( 'cbc_http_empty', __( 'Server je vratio prazan odgovor.', 'connect-by-code' ) );
		}

		wp_delete_file( $stall_file );
		wp_delete_file( $norange_file );
		Trace::write( 'http.ok', $http_ctx );

		return $path;
	}

	/**
	 * Replace $dest with a completed download. Leaves $dest untouched when $from is unreadable.
	 *
	 * @return string|\WP_Error
	 */
	public static function publish( string $from, string $dest ) {
		if ( '' === $from || '' === $dest ) {
			return new \WP_Error( 'cbc_http_commit', __( 'Preuzeta datoteka nije spremljena.', 'connect-by-code' ) );
		}

		if ( $from === $dest ) {
			return $dest;
		}

		if ( ! is_file( $from ) ) {
			return new \WP_Error( 'cbc_http_commit', __( 'Preuzeta datoteka nije spremljena.', 'connect-by-code' ) );
		}

		if ( is_file( $dest ) ) {
			wp_delete_file( $dest );
		}

		$slice = $dest . '.cbcslice';

		if ( is_file( $slice ) ) {
			wp_delete_file( $slice );
		}

		if ( @rename( $from, $dest ) ) {
			return $dest;
		}

		if ( @copy( $from, $dest ) ) {
			wp_delete_file( $from );

			return $dest;
		}

		return new \WP_Error( 'cbc_http_commit', __( 'Preuzeta datoteka nije spremljena.', 'connect-by-code' ) );
	}

	/**
	 * User-facing Croatian copy for HTTP error statuses.
	 */
	private static function status_message( int $status ): string {
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			return __( 'Prijava nije uspjela. Provjeri korisničko ime i lozinku.', 'connect-by-code' );
		}

		if ( 404 === $status ) {
			return __( 'Traženi feed nije pronađen. Provjeri podatke veze.', 'connect-by-code' );
		}

		if ( 429 === $status ) {
			return __( 'Previše zahtjeva. Pričekaj pa pokušaj ponovno.', 'connect-by-code' );
		}

		if ( $status >= 500 ) {
			return __( 'Dobavljačev server trenutno nije dostupan. Pričekaj malo pa pokušaj ponovno.', 'connect-by-code' );
		}

		return sprintf(
			/* translators: %d: HTTP status code */
			__( 'Veza nije uspjela (HTTP %d).', 'connect-by-code' ),
			$status
		);
	}

	/**
	 * Case-insensitive search through a file without loading it whole.
	 */
	public static function file_contains( string $path, string $needle ): bool {
		if ( ! is_file( $path ) || '' === $needle ) {
			return false;
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return false;
		}

		$keep = max( 1, strlen( $needle ) - 1 );
		$tail = '';

		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 65536 );

			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}

			$hay = $tail . $chunk;

			if ( false !== stripos( $hay, $needle ) ) {
				fclose( $handle );

				return true;
			}

			$tail = substr( $hay, -$keep );
		}

		fclose( $handle );

		return false;
	}

	/**
	 * Read the first bytes of a file — enough to sniff a response shape.
	 */
	public static function peek( string $path, int $bytes = 8192 ): string {
		if ( ! is_file( $path ) ) {
			return '';
		}

		$handle = fopen( $path, 'rb' );

		if ( ! $handle ) {
			return '';
		}

		$chunk = fread( $handle, max( 1, $bytes ) );
		fclose( $handle );

		return is_string( $chunk ) ? $chunk : '';
	}

	/**
	 * HTML or a SOAP fault saved in place of a catalog. Not a usable feed.
	 */
	public static function looks_like_feed_error( string $path ): bool {
		$head = strtolower( ltrim( self::peek( $path, 2048 ) ) );

		if ( '' === $head ) {
			return false;
		}

		if ( str_starts_with( $head, '<html' ) || str_starts_with( $head, '<!doctype' ) ) {
			return true;
		}

		return str_contains( $head, 'b2bexception' )
			|| str_contains( $head, 'faultstring' )
			|| str_contains( $head, 'too many request' );
	}
}
