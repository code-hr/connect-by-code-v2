<?php
/**
 * JSON, decoded whole: JSON feeds are small enough, and a file over the limit is refused with a
 * clear message instead of exhausting memory.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Json implements Reader_Interface {

	public const MAX_BYTES = 50 * 1024 * 1024;

	public function records( string $file, array $options ): \Generator {
		$data   = $this->decode( $file, (string) ( $options['encoding'] ?? '' ) );
		$record = trim( (string) ( $options['record'] ?? '' ), '/' );

		if ( '' === $record && ! array_is_list( $data ) ) {
			$record = self::find_list( $data );
		}

		$list = '' === $record ? $data : self::at( $data, $record );

		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			/* translators: %s: path in the JSON */
			throw new \RuntimeException( sprintf( __( 'Na putanji "%s" u JSON-u nema popisa zapisa.', 'connect-by-code' ), $record ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		unset( $data );

		foreach ( $list as $i => $item ) {
			if ( is_array( $item ) ) {
				yield new Array_Node( $item );
			}

			unset( $list[ $i ] );
		}
	}

	public function guess_record( string $file ): string {
		$data = $this->decode( $file, '' );

		return array_is_list( $data ) ? '' : self::find_list( $data );
	}

	private function decode( string $file, string $encoding ): array {
		$size = (int) filesize( $file );

		if ( $size > self::MAX_BYTES ) {
			/* translators: 1: file size in MB, 2: limit in MB */
			throw new \RuntimeException( sprintf( __( 'JSON feed ima %1$d MB, a najviše je dopušteno %2$d MB. Za veće feedove dobavljač treba ponuditi XML ili CSV, ili feed podijeliti po stranicama.', 'connect-by-code' ), (int) ceil( $size / 1048576 ), self::MAX_BYTES / 1048576 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$raw = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw );

		if ( ( '' !== $encoding && 'auto' !== $encoding && 'UTF-8' !== strtoupper( $encoding ) ) || ! preg_match( '//u', $raw ) ) {
			$raw = Csv::to_utf8( $raw, ( '' === $encoding || 'auto' === $encoding ) ? 'Windows-1250' : $encoding );
		}

		try {
			$data = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING );
		} catch ( \JsonException $e ) {
			/* translators: %s: parser message */
			throw new \RuntimeException( sprintf( __( 'Neispravan JSON: %s', 'connect-by-code' ), $e->getMessage() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( __( 'JSON ne sadrži objekt ni popis.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return $data;
	}

	/**
	 * The longest list of objects, up to three levels down, as a path like data/items.
	 */
	private static function find_list( array $data, string $prefix = '', int $level = 0 ): string {
		$best  = '';
		$count = 0;

		foreach ( $data as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			$path = $prefix . $key;

			if ( array_is_list( $value ) && isset( $value[0] ) && is_array( $value[0] ) && count( $value ) > $count ) {
				$best  = $path;
				$count = count( $value );
			} elseif ( ! array_is_list( $value ) && $level < 2 ) {
				$inner = self::find_list( $value, $path . '/', $level + 1 );

				$size = '' === $inner ? 0 : count( (array) self::at( $data, substr( $inner, strlen( $prefix ) ) ) );

				if ( $size > $count ) {
					$best  = $inner;
					$count = $size;
				}
			}
		}

		return $best;
	}

	private static function at( array $data, string $path ) {
		foreach ( explode( '/', $path ) as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}

			$data = $data[ $key ];
		}

		return $data;
	}
}
