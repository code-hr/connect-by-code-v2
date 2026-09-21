<?php
/**
 * Contract every supported supplier implements.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

interface Supplier_Interface {

	/**
	 * Machine slug, e.g. "microline". Matches the step 1 radio value.
	 */
	public function id(): string;

	/**
	 * Human name shown in the UI.
	 */
	public function label(): string;

	/**
	 * Protocol summary shown in the suppliers table, e.g. "SOAP / WSDL".
	 */
	public function connection_type(): string;

	/**
	 * Logo file name inside assets/img/suppliers/.
	 */
	public function logo(): string;

	/**
	 * Declarative credential definition that drives the step 2 form.
	 *
	 * Each entry supports: name, label, type, required, default, description,
	 * advanced, accept, options, show_when, stored_key.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function credential_fields(): array;

	/**
	 * Normalise submitted credentials before testing or storing them —
	 * file uploads become PEM blocks, defaults get filled in, and so on.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>|\WP_Error
	 */
	public function prepare_credentials( array $credentials );

	/**
	 * Reach the supplier and confirm the credentials work.
	 *
	 * @param array<string, mixed> $credentials
	 * @return true|\WP_Error
	 */
	public function test_connection( array $credentials );

	/**
	 * One paid fetch (or a cheap type API) turned into a local category index.
	 *
	 * @param array<string, mixed> $credentials
	 * @param bool                 $fresh Skip disk/transient cache and re-download.
	 * @param string               $scope categories | fields | all.
	 * @return array{categories: array<int, array<string, mixed>>, sample_fields: array<int, array<string, string>>, cache_file?: string}|\WP_Error
	 */
	public function index_catalog( array $credentials, bool $fresh = false, string $scope = 'all' );
}
