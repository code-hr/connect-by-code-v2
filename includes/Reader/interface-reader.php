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
	 * The records, each with its cursor as the key: plain data that says where reading goes on
	 * after this record (a byte offset and what the format needs there, never a count to skip).
	 *
	 * @param string $file    Local file.
	 * @param array  $options record (path to the records), encoding, delimiter.
	 * @param array  $from    A cursor of this file (Readers::fingerprint() binds it): go on after that record.
	 * @return \Generator<array, Node_Interface>
	 * @throws \RuntimeException When the file cannot be read or parsed: a cut or broken file too.
	 */
	public function records( string $file, array $options, array $from = array() ): \Generator;

	/**
	 * Finds where the records are, for detection. Empty string when every row is a record (CSV) or
	 * the top level is the list (JSON).
	 *
	 * @throws \RuntimeException When the file cannot be read or parsed.
	 */
	public function guess_record( string $file ): string;
}
