<?php
/**
 * One size limit for every supplier file, on every transport and in every archive, and enough free
 * disk for it: a file that is too big or does not fit stops with a clear error, never half written.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

use ConnectByCode\Hub\Suppliers\Supplier_Error;

defined( 'ABSPATH' ) || exit;

final class Size {

	/** Largest file a supplier may send or an archive may unpack into. Below PHP_INT_MAX also on 32-bit PHP. */
	public const MAX = 2000000000;

	/**
	 * Disk left free for the shop while a file is written. Every writer asks again after STEP bytes and
	 * stops when the rest of its file (or one more step) would eat into the reserve, so writers running
	 * at the same time (a catalog, price lists, images) take at most one step each from it: 8 of them
	 * still leave the disk above zero, without a shared register of reservations.
	 */
	private const RESERVE = 268435456;

	/** Free disk is asked again after this many bytes. */
	private const STEP = 33554432;

	/**
	 * Unpacked bytes per packed byte above which an archive is refused (zip bomb). Deflate cannot pack
	 * more than about 1032:1, so a real catalog (XML, CSV, JSON: about 5 to 50:1) is never refused; only
	 * crafted archives or other methods go above it, and the 2 GB limit and free disk hold anyway.
	 */
	private const RATIO = 1100;

	/** Archives below this unpacked size are never refused for their ratio. */
	private const SMALL = 16777216;

	public static function big(): Supplier_Error {
		return new Supplier_Error( 'too_big', 'Katalog prelazi 2 GB. Jedna datoteka ne može biti veća od toga.' );
	}

	public static function full(): Supplier_Error {
		return new Supplier_Error( 'disk_full', 'Na poslužitelju trgovine nema dovoljno slobodnog prostora za katalog. Oslobodi prostor ili se javi hostingu.', true );
	}

	/**
	 * Whether $more bytes still fit next to $path with the reserve left. Unknown free space is no refusal.
	 */
	public static function room( string $path, int $more ): bool {
		$free = @disk_free_space( dirname( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- some hosts disable it.

		return ! is_float( $free ) || $free >= $more + self::RESERVE;
	}

	/**
	 * @throws Supplier_Error
	 */
	public static function ensure( string $path, int $more ): void {
		if ( $more > self::MAX ) {
			throw self::big();
		}

		if ( ! self::room( $path, max( 0, $more ) ) ) {
			throw self::full();
		}
	}

	/**
	 * A transfer watch for progress callbacks: null while all is well, else the error to throw once the
	 * transfer has stopped. Free disk is checked for the announced size and again every 64 MB.
	 *
	 * @return callable(int, int): ?Supplier_Error Total (0 when unknown), bytes so far.
	 */
	public static function watch( string $path ): callable {
		$next = 0;

		return static function ( int $total, int $now ) use ( $path, &$next ): ?Supplier_Error {
			if ( $now > self::MAX || $total > self::MAX ) {
				return self::big();
			}

			if ( $now < $next ) {
				return null;
			}

			$next = $now + self::STEP;

			return self::room( $path, max( self::STEP, $total - $now ) ) ? null : self::full();
		};
	}

	/**
	 * Streams one archive member into $target, refusing what grows past the limit, the free disk or a
	 * sane packing ratio. $target is removed on any error.
	 *
	 * @param resource $source
	 * @throws Supplier_Error
	 */
	public static function unpack( $source, string $target, int $packed ): void {
		$out = fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $out ) {
			fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			throw new \RuntimeException( 'Cannot write ' . basename( $target ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		chmod( $target, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod

		$watch = self::watch( $target );
		$bytes = 0;

		// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming copy.
		try {
			while ( ! feof( $source ) ) {
				$chunk = fread( $source, 65536 );

				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				$bytes += strlen( $chunk );
				$error  = $watch( 0, $bytes );

				if ( null !== $error ) {
					throw $error;
				}

				if ( $bytes > self::SMALL && $bytes > max( 1, $packed ) * self::RATIO ) {
					throw new Supplier_Error( 'format', 'Zip datoteka se raspakirava u neočekivano veliku datoteku i nije prihvaćena.' );
				}

				if ( strlen( $chunk ) !== fwrite( $out, $chunk ) ) {
					throw self::full();
				}

				Worker::alive();
			}
		} catch ( \Throwable $error ) {
			fclose( $out );

			if ( is_file( $target ) ) {
				unlink( $target );
			}

			throw $error;
		} finally {
			if ( is_resource( $source ) ) {
				fclose( $source );
			}
		}

		fclose( $out );
		// phpcs:enable
	}
}
