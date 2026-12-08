<?php
/**
 * Writes supplier events to cbc_log. Every message and context passes through mask(), so
 * passwords, tokens and URL credentials never reach the table, the CLI or an error notice.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

use ConnectByCode\Database\Schema;

defined( 'ABSPATH' ) || exit;

class Log {

	/** Query parameters whose values are always hidden, whatever the profile says. */
	private const SECRET_PARAMS = '/([?&](?:[^=&#]*(?:pass|pwd|token|auth|secret|key|pin|j_p)[^=&#]*)=)[^&#\s"\']*/i';

	/** @var string[] Values to hide, registered when a profile's variables are resolved. */
	private static array $secrets = array();

	public static function secret( string $value ): void {
		if ( strlen( $value ) >= 3 ) {
			self::$secrets[ $value ] = true;
			// The same value as it appears inside a URL.
			self::$secrets[ rawurlencode( $value ) ] = true;
		}
	}

	public static function mask( string $text ): string {
		if ( self::$secrets ) {
			$text = str_replace( array_keys( self::$secrets ), '***', $text );
		}

		$text = preg_replace( self::SECRET_PARAMS, '$1***', $text ) ?? $text;

		// user:password@host in URLs.
		return preg_replace( '#(//[^/\s:@]+):[^/\s@]+@#', '$1:***@', $text ) ?? $text;
	}

	public static function info( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'info', $event, $message, $context );
	}

	public static function warning( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'warning', $event, $message, $context );
	}

	public static function error( string $supplier, string $event, string $message, array $context = array() ): void {
		self::write( $supplier, 'error', $event, $message, $context );
	}

	public static function write( string $supplier, string $level, string $event, string $message, array $context = array() ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::log(),
			array(
				'supplier' => $supplier,
				'level'    => $level,
				'event'    => $event,
				'message'  => self::mask( $message ),
				'context'  => $context ? self::mask( (string) wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) : null,
				'created'  => current_time( 'mysql', true ),
			)
		);
	}
}
