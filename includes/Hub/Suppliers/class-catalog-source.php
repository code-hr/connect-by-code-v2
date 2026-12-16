<?php
/**
 * A supplier whose catalog the hub downloads and normalizes.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

use ConnectByCode\Hub\Catalog\Field_Registry;

defined( 'ABSPATH' ) || exit;

interface Catalog_Source {

	/**
	 * Downloads the lists and writes the catalog through Hub\Catalog.
	 *
	 * @param array<string, string>                           $credentials
	 * @param callable(string $stage, int $progress, string $message): void $stage Reports progress for the wizard.
	 * @throws Supplier_Error
	 * @throws \ConnectByCode\Hub\Retry_Later When an access limit says wait.
	 */
	public function refresh( int $connection, array $credentials, callable $stage ): void;

	/**
	 * Technical specifications, on their own schedule. Returns false when the supplier has none.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error
	 * @throws \ConnectByCode\Hub\Retry_Later
	 */
	public function refresh_specs( int $connection, array $credentials ): bool;

	/**
	 * Price and stock of the products already in the catalog, from the supplier's lightest list.
	 *
	 * @param array<string, string> $credentials
	 * @return int Products whose price or stock changed.
	 * @throws Supplier_Error
	 * @throws \ConnectByCode\Hub\Retry_Later
	 */
	public function refresh_offers( int $connection, array $credentials ): int;

	/**
	 * Normalized fields this supplier fills, in display order: key => own label ('' keeps the common one).
	 *
	 * @return array<string, string>
	 */
	public function fields(): array;

	/**
	 * Where a prepared field comes from in the files, as [source, path]. A field with one place is that
	 * source field, shown under it; with several places the first, the others named as its rule.
	 *
	 * @return array<string, list<array{0: string, 1: string}>>
	 */
	public function origins(): array;

	/**
	 * The sources the mapping groups fields by, in order: source id => [name, file name]. A file name never
	 * carries a login or a query.
	 *
	 * @param array<string, string> $credentials
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function sources( array $credentials ): array;

	/**
	 * Learns the source fields from the files already downloaded, without a request, until the registry's
	 * time is up.
	 *
	 * @return bool Whether every stored file was read whole.
	 */
	public function scan_fields( int $connection, Field_Registry $registry ): bool;

	/**
	 * Image hosts that answer only with the shop's credentials. The hub fetches those images for the shop.
	 *
	 * @return list<string>
	 */
	public function private_image_hosts(): array;

	/**
	 * One image from a private host straight into a file.
	 *
	 * @param array<string, string> $credentials
	 * @throws Supplier_Error Reason no_image when the supplier has no file at that address.
	 */
	public function fetch_image( array $credentials, string $url, string $path ): void;
}
