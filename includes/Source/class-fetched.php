<?php
/**
 * What a transport brought: a file, nothing new, or an error.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

defined( 'ABSPATH' ) || exit;

class Fetched {

	public const OK           = 'ok';
	public const NOT_MODIFIED = 'not_modified';
	public const FAILED       = 'failed';

	/**
	 * @param string $status    One of the constants.
	 * @param string $file      Local file, when OK.
	 * @param bool   $temporary Whether the file is ours to delete.
	 * @param string $error     Masked error message, when FAILED.
	 * @param string $etag      ETag of the response.
	 * @param string $modified  Last-Modified of the response.
	 */
	public function __construct(
		public string $status,
		public string $file = '',
		public bool $temporary = false,
		public string $error = '',
		public string $etag = '',
		public string $modified = ''
	) {}

	public static function failed( string $error ): self {
		return new self( self::FAILED, '', false, $error );
	}

	public function ok(): bool {
		return self::OK === $this->status;
	}

	public function cleanup(): void {
		if ( $this->temporary && '' !== $this->file && is_file( $this->file ) ) {
			wp_delete_file( $this->file );
		}
	}
}
