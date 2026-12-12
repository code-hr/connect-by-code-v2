<?php
/**
 * Croatian date formats for admin screens.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Support;

defined( 'ABSPATH' ) || exit;

class Format {

	/** Month names in the genitive, as used after a day number. */
	private const MONTHS = array(
		1  => 'siječnja',
		2  => 'veljače',
		3  => 'ožujka',
		4  => 'travnja',
		5  => 'svibnja',
		6  => 'lipnja',
		7  => 'srpnja',
		8  => 'kolovoza',
		9  => 'rujna',
		10 => 'listopada',
		11 => 'studenoga',
		12 => 'prosinca',
	);

	/**
	 * E.g. 29. rujna 2027. in the site time zone, or — without a date.
	 */
	public static function day( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}

		$day = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );

		return (int) $day->format( 'j' ) . '. ' . self::MONTHS[ (int) $day->format( 'n' ) ] . ' ' . $day->format( 'Y' ) . '.';
	}

	/**
	 * E.g. 3. listopada 2026. u 00:30, or — without a time.
	 */
	public static function moment( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}

		return self::day( $ts ) . ' u ' . ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() )->format( 'H:i' );
	}

	/**
	 * E.g. danas u 14:05, sutra u 02:00, 5. listopada u 09:30, or — without a time.
	 */
	public static function when( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}

		$zone = wp_timezone();
		$at   = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $zone );
		$days = (int) ( new \DateTimeImmutable( 'today', $zone ) )->diff( $at->setTime( 0, 0 ) )->format( '%r%a' );
		$time = $at->format( 'H:i' );

		switch ( $days ) {
			case 0:
				return 'danas u ' . $time;
			case 1:
				return 'sutra u ' . $time;
			case -1:
				return 'jučer u ' . $time;
		}

		return (int) $at->format( 'j' ) . '. ' . self::MONTHS[ (int) $at->format( 'n' ) ] . ' u ' . $time;
	}

	/**
	 * E.g. 45 s, 3 min, 1 h 5 min.
	 */
	public static function duration( int $seconds ): string {
		$seconds = max( 0, $seconds );

		if ( $seconds < 60 ) {
			return $seconds . ' s';
		}

		$minutes = (int) round( $seconds / 60 );

		return $minutes < 60 ? $minutes . ' min' : intdiv( $minutes, 60 ) . ' h' . ( $minutes % 60 > 0 ? ' ' . ( $minutes % 60 ) . ' min' : '' );
	}

	/**
	 * The Croatian form for a count: one (1, 21, 31…), few (2–4, 22–24…; not 12–14), many.
	 */
	public static function plural( int $n, string $one, string $few, string $many ): string {
		$last = $n % 10;
		$tens = $n % 100;

		if ( 1 === $last && 11 !== $tens ) {
			return $one;
		}

		return $last >= 2 && $last <= 4 && ( $tens < 12 || $tens > 14 ) ? $few : $many;
	}
}
