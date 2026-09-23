<?php
/**
 * Wizard test overlay — phase and byte progress for one request.
 *
 * The long ALSO/ASBIS download is a single AJAX call. JS polls this
 * transient so the bar can move before that call returns.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Catalog_Progress {

	public const PHASE_CONNECTING  = 'connecting';
	public const PHASE_DOWNLOADING = 'downloading';
	public const PHASE_REUSING     = 'reusing';
	public const PHASE_INDEXING    = 'indexing';
	public const PHASE_DONE        = 'done';

	/**
	 * @param array<string, mixed> $payload
	 */
	public static function set( string $token, array $payload ): void {
		$token = self::sanitize_token( $token );

		if ( '' === $token ) {
			return;
		}

		$stored = get_transient( self::key( $token ) );
		$current = is_array( $stored ) ? $stored : array();

		if ( isset( $payload['phase'] ) && ! array_key_exists( 'message', $payload ) ) {
			$payload['message'] = '';
		}

		set_transient(
			self::key( $token ),
			array_merge(
				$current,
				$payload,
				array( 'updated' => time() )
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * @return array{phase: string, bytes: int, total: int, message: string}
	 */
	public static function get( string $token ): array {
		$token = self::sanitize_token( $token );
		$empty = array(
			'phase'   => self::PHASE_CONNECTING,
			'bytes'   => 0,
			'total'   => 0,
			'message' => '',
		);

		if ( '' === $token ) {
			return $empty;
		}

		$stored = get_transient( self::key( $token ) );

		if ( ! is_array( $stored ) ) {
			return $empty;
		}

		$phase   = sanitize_key( (string) ( $stored['phase'] ?? self::PHASE_CONNECTING ) );
		$bytes   = max( 0, (int) ( $stored['bytes'] ?? 0 ) );
		$total   = max( 0, (int) ( $stored['total'] ?? 0 ) );
		$message = (string) ( $stored['message'] ?? '' );

		return array(
			'phase'   => $phase,
			'bytes'   => $bytes,
			'total'   => $total,
			'message' => self::describe( $phase, $bytes, $total, $message ),
		);
	}

	public static function describe( string $phase, int $bytes = 0, int $total = 0, string $message = '' ): string {
		$message = trim( wp_strip_all_tags( $message ) );

		if ( '' !== $message && self::PHASE_DOWNLOADING !== $phase ) {
			return $message;
		}

		if ( self::PHASE_DOWNLOADING === $phase ) {
			$base = '' !== $message
				? $message
				: __( 'Preuzimam katalog s dobavljača…', 'connect-by-code' );

			if ( $bytes < 1 ) {
				return $base;
			}

			if ( $total > 0 ) {
				return sprintf(
					/* translators: 1: downloaded size, 2: total size */
					__( 'Preuzimam katalog… %1$s od %2$s.', 'connect-by-code' ),
					self::format_bytes( $bytes ),
					self::format_bytes( $total )
				);
			}

			return sprintf(
				/* translators: %s: downloaded size */
				__( 'Preuzimam katalog… %s.', 'connect-by-code' ),
				self::format_bytes( $bytes )
			);
		}

		if ( '' !== $message ) {
			return $message;
		}

		$defaults = array(
			self::PHASE_CONNECTING => __( 'Provjeravam pristupne podatke…', 'connect-by-code' ),
			self::PHASE_REUSING    => __( 'Čitam postojeći katalog s diska…', 'connect-by-code' ),
			self::PHASE_INDEXING   => __( 'Obrađujem katalog — kategorije i polja…', 'connect-by-code' ),
			self::PHASE_DONE       => __( 'Katalog je spreman.', 'connect-by-code' ),
		);

		return $defaults[ $phase ] ?? __( 'Pripremam katalog…', 'connect-by-code' );
	}

	public static function format_bytes( int $bytes ): string {
		$bytes = max( 0, $bytes );

		if ( $bytes < 1024 ) {
			return $bytes . ' B';
		}

		if ( $bytes < 1024 * 1024 ) {
			return (string) round( $bytes / 1024, 1 ) . ' KB';
		}

		return (string) round( $bytes / ( 1024 * 1024 ), 1 ) . ' MB';
	}

	public static function clear( string $token ): void {
		$token = self::sanitize_token( $token );

		if ( '' !== $token ) {
			delete_transient( self::key( $token ) );
		}
	}

	public static function sanitize_token( string $token ): string {
		$token = preg_replace( '/[^a-zA-Z0-9_-]/', '', $token ) ?? '';

		return strlen( $token ) >= 8 ? substr( $token, 0, 64 ) : '';
	}

	private static function key( string $token ): string {
		return 'cbc_prog_' . get_current_user_id() . '_' . $token;
	}
}
