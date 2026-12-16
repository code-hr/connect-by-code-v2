<?php
/**
 * One supplier: what the wizard shows, how credentials are checked, how the supplier is called.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

defined( 'ABSPATH' ) || exit;

interface Supplier {

	public function id(): string;

	/**
	 * Card and credential fields for the plugin wizard.
	 *
	 * @return array<string, mixed>
	 */
	public function describe(): array;

	/**
	 * Validates what the shop sent and turns it into the credentials we store.
	 * Runs inside the API request, so it never calls the supplier.
	 *
	 * @param array<string, string> $input Field values; files arrive in base64.
	 * @return array{credentials: array<string, string>, expires_at: int} expires_at is 0 without a certificate.
	 * @throws Supplier_Error
	 */
	public function prepare( array $input ): array;

	/**
	 * One light call to the supplier with stored credentials.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 */
	public function check( array $credentials ): void;
}
