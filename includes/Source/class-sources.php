<?php
/**
 * Transport registry. A new transport is one class and one line here.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

defined( 'ABSPATH' ) || exit;

class Sources {

	private const MAP = array(
		'http' => Http::class,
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
}
