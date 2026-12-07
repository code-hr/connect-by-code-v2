<?php
/**
 * Starts the next Connect photo batch without waiting for the shared Action Scheduler queue.
 *
 * The request is a normal admin-ajax call, so shared hosting needs no SSH, WP-CLI or extra daemon.
 * Action Scheduler keeps one fallback in case this request never arrives.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Run;

use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Images\Pace;

defined( 'ABSPATH' ) || exit;

class Pump {

	public static function boot(): void {
		add_action( 'shutdown', array( self::class, 'after_request' ) );
		add_action( 'wp_ajax_cbc_pump', array( self::class, 'handle' ) );
		add_action( 'wp_ajax_nopriv_cbc_pump', array( self::class, 'handle' ) );
	}

	/**
	 * Admin, cron and ajax requests may arm the next batch. The storefront does not.
	 */
	public static function after_request(): void {
		if ( defined( 'CBC_PUMP' ) ) {
			return;
		}

		if ( ! is_admin() && ! wp_doing_cron() && ! wp_doing_ajax() ) {
			return;
		}

		self::dispatch();
	}

	public static function dispatch( bool $follow = false ): void {
		if ( getenv( 'CBC_NO_MEDIA' ) ) {
			return;
		}

		if ( ! Media_Queue::pending() ) {
			return;
		}

		if ( ! $follow ) {
			$armed = (int) get_transient( 'cbc_pump_armed' );

			if ( $armed >= Pace::runners() ) {
				return;
			}

			set_transient( 'cbc_pump_armed', $armed + 1, 4 );
		}

		$token = (string) get_transient( 'cbc_pump_token' );

		if ( '' === $token ) {
			$token = wp_generate_password( 24, false );
			set_transient( 'cbc_pump_token', $token, 2 * MINUTE_IN_SECONDS );
		}

		self::send( $token );
	}

	public static function handle(): void {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- compared with a short-lived site token.
		$saved = (string) get_transient( 'cbc_pump_token' );

		if ( '' === $token || '' === $saved || ! hash_equals( $saved, $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		if ( ! defined( 'CBC_PUMP' ) ) {
			define( 'CBC_PUMP', true );
		}

		ignore_user_abort( true );
		status_header( 204 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Length: 0' );
		header( 'Connection: close' );

		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			while ( ob_get_level() > 0 ) {
				ob_end_flush();
			}

			flush();
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( Pace::budget() + 20 );
		}

		$budget = Pace::busy() || Pace::tight() ? 8 : 15;
		Media_Queue::run( 0, $budget );
		exit;
	}

	private static function send( string $token ): void {
		$url  = admin_url( 'admin-ajax.php' );
		$parts = wp_parse_url( $url );
		$host = (string) ( $parts['host'] ?? '' );
		$path = (string) ( $parts['path'] ?? '/wp-admin/admin-ajax.php' );
		$scheme = (string) ( $parts['scheme'] ?? 'https' );
		$port = (int) ( $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		$body = http_build_query(
			array(
				'action' => 'cbc_pump',
				'token'  => $token,
			)
		);
		$query = 'POST ' . $path . " HTTP/1.1\r\n"
			. 'Host: ' . $host . "\r\n"
			. "Content-Type: application/x-www-form-urlencoded\r\n"
			. 'Content-Length: ' . strlen( $body ) . "\r\n"
			. "Connection: Close\r\n\r\n"
			. $body;
		$target = ( 'https' === $scheme ? 'ssl://' : '' ) . $host;
		$socket = @fsockopen( $target, $port, $errno, $errstr, 0.5 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- local loopback, the body is not used.

		if ( false === $socket ) {
			wp_remote_post(
				$url,
				array(
					'timeout'   => 2,
					'blocking'  => true,
					'sslverify' => true,
					'body'      => array(
						'action' => 'cbc_pump',
						'token'  => $token,
					),
				)
			);

			return;
		}

		stream_set_timeout( $socket, 2 );
		fwrite( $socket, $query );
		fflush( $socket );
		$read = '';

		while ( strlen( $read ) < 256 && ! str_contains( $read, "\r\n\r\n" ) ) {
			$chunk = fread( $socket, 128 );

			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}

			$read .= $chunk;
		}

		fclose( $socket );
	}
}
