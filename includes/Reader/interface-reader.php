<?php
/**
 * A format: turns a local file into records, one at a time.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

interface Reader_Interface {

	/**
	 * @param string $file    Local file.
	 * @param array  $options record (path to the records), encoding, delimiter.
	 * @return \Generator<int, Node_Interface>
	 * @throws \RuntimeException When the file cannot be read or parsed.
	 */
	public function records( string $file, array $options ): \Generator;

	/**
	 * Finds where the records are, for detection. Empty string when every row is a record (CSV) or
	 * the top level is the list (JSON).
	 *
	 * @throws \RuntimeException When the file cannot be read or parsed.
	 */
	public function guess_record( string $file ): string;
}
