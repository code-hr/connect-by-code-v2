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
	 * The one way to call a supplier. Within the source's min_interval it serves the download kept
	 * from the last call, or waits; every call that went out is recorded, failed ones too, so an
	 * error is never repeated sooner than the supplier allows.
	 *
	 * @param array $state Validators and, for a probe, max_bytes and timeout.
	 * @param bool  $take  The first import takes the kept download; a probe only looks at it.
	 * @param bool  $force Ignore min_interval (wp cbc fetch --force).
	 */
	public static function fetch( array $source, Profile $profile, array $state, bool $take, bool $force = false ): Fetched {
		$key     = Recent::key( $source, $profile );
		$limited = $source['min_interval'] > 0;
		$kept    = $limited && ! $force ? Recent::kept( $key, $take ) : null;

		if ( $kept ) {
			return $kept;
		}

		$wait = $force ? 0 : Recent::wait( $key, $source['min_interval'] );

		if ( $wait > 0 ) {
			/* translators: 1: minutes allowed between calls, 2: minutes left */
			return new Fetched( Fetched::WAIT, '', false, sprintf( __( 'Dobavljač dopušta poziv najviše svakih %1$d min. Sljedeći je moguć za %2$d min.', 'connect-by-code' ), ceil( $source['min_interval'] / 60 ), ceil( $wait / 60 ) ) );
		}

		$fetched = self::make( $source['transport'] )->fetch( $source, $profile, $state );

		if ( $fetched->called ) {
			Recent::mark( $key, $fetched );
		}

		// A download cut at the probe's limit is not the whole feed.
		if ( $limited && ! $take && $fetched->ok() && filesize( $fetched->file ) < (int) ( $state['max_bytes'] ?? PHP_INT_MAX ) ) {
			Recent::keep( $key, $fetched );
		}

		return $fetched;
	}
}
