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
use ConnectByCode\Hub\Catalog\Store;
use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Http_Error;
use ConnectByCode\Hub\Jobs\Catalog_Fields;
use ConnectByCode\Hub\Queue;
use ConnectByCode\Hub\Schedule;
use ConnectByCode\Hub\Slots;
use ConnectByCode\Hub\Suppliers\Custom_Catalog;
use ConnectByCode\Hub\Suppliers\Custom_File;
use ConnectByCode\Hub\Suppliers\Registry;
use ConnectByCode\Hub\Suppliers\Specs_By_Choice;
use ConnectByCode\Hub\Suppliers\Supplier_Error;
use ConnectByCode\License\License;

defined( 'ABSPATH' ) || exit;

class Catalog {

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
				array_keys( is_array( $saved['fields'] ?? null ) ? $saved['fields'] : array() )
			);
			$fields = $table['fields'];

			if ( $custom ) {
				$data['needs']  = Custom_Catalog::needs( Connections::credentials( $connection ) );
				$fields         = self::with_spec_sample( $connection, $fields, $sample );
				$outline        = self::catalog_outline( $id );
				$fields         = self::with_nests( $fields, $outline['nests'] );
				$data['source'] = $outline['source'];

				// Suggestions only until the merchant saves a mapping; a saved one is never changed.
				if ( array() === (array) ( $saved['fields'] ?? array() ) ) {
					$fields = Field_Names::suggest( $fields, Custom_Catalog::role_map( $credentials ) );
				}
			}

			$data += array(
				'categories'  => Store::tree( $id ),
				'brands'      => Store::brands( $id ),
				'fields'      => $fields,
				'sources'     => $table['sources'],
				'settings'    => array() === $saved ? null : $saved,
				// Fields of item details still being learned (or not known yet): the wizard says so and asks again.
				'item_fields' => Catalog_Fields::state( $id, $source ),
			);
		}

		return $data;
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
		$split      = Store::brand_categories( $id, $categories );

		return array(
			'ok'     => true,
			'brands' => array_map(
				static fn ( array $brand ): array => array_merge( $brand, array( $split[ $brand[0] ] ?? array() ) ),
				Store::brands( $id, $categories )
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

		if ( $source instanceof Custom_Catalog ) {
			$chosen = array();

			foreach ( $fields as $target ) {
				foreach ( self::target_list( $target ) as $item ) {
					$chosen[] = $item;
				}
			}

			$needs = Custom_Catalog::needs( Connections::credentials( $connection ) );

			if ( ! in_array( 'sku', $chosen, true ) || ! in_array( 'name', $chosen, true ) || ! in_array( 'regular_price', $chosen, true ) ) {
				throw new Http_Error( 422, 'fields', 'SKU, naziv i cijena moraju biti mapirani.' );
			}

			if ( '' !== $needs['stock'] && ! in_array( 'stock', self::target_list( $fields[ $needs['stock'] ] ?? '' ), true ) ) {
				throw new Http_Error( 422, 'fields', 'Zaliha iz koraka povezivanja mora ići na Zalihu.' );
			}
		} elseif ( array() === self::target_list( $fields['name'] ?? '' ) || array() === self::target_list( $fields['price'] ?? '' ) ) {
			throw new Http_Error( 422, 'fields', 'Naziv i cijena moraju se preuzimati.' );
		}

		$previous = self::settings( $connection );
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

		// The first mapping of an own supplier renames its rows in the background (Jobs\Custom_Identity);
		// the shop's reads wait for it.
		Db::run(
			'UPDATE {connections} SET settings = ?, configured_at = UTC_TIMESTAMP()' . ( $identity ? ', identity_at = UTC_TIMESTAMP()' : '' ) . ' WHERE id = ?',
			array( self::json( $settings ), $id )
		);

		if ( $identity ) {
			Queue::push( 'custom_identity', array( 'connection' => $id ) );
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

		if (
			null === $source
			|| ! in_array( Images::host( $url ), $source->private_image_hosts(), true )
			|| ! in_array( $url, Images::of( (int) $connection['id'], $sku ), true )
		) {
			throw new Http_Error( 404, 'no_image', 'Ove slike nema u katalogu dobavljača.' );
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
		$probe = json_decode( (string) ( $credentials['probe'] ?? '' ), true );
		$pair  = Custom_File::stored_join( is_array( $probe ) ? ( $probe['join'] ?? '' ) : '' );

		if ( '' === $pair['catalog'] || '' === $pair['offers'] || ! Custom_File::has_offers( $credentials ) ) {
			return array();
		}

		$links = array();

		foreach ( array( 'katalog' => $pair['catalog'], 'cjenik' => $pair['offers'] ) as $source => $key ) {
			$path = $key;

			foreach ( Db::lists( 'SELECT field_key, path FROM {catalog_fields} WHERE connection_id = ? AND source = ?', array( $id, $source ) ) as [ $field, $at ] ) {
				if ( $field === $key || ( ! str_contains( (string) $at, '/' ) && Custom_File::key( (string) $at ) === $key ) ) {
					$path = (string) $at;
					break;
				}
			}

			$links[] = array( $source, $path );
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
		$offers  = Files::path( $connection, Custom_File::OFFERS );

		if ( is_file( $offers ) ) {
			$extra = Custom_File::outline( $offers );

			$outline['source'] = Custom_File::join_source( $outline['source'], $extra['source'] );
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
