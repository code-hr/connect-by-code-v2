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

	/** The first import of a source: it starts from the kept download while that is fresh. */
	public const FIRST = 'first';

	private const MAP = array(
		'http' => Http::class,
		'ftp'  => Ftp::class,
		'sftp' => Ftp::class,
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
	 * The one way to call a supplier. Within the source's min_interval it never calls: a probe and the
	 * first import get the download kept from the last call (Recent), anything else waits. Every call
	 * that went out is recorded, failed ones too, so an error is never repeated sooner than allowed.
	 *
	 * @param array  $state Validators and, for a probe, max_bytes and timeout.
	 * @param string $use   PROBE, FIRST or '' (a later cycle): when the kept download may stand in.
	 * @param bool   $force Ignore min_interval (wp cbc fetch --force).
	 */
	public static function fetch( array $source, Profile $profile, array $state, string $use = '', bool $force = false ): Fetched {
		$key     = Recent::key( $source, $profile );
		$limited = $source['min_interval'] > 0 && ! $force;
		$wait    = $limited ? Recent::wait( $key, $source['min_interval'] ) : 0;
		$kept    = $limited && ( self::FIRST === $use || ( self::PROBE === $use && $wait > 0 ) ) ? Recent::kept( $key ) : null;

		if ( $kept ) {
			$kept->wait = $wait;

			return $kept;
		}

		if ( $wait > 0 ) {
			/* translators: 1: minutes allowed between calls, 2: time of day, 3: minutes left */
			return new Fetched( Fetched::WAIT, '', false, sprintf( __( 'Dobavljač dopušta poziv najviše svakih %1$d min. Novi dohvat moguć je oko %2$s (za %3$d min).', 'connect-by-code' ), ceil( $source['min_interval'] / 60 ), wp_date( 'H:i', time() + $wait ), ceil( $wait / 60 ) ) );
		}

		$fetched = self::make( $source['transport'] )->fetch( $source, $profile, $state );

		if ( ! $fetched->called ) {
			return $fetched;
		}

		Recent::mark( $key, $fetched );

		// A probe keeps a whole download (one cut at its limit is not the whole feed), so the first
		// import of a limited source starts from it; a cycle keeps one after staging it (Fetcher).
		if ( self::PROBE === $use && $source['min_interval'] > 0 && $fetched->ok() && filesize( $fetched->file ) < (int) ( $state['max_bytes'] ?? PHP_INT_MAX ) ) {
			Recent::keep( $key, $fetched );
		} elseif ( Fetched::NOT_MODIFIED === $fetched->status ) {
			Recent::touch( $key );
		}

		return $fetched;
	}
}
