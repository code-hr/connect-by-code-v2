<?php
/**
 * Transport registry, and the one way to call a supplier (fetch). A new transport is one class and
 * one line here.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

use ConnectByCode\Profile\Profile;

defined( 'ABSPATH' ) || exit;

class Sources {

	/** A probe: the kept download stands in for a call while the limit holds. */
	public const PROBE = 'probe';

	/** The first import of a source: it starts from the kept download (the probe's whole feed) while that is fresh. */
	public const FIRST = 'first';

	private const MAP = array(
		'http' => Http::class,
		'ftp'  => Ftp::class,
		'sftp' => Sftp::class,
		'cert' => Cert::class,
		'file' => File::class,
	);

	/**
	 * @throws \InvalidArgumentException For an unknown transport.
	 */
	public static function make( string $transport ): Source_Interface {
		$class = self::MAP[ $transport ] ?? null;

		if ( null === $class ) {
			/* translators: %s: transport name */
			throw new \InvalidArgumentException( sprintf( __( 'Nepoznata vrsta izvora "%s".', 'connect-by-code' ), $transport ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return new $class();
	}

	/**
	 * The one way to call a supplier. Within the source's min_interval it never calls: a probe gets
	 * the download kept from the last call (Recent), anything else waits. The first import starts from
	 * the kept download while it is fresh, whatever the limit: the probe kept the whole feed after
	 * reading all of it (Probe), and the first import must not download it again. Every request
	 * for the data is a call: the first, the rest of a broken transfer (Range, REST), a try after an
	 * error, a resumed task, a new draft or test. It is claimed when attempted (Recent::claim()), for
	 * the wizard, a supplier and a task alike, and recorded, failed ones too, so an error is never
	 * repeated sooner than allowed. While a transfer of the source runs it is not called again, even
	 * once its interval has passed; the interval is the longer of the caller's and the last call's.
	 * Sources of one address (files of one ZIP) share a download: within the limit a cycle reads
	 * the kept download another of them made after its own last one (Recent::newer()).
	 *
	 * @param array  $state Validators; fetched: when the source last read a download (a cycle).
	 * @param string $use   PROBE, FIRST or '' (a later cycle): when the kept download may stand in.
	 * @param bool   $force Not the kept download nor the validators (wp cbc fetch --force); the limit holds.
	 */
	public static function fetch( array $source, Profile $profile, array $state, string $use = '', bool $force = false ): Fetched {
		$key  = Recent::key( $source, $profile );
		$wait = Recent::wait( $key, $source['min_interval'] );
		$kept = ! $force && ( self::FIRST === $use || ( $wait > 0 && ( self::PROBE === $use || Recent::newer( $key, (int) ( $state['fetched'] ?? 0 ) ) ) ) ) ? Recent::kept( $key ) : null;

		if ( $kept ) {
			$kept->wait = $wait;

			return $kept;
		}

		// Claimed before the call: another caller of the same source (taken a moment ago) waits too.
		$claim = $wait ? null : Recent::claim( $key, $source['min_interval'] );
		$wait  = null === $claim ? max( 1, Recent::wait( $key, $source['min_interval'] ) ) : 0;

		if ( $wait > 0 && Recent::busy( $key ) ) {
			return new Fetched( Fetched::WAIT, '', false, __( 'Isti izvor upravo se preuzima; novi dohvat moguć je kad to preuzimanje završi.', 'connect-by-code' ) );
		}

		if ( $wait > 0 ) {
			/* translators: 1: minutes allowed between calls, 2: time of day, 3: minutes left */
			return new Fetched( Fetched::WAIT, '', false, sprintf( __( 'Dobavljač dopušta poziv najviše svakih %1$d min. Novi dohvat moguć je oko %2$s (za %3$d min).', 'connect-by-code' ), ceil( max( $source['min_interval'], $wait ) / 60 ), wp_date( 'H:i', time() + $wait ), ceil( $wait / 60 ) ) );
		}

		$at      = time();
		$fetched = self::make( $source['transport'] )->fetch( $source, $profile, $state );

		if ( ! $fetched->called ) {
			null !== $claim && Recent::unclaim( $key, $claim );

			return $fetched;
		}

		// A probe keeps its download only once all of it was read (Probe); a cycle once it was staged (Fetcher).
		Recent::mark( $key, $fetched, $at );

		if ( Fetched::NOT_MODIFIED === $fetched->status ) {
			Recent::touch( $key );
		}

		return $fetched;
	}
}
