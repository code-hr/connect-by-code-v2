<?php
/**
 * What a transport brought: a file, nothing new, an error, or a wait (the supplier's min_interval).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Source;

defined( 'ABSPATH' ) || exit;

class Fetched {

	public const OK           = 'ok';
	public const NOT_MODIFIED = 'not_modified';
	public const FAILED       = 'failed';
	public const WAIT         = 'wait';

	/** Seconds since the download, when it is the one kept from an earlier call. */
	public int $age = 0;

	/** Seconds until the supplier may be called again, when the kept download stands in for a call. */
	public int $wait = 0;

	/** False when the request never left the shop (refused before it was sent). */
	public bool $called = true;

	/**
	 * A transfer that broke off after data arrived (or met a changed file): worth another try,
	 * from the part kept when it could be kept (Http::part()).
	 */
	public bool $retry = false;

	/** Seconds the supplier asked to wait before the next call (Retry-After), as long as it says. */
	public int $after = 0;

	/** The ZIP archive this file was unpacked from (Archive::open()): what is kept (Recent) and cleaned up with it. */
	public ?Fetched $archive = null;

	/** The fingerprint an SFTP server offered while its source has none confirmed (Sftp), for the user to confirm. */
	public string $host_key = '';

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

	/** Refused before anything was sent, so the supplier's limit is not spent. */
	public static function refused( string $error ): self {
		$out         = self::failed( $error );
		$out->called = false;

		return $out;
	}

	public function ok(): bool {
		return self::OK === $this->status;
	}

	public function cleanup(): void {
		if ( $this->temporary && '' !== $this->file && is_file( $this->file ) ) {
			wp_delete_file( $this->file );
		}

		$this->archive && $this->archive->cleanup();
	}
}
