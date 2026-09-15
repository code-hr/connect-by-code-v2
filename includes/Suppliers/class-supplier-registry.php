<?php
/**
 * Registry of supported suppliers.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Suppliers;

defined( 'ABSPATH' ) || exit;

class Supplier_Registry {

	/**
	 * @var array<string, Supplier_Interface>
	 */
	private array $suppliers = array();

	public function __construct() {
		$this->register( new Also() );
		$this->register( new Msan() );
		$this->register( new Asbis() );
		$this->register( new Microline() );
	}

	public function register( Supplier_Interface $supplier ): void {
		$this->suppliers[ $supplier->id() ] = $supplier;
	}

	/**
	 * @return array<string, Supplier_Interface>
	 */
	public function all(): array {
		return $this->suppliers;
	}

	public function get( string $id ): ?Supplier_Interface {
		return $this->suppliers[ $id ] ?? null;
	}

	public function has( string $id ): bool {
		return isset( $this->suppliers[ $id ] );
	}

	/**
	 * Label for a slug, falling back to the slug itself for unknown suppliers.
	 */
	public function label( string $id ): string {
		$supplier = $this->get( $id );

		return $supplier ? $supplier->label() : $id;
	}
}
