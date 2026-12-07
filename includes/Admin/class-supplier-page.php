<?php
/**
 * A saved supplier's own page: tabs for everything the wizard set when the supplier was added.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\License\License;
use ConnectByCode\Suppliers\Sources;

defined( 'ABSPATH' ) || exit;

class Supplier_Page {

	public const PAGE = 'connect-by-code-supplier';

	private const FIRST = 'overview';

	public static function url( string $supplier, string $tab = '' ): string {
		$args = array(
			'page'     => self::PAGE,
			'supplier' => $supplier,
		);

		if ( '' !== $tab && self::FIRST !== $tab ) {
			$args['tab'] = $tab;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Tab => icon, label, plan badge, open on the current plan.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function tabs(): array {
		return array(
			'overview'   => array( 'dashicons-admin-home', __( 'Pregled', 'connect-by-code' ), '', true ),
			'connection' => array( 'dashicons-admin-network', __( 'Povezivanje', 'connect-by-code' ), '', true ),
			'fields'     => array( 'dashicons-tag', __( 'Polja', 'connect-by-code' ), '', true ),
			'categories' => array( 'dashicons-category', __( 'Kategorije', 'connect-by-code' ), '', true ),
			'brands'     => array( 'dashicons-awards', __( 'Marža po brendu', 'connect-by-code' ), 'PRO', License::allows_brand_margin() ),
			'articles'   => array( 'dashicons-products', __( 'Marža po artiklu', 'connect-by-code' ), 'BUSINESS', License::allows_article_margin() ),
			'pricing'    => array( 'dashicons-money-alt', __( 'Cijene', 'connect-by-code' ), '', true ),
			'settings'   => array( 'dashicons-admin-generic', __( 'Postavke', 'connect-by-code' ), '', true ),
		);
	}

	/**
	 * The saved supplier from ?supplier=, or an empty string.
	 */
	public static function supplier(): string {
		$id = isset( $_GET['supplier'] ) ? sanitize_key( wp_unslash( $_GET['supplier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks what to show.

		return '' !== $id && null !== Sources::get( $id ) ? $id : '';
	}

	/**
	 * The tab from ?tab= when the plan opens it, otherwise Pregled.
	 */
	public static function tab(): string {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks what to show.
		$tabs = self::tabs();

		return isset( $tabs[ $tab ] ) && $tabs[ $tab ][3] ? $tab : self::FIRST;
	}
}
