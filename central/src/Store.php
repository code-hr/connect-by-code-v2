<?php
/**
 * The trigger's database: rows of wake_sites, read and written with "?" placeholders. The reference and
 * its tests use PDO (Pdo_Store); connect.code.hr uses WordPress's connection (cbc_wake_store() in the theme).
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

interface Store {

	/**
	 * @param list<mixed> $args
	 * @return list<array<string, mixed>>
	 */
	public function all( string $sql, array $args ): array;

	/**
	 * Rows changed.
	 *
	 * @param list<mixed> $args
	 */
	public function run( string $sql, array $args ): int;
}

final class Pdo_Store implements Store {

	public function __construct( private \PDO $db ) {
	}

	public function all( string $sql, array $args ): array {
		$statement = $this->db->prepare( $sql );
		$statement->execute( $args );

		return $statement->fetchAll( \PDO::FETCH_ASSOC );
	}

	public function run( string $sql, array $args ): int {
		$statement = $this->db->prepare( $sql );
		$statement->execute( $args );

		return $statement->rowCount();
	}
}
