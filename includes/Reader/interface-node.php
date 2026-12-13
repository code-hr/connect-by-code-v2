<?php
/**
 * One record of a feed, read through the path syntax of Path.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Reader;

defined( 'ABSPATH' ) || exit;

interface Node_Interface {

	/**
	 * @return string[] Every value the path reaches, trimmed, empty ones left out.
	 */
	public function values( string $path ): array;

	/** Whether the record has the key at all, even with an empty value. */
	public function has( string $path ): bool;

	/**
	 * Name/value pairs, e.g. lastnost[@naziv] with the value as text, or element[@Name, @Value].
	 *
	 * @param string $path  The repeated element.
	 * @param string $name  Path to the name, relative to the element.
	 * @param string $value Path to the value, relative to the element; "." for its text.
	 * A name repeated (or a value path that reaches more than one value) gives all its values in order.
	 *
	 * @return array<string, string[]>
	 */
	public function pairs( string $path, string $name, string $value = '.' ): array;

	/**
	 * For detection: every value in the record with its structural path and the attributes of its
	 * element.
	 *
	 * @return array<int, array{path: string, attrs: array<string, string>, text: string}>
	 */
	public function leaves(): array;
}
