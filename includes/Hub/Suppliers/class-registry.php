<?php
/**
 * Suppliers the hub knows. The plugin draws the wizard cards and fields from describe_all().
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Suppliers;

defined( 'ABSPATH' ) || exit;

class Registry {

	/** @var array<string, class-string<Supplier>> */
	private const READY = array(
		'also'      => Also::class,
		'msan'      => Msan::class,
		'asbis'     => Asbis::class,
		'microline' => Microline::class,
	);

	/**
	 * Cards shown as "Uskoro" until their class is in READY. Order is the order in the wizard.
	 *
	 * @var array<string, array{label: string, logo: string, connection: string, icon: string}>
	 */
	private const CARDS = array(
		'also'      => array(),
		'msan'      => array(),
		'asbis'     => array(),
		'microline' => array(),
	);

	/** @var array<string, class-string<Catalog_Source>> */
	private const CATALOGS = array(
		'also'      => Also_Catalog::class,
		'msan'      => Msan_Catalog::class,
		'asbis'     => Asbis_Catalog::class,
		'microline' => Microline_Catalog::class,
	);

	public static function get( string $id ): ?Supplier {
		if ( Custom::is( $id ) ) {
			return new Custom();
		}

		$class = self::READY[ $id ] ?? null;

		return null === $class ? null : new $class();
	}

	public static function catalog( string $id ): ?Catalog_Source {
		if ( Custom::is( $id ) ) {
			return new Custom_Catalog();
		}

		$class = self::CATALOGS[ $id ] ?? null;

		return null === $class ? null : new $class();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function describe_all(): array {
		$list = array();

		foreach ( self::CARDS as $id => $card ) {
			$supplier = self::get( $id );

			if ( null !== $supplier ) {
				$list[] = $supplier->describe();
				continue;
			}

			$list[] = array(
				'id'         => $id,
				'label'      => $card['label'],
				'logo'       => $card['logo'],
				'connection' => $card['connection'],
				'ready'      => false,
				'features'   => array(
					array(
						'icon' => $card['icon'],
						'text' => $card['connection'],
					),
					array(
						'icon' => 'dashicons-tag',
						'text' => 'Automatsko mapiranje',
					),
					array(
						'icon' => 'dashicons-update',
						'text' => 'Redovita ažuriranja',
					),
				),
				'fields'     => array(),
			);
		}

		return $list;
	}
}
