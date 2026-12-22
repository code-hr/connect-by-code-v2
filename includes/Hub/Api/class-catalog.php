<?php
/**
 * A connection's catalog for the wizard and the import: state, category tree, brands, fields, the shop's
 * choice, and its products page by page. The answers are the hub's, as hub.code.hr gave them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Api;

use ConnectByCode\Import\Config;
use ConnectByCode\Import\Targets;
use ConnectByCode\Hub\Retry_Later;
use ConnectByCode\Hub\Catalog\Catalogs;
use ConnectByCode\Hub\Catalog\Feed;
use ConnectByCode\Hub\Catalog\Field_Names;
use ConnectByCode\Hub\Catalog\Fields;
use ConnectByCode\Hub\Catalog\Files;
use ConnectByCode\Hub\Catalog\Held;
use ConnectByCode\Hub\Catalog\Images;
use ConnectByCode\Hub\Catalog\Source_Fields;
use ConnectByCode\Hub\Catalog\Stock_Rules;
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Http_Error;
use ConnectByCode\Hub\Jobs\Catalog_Fields;
use ConnectByCode\Hub\Jobs\Stock_Recompute;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Slots;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Custom_Sources;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Specs_By_Choice;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\License\License;
use ConnectByCode\Pricing\Price_Way;

defined( 'ABSPATH' ) || exit;

class Catalog {

	/** Supplier fields a price list refresh updates too (hub columns): the only sources of the price for now. */

	/** @var array<string, mixed> Query of the request path. */
	private array $query;

	/** @var array<string, mixed> Request body. */
	private array $input;

	/**
	 * @param array<string, mixed> $query
	 * @param array<string, mixed> $input
	 */
	public function __construct( array $query, array $input ) {
		$this->query = $query;
		$this->input = $input;
	}

	/**
	 * GET /v1/connections/{supplier}/catalog
	 * The tree and lists come once the first refresh finished; until then only the state.
	 *
	 * @return array<string, mixed>
	 */
	public function show( string $supplier ): array {
		$connection = self::connection( $supplier, false );
		$id         = (int) $connection['id'];
		$catalog    = Catalogs::view( $id );
		$data       = array(
			'ok'      => true,
			'catalog' => $catalog,
		);

		if ( $catalog['refreshed_at'] > 0 ) {
			$source = Registry::catalog( $supplier );
			$custom = $source instanceof Custom_Catalog;

			if ( $custom ) {
				Custom_Catalog::remember_keys( $id );
				$connection = Connections::by_id( $id ) ?? $connection;
			}

			$credentials = Connections::credentials( $connection );
			$labels      = null === $source ? array() : ( $custom ? Custom_Catalog::fields_of( $credentials ) : $source->fields() );
			$origins     = null === $source ? array() : $source->origins();
			$sources     = null === $source ? array() : $source->sources( $credentials );
			$saved       = self::settings( $connection ) ?? array();
			$aliases     = Fields::aliases( $labels, $origins, $sources );

			// A mapping saved on a source field that a prepared key shows means that key.
			if ( is_array( $saved['fields'] ?? null ) ) {
				$saved['fields'] = self::unalias( $saved['fields'], $aliases );
			}

			$sample = Store::sample_of( $id );
			$table  = Fields::describe(
				$labels,
				$sample,
				$custom,
				$id,
				$origins,
				$sources,
				$custom ? self::custom_links( $id, $credentials ) : ( count( $origins['sku'] ?? array() ) > 1 ? $origins['sku'] : array() ),
				// Keys with a destination only: a key saved as "Ne uvozi" is not a mapping to keep showing.
				array_keys( array_filter( is_array( $saved['fields'] ?? null ) ? $saved['fields'] : array(), static fn ( $target ): bool => array() !== self::target_list( $target ) ) )
			);
			$fields = $table['fields'];

			if ( is_array( $saved['fields'] ?? null ) ) {
				$saved['fields'] = self::status_on_read( $saved['fields'], $saved['stock_rules'] ?? null, array_column( $fields, 'key' ) );
			}

			if ( $custom ) {
				$data['needs']          = Custom_Catalog::needs( Connections::credentials( $connection ) );
				$data['category_field'] = (string) ( Custom_Catalog::role_map( Connections::credentials( $connection ) )['category'] ?? '' );
				$fields         = self::with_spec_sample( $connection, $fields, $sample );
				$outline        = self::catalog_outline( $id );
				$fields         = self::with_nests( $fields, $outline['nests'] );
				$data['source'] = $outline['source'];

				// Suggestions only until the merchant saves a mapping; a saved one is never changed. They stay
				// as the recommendation ("Vrati preporučeno mapiranje").
				$suggested = array_column( Field_Names::suggest( $fields, Custom_Catalog::role_map( $credentials ) ), 'target', 'key' );
				$fresh     = array() === (array) ( $saved['fields'] ?? array() );

				foreach ( $fields as $i => $field ) {
					$target                      = $suggested[ $field['key'] ] ?? '';
					$fields[ $i ]['recommended'] = is_array( $target ) ? (string) ( $target[0] ?? '' ) : (string) $target;

					if ( $fresh ) {
						$fields[ $i ]['target'] = $target;
					}
				}

				$data['identity'] = Custom_Catalog::identity( $saved );
			} else {
				foreach ( $fields as $i => $field ) {
					$target                      = $field['target'] ?? '';
					$fields[ $i ]['recommended'] = is_array( $target ) ? (string) ( $target[0] ?? '' ) : (string) $target;
				}

				$data['identity'] = 'sku';
			}

			$price_source = $custom ? self::price_catalog( $id, $saved ) : '';
			$price_source = ( $saved['price_catalog'] ?? '' ) === $price_source ? '' : $price_source;

			$data += array(
				'categories'  => Store::tree( $id ),
				'brands'      => Store::brands( $id ),
				'fields'      => $fields,
				'sources'     => self::with_prices( $table['sources'], $source, $credentials ),
				'settings'    => array() === $saved ? null : array( 'price_options' => Price_Way::options( $saved['price_options'] ?? null ) ) + $saved,
				// The own supplier's price column saved before 2.1.8 that the price list has too: the price list
				// pass still writes the price list's value until the shop picks the source and saves.
				'price_source' => $price_source,
				// Fields of joined sources whose rows gave one product different values (2.1.8), by count; a
				// destination of one value takes none of them (Feed::fields()).
				'split'        => $custom ? self::split( $id ) : array(),
				// Fields of item details still being learned (or not known yet): the wizard says so and asks again.
				'item_fields' => Catalog_Fields::state( $id, $source ),
				// The stock rule editor: the fields a rule reads, the supplier's recommendation, a recompute.
				'stock'       => array(
					'fields'      => self::rule_fields( $fields ),
					'recommended' => $custom ? null : Stock_Rules::recommended( $supplier ),
					// The field a mapping still sends to the removed "Zaliha" (2.1.7): the shop maps stock again.
					'remap'       => Stock_Rules::field_of( $saved, 'stock' ),
					// Stock fields saved before 2.1.8 that the catalog and the price list both have: the rules
					// still read the price list's value until the shop picks the source and saves.
					'sources'     => self::stock_ambiguous( $id, $saved ),
					'paused'      => '' !== Slots::paused( $connection ),
					'recompute'   => null === ( $connection['stock_at'] ?? null ) ? null : array( 'paused' => '' !== Slots::paused( $connection ) ),
				),
			);
		}

		return $data;
	}

	/**
	 * Names of the product attributes of the fields mapped to "Atribut proizvoda": the shop's name, else the
	 * saved one, else the source field's own name (the last part of its path), never translated. Two fields
	 * of one name would make one attribute of two values: refused, the shop names them apart.
	 *
	 * @param array<string, string|list<string>> $fields
	 * @param array<string, string>              $labels Fields::mappable().
	 * @param mixed                              $input
	 * @param mixed                              $saved
	 * @return array<string, string>
	 */
	private static function attribute_names( int $id, array $fields, array $labels, $input, $saved ): array {
		$input = is_array( $input ) ? $input : array();
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		$taken = array();

		foreach ( $fields as $key => $target ) {
			if ( ! in_array( 'attribute', self::target_list( $target ), true ) ) {
				continue;
			}

			$name = trim( sanitize_text_field( (string) ( $input[ $key ] ?? $saved[ $key ] ?? '' ) ) );

			if ( '' === $name ) {
				$path = (string) ( Db::value( 'SELECT path FROM {catalog_fields} WHERE connection_id = ? AND field_key = ?', array( $id, (string) $key ) ) ?? '' );
				$path = '' === $path ? (string) ( $labels[ $key ] ?? $key ) : $path;
				$name = ltrim( (string) preg_replace( '#^.*/#', '', $path ), '@' );
			}

			$name = mb_substr( $name, 0, 200 );
			$slug = sanitize_title( $name );

			if ( '' === $slug ) {
				throw new Http_Error( 422, 'attribute_names', 'Atribut proizvoda treba naziv.' );
			}

			if ( isset( $taken[ $slug ] ) ) {
				/* translators: %s: attribute name */
				throw new Http_Error( 422, 'attribute_names', sprintf( 'Dva polja imaju isti naziv atributa „%s”. Promijeni naziv jednoga (zupčanik uz mapiranje).', $name ) );
			}

			$taken[ $slug ]       = true;
			$out[ (string) $key ] = $name;
		}

		return $out;
	}

	/**
	 * Marks the sources the price schedule reads again ('prices'): a price field from any other source is
	 * refreshed only with the catalog, and the wizard says so (2.1.8).
	 *
	 * @param list<array{id: string, name: string, file: string}> $sources
	 * @param array<string, mixed>                                $credentials
	 * @return list<array<string, mixed>>
	 */
	private static function with_prices( array $sources, ?object $source, array $credentials ): array {
		if ( $source instanceof Custom_Catalog ) {
			$ids = array_column( Custom_Sources::prices( $credentials ), 'id' );
		} elseif ( $source instanceof \ConnectByCode\Hub\Suppliers\Also_Catalog ) {
			$ids = array( 'katalog', 'zaliha' ); // ALSO's price pass reads the XML catalog and stock.txt again.
		} else {
			$ids = array( 'cjenik' );
		}

		foreach ( $sources as $i => $one ) {
			$sources[ $i ]['prices'] = in_array( (string) $one['id'], $ids, true );
		}

		return $sources;
	}

	/**
	 * Each field key a stock rule or the quantity may name, with the keys holding its value: its source
	 * fields first (the value as the supplier gives it, Microline's -1 included), the prepared key last.
	 *
	 * @param array<string, string> $labels  Mappable keys (Fields::mappable()).
	 * @param array<string, string> $aliases Source field id => prepared key (Fields::aliases()).
	 * @return array<string, list<string>>
	 */
	private static function rule_keys( array $labels, array $aliases ): array {
		$out = array();

		foreach ( array_keys( $labels ) as $key ) {
			$out[ (string) $key ] = array_merge( array_map( 'strval', array_keys( $aliases, (string) $key, true ) ), array( (string) $key ) );
		}

		foreach ( $aliases as $alias => $key ) {
			if ( isset( $out[ $key ] ) ) {
				$out[ (string) $alias ] = $out[ $key ];
			}
		}

		return $out;
	}

	/**
	 * The status destination switches the stock rules on; the rules name the source fields they read. A
	 * status saved on a field the rules never read (ALSO's stock, pieces since 2.1.8, with rules on the
	 * catalog's Status) is shown on the one field they read, so the table names what is read. The saved
	 * settings and the sync stay as they are; the next save keeps the field shown.
	 *
	 * @param array<string, mixed> $fields Saved field => target(s).
	 * @param mixed                $rules  Saved stock rules.
	 * @param list<string>         $shown  Keys of the table's rows.
	 * @return array<string, mixed>
	 */
	private static function status_on_read( array $fields, $rules, array $shown ): array {
		$key = Stock_Rules::field_of( array( 'fields' => $fields ), 'stock_status' );
		$read = array();

		foreach ( is_array( $rules ) && is_array( $rules['groups'] ?? null ) ? $rules['groups'] : array() as $group ) {
			foreach ( is_array( $group['when'] ?? null ) ? $group['when'] : array() as $condition ) {
				$read[ (string) ( $condition['field'] ?? '' ) ] = true;
			}
		}

		$read = array_keys( $read );

		if ( '' === $key || 1 !== count( $read ) || $read[0] === $key || array_key_exists( $read[0], $fields ) || ! in_array( $read[0], $shown, true ) ) {
			return $fields;
		}

		$targets = array_values( array_diff( array_map( 'strval', (array) $fields[ $key ] ), array( 'stock_status' ) ) );

		if ( array() === $targets ) {
			unset( $fields[ $key ] );
		} else {
			$fields[ $key ] = 1 === count( $targets ) ? $targets[0] : $targets;
		}

		$fields[ $read[0] ] = 'stock_status';

		return $fields;
	}

	/**
	 * Own columns the stock reads that the catalog and the price list both have (2.1.8): read from the
	 * catalog only (Stock_Rules::value()). A price list column is its own field (its Source_Fields id); a
	 * column only the price list has is that field already, and source field ids name their source.
	 *
	 * @param array<string, mixed> $settings
	 * @return list<string>
	 */
	private static function stock_catalog( int $id, array $settings ): array {
		$config = Stock_Rules::from( array_diff_key( $settings, array( 'stock_catalog' => true ) ) );

		if ( null === $config ) {
			return array();
		}

		$out = array();

		foreach ( Stock_Rules::keys( $config ) as $key ) {
			if ( self::twin( $id, $key ) ) {
				$out[] = $key;
			}
		}

		return $out;
	}

	/**
	 * The last build's fields with different values in several joined rows of one product, and the
	 * destinations that take a list (pictures, tags, specifications, attributes, terms).
	 *
	 * @return array{fields: list<array{key: string, count: int}>, lists: list<string>}
	 */
	private static function split( int $id ): array {
		$counts = get_option( Custom_Catalog::SPLIT . $id, array() );
		$fields = array();

		foreach ( is_array( $counts ) ? $counts : array() as $key => $count ) {
			$fields[] = array(
				'key'   => (string) $key,
				'count' => (int) $count,
			);
		}

		$lists = array_values( array_filter( array_map( 'strval', array_keys( \ConnectByCode\Import\Targets::all() ) ), array( Feed::class, 'takes_list' ) ) );

		return array(
			'fields' => array_slice( $fields, 0, 100 ),
			'lists'  => $lists,
		);
	}

	/**
	 * Whether an own column of the catalog has a column of the same name in the price list (2.1.8): two
	 * fields, the catalog's under its name, the price list's under its Source_Fields id.
	 */
	private static function twin( int $id, string $key ): bool {
		if ( 1 === preg_match( '/^f[0-9a-f]{12}$/', $key ) ) {
			return false;
		}

		$seen = Db::lists( 'SELECT source, path FROM {catalog_fields} WHERE connection_id = ? AND field_key = ?', array( $id, $key ) );

		if ( array() === $seen || 'katalog' !== (string) $seen[0][0] ) {
			return false;
		}

		// The same column in a joined source (the price list, any other since 2.1.8) is a field of its own.
		$stored = Connections::by_id( $id );

		foreach ( Custom_Sources::extra( null === $stored ? array() : Connections::credentials( $stored ) ) as $extra ) {
			if ( null !== Db::value( 'SELECT 1 FROM {catalog_fields} WHERE connection_id = ? AND field_key = ?', array( $id, Source_Fields::id( $extra['id'], (string) $seen[0][1] ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The own supplier's price column (the first field mapped to the regular price, as the price list pass
	 * reads it) when the price list has a column of the same name (2.1.8): its price comes from the catalog.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function price_catalog( int $id, array $settings ): string {
		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $target ) {
			if ( in_array( 'regular_price', self::target_list( $target ), true ) ) {
				return self::twin( $id, (string) $key ) ? (string) $key : '';
			}
		}

		return '';
	}

	/**
	 * Saved stock fields that need the shop's choice of source: both files have them, and the saved rules
	 * read the price list's value under the catalog's name (as before 2.1.8).
	 *
	 * @param array<string, mixed> $saved
	 * @return list<string>
	 */
	private static function stock_ambiguous( int $id, array $saved ): array {
		$kept = is_array( $saved['stock_catalog'] ?? null ) ? array_map( 'strval', $saved['stock_catalog'] ) : array();

		return array_values( array_diff( self::stock_catalog( $id, $saved ), $kept ) );
	}

	/**
	 * Fields of the Polja table for the stock rules: a prepared key read from several places (ALSO's stock:
	 * catalog status, then pieces) is offered as its first source field, whose value a rule compares.
	 *
	 * @param list<array<string, mixed>> $fields Fields::describe() rows.
	 * @return list<array{key: string, label: string, source: string, sample: string}>
	 */
	private static function rule_fields( array $fields ): array {
		$out = array();

		foreach ( $fields as $field ) {
			// A merged key from before 2.1.8 is no field a rule may read: its source fields are rows of their own.
			if ( ! empty( $field['merged'] ) ) {
				continue;
			}

			$out[] = array(
				'key'    => array() === ( $field['rule'] ?? array() ) ? (string) $field['key'] : Source_Fields::id( (string) $field['source'], (string) $field['label'] ),
				'label'  => (string) $field['label'],
				'source' => (string) $field['source'],
				'sample' => (string) ( $field['sample'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * POST /v1/connections/{supplier}/catalog
	 * Fetches the catalog again, e.g. after a failed refresh.
	 *
	 * @return array<string, mixed>
	 */
	public function refresh( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );

		if ( Connections::CONNECTED !== $connection['status'] ) {
			throw new Http_Error( 409, 'not_connected', 'Veza s dobavljačem nije aktivna. Poveži ga ponovo.' );
		}

		Catalogs::queue( (int) $connection['id'] );

		return array(
			'ok'      => true,
			'catalog' => Catalogs::view( (int) $connection['id'] ),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/brands {categories: [id, ...]}
	 * Each brand comes as [name, products, available, requested, [[category id, products, available, requested], ...]].
	 *
	 * @return array<string, mixed>
	 */
	public function brands( string $supplier ): array {
		$connection = self::connection( $supplier, false );
		$id         = (int) $connection['id'];
		$categories = self::categories( $id, $this->input['categories'] ?? null );
		$field      = isset( $this->input['brand_field'] ) && is_scalar( $this->input['brand_field'] ) ? mb_substr( (string) $this->input['brand_field'], 0, 128 ) : null;
		$split      = Store::brand_categories( $id, $categories, $field );

		return array(
			'ok'     => true,
			'brands' => array_map(
				static fn ( array $brand ): array => array_merge( $brand, array( $split[ $brand[0] ] ?? array() ) ),
				Store::brands( $id, $categories, $field )
			),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/settings {categories, woo, fields}
	 * Answers with the number of products the choice covers.
	 *
	 * @return array<string, mixed>
	 */
	public function save( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );
		$id         = (int) $connection['id'];
		$input      = $this->input;
		$source     = Registry::catalog( $supplier );

		if ( null === $source || 0 === Catalogs::view( $id )['refreshed_at'] ) {
			throw new Http_Error( 409, 'catalog', 'Katalog dobavljača još se preuzima. Pričekaj da završi.' );
		}

		$categories = self::categories( $id, $input['categories'] ?? null );

		if ( array() === $categories ) {
			throw new Http_Error( 422, 'categories', 'Odaberi barem jednu kategoriju.' );
		}

		$woo = array();

		foreach ( is_array( $input['woo'] ?? null ) ? $input['woo'] : array() as $category => $term ) {
			if ( in_array( (string) $category, $categories, true ) && is_numeric( $term ) && (int) $term > 0 ) {
				$woo[ (string) $category ] = (int) $term;
			}
		}

		$fields   = array();
		$prepared = $source instanceof Custom_Catalog ? Custom_Catalog::fields_of( Connections::credentials( $connection ) ) : $source->fields();
		$labels   = Fields::mappable( $id, $prepared );
		$seen     = array();
		$aliases  = Fields::aliases( $prepared, $source->origins(), $source->sources( Connections::credentials( $connection ) ) );

		foreach ( self::unalias( is_array( $input['fields'] ?? null ) ? $input['fields'] : array(), $aliases ) as $key => $target ) {
			if ( ! isset( $labels[ (string) $key ] ) ) {
				continue;
			}

			$list = array();

			foreach ( self::target_list( $target ) as $item ) {
				if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $item ) ) {
					continue;
				}

				// One supplier field per destination across all sources, except where the destination takes several (Targets).
				if ( isset( $seen[ $item ] ) && ! Targets::multiple( $item ) ) {
					throw new Http_Error( 422, 'fields', 'Isto odredište ne može primiti dva polja dobavljača.' );
				}

				$seen[ $item ] = true;
				$list[]        = $item;
			}

			$fields[ (string) $key ] = count( $list ) > 1 ? $list : ( $list[0] ?? '' );
		}

		$previous = self::settings( $connection );
		$was      = is_array( $previous['fields'] ?? null ) ? $previous['fields'] : array();

		// A key the plugin fills from several source fields (2.1.8) keeps only what was saved on it: saved
		// again unchanged or removed (wholly or a destination of it), never a new or another destination.
		foreach ( Fields::merged( $prepared, $source->origins(), $source->sources( Connections::credentials( $connection ) ) ) as $key ) {
			if ( array() !== array_diff( self::target_list( $fields[ $key ] ?? '' ), self::target_list( $was[ $key ] ?? '' ) ) ) {
				throw new Http_Error( 422, 'fields', 'Spojeno polje iz starije verzije ne prima novo odredište. Odaberi odredište na retku izvornog polja.' );
			}
		}

		// Stock (2.1.7): the quantity and/or the status destination, or none. The old "Zaliha (dosadašnje
		// ponašanje)" is removed and never saved again. The status is the result of the shop's rules, so it is
		// saved only with them.
		if ( isset( $seen['stock'] ) ) {
			throw new Http_Error( 422, 'fields', 'Odredište „Zaliha (dosadašnje ponašanje)” je uklonjeno. Zalihu mapiraj na „Količina zalihe” i/ili „Status zalihe” ili je ostavi nemapiranu.' );
		}

		$stock_rules = null;
		$quantity    = Stock_Rules::field_of( array( 'fields' => $fields ), 'stock_quantity' );

		$sources = self::rule_keys( $labels, $aliases );

		if ( isset( $seen['stock_status'] ) ) {
			try {
				$stock_rules = Stock_Rules::clean( $input['stock_rules'] ?? $previous['stock_rules'] ?? Stock_Rules::recommended( $supplier ), $sources );
			} catch ( \InvalidArgumentException $error ) {
				throw new Http_Error( 422, 'stock_rules', $error->getMessage() );
			}
		}

		// Nothing is required for the save itself (2.1.7): a supplier may give only prices, stock or content.
		// New products need SKU, name and a price (Product_Writer::may_create()); the wizard says what is missing.
		// Any real source field may be the purchase price (2.1.8, Feed::price_of()): the recommendation is a
		// recommendation only.

		$identity = '';

		// An own supplier's products are its rows: their key is fixed with the first mapping and stays when the
		// shop maps its SKU from another field later.
		if ( $source instanceof Custom_Catalog ) {
			$identity = null === $connection['configured_at'] ? '' : Custom_Catalog::identity( is_array( $previous ) ? $previous : array() );

			if ( '' === $identity ) {
				$identity = Custom_Catalog::identity( array( 'fields' => $fields ) );
			}

			if ( '' === $identity ) {
				throw new Http_Error( 422, 'fields', 'Prvo spremanje traži polje SKU: po njemu se proizvodi dobavljača razlikuju.' );
			}
		}

		$old      = is_array( $previous['categories'] ?? null ) ? array_map( 'strval', $previous['categories'] ) : array();
		$added    = array_values( array_diff( $categories, $old ) );
		$removed  = array_values( array_diff( $old, $categories ) );
		$products = Store::count( $id, $categories );

		if ( 0 === $products ) {
			throw new Http_Error( 422, 'empty', 'U odabranim kategorijama nema artikala.' );
		}

		$intake = self::intake_flags( $input['intake'] ?? null ) ?? self::intake_flags( $previous['intake'] ?? null );

		$settings = array(
			'categories' => $categories,
			'woo'        => (object) $woo,
			'fields'     => $fields,
		);

		if ( null !== $intake ) {
			$settings['intake'] = $intake;
		}

		if ( '' !== $identity ) {
			$settings['identity'] = $identity;
		}

		if ( null !== $stock_rules ) {
			$settings['stock_rules'] = $stock_rules;
		}

		// "Atribut proizvoda" (2.1.8): each field its own attribute, named as the shop chose or after the source
		// field. Kept (empty) once used, so the attributes of a mapping removed later are taken away again.
		$attribute_names = self::attribute_names( $id, $fields, $labels, $input['attribute_names'] ?? null, $previous['attribute_names'] ?? null );

		if ( array() !== $attribute_names || isset( $previous['attribute_names'] ) ) {
			$settings['attribute_names'] = (object) $attribute_names;
		}

		// VAT of the purchase price, VAT and rounding of the supplier's own selling and sale price (2.1.8), saved
		// while a price is mapped. Kept as saved without a choice sent: an older form keeps the purchase price as
		// it was (legacy).
		if ( isset( $seen['regular_price'] ) || isset( $seen['selling_price'] ) || isset( $seen['sale_price'] ) ) {
			$settings['price_options'] = Price_Way::options( $input['price_options'] ?? $previous['price_options'] ?? null );
		}

		if ( isset( $seen['selling_price'] ) || isset( $seen['sale_price'] ) ) {

			// An own catalog field of a name a joined source has too is the catalog's value (2.1.8).
			if ( $source instanceof Custom_Catalog ) {
				$twins = array();

				foreach ( $fields as $key => $target ) {
					if ( array() !== array_intersect( Feed::PRICES, self::target_list( $target ) ) && self::twin( $id, (string) $key ) ) {
						$twins[] = (string) $key;
					}
				}

				if ( array() !== $twins ) {
					$settings['prices_catalog'] = $twins;
				}
			}
		}

		if ( '' !== $quantity ) {
			$settings['stock_quantity'] = $sources[ $quantity ] ?? array( $quantity );
		}

		$catalog = self::stock_catalog( $id, $settings );
		$confirm = ! empty( $input['confirm_sources'] );

		// A field saved before 2.1.8 that the catalog and a joined source both have keeps its old source
		// until the shop confirms the change (2.1.8): saving anything else never confirms it.
		if ( ! $confirm && is_array( $previous ) ) {
			$catalog = array_values( array_diff( $catalog, self::stock_ambiguous( $id, $previous ) ) );
		}

		if ( array() !== $catalog ) {
			$settings['stock_catalog'] = $catalog;
		}

		$price = $source instanceof Custom_Catalog ? self::price_catalog( $id, $settings ) : '';

		if ( ! $confirm && is_array( $previous ) && '' !== $price && $price !== (string) ( $previous['price_catalog'] ?? '' ) && $price === self::price_catalog( $id, $previous ) ) {
			$price = '';
		}

		if ( '' !== $price ) {
			$settings['price_catalog'] = $price;
		}

		// The SKU of products already in the shop changes only with the shop's confirmation (after the review),
		// and only while SKU comes from the field it was confirmed for.
		$sku_key = Feed::sku_key( array( 'fields' => $fields ) );

		if ( '' !== $sku_key && ( ! empty( $input['sku_apply'] ) || ( is_array( $previous ) && $sku_key === (string) ( $previous['sku_apply'] ?? '' ) ) ) ) {
			$settings['sku_apply'] = $sku_key;
		}

		$rebuild = false;

		if ( $source instanceof Custom_Catalog ) {
			$variations = Custom_Catalog::variation_map( $input['variations'] ?? null );
			$error      = Custom_Catalog::variation_error( $variations );

			if ( '' !== $error ) {
				throw new Http_Error( 422, 'variations', $error );
			}

			foreach ( array( $variations['list'], $variations['parent'] ) as $key ) {
				if ( '' !== $key && isset( $fields[ $key ] ) ) {
					$fields[ $key ] = '';
				}
			}

			foreach ( array_keys( $variations['attributes'] ) as $key ) {
				if ( isset( $fields[ $key ] ) ) {
					$fields[ $key ] = '';
				}
			}

			$settings['fields']     = $fields;
			$settings['variations'] = $variations;
			$rebuild                = ! empty( $previous['variable'] ) || wp_json_encode( Custom_Catalog::variation_map( $previous['variations'] ?? null ) ) !== wp_json_encode( $variations );
		}

		// A mapping moved from the old hub keeps ALSO's old "image" meaning until the gallery is mapped itself.
		if ( ! empty( $previous['v1_gallery'] ) && Feed::v1_gallery( $settings ) ) {
			$settings['v1_gallery'] = true;
		}

		// Mapped fields of the per item details: the feed then carries them (Feed::takes_specs()).
		$details = Source_Fields::per_item_mapped( $id, $fields );

		if ( array() !== $details ) {
			$settings['details'] = $details;
		}

		$changed  = self::json( $settings ) !== (string) ( $connection['settings'] ?? '' );
		$identity = $source instanceof Custom_Catalog && null === $connection['configured_at'];

		// Other stock rules (or none any more) are applied to the stored catalog in the background, from local
		// data only (Jobs\Stock_Recompute); the shop's reads wait for it. Saving works while paused.
		$restock = Stock_Recompute::revision( Stock_Rules::from( $settings ) ) !== Stock_Recompute::revision( is_array( $previous ) ? Stock_Rules::from( $previous ) : null );

		// The first mapping of an own supplier renames its rows in the background (Jobs\Custom_Identity);
		// the shop's reads wait for it.
		Db::run(
			'UPDATE {connections} SET settings = ?, configured_at = UTC_TIMESTAMP()' . ( $identity ? ', identity_at = UTC_TIMESTAMP()' : '' ) . ( $restock ? ', stock_at = UTC_TIMESTAMP()' : '' ) . ' WHERE id = ?',
			array( self::json( $settings ), $id )
		);

		if ( $identity ) {
			Queue::push( 'custom_identity', array( 'connection' => $id ) );
		}

		Stock_Rules::forget();
		Feed::forget_keeps();

		if ( $restock ) {
			Queue::push( 'stock_rules', array( 'connection' => $id ) );
		}

		if ( $changed ) {
			Config::bump();
		}

		Schedule::soon();

		// Specifications and item details only for a changed mapping that takes them; the job reads what is
		// stored and asks the supplier only for what is missing.
		$wants_specs = $changed && ( in_array( 'specifications', $fields, true ) || array() !== $details ) && ! Queue::pending( 'catalog_specs', array( 'connection' => $id ) );

		if ( $wants_specs && ( $source instanceof Specs_By_Choice || $source instanceof Custom_Catalog ) ) {
			Queue::push( 'catalog_specs', array( 'connection' => $id ) );
		}

		if ( $rebuild ) {
			Custom_Catalog::reuse( $id );
			Catalogs::queue( $id );
		}

		return array(
			'ok'                 => true,
			'products'           => $products,
			'categories'         => Store::filled_categories( $id, $categories ),
			'catalog_categories' => Store::filled_categories( $id ),
			'added'              => $added,
			'removed'            => $removed,
		);
	}

	/**
	 * GET /v1/connections/{supplier}/products?after={sku}&limit={n}&fit=1
	 * fit=1 returns only new products that pass the shop's intake rules.
	 * The saved choice mapped to WooCommerce fields, in SKU order. The first page also carries the total;
	 * as_of marks the catalog state the shop starts from.
	 *
	 * @return array<string, mixed>
	 */
	public function products( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );
		$settings   = self::configured( $connection );
		$id         = (int) $connection['id'];
		$source     = Registry::catalog( $supplier );
		$after      = $this->after();
		$data       = array(
			'ok'    => true,
			'as_of' => Catalogs::as_of( $id ),
		);

		$only = $this->only( is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array() );

		if ( null !== $only ) {
			$settings['categories'] = $only;
		}

		$fit = '1' === (string) ( $this->query['fit'] ?? '' );

		if ( '' === $after ) {
			$data['total'] = $fit ? Feed::count_fit( $id, $settings ) : Store::count( $id, $settings['categories'] );
		}

		return $data + Feed::page( $id, $settings, $after, $this->limit(), null === $source ? array() : $source->private_image_hosts(), $fit );
	}

	/**
	 * GET /v1/connections/{supplier}/skus?after={sku}&limit={n}
	 * SKUs in the saved choice, without product bodies. The first page also carries the total.
	 *
	 * @return array<string, mixed>
	 */
	public function skus( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );
		$settings   = self::configured( $connection );
		$id         = (int) $connection['id'];
		$after      = $this->after();
		$data       = array( 'ok' => true );

		if ( '1' === (string) ( $this->query['anywhere'] ?? '' ) ) {
			$only = $this->only( array_map( 'strval', array_keys( Store::category_ids( $id ) ) ) );

			return $data + Feed::listed( $id, $only ?? array(), $after, $this->limit() );
		}

		$only = $this->only( is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array() );

		if ( null !== $only ) {
			$settings['categories'] = $only;
		}

		if ( '' === $after ) {
			$data['total'] = Store::count( $id, is_array( $settings['categories'] ?? null ) ? $settings['categories'] : array() );
		}

		return $data + Feed::skus( $id, $settings, $after, $this->limit() );
	}

	/**
	 * GET /v1/connections/{supplier}/changes?since={unix}&after={sku}&limit={n}&fit=1&new=0
	 * What changed in the catalog at or after the shop's last as_of. The shop keeps this page's as_of
	 * for its next read; when nothing was written since, the answer comes without reading products.
	 * fit=1 limits that to SKUs the shop keeps, plus new products intake allows. new=0 drops the new ones.
	 *
	 * @return array<string, mixed>
	 */
	public function changes( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );
		$settings   = self::configured( $connection );
		$since      = is_numeric( $this->query['since'] ?? null ) ? (int) $this->query['since'] : 0;

		if ( $since <= 0 ) {
			throw new Http_Error( 422, 'since', 'Nedostaje vrijeme zadnje sinkronizacije.' );
		}

		$id    = (int) $connection['id'];
		$after = $this->after();
		$data  = array(
			'ok'    => true,
			'as_of' => Catalogs::as_of( $id ),
		);

		$fit       = '1' === (string) ( $this->query['fit'] ?? '' );
		$allow_new = '0' !== (string) ( $this->query['new'] ?? '1' );

		if ( ( ! $fit || ! $allow_new ) && ! Catalogs::changed_since( $id, $since ) ) {
			return $data + array(
				'total'   => 0,
				'items'   => array(),
				'scanned' => 0,
				'next'    => '',
			);
		}

		if ( '' === $after ) {
			$data['total'] = $fit ? Feed::count_narrow( $id, $settings, $since, $allow_new ) : Feed::count_changes( $id, $settings, $since );

			if ( 0 === $data['total'] ) {
				return $data + array(
					'items'   => array(),
					'scanned' => 0,
					'next'    => '',
				);
			}
		}

		$source = Registry::catalog( $supplier );

		return $data + Feed::changes( $id, $settings, $since, $after, $this->limit(), null === $source ? array() : $source->private_image_hosts(), $fit, $allow_new );
	}

	/**
	 * GET /v1/connections/{supplier}/held
	 * How many SKUs the shop has told the hub it keeps. Zero means the shop should send them.
	 *
	 * @return array<string, mixed>
	 */
	public function held_show( string $supplier ): array {
		$connection = self::connection( $supplier, true );

		return array(
			'ok'    => true,
			'count' => Held::count( (int) $connection['id'] ),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/held {add: [sku], remove: [sku]}
	 *
	 * @return array<string, mixed>
	 */
	public function held_save( string $supplier ): array {
		$connection = self::connection( $supplier, true );
		$id         = (int) $connection['id'];

		Held::add( $id, self::sku_list( $this->input['add'] ?? null ) );
		Held::remove( $id, self::sku_list( $this->input['remove'] ?? null ) );

		return array(
			'ok'    => true,
			'count' => Held::count( $id ),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/intake {create_new, skip_no_stock, import_on_request}
	 * The shop's rules for a product it does not keep yet. Kept SKUs are updated either way.
	 *
	 * @return array<string, mixed>
	 */
	public function intake( string $supplier ): array {
		$connection = self::connection( $supplier, true );
		$settings   = self::configured( $connection, false );
		$intake     = self::intake_flags( $this->input );

		if ( null === $intake ) {
			throw new Http_Error( 422, 'intake', 'Nedostaju pravila uvoza.' );
		}

		$changed            = ( $settings['intake'] ?? null ) !== $intake;
		$settings['intake'] = $intake;

		Db::run( 'UPDATE {connections} SET settings = ? WHERE id = ?', array( self::json( $settings ), (int) $connection['id'] ) );

		// Every import sends the rules again (Held); only a change is a new configuration.
		if ( $changed ) {
			Config::bump();
		}

		return array( 'ok' => true );
	}

	/**
	 * POST /v1/connections/{supplier}/items {skus: [...]}
	 * Products the shop asks for by SKU: full items for those in its choice, removed or excluded otherwise.
	 *
	 * @return array<string, mixed>
	 */
	public function items( string $supplier ): array {
		$connection = self::connection( $supplier, true, true );
		$settings   = self::configured( $connection );
		$input      = $this->input['skus'] ?? null;
		$skus       = array_values(
			array_unique(
				array_filter(
					array_map( static fn ( $sku ): string => is_string( $sku ) ? mb_substr( trim( $sku ), 0, 64 ) : '', is_array( $input ) ? array_slice( $input, 0, Feed::MAX_LIMIT ) : array() ),
					static fn ( string $sku ): bool => '' !== $sku
				)
			)
		);

		$source = Registry::catalog( $supplier );

		return array(
			'ok'    => true,
			'items' => Feed::items( (int) $connection['id'], $settings, $skus, null === $source ? array() : $source->private_image_hosts() ),
		);
	}

	/**
	 * POST /v1/connections/{supplier}/schedule {catalog_every, offers_every} in seconds.
	 *
	 * @return array<string, mixed>
	 */
	public function schedule( string $supplier ): array {
		$connection = self::connection( $supplier, true );
		$catalog    = is_numeric( $this->input['catalog_every'] ?? null ) ? (int) $this->input['catalog_every'] : 0;
		$offers     = is_numeric( $this->input['offers_every'] ?? null ) ? (int) $this->input['offers_every'] : 0;

		if ( ! in_array( $catalog, Schedule::CATALOG, true ) || ! in_array( $offers, Schedule::OFFERS, true ) ) {
			throw new Http_Error( 422, 'schedule', 'Taj raspored nije dostupan.' );
		}

		Schedule::save( (int) $connection['id'], $catalog, $offers );

		return array(
			'ok'       => true,
			'schedule' => Schedule::view( (array) Connections::by_id( (int) $connection['id'] ) ),
		);
	}

	/**
	 * GET /v1/connections/{supplier}/image?sku=&url=
	 * One image from a host that answers only with the shop's credentials (MSAN), straight into $file.
	 * The address must be one the catalog lists for that product.
	 *
	 * @throws Http_Error When the image is not served.
	 */
	public function image( string $supplier, string $file ): void {
		$connection = self::connection( $supplier, true, true );
		$source     = Registry::catalog( $supplier );
		$sku        = is_string( $this->query['sku'] ?? null ) ? mb_substr( $this->query['sku'], 0, 64 ) : '';
		$url        = is_string( $this->query['url'] ?? null ) ? $this->query['url'] : '';

		// Connect's own answer, not the supplier's 404: the product left the catalog or its selection, or the
		// address is no longer a mapped photo of it. The shop drops the request (a content write brings the
		// current one); a real 404 of the supplier stays no_image below.
		if (
			null === $source
			|| ! in_array( Images::host( $url ), $source->private_image_hosts(), true )
			|| ! in_array( $url, Images::of( (int) $connection['id'], $sku ), true )
		) {
			throw new Http_Error( 404, 'photo_stale', 'Ova adresa slike više nije u aktualnom katalogu dobavljača.' );
		}

		if ( Connections::CONNECTED !== $connection['status'] ) {
			throw new Http_Error( 409, 'not_connected', 'Veza s dobavljačem nije aktivna. Poveži ga ponovo.' );
		}

		try {
			$source->fetch_image( Connections::credentials( $connection ), $url, $file );
		} catch ( Supplier_Error $error ) {
			if ( 'no_image' === $error->reason ) {
				throw new Http_Error( 404, 'no_image', $error->getMessage() );
			}

			throw new Http_Error( $error->retry ? 503 : 502, $error->reason, $error->getMessage() );
		} catch ( Retry_Later $later ) {
			throw new Http_Error( 503, 'supplier_busy', $later->getMessage() );
		}

		if ( '' === Images::type( $file ) ) {
			throw new Http_Error( 502, 'not_image', 'Dobavljač je na adresi slike vratio drugu vrstu datoteke.' );
		}
	}

	/**
	 * The shop's connection to this supplier, or the hub's refusal.
	 *
	 * @param bool $refresh The license must be active: calls that change or read the catalog choice.
	 * @param bool $working Only while the connection prepares its data (Slots::prepares()): a pause the
	 *                      plan has room for keeps the catalog, its choice and settings usable.
	 * @return array<string, mixed>
	 * @throws Http_Error Without a license, an active license, the connection, or paused beyond the plan.
	 */
	/** Distinct values the stock preview lists per field. */
	public const PREVIEW_VALUES = 300;

	/**
	 * What stock rules not saved yet would give (2.1.7), read only, with the same engine as the sync
	 * (Stock_Rules::state() over the stored rows): the values of each field the rules read and what they
	 * lead to, totals, the expected changes of products in the shop, quantity against status and unknown
	 * values. Nothing is saved or asked. Stops after $seconds: the answer then says how far it got.
	 *
	 * @param array<string, mixed> $fields     The mapping as in the form.
	 * @param mixed                $rules      The rules as in the form.
	 * @param list<string>         $categories The choice in the form; empty: the whole catalog.
	 * @return array<string, mixed>
	 * @throws Http_Error Rules that would not be saved (the same check as saving).
	 */
	public static function stock_preview( string $supplier, array $fields, $rules, array $categories, float $seconds = 15.0 ): array {
		global $wpdb;

		$connection  = self::connection( $supplier, false );
		$id          = (int) $connection['id'];
		$source      = Registry::catalog( $supplier );
		$credentials = Connections::credentials( $connection );
		$prepared    = $source instanceof Custom_Catalog ? Custom_Catalog::fields_of( $credentials ) : ( null === $source ? array() : $source->fields() );
		$aliases     = null === $source ? array() : Fields::aliases( $prepared, $source->origins(), $source->sources( $credentials ) );
		$keys        = self::rule_keys( Fields::mappable( $id, $prepared ), $aliases );
		$fields      = self::unalias( $fields, $aliases );
		$settings    = array( 'fields' => $fields );
		$quantity    = Stock_Rules::field_of( $settings, 'stock_quantity' );

		if ( Stock_Rules::maps( $settings, 'stock_status' ) ) {
			try {
				$settings['stock_rules'] = Stock_Rules::clean( $rules, $keys );
			} catch ( \InvalidArgumentException $error ) {
				throw new Http_Error( 422, 'stock_rules', $error->getMessage() );
			}
		}

		if ( '' !== $quantity ) {
			$settings['stock_quantity'] = $keys[ $quantity ] ?? array( $quantity );
		}

		// The preview reads what a save would read (2.1.8): a catalog field from the catalog only.
		$settings['stock_catalog'] = self::stock_catalog( $id, $settings );
		$config                    = Stock_Rules::from( $settings );
		$out    = array(
			'complete'       => true,
			'scanned'        => 0,
			'total'          => 0,
			'totals'         => array_fill_keys( array( 'instock', 'outofstock', 'onbackorder', 'keep' ), 0 ),
			'invalid'        => 0,
			'values'         => array(),
			'changes'        => array(
				'linked'      => 0,
				'change'      => 0,
				'transitions' => array(),
				'quantity'    => 0,
			),
			'contradictions' => array(
				'count'    => 0,
				'examples' => array(),
			),
		);

		if ( null === $config ) {
			return $out;
		}

		// The fields a rule or the quantity reads, each with the keys its value is in.
		$watch = array();

		foreach ( $config['groups'] as $group ) {
			foreach ( $group['when'] as $condition ) {
				$watch[ (string) $condition['field'] ] = $condition['keys'];
			}
		}

		if ( '' !== $quantity ) {
			$watch[ $quantity ] = $config['quantity'];
		}

		$values = array_fill_keys( array_keys( $watch ), array() );
		$more   = array_fill_keys( array_keys( $watch ), false );
		$names  = array( Stock_Rules::IN => 'instock', Stock_Rules::OUT => 'outofstock', Stock_Rules::BACKORDER => 'onbackorder' );
		$shop   = \ConnectByCode\Settings\Settings::get();
		$asked  = ! empty( $shop['import_on_request'] );
		$chosen = array() === $categories ? array() : self::categories( $id, $categories );
		$scope  = array() === $chosen ? '' : ' AND category_id IN (' . implode( ', ', array_fill( 0, count( $chosen ), '?' ) ) . ')';
		$links  = \ConnectByCode\Import\Schema::products();
		$until  = microtime( true ) + $seconds;
		$after  = '';

		$out['total'] = (int) Db::value( 'SELECT COUNT(*) FROM {catalog_products} WHERE connection_id = ? AND active = 1' . $scope, array_merge( array( $id ), $chosen ) );

		do {
			$rows = Db::rows(
				'SELECT sku, stock, availability, offer_fields, content FROM {catalog_products} WHERE connection_id = ? AND active = 1' . $scope . ' AND sku > ? ORDER BY sku LIMIT 500',
				array_merge( array( $id ), $chosen, array( $after ) )
			);

			if ( array() === $rows ) {
				break;
			}

			$after  = (string) end( $rows )['sku'];
			$states = array();

			foreach ( $rows as $row ) {
				++$out['scanned'];

				$offer   = json_decode( (string) ( $row['offer_fields'] ?? '' ), true );
				$offer   = is_array( $offer ) ? $offer : null;
				$content = json_decode( (string) $row['content'], true );
				$content = is_array( $content ) ? $content : array();
				$state   = Stock_Rules::state( $config, $row, $offer, $content );
				$name    = $names[ $state ] ?? 'keep';

				++$out['totals'][ $name ];
				$states[ (string) $row['sku'] ] = array( $state, '' === $quantity ? null : Stock_Rules::pieces( $config, $row, $offer, $content ) );

				foreach ( $watch as $field => $held ) {
					$value = Stock_Rules::value( array( 'keys' => $held ), $row, $offer, $content, $config['catalog'] ?? array() );
					$value = is_array( $value ) ? ( 1 === count( $value ) ? reset( $value ) : wp_json_encode( $value ) ) : $value;
					$text  = is_scalar( $value ) ? trim( (string) $value ) : '';

					if ( ! isset( $values[ $field ][ $text ] ) ) {
						if ( count( $values[ $field ] ) >= self::PREVIEW_VALUES ) {
							$more[ $field ] = true;
							continue;
						}

						$values[ $field ][ $text ] = array( 0, array() );
					}

					++$values[ $field ][ $text ][0];
					$values[ $field ][ $text ][1][ $name ] = true;
				}

				if ( '' !== $quantity && null === $states[ (string) $row['sku'] ][1] ) {
					$raw = Stock_Rules::value( array( 'keys' => $config['quantity'] ), $row, $offer, $content, $config['catalog'] ?? array() );

					if ( is_scalar( $raw ) && '' !== trim( (string) $raw ) ) {
						++$out['invalid'];
					}
				}

				// Quantity and status that say different things: the pieces decide (Stock_Rules::state()).
				if ( '' !== $quantity && $config['status'] && null !== $states[ (string) $row['sku'] ][1] ) {
					$pieces = $states[ (string) $row['sku'] ][1];
					$status = Stock_Rules::status( $config, $row, $offer, $content );

					if ( ( $pieces > 0 && in_array( $status, array( Stock_Rules::OUT, Stock_Rules::BACKORDER ), true ) ) || ( $pieces <= 0 && Stock_Rules::IN === $status ) ) {
						++$out['contradictions']['count'];

						if ( count( $out['contradictions']['examples'] ) < 5 ) {
							$out['contradictions']['examples'][] = array( (string) $row['sku'], $pieces, $names[ $status ] );
						}
					}
				}
			}

			self::preview_changes( $out['changes'], $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id FROM {$links} WHERE supplier = %s AND product_id > 0 AND sku IN (" . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', array_merge( array( $supplier ), array_map( 'strval', array_keys( $states ) ) ) ), ARRAY_A ), $states, '' !== $quantity, $asked ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name from Schema, one placeholder per SKU.
		} while ( microtime( true ) < $until );

		$out['complete'] = $out['scanned'] >= $out['total'];

		foreach ( $values as $field => $list ) {
			uasort( $list, static fn ( array $a, array $b ): int => $b[0] <=> $a[0] );

			$out['values'][ $field ] = array(
				'list'    => array_map(
					static fn ( string $value, array $seen ): array => array( $value, $seen[0], 1 === count( $seen[1] ) ? (string) array_key_first( $seen[1] ) : 'mixed' ),
					array_map( 'strval', array_keys( $list ) ),
					array_values( $list )
				),
				'limited' => $more[ $field ],
			);
		}

		ksort( $out['changes']['transitions'] );
		$out['changes']['transitions'] = array_map(
			static fn ( string $move, int $count ): array => array_merge( explode( '>', $move ), array( $count ) ),
			array_keys( $out['changes']['transitions'] ),
			array_values( $out['changes']['transitions'] )
		);

		return $out;
	}

	/**
	 * Expected stock status changes of linked products: as Product_Writer::stock() would write the result.
	 * A status alone leaves a product that manages its pieces alone; a locked product stays as it is.
	 *
	 * @param array<string, mixed>                          $changes
	 * @param list<array{sku: string, product_id: string}>  $links
	 * @param array<string, array{0: ?int, 1: ?int}>        $states SKU => [result, pieces].
	 */
	private static function preview_changes( array &$changes, array $links, array $states, bool $pieces, bool $asked ): void {
		if ( array() === $links ) {
			return;
		}

		global $wpdb;

		$ids  = array_map( static fn ( array $link ): int => (int) $link['product_id'], $links );
		$meta = array();

		foreach ( $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock_status', '_manage_stock', '_cbc_locked') AND post_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
			$meta[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}

		foreach ( $links as $link ) {
			[ $state, $count ] = $states[ (string) $link['sku'] ] ?? array( null, null );
			$own                = $meta[ (int) $link['product_id'] ] ?? array();
			$now                = $own['_stock_status'] ?? 'instock';

			++$changes['linked'];

			if ( null === $state || 'yes' === ( $own['_cbc_locked'] ?? '' ) ) {
				continue;
			}

			if ( ! $pieces && 'yes' === ( $own['_manage_stock'] ?? '' ) ) {
				++$changes['quantity'];
				continue;
			}

			if ( Stock_Rules::IN === $state ) {
				$next = 'instock';
			} elseif ( Stock_Rules::BACKORDER === $state && $asked ) {
				$next = 'onbackorder';
			} else {
				$next = 'outofstock';
			}

			if ( $next !== $now ) {
				++$changes['change'];
				$move = $now . '>' . $next;

				$changes['transitions'][ $move ] = ( $changes['transitions'][ $move ] ?? 0 ) + 1;
			}
		}
	}

	/**
	 * What taking the shop's SKU from $key would do to the products this supplier has in the shop (2.1.7):
	 * read only, from the local catalog and the shop's SKU index; nothing is asked or written. Collisions are
	 * SKUs another product holds or two products would get; such a product keeps its SKU.
	 *
	 * @return array{linked: int, change: int, same: int, empty: int, missing: int, collide: int, examples: list<array{0: string, 1: string}>, complete: bool}
	 */
	public static function sku_review( string $supplier, string $key, float $seconds = 15.0 ): array {
		global $wpdb;

		$connection = self::connection( $supplier, false );
		$id         = (int) $connection['id'];
		$source     = Registry::catalog( $supplier );
		$custom     = $source instanceof Custom_Catalog;
		$saved      = self::settings( $connection ) ?? array();
		$out        = array(
			'linked'   => 0,
			'change'   => 0,
			'same'     => 0,
			'empty'    => 0,
			'missing'  => 0,
			'collide'  => 0,
			'examples' => array(),
			'complete' => true,
		);

		if ( null === $source || '' === $key ) {
			return $out;
		}

		$credentials = Connections::credentials( $connection );
		$prepared    = $custom ? Custom_Catalog::fields_of( $credentials ) : $source->fields();
		$key         = (string) array_key_first( self::unalias( array( $key => 'sku' ), Fields::aliases( $prepared, $source->origins(), $source->sources( $credentials ) ) ) );
		$settings    = array( 'fields' => array( $key => 'sku' ) );

		if ( $custom ) {
			$identity = Custom_Catalog::identity( $saved );

			if ( '' === $identity ) {
				return $out;
			}

			$settings['identity'] = $identity;
		}

		$links  = \ConnectByCode\Import\Schema::products();
		$lookup = $wpdb->prefix . 'wc_product_meta_lookup';
		$until  = microtime( true ) + $seconds;
		$after  = '';
		$seen   = array();

		do {
			$page = $wpdb->get_results( $wpdb->prepare( "SELECT sku, product_id FROM {$links} WHERE supplier = %s AND product_id > 0 AND sku > %s ORDER BY sku LIMIT 500", $supplier, $after ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from Schema.

			if ( array() === $page ) {
				break;
			}

			$after = (string) end( $page )['sku'];
			$skus  = array_column( $page, 'sku' );
			$rows  = array();

			foreach ( Db::rows( 'SELECT sku, name, brand, ean, price, retail_price, content FROM {catalog_products} WHERE connection_id = ? AND sku IN (' . implode( ', ', array_fill( 0, count( $skus ), '?' ) ) . ')', array_merge( array( $id ), $skus ) ) as $row ) {
				$rows[ (string) $row['sku'] ] = $row;
			}

			$ids     = array_map( 'intval', array_column( $page, 'product_id' ) );
			$current = array();

			foreach ( $wpdb->get_results( "SELECT product_id, sku FROM {$lookup} WHERE product_id IN (" . implode( ',', $ids ) . ')', ARRAY_A ) as $found ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers.
				$current[ (int) $found['product_id'] ] = (string) $found['sku'];
			}

			$moves = array();

			foreach ( $page as $link ) {
				++$out['linked'];
				$row = $rows[ (string) $link['sku'] ] ?? null;

				if ( null === $row ) {
					++$out['missing'];
					continue;
				}

				$content = json_decode( (string) $row['content'], true );
				$new     = Feed::woo_sku( $row, is_array( $content ) ? $content : array(), $settings, $custom );
				$product = (int) $link['product_id'];
				$old     = $current[ $product ] ?? '';

				if ( '' === $new ) {
					++$out['empty'];
				} elseif ( $new === $old ) {
					++$out['same'];
				} else {
					$moves[ $new ][] = array( $product, $old );
				}
			}

			$held = array();

			if ( array() !== $moves ) {
				$names = array_map( 'strval', array_keys( $moves ) );

				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT product_id, sku FROM {$lookup} WHERE sku IN (" . implode( ', ', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ), ARRAY_A ) as $found ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
					$held[ (string) $found['sku'] ][] = (int) $found['product_id'];
				}
			}

			foreach ( $moves as $new => $products ) {
				$new = (string) $new;

				foreach ( $products as $index => [ $product, $old ] ) {
					$other = array_diff( $held[ $new ] ?? array(), array( $product ) );

					if ( array() !== $other || $index > 0 || isset( $seen[ $new ] ) ) {
						++$out['collide'];
					} else {
						++$out['change'];

						if ( count( $out['examples'] ) < 5 ) {
							$out['examples'][] = array( $old, $new );
						}
					}

					$seen[ $new ] = true;
				}
			}

			if ( microtime( true ) > $until ) {
				$out['complete'] = count( $page ) < 500;
				break;
			}
		} while ( 500 === count( $page ) );

		return $out;
	}

	public static function connection( string $supplier, bool $refresh, bool $working = false ): array {
		if ( ! License::has_license() ) {
			throw new Http_Error( 401, 'token' );
		}

		if ( $refresh && ! License::is_active() ) {
			throw new Http_Error( 403, 'license', 'Licenca je istekla. Obnovi je pa nastavi.' );
		}

		$connection = Connections::find( $supplier );

		if ( null === $connection ) {
			throw new Http_Error( 404, 'connection', 'Ovaj dobavljač još nije povezan.' );
		}

		if ( $working && ! Slots::prepares( $connection ) ) {
			throw new Http_Error( 403, 'paused', 'Dobavljač je pauziran. Nastavi ga u postavkama dobavljača.' );
		}

		return $connection;
	}

	/**
	 * The saved choice, or the hub's refusal before the shop saved one.
	 *
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>
	 */
	private static function configured( array $connection, bool $read = true ): array {
		$settings = self::settings( $connection );

		if ( null === $settings || null === $connection['configured_at'] ) {
			throw new Http_Error( 409, 'not_configured', 'Postavke uvoza za ovog dobavljača još nisu spremljene.' );
		}

		// The first mapping still renames the rows: the shop waits instead of reading half-named products.
		if ( $read && null !== ( $connection['identity_at'] ?? null ) ) {
			throw new Http_Error( 503, 'preparing', 'Pripremam šifre proizvoda. Uvoz se nastavlja automatski.' );
		}

		// New stock rules are applied to the whole catalog first (Jobs\Stock_Recompute): never half old, half new.
		if ( $read && null !== ( $connection['stock_at'] ?? null ) ) {
			throw new Http_Error( 503, 'preparing', 'Primjenjujem pravila zalihe na katalog. Uvoz se nastavlja automatski.' );
		}

		// A connection configured before its local catalog was ever read (moved from the old hub): an empty
		// catalog would answer that every linked product is gone. The shop waits for the first whole read.
		if ( $read && null === Db::value( 'SELECT refreshed_at FROM {catalogs} WHERE connection_id = ?', array( (int) $connection['id'] ) ) ) {
			throw new Http_Error( 503, 'preparing', 'Katalog dobavljača još nije pročitan. Uvoz se nastavlja automatski.' );
		}

		return $settings;
	}

	private function after(): string {
		return is_string( $this->query['after'] ?? null ) ? mb_substr( $this->query['after'], 0, 64 ) : '';
	}

	private function limit(): int {
		return is_numeric( $this->query['limit'] ?? null ) ? (int) $this->query['limit'] : 100;
	}

	/**
	 * Category ids from ?only=, limited to $allowed. Null when the query is absent.
	 *
	 * @param list<string> $allowed
	 * @return list<string>|null
	 */
	private function only( array $allowed ): ?array {
		if ( ! isset( $this->query['only'] ) || ! is_string( $this->query['only'] ) ) {
			return null;
		}

		$allowed = array_fill_keys( $allowed, true );
		$ids     = array();

		foreach ( explode( ',', $this->query['only'] ) as $id ) {
			$id = trim( $id );

			if ( '' !== $id && isset( $allowed[ $id ] ) ) {
				$ids[ $id ] = true;
			}
		}

		return array_map( 'strval', array_keys( $ids ) );
	}

	/**
	 * Known category ids from the request, in their original form.
	 *
	 * @param mixed $input
	 * @return list<string>
	 */
	private static function categories( int $connection, $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$known = Store::category_ids( $connection );

		return array_values(
			array_unique(
				array_filter(
					array_map( static fn ( $id ): string => is_scalar( $id ) ? (string) $id : '', $input ),
					static fn ( string $id ): bool => '' !== $id && isset( $known[ $id ] )
				)
			)
		);
	}

	/**
	 * One saved destination, or a list of them. A plain string stays a one-item list.
	 *
	 * @param mixed $target
	 * @return list<string>
	 */
	private static function target_list( $target ): array {
		if ( is_string( $target ) ) {
			return '' === $target ? array() : array( $target );
		}

		if ( ! is_array( $target ) ) {
			return array();
		}

		$list = array();

		foreach ( $target as $item ) {
			if ( is_string( $item ) && '' !== $item ) {
				$list[] = $item;
			}
		}

		return $list;
	}

	/**
	 * @param array<string, mixed> $connection
	 * @return array<string, mixed>|null
	 */
	/**
	 * A mapping with each source field that a prepared key shows put under that key; the key's own
	 * entry wins.
	 *
	 * @param array<string, mixed>  $fields
	 * @param array<string, string> $aliases
	 * @return array<string, mixed>
	 */
	private static function unalias( array $fields, array $aliases ): array {
		$out = array();

		foreach ( $fields as $key => $target ) {
			$key = (string) $key;

			if ( isset( $aliases[ $key ] ) ) {
				if ( ! array_key_exists( $aliases[ $key ], $fields ) && ! isset( $out[ $aliases[ $key ] ] ) ) {
					$out[ $aliases[ $key ] ] = $target;
				}

				continue;
			}

			$out[ $key ] = $target;
		}

		return $out;
	}

	/**
	 * [source, path] of the two columns that join an own supplier's catalog and price list.
	 *
	 * @param array<string, string> $credentials
	 * @return list<array{0: string, 1: string}>
	 */
	private static function custom_links( int $id, array $credentials ): array {
		$links = array();

		foreach ( Custom_Sources::extra( $credentials ) as $extra ) {
			$pair = Custom_Sources::join( $credentials, $extra );

			if ( '' === $pair['catalog'] || '' === $pair['offers'] ) {
				continue;
			}

			foreach ( array( Custom_Sources::MAIN => $pair['catalog'], $extra['id'] => $pair['offers'] ) as $source => $key ) {
				$path = $key;

				foreach ( Db::lists( 'SELECT field_key, path FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $id, $source ) ) as [ $field, $at ] ) {
					if ( $field === $key || ( ! str_contains( (string) $at, '/' ) && Custom_File::key( (string) $at ) === $key ) ) {
						$path = (string) $at;
						break;
					}
				}

				$link = array( (string) $source, $path );

				if ( ! in_array( $link, $links, true ) ) {
					$links[] = $link;
				}
			}
		}

		return $links;
	}

	private static function settings( array $connection ): ?array {
		$settings = is_string( $connection['settings'] ?? null ) ? json_decode( $connection['settings'], true ) : null;

		return is_array( $settings ) ? $settings : null;
	}

	/**
	 * @param mixed $input
	 * @return array{create_new: bool, skip_no_stock: bool, import_on_request: bool}|null
	 */
	private static function intake_flags( $input ): ?array {
		if ( ! is_array( $input ) || ! array_key_exists( 'create_new', $input ) ) {
			return null;
		}

		return array(
			'create_new'        => ! empty( $input['create_new'] ),
			'skip_no_stock'     => ! empty( $input['skip_no_stock'] ),
			'import_on_request' => ! empty( $input['import_on_request'] ),
		);
	}

	/**
	 * @param mixed $input
	 * @return list<string>
	 */
	private static function sku_list( $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$skus = array();

		foreach ( array_slice( $input, 0, 500 ) as $sku ) {
			if ( ! is_string( $sku ) ) {
				continue;
			}

			$sku = trim( $sku );

			if ( '' === $sku || mb_strlen( $sku ) > 64 ) {
				continue;
			}

			$skus[ $sku ] = true;
		}

		return array_map( 'strval', array_keys( $skus ) );
	}

	/**
	 * The settings as the hub stored them.
	 *
	 * @param array<string, mixed> $settings
	 */
	private static function json( array $settings ): string {
		return (string) json_encode( $settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
	/**
	 * The mapped table key shows a short list of pairs. The shop still receives the full table.
	 *
	 * @param array<string, mixed>                                              $connection
	 * @param list<array{key: string, label: string, target: string, sample: string}> $fields
	 * @param array<string, mixed>|null                                         $sample
	 * @return list<array{key: string, label: string, target: string, sample: string}>
	 */
	private static function with_spec_sample( array $connection, array $fields, ?array $sample ): array {
		$settings = self::settings( $connection );
		$map      = is_array( $settings ) && is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array();
		$preview  = Fields::spec_preview( is_array( $sample ) ? ( $sample['specs'] ?? null ) : null );

		if ( '' === $preview ) {
			return $fields;
		}

		foreach ( $fields as $index => $field ) {
			if ( in_array( 'specifications', self::target_list( $map[ $field['key'] ] ?? '' ), true ) ) {
				$fields[ $index ]['sample'] = $preview;
			}
		}

		return $fields;
	}

	/**
	 * @return array{source: string, nests: array<string, list<array{key: string, sample: string}>>}
	 */
	private static function catalog_outline( int $connection ): array {
		$path = Files::path( $connection, Custom_File::CATALOG );

		if ( ! is_file( $path ) ) {
			return array(
				'source' => '',
				'nests'  => array(),
			);
		}

		$outline = Custom_File::outline( $path );
		$stored  = Connections::by_id( $connection );

		foreach ( Custom_Sources::extra( null === $stored ? array() : Connections::credentials( $stored ) ) as $extra ) {
			$file = Files::path( $connection, Custom_Sources::file( $extra['id'] ) );

			if ( is_file( $file ) ) {
				$outline['source'] = Custom_File::join_source( $outline['source'], Custom_File::outline( $file )['source'] );
			}
		}

		return $outline;
	}

	/**
	 * @param list<array{key: string, label: string, target: string, sample: string}> $fields
	 * @param array<string, list<array{key: string, sample: string}>>                 $nests
	 * @return list<array<string, mixed>>
	 */
	private static function with_nests( array $fields, array $nests ): array {
		foreach ( $fields as $index => $field ) {
			$key = (string) ( $field['key'] ?? '' );

			if ( '' === $key || ! isset( $nests[ $key ] ) || ! is_array( $nests[ $key ] ) ) {
				continue;
			}

			$rows = array();

			foreach ( $nests[ $key ] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$name = Custom_File::key( (string) ( $row['key'] ?? '' ) );

				if ( '' === $name ) {
					continue;
				}

				$rows[] = array(
					'key'    => $name,
					'sample' => (string) ( $row['sample'] ?? '' ),
				);
			}

			if ( array() === $rows ) {
				continue;
			}

			$fields[ $index ]['inside'] = $rows;
			$fields[ $index ]['sample'] = self::nest_sample( $rows );
		}

		return $fields;
	}

	/**
	 * @param list<array{key: string, sample: string}> $rows
	 */
	private static function nest_sample( array $rows ): string {
		$lines = array();

		foreach ( array_slice( $rows, 0, 3 ) as $row ) {
			$sample  = trim( (string) $row['sample'] );
			$lines[] = $row['key'] . ': ' . ( '' === $sample ? '—' : $sample );
		}

		$rest = count( $rows ) - count( $lines );

		if ( $rest > 0 ) {
			$lines[] = sprintf( '(%d ostalih)', $rest );
		}

		return implode( "\n", $lines );
	}

}
