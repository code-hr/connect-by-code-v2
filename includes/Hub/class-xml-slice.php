<?php
/**
 * Stream wrapper behind Xml_Cursor::open(): the declaration and ancestors of a record, then the file from
 * the record on. Read only.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub;

defined( 'ABSPATH' ) || exit;

final class Xml_Slice {

	/** @var resource|null Set by PHP for stream wrappers. */
	public $context;

	/** @var resource|null */
	private $handle = null;

	private string $head = '';

	private string $uri = '';

	public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ): bool {
		$slice = Xml_Cursor::slice( $path );

		if ( null === $slice || ! str_starts_with( $mode, 'r' ) ) {
			return false;
		}

		$handle = fopen( $slice['file'], 'rb' );

		if ( false === $handle || 0 !== fseek( $handle, $slice['offset'] ) ) {
			return false;
		}

		$this->handle = $handle;
		$this->head   = $slice['head'];
		$this->uri    = $path;

		return true;
	}

	public function stream_read( int $count ): string|false {
		if ( '' !== $this->head ) {
			$out        = substr( $this->head, 0, $count );
			$this->head = (string) substr( $this->head, strlen( $out ) );

			return $out;
		}

		return is_resource( $this->handle ) ? fread( $this->handle, $count ) : false;
	}

	public function stream_eof(): bool {
		return '' === $this->head && ( ! is_resource( $this->handle ) || feof( $this->handle ) );
	}

	/**
	 * @return array<int|string, int>
	 */
	public function stream_stat(): array {
		return array();
	}

	/**
	 * @return array<int|string, int>|false
	 */
	public function url_stat( string $path, int $flags ): array|false {
		return null === Xml_Cursor::slice( $path ) ? false : array();
	}

	public function stream_close(): void {
		if ( is_resource( $this->handle ) ) {
			fclose( $this->handle );
		}

		$this->handle = null;
		Xml_Cursor::release( $this->uri );
	}
}
