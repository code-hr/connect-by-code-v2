<?php
/**
 * A supplier profile: data, not code. Sources (each with a role, transport, format, record path and
 * field mapping) plus the profile's variables. Variable values are resolved here and registered
 * with Log so they never show up in messages.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Profile;

use ConnectByCode\Import\Stock;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Profile {

	public const ROLES      = array( 'catalog', 'price_stock' );
	public const TRANSPORTS = array( 'http', 'ftp', 'sftp', 'cert', 'file' );

	/** URL schemes of each transport, checked once the variables are known. */
	public const SCHEMES = array(
		'http' => array( 'http', 'https' ),
		'ftp'  => array( 'ftp', 'ftps' ),
		'sftp' => array( 'sftp' ),
		'cert' => array( 'https' ),
	);
	public const FORMATS    = array( '', 'xml', 'csv', 'json' );
	public const DECIMALS   = array( 'auto', 'comma', 'dot' );


	public string $id;
	public string $name;

	/** @var array<string, array{secret: bool, label: string, type: string}> type: '' or certificate (the value is a stored file's name). */
	public array $vars;

	/** @var array<int, array> Sources, catalog first. */
	public array $sources;

	/** @var string[] Sources a row must have come from before step 3 may create a product. */
	public array $require_sources;

	/** Template margin as a share (0.2 = 20 %), only a fallback: Rules holds the shop's own. Null: none. */
	public ?float $default_margin;

	/** What matches this supplier's rows to other suppliers' products: ean (default) or sku. */
	public string $match_key;

	/** ISO code of the supplier's prices; '' means the shop's currency. Apply refuses another one. */
	public string $currency;

	/** @var array<string, string> Variable values. */
	private array $values;

	private function __construct() {}

	/**
	 * @param array $data   Profile JSON, decoded.
	 * @param array $values Variable values by name.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 */
	public static function from_array( array $data, array $values = array() ): self {
		$profile       = new self();
		$profile->id   = sanitize_key( (string) ( $data['id'] ?? '' ) );
		$profile->name = sanitize_text_field( (string) ( $data['name'] ?? $profile->id ) );

		if ( '' === $profile->id || strlen( $profile->id ) > 64 ) {
			self::fail( __( 'Profil mora imati id (do 64 znaka: mala slova, brojke, - i _).', 'connect-by-code' ) );
		}

		$profile->vars = array();

		foreach ( (array) ( $data['vars'] ?? array() ) as $name => $var ) {
			$name = sanitize_key( (string) $name );
			$var  = is_array( $var ) ? $var : array();

			$profile->vars[ $name ] = array(
				'secret'   => ! empty( $var['secret'] ),
				'label'    => sanitize_text_field( (string) ( $var['label'] ?? $name ) ),
				// What exactly to enter (the address's file and parameters), under the field.
				'hint'     => sanitize_text_field( (string) ( $var['hint'] ?? '' ) ),
				'type'     => 'certificate' === ( $var['type'] ?? '' ) ? 'certificate' : '',
				// The same for every shop (e.g. a supplier's service address): an empty value means this.
				'default'  => sanitize_text_field( (string) ( $var['default'] ?? '' ) ),
				// May stay empty (e.g. the password of an unencrypted key).
				'optional' => ! empty( $var['optional'] ),
			);
		}

		$profile->values = array();

		foreach ( $profile->vars as $name => $var ) {
			$value = (string) ( $values[ $name ] ?? '' );
			$value = '' === $value ? $var['default'] : $value;

			$profile->values[ $name ] = $value;

			if ( $var['secret'] ) {
				Log::secret( $value );
			}
		}

		$sources = array();

		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$sources[] = self::source( is_array( $source ) ? $source : array(), $profile );
		}

		if ( ! $sources ) {
			self::fail( __( 'Profil nema nijedan izvor.', 'connect-by-code' ) );
		}

		if ( count( array_unique( array_column( $sources, 'id' ) ) ) !== count( $sources ) ) {
			self::fail( __( 'Izvori u profilu moraju imati različite id-eve.', 'connect-by-code' ) );
		}

		// Catalog sources run first: they decide the run and create rows that price sources update.
		usort( $sources, static fn( $a, $b ) => array_search( $a['role'], self::ROLES, true ) <=> array_search( $b['role'], self::ROLES, true ) );

		$margin = $data['default_margin'] ?? null;

		if ( null !== $margin && ( ! is_numeric( $margin ) || (float) $margin < 0 || (float) $margin >= 10 ) ) {
			self::fail( __( 'default_margin mora biti udio između 0 i 10 (npr. 0.2 za 20 %).', 'connect-by-code' ) );
		}

		$profile->default_margin = null === $margin ? null : (float) $margin;
		$profile->match_key      = (string) ( $data['match_key'] ?? 'ean' );
		$profile->currency       = strtoupper( (string) ( $data['currency'] ?? '' ) );

		if ( ! in_array( $profile->match_key, array( 'ean', 'sku' ), true ) ) {
			self::fail( __( 'match_key mora biti ean ili sku.', 'connect-by-code' ) );
		}

		if ( '' !== $profile->currency && ! preg_match( '/^[A-Z]{3}$/', $profile->currency ) ) {
			self::fail( __( 'currency mora biti troslovna oznaka valute (npr. EUR).', 'connect-by-code' ) );
		}

		$profile->sources         = $sources;
		$profile->require_sources = array_values( array_map( 'sanitize_key', (array) ( $data['require_sources'] ?? array() ) ) );

		$unknown = array_diff( $profile->require_sources, array_column( $sources, 'id' ) );

		if ( $unknown ) {
			/* translators: %s: source ids */
			self::fail( sprintf( __( 'require_sources navodi nepostojeće izvore: %s.', 'connect-by-code' ), implode( ', ', $unknown ) ) );
		}

		return $profile;
	}

	private static function source( array $s, self $profile ): array {
		$id = sanitize_key( (string) ( $s['id'] ?? '' ) );

		/* translators: %s: source id */
		$label = sprintf( __( 'Izvor "%s"', 'connect-by-code' ), $id );

		if ( '' === $id ) {
			self::fail( __( 'Svaki izvor mora imati id.', 'connect-by-code' ) );
		}

		$source = array(
			'id'           => $id,
			// Only shown; the id stays the same when the name or the order changes.
			'name'         => sanitize_text_field( (string) ( $s['name'] ?? '' ) ),
			'role'         => (string) ( $s['role'] ?? 'catalog' ),
			'transport'    => (string) ( $s['transport'] ?? 'http' ),
			'url'          => (string) ( $s['url'] ?? '' ),
			'path'         => (string) ( $s['path'] ?? '' ),
			'auth'         => is_array( $s['auth'] ?? null ) ? $s['auth'] : array(),
			'cert'         => is_array( $s['cert'] ?? null ) ? $s['cert'] : array(),
			'timeout'      => max( 5, min( 600, (int) ( $s['timeout'] ?? 120 ) ) ),
			'min_interval' => max( 0, (int) ( $s['min_interval'] ?? 0 ) ),
			'format'       => (string) ( $s['format'] ?? '' ),
			'record'       => (string) ( $s['record'] ?? '' ),
			'encoding'     => (string) ( $s['encoding'] ?? 'auto' ),
			'delimiter'    => (string) ( $s['delimiter'] ?? '' ),
			'decimal'      => (string) ( $s['decimal'] ?? 'auto' ),
			// No default: until the profile says whether msrp includes VAT, msrp is not stored.
			'msrp_vat'     => isset( $s['msrp_vat_included'] ) ? (bool) $s['msrp_vat_included'] : null,
			'vat_rate'     => $s['vat_rate'] ?? 25,
			// Where a relative URL of the feed starts: literal, or a path of the feed (/items/@baseURLForPictures).
			'url_base'     => (string) ( $s['url_base'] ?? '' ),
			'fields'       => is_array( $s['fields'] ?? null ) ? $s['fields'] : array(),
		);

		foreach ( array( 'role' => self::ROLES, 'transport' => self::TRANSPORTS, 'format' => self::FORMATS, 'decimal' => self::DECIMALS ) as $key => $allowed ) {
			if ( ! in_array( $source[ $key ], $allowed, true ) ) {
				/* translators: 1: source label, 2: setting name, 3: value */
				self::fail( sprintf( __( '%1$s: nepoznata vrijednost %2$s "%3$s".', 'connect-by-code' ), $label, $key, $source[ $key ] ) );
			}
		}

		if ( 'file' !== $source['transport'] && '' === $source['url'] ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s nema URL.', 'connect-by-code' ), $label ) );
		}

		$url    = $profile->expand( $source['url'] );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		if ( isset( self::SCHEMES[ $source['transport'] ] ) && '' !== $url && ! str_contains( $url, '{' ) && ! in_array( $scheme, self::SCHEMES[ $source['transport'] ], true ) ) {
			/* translators: 1: source label, 2: allowed schemes, e.g. ftp:// ili ftps:// */
			self::fail( sprintf( __( '%1$s: adresa mora počinjati s %2$s.', 'connect-by-code' ), $label, implode( ' ili ', array_map( static fn( $x ) => $x . '://', self::SCHEMES[ $source['transport'] ] ) ) ) );
		}

		if ( 'cert' === $source['transport'] && ( empty( $source['cert']['file'] ) || ! isset( $source['cert']['pin'] ) ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s treba certifikat (cert.file) i PIN (cert.pin).', 'connect-by-code' ), $label ) );
		}

		if ( ! isset( $source['fields']['sku'] ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s mora mapirati šifru (sku).', 'connect-by-code' ), $label ) );
		}

		// A target of the shop (Targets) is known by its id alone: one the shop no longer has stays.
		$unknown = array_filter( array_diff( array_keys( $source['fields'] ), self::fields() ), static fn( $f ) => ! Targets::is( (string) $f ) );

		if ( $unknown ) {
			/* translators: 1: source label, 2: field names */
			self::fail( sprintf( __( '%1$s: nepoznata polja %2$s.', 'connect-by-code' ), $label, implode( ', ', $unknown ) ) );
		}

		// Stock rules that are incomplete or give one value two statuses are refused (Stock::check()).
		if ( is_array( $source['fields']['stock'] ?? null ) && isset( $source['fields']['stock']['mode'] ) ) {
			try {
				Stock::check( (array) ( $source['fields']['stock']['rules'] ?? array() ) );
			} catch ( \InvalidArgumentException $e ) {
				self::fail( $label . ': ' . $e->getMessage() );
			}
		}

		preg_match_all( '/\{([a-z0-9_-]+)\}/', $source['url'] . wp_json_encode( $source['auth'] ) . wp_json_encode( $source['cert'] ), $used );

		foreach ( array_unique( $used[1] ) as $name ) {
			if ( ! isset( $profile->vars[ $name ] ) ) {
				/* translators: 1: source label, 2: variable name */
				self::fail( sprintf( __( '%1$s koristi nepoznatu varijablu {%2$s}.', 'connect-by-code' ), $label, $name ) );
			}
		}

		return $source;
	}

	/**
	 * Replaces {var} with the variable's value; URL-encodes values when the template is a URL with
	 * the variable in its query string. A variable that holds a whole URL is inserted as is; one the
	 * template follows with "/" loses its own trailing "/" (a base address typed with or without it).
	 */
	public function expand( string $template, bool $url = false ): string {
		return (string) preg_replace_callback(
			'/\{([a-z0-9_-]+)\}(?=(\/)?)/',
			function ( array $m ) use ( $template, $url ): string {
				$value = $this->values[ $m[1] ] ?? $m[0];
				$value = '/' === ( $m[2] ?? '' ) ? rtrim( $value, '/' ) : $value;

				if ( ! $url || 0 === strpos( $template, $m[0] ) ) {
					return $value;
				}

				return rawurlencode( $value );
			},
			$template
		);
	}

	/**
	 * Whether step 3 may create a product from a staged row: it has a sku and a name, and came from
	 * every source in require_sources (a price list alone never creates products).
	 */
	public function creatable( array $data ): bool {
		if ( '' === (string) ( $data['sku'] ?? '' ) || '' === (string) ( $data['name'] ?? '' ) ) {
			return false;
		}

		return ! array_diff( $this->require_sources, (array) ( $data['_sources'] ?? array() ) );
	}

	/**
	 * The normalized fields a source may map, by stable id (the keys of a source's "fields"), in the
	 * order the suggestion ranks them. One place for what the mapping, the normalizer, staging and
	 * the writers share; each keeps its own rules for what a field means.
	 *
	 *   label     the field's name (a kept rule shows it)
	 *   group     menu group of its choices
	 *   type      how a value is read (Normalizer): id, gtin, text, html, price, quantity,
	 *             availability, levels, tags, shipping, weight, dimension, url, urls, pairs, number,
	 *             email, choice, bool
	 *   part      offer (the bulk price and stock path, its own hash) or content (WC_Product::save)
	 *   gather    values from repeated rows of one sku are collected, not replaced (Staging)
	 *   choices   "Uvozi kao": choice id => [label, more than one key may take it]; none: the field
	 *             is filled with another one (in_stock with stock)
	 *   required  what the mapping misses when no source fills it ('' when not required)
	 *   names     feed names the suggestion matches, best first (Detector)
	 *   kinds     kinds of detected values the suggestion accepts (Detector)
	 *   license   licence capability a target needs: '' every plan, acf, taxonomies (Targets::allowed())
	 *   note      a field no longer offered: a mapping that has it shows it as a rule to correct (Field_Map)
	 *   values, write   the shop's own targets only (Targets::found())
	 *
	 * With $shop also the targets the shop defines (attributes, taxonomies, ACF, meta: Targets),
	 * found once per request and only by those who need them, never on the price and stock path.
	 *
	 * @return array<string, array{label: string, group: string, type: string, part: string, gather: bool, choices: array, required: string, names: string[], kinds: string[], license: string, note: string, values: array, write: array}>
	 */
	public static function targets( bool $shop = false ): array {
		static $cache = array();

		$locale            = determine_locale();
		$cache[ $locale ] ??= self::registry();

		return $shop ? $cache[ $locale ] + Targets::found( array( self::class, 'target' ) ) : $cache[ $locale ];
	}

	/**
	 * One target of the registry with its defaults (see targets()).
	 *
	 * @param array $extra Any other key.
	 */
	public static function target( string $label, string $group, string $type, array $choices, array $names = array(), array $kinds = array(), array $extra = array() ): array {
		return array_merge(
			array(
				'label'    => $label,
				'group'    => $group,
				'type'     => $type,
				'part'     => 'content',
				'gather'   => false,
				'choices'  => $choices,
				'required' => '',
				'names'    => $names,
				'kinds'    => $kinds,
				'license'  => '',
				'note'     => '',
				'values'   => array(),
				'write'    => array(),
			),
			$extra
		);
	}

	/**
	 * The fields the plugin knows itself (targets()). A WooCommerce field is named as the product
	 * screen names it, in WooCommerce's text domain (there is no public API for these labels); a
	 * taxonomy by its registered labels. The cost and the recommended price are the plugin's own
	 * (the supplier's offer, not a WooCommerce price). The category is not a choice of the mapping:
	 * its keys are set with the categories (Field_Map keeps them).
	 */
	private static function registry(): array {
		$tax     = static fn( string $taxonomy, string $label, string $fallback ) => taxonomy_exists( $taxonomy ) ? (string) get_taxonomy( $taxonomy )->labels->{$label} : $fallback;
		$product = __( 'Product', 'woocommerce' );
		$stock   = __( 'Inventory', 'woocommerce' );
		$offer   = __( 'Podaci ponude (Connect by CODE.)', 'connect-by-code' );
		$size    = __( 'Shipping', 'woocommerce' );
		$more    = __( 'Attributes', 'woocommerce' );
		/* translators: %s: WooCommerce's "Images" */
		$photo   = sprintf( __( '%s (uvoz u pripremi)', 'connect-by-code' ), __( 'Images', 'woocommerce' ) );
		$number  = array( 'int', 'decimal' );
		$field   = array( self::class, 'target' );
		$brand   = $tax( 'product_brand', 'singular_name', __( 'Brand', 'woocommerce' ) );
		$tags    = $tax( 'product_tag', 'name', __( 'Tags', 'woocommerce' ) );
		$label   = array(
			'sku'               => __( 'SKU', 'woocommerce' ),
			'ean'               => __( 'GTIN, UPC, EAN, or ISBN', 'woocommerce' ),
			'name'              => __( 'Product name', 'woocommerce' ),
			'description'       => __( 'Product description', 'woocommerce' ),
			'short_description' => __( 'Product short description', 'woocommerce' ),
			'stock'             => __( 'Quantity', 'woocommerce' ),
			'weight'            => __( 'Weight', 'woocommerce' ),
			'length'            => __( 'Length', 'woocommerce' ),
			'width'             => __( 'Width', 'woocommerce' ),
			'height'            => __( 'Height', 'woocommerce' ),
			'shipping_class'    => __( 'Shipping class', 'woocommerce' ),
			'image'             => __( 'Product image', 'woocommerce' ),
			'gallery'           => __( 'Product gallery', 'woocommerce' ),
		);

		return array(
			'sku'           => $field( $label['sku'], $stock, 'id', array( 'sku' => array( $label['sku'], false ) ), array( 'sku', 'izdelekid', 'productcode', 'wic', 'key', 'sifra', 'itemcode', 'productid', 'articleid', 'artikl', 'partno', 'code', 'id' ), array( 'text', 'int', 'ean' ) ),
			'ean'           => $field( $label['ean'], $stock, 'gtin', array( 'ean' => array( $label['ean'], false ) ), array( 'ean', 'bar', 'barcode', 'gtin', 'ean13', 'upc', 'eancode', 'crtnikod' ), array( 'ean' ) ),
			'name'          => $field( $label['name'], $product, 'text', array( 'name' => array( $label['name'], false ) ), array( 'name', 'naziv', 'izdelekime', 'ime', 'title', 'productname', 'nazivproizvoda', 'productdescription', 'description' ), array( 'text' ), array( 'required' => __( 'naziv proizvoda', 'connect-by-code' ) ) ),
			'description'   => $field( $label['description'], $product, 'html', array( 'description' => array( $label['description'], false ) ), array( 'longdescription', 'opis', 'description', 'marketinginfo', 'dugiopis', 'fulldescription', 'body', 'details' ), array( 'text', 'html' ) ),
			'short_description' => $field( $label['short_description'], $product, 'html', array( 'short_description' => array( $label['short_description'], false ) ), array( 'shortdescription', 'kratkiopis', 'shortdesc', 'excerpt', 'summary', 'sazetak', 'intro' ), array( 'text', 'html' ) ),
			'brand'         => $field( $brand, $product, 'text', array( 'brand' => array( $brand, false ) ), array( 'brand', 'blagovnaznamka', 'znamka', 'vendor', 'vendorname', 'trademark', 'manufacturer', 'manufacturername', 'proizvodjac', 'proizvodac', 'marka' ), array( 'text' ) ),
			'category_path' => $field(
				$tax( 'product_cat', 'name', __( 'Categories', 'woocommerce' ) ),
				$product,
				'levels',
				array(),
				array( 'kategorija', 'category', 'categoryname', 'productcategory', 'producttype', 'maincategory', 'group', 'groupname', 'grupa', 'skupina', 'vrsta', 'type' ),
				array( 'text' )
			),
			'tags'          => $field( $tags, $product, 'tags', array( 'tag' => array( $tags, true ) ), array( 'tags', 'tag', 'oznake', 'oznaka', 'keywords', 'kljucnerijeci' ), array( 'text' ), array( 'gather' => true ) ),
			'cost'          => $field( __( 'Nabavna cijena', 'connect-by-code' ), $offer, 'price', array( 'cost' => array( __( 'Nabavna cijena', 'connect-by-code' ), false ) ), array( 'nabavnacena', 'nabavnacijena', 'cost', 'myprice', 'dc', 'nabavna', 'purchaseprice', 'netprice', 'dealerprice', 'vpc', 'sp', 'price', 'cijena', 'cena', 'unitprice', 'baseprice' ), $number, array( 'part' => 'offer', 'required' => __( 'nabavnu cijenu', 'connect-by-code' ) ) ),
			// Stored as before, but not written to the shop: no longer offered.
			'msrp'          => $field( __( 'Preporučena cijena', 'connect-by-code' ), $offer, 'price', array(), array(), $number, array( 'part' => 'offer', 'note' => __( 'ne utječe na prodajnu cijenu u trgovini', 'connect-by-code' ) ) ),
			'stock'         => $field( $label['stock'], $stock, 'quantity', array( 'stock' => array( $label['stock'], false ) ), array( 'zaloga', 'zaliha', 'stock', 'kolicina', 'quantity', 'qty', 'avail', 'quantityavailable', 'stanje', 'onhand' ), array( 'int' ), array( 'part' => 'offer', 'required' => __( 'količinu', 'connect-by-code' ) ) ),
			'in_stock'      => $field( __( 'Stock status', 'woocommerce' ), $stock, 'availability', array(), array( 'availability', 'availabilitystatus', 'dostupnost', 'raspolozivost', 'instock', 'available' ), array( 'text', 'bool' ), array( 'part' => 'offer' ) ),
			'weight'        => $field( $label['weight'], $size, 'weight', array( 'weight' => array( $label['weight'], false ) ) ),
			'length'        => $field( $label['length'], $size, 'dimension', array( 'length' => array( $label['length'], false ) ) ),
			'width'         => $field( $label['width'], $size, 'dimension', array( 'width' => array( $label['width'], false ) ) ),
			'height'        => $field( $label['height'], $size, 'dimension', array( 'height' => array( $label['height'], false ) ) ),
			'shipping_class' => $field( $label['shipping_class'], $size, 'shipping', array( 'shipping_class' => array( $label['shipping_class'], false ) ), array( 'shippingclass', 'klasadostave', 'deliveryclass', 'shippinggroup' ), array( 'text' ) ),
			// Photos come in step 9: until then they are read and staged, not written to the shop.
			'image'         => $field( $label['image'], $photo, 'url', array( 'image' => array( $label['image'], false ) ), array( 'image', 'mainimage', 'featuredimage', 'slika', 'slikavelika', 'glavnaslika', 'picture', 'pictureurl', 'pictureurlhighresolution', 'imageurl', 'photo', 'foto', 'img' ), array( 'image', 'url' ) ),
			'gallery'       => $field( $label['gallery'], $photo, 'urls', array( 'gallery' => array( $label['gallery'], true ) ), array( 'gallery', 'galerija', 'images', 'slike', 'dodatneslike', 'dodatnaslika', 'additionalimages', 'moreimages', 'pictures', 'photos' ), array( 'image', 'url' ), array( 'gather' => true ) ),
			// The first mapping of photos (one list): kept where a mapping has it, no longer offered.
			'images'        => $field( __( 'Images', 'woocommerce' ), $photo, 'urls', array(), array(), array(), array( 'gather' => true, 'note' => __( 'prvi oblik: prva je slika proizvoda, ostale galerija; uvoz fotografija dolazi kasnije', 'connect-by-code' ) ) ),
			'attributes'    => $field( __( 'Lokalna svojstva', 'connect-by-code' ), $more, 'pairs', array( 'attribute' => array( __( 'Lokalno svojstvo (atribut proizvoda)', 'connect-by-code' ), true ) ), array( 'lastnost', 'dodatnelastnosti', 'attributes', 'attribute', 'attrlist', 'property', 'properties', 'specs', 'specifications', 'parametri', 'svojstva' ), array( 'pairs' ), array( 'gather' => true ) ),
		);
	}

	/**
	 * Ids of the fields whose $key is $value, or of every field.
	 *
	 * @param mixed $value Compared strictly.
	 * @return string[]
	 */
	public static function fields( string $key = '', $value = true ): array {
		$targets = self::targets();

		return '' === $key ? array_keys( $targets ) : array_keys( array_filter( $targets, static fn( $t ) => $t[ $key ] === $value ) );
	}

	/**
	 * Id of the main source: the first catalog, or the first source. It gives the sku; every other
	 * source is joined to it by its own sku.
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 */
	public static function main( array $sources ): string {
		foreach ( $sources as $source ) {
			if ( 'price_stock' !== ( $source['role'] ?? 'catalog' ) ) {
				return (string) $source['id'];
			}
		}

		return (string) ( $sources[0]['id'] ?? '' );
	}

	/**
	 * @return string[] Ids of catalog sources: a row they no longer list has left the feed.
	 */
	public function catalog_sources(): array {
		return array_column( array_filter( $this->sources, static fn( $s ) => 'catalog' === $s['role'] ), 'id' );
	}

	public function source_by_id( string $id ): ?array {
		foreach ( $this->sources as $source ) {
			if ( $source['id'] === $id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * @return string[] Names of variables that have no value yet.
	 */
	public function missing_vars(): array {
		return array_keys( array_filter( $this->values, fn( $v, $name ) => '' === $v && ! $this->vars[ $name ]['optional'], ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * @throws \InvalidArgumentException Always.
	 */
	private static function fail( string $message ): void {
		throw new \InvalidArgumentException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}
}
