<?php
/**
 * SFTP for one authorized fetch. Uses a copy of phpseclib only when no other plugin has loaded it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Fetch;

defined( 'ABSPATH' ) || exit;

class Sftp {

	private static bool $loaded = false;

	public static function load(): void {
		if ( self::$loaded || class_exists( 'phpseclib3\\Net\\SFTP', false ) ) {
			self::$loaded = true;

			return;
		}

		spl_autoload_register(
			static function ( string $class ): void {
				if ( ! str_starts_with( $class, 'phpseclib3\\' ) ) {
					return;
				}

				$file = __DIR__ . '/phpseclib/' . str_replace( '\\', '/', substr( $class, 11 ) ) . '.php';

				if ( is_file( $file ) ) {
					require $file;
				}
			}
		);
		self::$loaded = true;
	}

	/**
	 * @param array<string, mixed> $request
	 */
	public static function save( array $request, string $dest, ?callable $progress = null ): void {
		$pins = array();
		$list = isset( $request['host_keys'] ) && is_array( $request['host_keys'] ) ? $request['host_keys'] : array( $request['host_key'] ?? '' );

		foreach ( $list as $pin ) {
			$pin = strtolower( trim( (string) $pin ) );

			if ( 1 === preg_match( '/^[a-f0-9]{64}$/', $pin ) && ! in_array( $pin, $pins, true ) ) {
				$pins[] = $pin;
			}
		}

		if ( array() === $pins ) {
			throw new \RuntimeException( 'host_key' );
		}

		self::load();
		$host = (string) $request['host'];
		$ip   = (string) ( $request['pinned_ip'] ?? '' );

		try {
			$chosen = Pin::resolve( $host, '' !== $ip ? array( $ip ) : null )[0];
		} catch ( \RuntimeException $error ) {
			throw new \RuntimeException( 'target' );
		}

		$sftp = new \phpseclib3\Net\SFTP( $chosen, (int) ( $request['port'] ?? 22 ), 20 );

		try {
			$key  = $sftp->getServerPublicHostKey();
			$hash = is_string( $key ) ? hash( 'sha256', $key ) : '';
			$match = false;

			foreach ( $pins as $pin ) {
				if ( hash_equals( $pin, $hash ) ) {
					$match = true;
					break;
				}
			}

			if ( ! $match ) {
				throw new \RuntimeException( 'host_key' );
			}

			if ( ! $sftp->login( (string) ( $request['username'] ?? '' ), (string) ( $request['password'] ?? '' ) ) ) {
				throw new \RuntimeException( 'authentication_failure' );
			}

			$path = (string) ( $request['path'] ?? '' );

			if ( ! $sftp->get( $path, $dest, 0, -1, $progress ) ) {
				throw new \RuntimeException( self::missing( $sftp, $path ) ? 'missing_file' : 'transfer' );
			}
		} finally {
			$sftp->disconnect();
		}
	}

	/**
	 * A missing remote file fails at once. A broken session does not look like a missing file.
	 */
	private static function missing( \phpseclib3\Net\SFTP $sftp, string $path ): bool {
		$detail = strtoupper( (string) $sftp->getLastSFTPError() );

		if ( str_contains( $detail, 'NO_SUCH_FILE' ) || str_contains( $detail, 'NOT_FOUND' ) ) {
			return true;
		}

		return $sftp->isConnected() && false === $sftp->stat( $path );
	}
}
