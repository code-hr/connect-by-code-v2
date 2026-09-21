<?php
/**
 * Email on connection/catalog errors, rate-limited per supplier and event.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Logs;

use ConnectByCode\Settings\Plugin_Settings;

defined( 'ABSPATH' ) || exit;

class Notifier {

	private const EVENTS = array( 'connection.error', 'catalog.error' );

	/**
	 * @param array<string, mixed> $entry
	 */
	public static function maybe_send( array $entry ): void {
		if ( ! Plugin_Settings::notify_errors() ) {
			return;
		}

		$event = Log_Store::sanitize_event( (string) ( $entry['event'] ?? '' ) );

		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return;
		}

		$emails = Plugin_Settings::notify_emails();

		if ( array() === $emails ) {
			return;
		}

		$sid = max( 0, (int) ( $entry['supplier_id'] ?? 0 ) );
		$key = 'cbc_mail_' . $sid . '_' . $event;

		if ( get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, HOUR_IN_SECONDS );

		$name    = (string) ( $entry['supplier_name'] ?? '' );
		$message = trim( wp_strip_all_tags( (string) ( $entry['message'] ?? '' ) ) );
		$title   = Log_Store::title( $event );
		$subject = $title . ( '' !== $name ? ' — ' . $name : '' );
		$logs    = admin_url( 'admin.php?page=connect-by-code-logs' . ( $sid > 0 ? '&supplier=' . $sid : '' ) );

		$body  = $subject . "\n\n";
		$body .= ( '' !== $message ? $message . "\n\n" : '' );
		$body .= $logs . "\n";

		wp_mail( $emails, sprintf( '[Connect by CODE] %s', $subject ), $body );
	}
}
