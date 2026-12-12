<?php
/**
 * A local file read in blocks for the record splitters of Xml and Json: what is not consumed yet
 * stays in $buf, from the byte at $base; $pos is the next byte to look at. Only the current record
 * (or token) and one block are ever in memory, and a record larger than Readers::MAX_RECORD is a
 * clear error, never a part of it. Reading may start at any byte a cursor saved (offset()).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

class Stream {

	private const BLOCK = 1048576;

	public string $buf = '';
	public int $pos    = 0;
	public bool $eof   = false;

	/** File offset of $buf[0]. */
	public int $base;

	/** File offset from which nothing is dropped (a batch of records being gathered); -1: none. */
	public int $hold = -1;

	/** @var resource */
	private $handle;

	/**
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	public function __construct( string $file, int $offset = 0 ) {
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming.

		if ( false === $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
			throw new \RuntimeException( __( 'Datoteku izvora nije moguće otvoriti.', 'connect-by-code' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		$this->handle = $handle;
		$this->base   = $offset;
	}

	/**
	 * Reads one more block; what lies before $pos (and before $hold, when set) is dropped first.
	 *
	 * @return bool False at the end of the file.
	 * @throws \RuntimeException When one record would not fit in Readers::MAX_RECORD.
	 */
	public function more(): bool {
		$keep = $this->hold >= 0 ? min( $this->pos, $this->hold - $this->base ) : $this->pos;

		if ( $keep > 0 ) {
			$this->buf   = substr( $this->buf, $keep );
			$this->base += $keep;
			$this->pos  -= $keep;
		}

		if ( $this->eof ) {
			return false;
		}

		$block = (string) fread( $this->handle, self::BLOCK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

		if ( '' === $block ) {
			$this->eof = true;

			return false;
		}

		$this->buf .= $block;

		if ( strlen( $this->buf ) > Readers::MAX_RECORD + self::BLOCK ) {
			throw new \RuntimeException( Readers::too_big() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
		}

		return true;
	}

	/** File offset of $pos. */
	public function offset(): int {
		return $this->base + $this->pos;
	}

	/**
	 * Skips whitespace and returns the next byte without taking it, or '' at the end of the file.
	 */
	public function peek(): string {
		do {
			$this->pos += strspn( $this->buf, " \t\r\n", $this->pos );

			if ( $this->pos < strlen( $this->buf ) ) {
				return $this->buf[ $this->pos ];
			}
		} while ( $this->more() );

		return '';
	}

	/**
	 * Matches an anchored pattern (\G) at $pos, reading more while it may need more bytes. A match
	 * that reaches the end of the buffer is taken only at the end of the file (a number or a name
	 * could go on).
	 *
	 * @return array|null The match, $pos moved past it; null when it does not match.
	 * @throws \RuntimeException When the pattern fails in PCRE itself.
	 */
	public function match( string $pattern ): ?array {
		while ( true ) {
			$found = preg_match( $pattern, $this->buf, $m, 0, $this->pos );

			if ( false === $found || PREG_NO_ERROR !== preg_last_error() ) {
				throw new \RuntimeException( Readers::too_big() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			if ( $found && ( $this->pos + strlen( $m[0] ) < strlen( $this->buf ) || $this->eof ) ) {
				$this->pos += strlen( $m[0] );

				return $m;
			}

			if ( ! $this->more() ) {
				if ( $found ) {
					$this->pos += strlen( $m[0] );

					return $m;
				}

				return null;
			}
		}
	}

	/**
	 * Moves $pos past the next $needle, reading more as needed.
	 *
	 * @return bool False when the file ends first.
	 */
	public function past( string $needle ): bool {
		$from = $this->pos;

		while ( false === ( $at = strpos( $this->buf, $needle, $from ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$from = max( $this->pos, strlen( $this->buf ) - strlen( $needle ) + 1 ) + $this->base;

			if ( ! $this->more() ) {
				return false;
			}

			$from -= $this->base;
		}

		$this->pos = $at + strlen( $needle );

		return true;
	}

	public function close(): void {
		fclose( $this->handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}
}
