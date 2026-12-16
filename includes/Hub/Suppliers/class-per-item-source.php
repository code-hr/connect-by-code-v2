<?php
/**
 * A catalog source with per item sources: details of one product asked for by its key (e.g. MICROLINE
 * ItemData). Their fields cannot come from a downloaded file, so the mapping learns them from one whole
 * answer: a stored one, or a representative item asked for when there is none.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

defined( 'ABSPATH' ) || exit;

interface Per_Item_Source {

	/**
	 * One whole answer of each per item source: a stored one when there is one; otherwise a
	 * representative item of the connection's catalog, asked for through the supplier's call regulator
	 * (Calls) and stored where the regular details run reads it, so the import does not ask for it again.
	 * An item without data is kept as such and the next candidate is asked, three requests per source at
	 * most; a failed request ends the round.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, array<string, string|list<string>>> Source id => the answer's values by path; a source without an answer is left out.
	 * @throws Supplier_Error
	 * @throws \ConnectByCode\Hub\Retry_Later
	 */
	public function item_sample( int $connection, array $credentials ): array;
}
