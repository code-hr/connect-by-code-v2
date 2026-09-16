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

		$current = self::get( $token );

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

		return array(
			'phase'   => sanitize_key( (string) ( $stored['phase'] ?? self::PHASE_CONNECTING ) ),
			'bytes'   => max( 0, (int) ( $stored['bytes'] ?? 0 ) ),
			'total'   => max( 0, (int) ( $stored['total'] ?? 0 ) ),
			'message' => (string) ( $stored['message'] ?? '' ),
		);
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
