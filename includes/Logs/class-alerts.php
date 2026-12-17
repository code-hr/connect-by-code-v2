<?php
/**
 * Problems still open, per supplier and part: connection, catalog, price and stock, import, license.
 * An error opens one, the next success of the same part closes it. One e-mail goes out when a problem
 * opens and one when it closes, so a refusal repeated on every refresh stays one message. Everything a
 * request opens or closes goes out together when it ends.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Logs;

use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Alerts {

	private const OPTION = 'cbc_problems';

	/** A wrong login shows in the wizard right away, so connection problems skip the mail. */
	private const MAILED = array( 'catalog', 'offers', 'import', 'license' );

	/** Older events, e.g. on the first read after an update, fill the log without a mail. */
	private const FRESH = DAY_IN_SECONDS;

	/** Events that close their part's problem without anything working again. */
	private const SILENT = array( 'license.off' );

	/** @var list<array{open: bool, part: string, supplier: string, message: string, time: int}> */
	private static array $outbox = array();

	/**
	 * @return array<string, array{0: string, 1: string}> Part => when it breaks, when it works again.
	 */
	public static function parts(): array {
		return array(
			'connection' => array( __( 'Veza s dobavljačem ne radi', 'connect-by-code' ), __( 'Veza s dobavljačem opet radi', 'connect-by-code' ) ),
			'catalog'    => array( __( 'Katalog se ne osvježava', 'connect-by-code' ), __( 'Katalog se opet osvježava', 'connect-by-code' ) ),
			'offers'     => array( __( 'Cijene i zalihe ne stižu', 'connect-by-code' ), __( 'Cijene i zalihe opet stižu', 'connect-by-code' ) ),
			'import'     => array( __( 'Uvoz u trgovinu je zaustavljen', 'connect-by-code' ), __( 'Uvoz u trgovinu opet radi', 'connect-by-code' ) ),
			'images'     => array( __( 'Fotografije se ne preuzimaju', 'connect-by-code' ), __( 'Fotografije se opet preuzimaju', 'connect-by-code' ) ),
			'license'    => array( __( 'Licenca nije aktivna', 'connect-by-code' ), __( 'Licenca je opet aktivna', 'connect-by-code' ) ),
			'migration'  => array( __( 'Prijenos sa starog poslužitelja čeka', 'connect-by-code' ), __( 'Prijenos sa starog poslužitelja je gotov', 'connect-by-code' ) ),
		);
	}

	/**
	 * A new log row: an error opens its part's problem, anything else of that part closes it.
	 */
	public static function note( string $event, string $supplier, string $message, int $time ): void {
		$part = (string) strtok( $event, '.' );

		if ( ! isset( self::parts()[ $part ] ) ) {
			return;
		}

		if ( ! Log::is_error( $event ) ) {
			self::clear( $part, $supplier, $time, ! in_array( $event, self::SILENT, true ) );
			return;
		}

		$open = self::all();
		$key  = $part . ':' . $supplier;
		$new  = ! isset( $open[ $key ] );

		$open[ $key ] = array(
			'part'     => $part,
			'supplier' => $supplier,
			'message'  => $message,
			'since'    => $new ? $time : (int) $open[ $key ]['since'],
			'mailed'   => $new ? self::queue( true, $part, $supplier, $message, $time ) : ! empty( $open[ $key ]['mailed'] ),
		);

		update_option( self::OPTION, $open, false );
	}

	/**
	 * Drops the problems of a supplier that pauses or leaves, without a mail.
	 */
	public static function forget( string $supplier ): void {
		$open = array_filter( self::all(), static fn ( array $problem ): bool => (string) $problem['supplier'] !== $supplier );

		if ( count( $open ) !== count( self::all() ) ) {
			update_option( self::OPTION, $open, false );
		}
	}

	/**
	 * Closes a problem, also without a log row, e.g. after an import that found nothing to change.
	 * The mail that it works again goes only to those who got the one that it broke.
	 */
	public static function clear( string $part, string $supplier, int $time = 0, bool $mail = true ): void {
		$open = self::all();
		$key  = $part . ':' . $supplier;

		if ( ! isset( $open[ $key ] ) ) {
			return;
		}

		$mailed = ! empty( $open[ $key ]['mailed'] );

		unset( $open[ $key ] );
		update_option( self::OPTION, $open, false );

		if ( $mail && $mailed ) {
			self::queue( false, $part, $supplier, '', $time > 0 ? $time : time() );
		}
	}

	/**
	 * Open problems of the license and of saved suppliers, newest first.
	 *
	 * @return list<array{part: string, supplier: string, label: string, title: string, message: string, since: int}>
	 */
	public static function problems(): array {
		$list = array();

		foreach ( self::all() as $problem ) {
			if ( '' !== $problem['supplier'] && null === Sources::get( $problem['supplier'] ) ) {
				continue;
			}

			$list[] = array(
				'part'     => $problem['part'],
				'supplier' => $problem['supplier'],
				'label'    => '' !== $problem['supplier'] ? Log::label( $problem['supplier'] ) : '',
				'title'    => self::parts()[ $problem['part'] ][0],
				'message'  => $problem['message'],
				'since'    => $problem['since'],
			);
		}

		usort( $list, static fn ( array $a, array $b ): int => $b['since'] <=> $a['since'] );

		return $list;
	}

	/**
	 * The supplier's newest open problem.
	 *
	 * @return array{part: string, supplier: string, label: string, title: string, message: string, since: int}|null
	 */
	public static function of( string $supplier ): ?array {
		foreach ( self::problems() as $problem ) {
			if ( $supplier === $problem['supplier'] ) {
				return $problem;
			}
		}

		return null;
	}

	/**
	 * Sends what this request opened and closed, as one e-mail.
	 */
	public static function send(): void {
		$items        = self::$outbox;
		self::$outbox = array();

		if ( array() === $items ) {
			return;
		}

		$blocks = array();

		foreach ( $items as $item ) {
			$head = self::parts()[ $item['part'] ][ $item['open'] ? 0 : 1 ];

			if ( '' !== $item['supplier'] ) {
				$head = Log::label( $item['supplier'] ) . ': ' . $head;
			}

			$lines = array( $head );

			if ( '' !== $item['message'] ) {
				$lines[] = $item['message'];
			}

			/* translators: %s: date and time */
			$lines[]  = sprintf( __( 'Vrijeme: %s', 'connect-by-code' ), Format::moment( $item['time'] ) );
			$blocks[] = implode( "\n", $lines );
		}

		$subject = 1 === count( $items )
			? strtok( $blocks[0], "\n" )
			/* translators: %s: number of notices */
			: sprintf( __( '%s obavijesti o sinkronizaciji', 'connect-by-code' ), number_format_i18n( count( $items ) ) );

		self::mail( (string) $subject, implode( "\n\n", $blocks ) );
	}

	/**
	 * A test message to the recipients from the settings.
	 */
	public static function test(): bool {
		return self::mail(
			__( 'Probna obavijest', 'connect-by-code' ),
			__( 'Obavijesti stižu na ovu adresu. Ovdje ćeš dobiti poruku kad katalog, cijene i zalihe ili uvoz kod nekog dobavljača zapnu, i još jednu kad opet prorade.', 'connect-by-code' )
		);
	}

	/**
	 * @return bool Whether the mail goes out.
	 */
	private static function queue( bool $open, string $part, string $supplier, string $message, int $time ): bool {
		if ( ! in_array( $part, self::MAILED, true ) || $time < time() - self::FRESH || ! Settings::get()['notify'] ) {
			return false;
		}

		if ( array() === self::$outbox ) {
			add_action( 'shutdown', array( self::class, 'send' ) );
		}

		self::$outbox[] = array(
			'open'     => $open,
			'part'     => $part,
			'supplier' => $supplier,
			'message'  => $message,
			'time'     => $time,
		);

		return true;
	}

	private static function mail( string $subject, string $body ): bool {
		$to = Settings::recipients();

		if ( array() === $to ) {
			return false;
		}

		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$foot = array(
			/* translators: 1: site name, 2: site address */
			sprintf( __( 'Trgovina: %1$s (%2$s)', 'connect-by-code' ), $site, home_url( '/' ) ),
			/* translators: %s: address of the log page */
			sprintf( __( 'Logovi: %s', 'connect-by-code' ), admin_url( 'admin.php?page=connect-by-code-logs' ) ),
			/* translators: %s: address of the settings page */
			sprintf( __( 'Obavijesti uređuješ u Postavkama: %s', 'connect-by-code' ), admin_url( 'admin.php?page=connect-by-code-settings' ) ),
		);

		return wp_mail( $to, '[Connect by CODE.] ' . $subject, $body . "\n\n--\n" . implode( "\n", $foot ) );
	}

	/**
	 * @return array<string, array{part: string, supplier: string, message: string, since: int, mailed: bool}>
	 */
	private static function all(): array {
		wp_cache_delete( self::OPTION, 'options' );

		$open = get_option( self::OPTION, array() );

		return is_array( $open ) ? $open : array();
	}
}
