<?php
/**
 * New supplier wizard: AJAX actions for connecting a supplier and following the check.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Images\Media_Queue;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Import;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Log;
use ConnectByCode\Pricing\Articles;
use ConnectByCode\Pricing\Margins;
use ConnectByCode\Pricing\Repricer;
use ConnectByCode\Settings\Settings;
use ConnectByCode\Suppliers\Catalog;
use ConnectByCode\Suppliers\Connections;
use ConnectByCode\Suppliers\Custom;
use ConnectByCode\Suppliers\Schedule;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Suppliers\Suppliers;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Wizard {

	public const NONCE = 'cbc_wizard';

	public const PAGE = 'connect-by-code-add-supplier';

	/** Certificates and keys are a few kilobytes. */
	private const MAX_FILE = 65536;

	/** Fields that every import needs. */
	private const REQUIRED_FIELDS = array( 'name', 'price' );

	public function register(): void {
		add_action( 'wp_ajax_cbc_connect_supplier', array( $this, 'connect' ) );
		add_action( 'wp_ajax_cbc_reveal_secret', array( $this, 'reveal' ) );
		add_action( 'wp_ajax_cbc_connection_status', array( $this, 'status' ) );
		add_action( 'wp_ajax_cbc_source_continue', array( $this, 'source_continue' ) );
		add_action( 'wp_ajax_cbc_catalog', array( $this, 'catalog' ) );
		add_action( 'wp_ajax_cbc_category_field', array( $this, 'category_field' ) );
		add_action( 'wp_ajax_cbc_catalog_brands', array( $this, 'brands' ) );
		add_action( 'wp_ajax_cbc_article_search', array( $this, 'articles' ) );
		add_action( 'wp_ajax_cbc_save_supplier', array( $this, 'save' ) );
		add_action( 'wp_ajax_cbc_custom_keys', array( $this, 'custom_keys' ) );
		add_action( 'wp_ajax_cbc_connection_sources', array( $this, 'sources' ) );
		add_action( 'wp_ajax_cbc_connection_source_add', array( $this, 'source_add' ) );
		add_action( 'wp_ajax_cbc_connection_source_save', array( $this, 'source_save' ) );
		add_action( 'wp_ajax_cbc_connection_source_remove', array( $this, 'source_remove' ) );
	}

	/**
	 * @param string $supplier Opens the wizard at the categories of a connected supplier.
	 */
	public static function url( string $supplier = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::PAGE );

		return '' === $supplier ? $url : add_query_arg( 'supplier', $supplier, $url );
	}

	/**
	 * Texts and settings for assets/js/wizard.js.
	 *
	 * @return array<string, mixed>
	 */
	public static function script_data(): array {
		$resume = Sources::get( self::resume() ) ?? array();

		return array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'nonce'         => wp_create_nonce( self::NONCE ),
			'resume'        => self::resume(),
			'wooCategories' => self::woo_categories(),
			'wooTargets'    => self::woo_targets(),
			'required'      => self::REQUIRED_FIELDS,
			'margin'        => Settings::pricing()['margin'],
			'brandMargin'   => License::allows_brand_margin(),
			'articleMargin' => License::allows_article_margin(),
			'articleTerm'    => Articles::MIN_TERM,
			'stockMode'      => Settings::get()['stock_mode'],
			'importQuantity' => (bool) ( $resume['import_quantity'] ?? false ),
			'importStock'    => array_key_exists( 'import_stock', $resume ) ? (bool) $resume['import_stock'] : null,
			'availability'   => is_array( $resume['availability'] ?? null ) ? $resume['availability'] : null,
			'availabilityHold' => array_key_exists( 'import_stock', $resume ) && empty( $resume['import_stock'] ) && empty( $resume['availability_confirmed'] ),
			'importImages'   => array_key_exists( 'import_images', $resume ) ? (bool) $resume['import_images'] : null,
			'importGallery'  => array_key_exists( 'import_gallery', $resume ) ? (bool) $resume['import_gallery'] : null,
			'customKeys'     => self::saved_custom_keys(),
			'texts'          => array(
				'sending'        => __( 'Šaljem podatke na server…', 'connect-by-code' ),
				'checking'       => __( 'Povezivanje s dobavljačem…', 'connect-by-code' ),
				'required'       => __( 'Ispuni označena polja.', 'connect-by-code' ),
				'network'        => __( 'Veza sa serverom je prekinuta. Pokušaj ponovo.', 'connect-by-code' ),
				'timeout'        => __( 'Provjera još traje na serveru. Možeš zatvoriti stranicu, dohvat se nastavlja sam.', 'connect-by-code' ),
				'alsoWait'       => __( 'ALSO prima jedan pokušaj povezivanja unutar sat vremena. Pokušajte ponovo za %d min.', 'connect-by-code' ),
				'catalogQueued'  => __( 'Server priprema preuzimanje kataloga…', 'connect-by-code' ),
				'retry'          => __( 'Pokušaj ponovo', 'connect-by-code' ),
				'redownload'     => __( 'Preuzmi ponovo', 'connect-by-code' ),
				'catalogSlow'    => __( 'Preuzimanje traje dulje nego obično. Možeš zatvoriti stranicu i vratiti se kasnije, server nastavlja sam.', 'connect-by-code' ),
				'auto'           => __( 'Automatski', 'connect-by-code' ),
				'autoHint'       => __( 'Stvara istu kategoriju u WooCommerceu', 'connect-by-code' ),
				'available'      => __( 'dostupno', 'connect-by-code' ),
				'on_request'     => __( 'na upit', 'connect-by-code' ),
				'noBrand'        => __( 'Bez brenda', 'connect-by-code' ),
				'noCategories'   => __( 'Odaberi barem jednu kategoriju s artiklima.', 'connect-by-code' ),
				'catalogPartial' => __( 'Kategorije se još učitavaju. Broj artikala još nije poznat, a stablo nije konačno.', 'connect-by-code' ),
				'catalogCounting'=> __( 'broj se još zbraja', 'connect-by-code' ),
				'catalogWait'    => __( 'Pričekaj da katalog bude potpun prije nastavka.', 'connect-by-code' ),
				'noMatches'      => __( 'Nijedna kategorija ne odgovara pretrazi.', 'connect-by-code' ),
				'noBrandMatches' => __( 'Nijedan brend ne odgovara pretrazi.', 'connect-by-code' ),
				'loadingBrands'  => __( 'Učitavam brendove iz odabranih kategorija…', 'connect-by-code' ),
				'skip'           => __( '— Ne preuzimaj —', 'connect-by-code' ),
				'fieldsRequired' => __( 'Mapiraj SKU, naziv i cijenu.', 'connect-by-code' ),
				'stockRequired'  => __( 'Zaliha iz koraka povezivanja mora ići na Zalihu.', 'connect-by-code' ),
				'productFields'  => __( 'Polja proizvoda', 'connect-by-code' ),
				'attributes'     => __( 'Atributi', 'connect-by-code' ),
				'taxonomies'     => __( 'Taksonomije', 'connect-by-code' ),
				'acf'            => __( 'ACF', 'connect-by-code' ),
				'variations'     => __( 'Varijacije', 'connect-by-code' ),
				'useVariations'  => __( 'Koristi varijacije', 'connect-by-code' ),
				'parentSku'      => __( 'Šifra roditelja', 'connect-by-code' ),
				'variationAttr'  => __( 'Atribut izvedbe', 'connect-by-code' ),
				'childSku'       => __( 'Šifra izvedbe', 'connect-by-code' ),
				'localAttr'      => __( 'Atribut', 'connect-by-code' ),
				'variationNeed'  => __( 'Za listu izvedbi odaberi šifru izvedbe i barem jedan atribut.', 'connect-by-code' ),
				'parentNeed'     => __( 'Za šifru roditelja odaberi barem jedan atribut izvedbe.', 'connect-by-code' ),
				'attrNeed'       => __( 'Atribut izvedbe treba listu izvedbi ili šifru roditelja.', 'connect-by-code' ),
				'fallbackLabel'  => __( 'Šifra roditelja kad artikl nema SKU', 'connect-by-code' ),
				'variationTitle' => __( 'Izvedbe', 'connect-by-code' ),
				'saving'         => __( 'Spremam postavke…', 'connect-by-code' ),
				'open'           => __( 'Otvori podkategorije', 'connect-by-code' ),
				'close'          => __( 'Zatvori podkategorije', 'connect-by-code' ),
				'openBrand'      => __( 'Prikaži kategorije brenda', 'connect-by-code' ),
				'closeBrand'     => __( 'Sakrij kategorije brenda', 'connect-by-code' ),
				'margin'         => __( 'Marža', 'connect-by-code' ),
				'fromSupplier'   => __( 'dobavljač', 'connect-by-code' ),
				'fromSettings'   => __( 'Postavke', 'connect-by-code' ),
				/* translators: %s: number of products */
				'saved'          => __( 'Promjene su spremljene i uvoz je pokrenut. Artikala u odabiru: %s.', 'connect-by-code' ),
				'savedSettings'  => __( 'Promjene su spremljene.', 'connect-by-code' ),
				'notLoaded'      => __( 'Katalog dobavljača se još učitava. Spremi kad se pojave kategorije.', 'connect-by-code' ),
				'noArticles'     => __( 'Pretraži šifru ili naziv artikla i dodaj mu vlastitu maržu.', 'connect-by-code' ),
				'noHits'         => __( 'Nijedan artikl ovog dobavljača u trgovini ne odgovara pretrazi.', 'connect-by-code' ),
				'searching'      => __( 'Tražim artikle…', 'connect-by-code' ),
				'articleAdded'   => __( 'već ima maržu', 'connect-by-code' ),
				'articleAway'    => __( 'Artikl je trenutno izvan trgovine. Marža vrijedi čim se vrati.', 'connect-by-code' ),
				'removeArticle'  => __( 'Makni maržu artikla', 'connect-by-code' ),
				/* translators: 1: Woo field, 2: supplier field */
				'stealTitle'     => __( 'Spojiti „%1$s” s „%2$s”?', 'connect-by-code' ),
				/* translators: 1: Woo field, 2: current supplier field, 3: new supplier field */
				'stealBody'      => __( '„%1$s” je sada na „%2$s”. To je osjetljivo polje. Ako nastaviš, preuzimat će se „%3$s”, a „%2$s” više ne.', 'connect-by-code' ),
				'stealPrice'     => __( 'Od nje plugin računa prodajnu cijenu s tvojom maržom. Ako spojiš npr. preporučenu MPC, marža ide na tu vrijednost, ne na nabavnu.', 'connect-by-code' ),
				'stealName'      => __( 'Kupci vide ovo kao ime proizvoda.', 'connect-by-code' ),
				'stealStock'     => __( 'Po ovome plugin zna je li artikl na stanju i skriva ga kad zalihe nestanu. Krivi izvor daje krivu dostupnost.', 'connect-by-code' ),
				'stealOk'        => __( 'Spoji', 'connect-by-code' ),
			),
		);
	}

	/**
	 * Supplier from ?supplier=, when it can be connected.
	 */
	private static function resume(): string {
		static $resolved = false;
		static $found    = '';

		if ( $resolved ) {
			return $found;
		}

		$resolved = true;
		$id       = isset( $_GET['supplier'] ) ? sanitize_key( wp_unslash( $_GET['supplier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only preselects a step.

		if ( Custom::is( $id ) ) {
			if ( null !== Sources::get( $id ) ) {
				$found = $id;

				return $found;
			}

			$status = Connections::status( $id );
			$found  = is_wp_error( $status ) ? '' : $id;

			return $found;
		}

		$found = '' !== $id && null !== Suppliers::ready( $id ) ? $id : '';

		return $found;
	}

	/**
	 * Catalog keys already confirmed for the open custom supplier.
	 *
	 * @return array{probe: array<string, mixed>, map: array<string, string>, confirmed: bool, label: string}|null
	 */
	private static function saved_custom_keys(): ?array {
		$id = self::resume();

		if ( ! Custom::is( $id ) ) {
			return null;
		}

		$status = Connections::status( $id );

		if ( is_wp_error( $status ) || ! is_array( $status['probe'] ?? null ) ) {
			return null;
		}

		return array(
			'probe'     => $status['probe'],
			'map'       => is_array( $status['map'] ?? null ) ? $status['map'] : array(),
			'confirmed' => ! empty( $status['confirmed'] ),
			'label'     => (string) ( $status['label'] ?? '' ),
		);
	}

	/**
	 * Product categories in tree order: id, depth, name. The default category is left out.
	 *
	 * @return list<array{0: int, 1: int, 2: string}>
	 */
	private static function woo_categories(): array {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);

		if ( ! is_array( $terms ) ) {
			return array();
		}

		$default  = (int) get_option( 'default_product_cat', 0 );
		$children = array();

		foreach ( $terms as $term ) {
			if ( (int) $term->term_id !== $default ) {
				$children[ (int) $term->parent ][] = $term;
			}
		}

		$out  = array();
		$walk = static function ( int $parent, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent ] ?? array() as $term ) {
				$out[] = array( (int) $term->term_id, $depth, html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) );
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};

		$walk( 0, 0 );

		return $out;
	}

	/**
	 * Where a supplier field can go: product fields, global attributes, taxonomies, then ACF. Value, label, group.
	 *
	 * @return list<array{0: string, 1: string, 2: string}>
	 */
	/**
	 * @param array{list: string, parent: string, fallback: string, sku: string, price: string, stock: string, attributes: array<string, string>} $map
	 */
	private static function variation_message( array $map ): string {
		if ( '' !== $map['list'] && ( '' === $map['sku'] || array() === $map['attributes'] ) ) {
			return __( 'Za listu izvedbi odaberi šifru izvedbe i barem jedan atribut.', 'connect-by-code' );
		}

		if ( '' === $map['list'] && '' !== $map['parent'] && array() === $map['attributes'] ) {
			return __( 'Za šifru roditelja odaberi barem jedan atribut izvedbe.', 'connect-by-code' );
		}

		if ( '' === $map['list'] && '' === $map['parent'] && array() !== $map['attributes'] ) {
			return __( 'Atribut izvedbe treba listu izvedbi ili šifru roditelja.', 'connect-by-code' );
		}

		return '';
	}

	private static function woo_targets(): array {
		$targets = array(
			array( 'sku', __( 'SKU', 'connect-by-code' ), 'product' ),
			array( 'name', __( 'Naziv', 'connect-by-code' ), 'product' ),
			array( 'regular_price', __( 'Cijena', 'connect-by-code' ), 'product' ),
			array( 'stock', __( 'Zaliha', 'connect-by-code' ), 'product' ),
			array( 'global_unique_id', __( 'EAN / GTIN', 'connect-by-code' ), 'product' ),
			array( 'brand', __( 'Brend', 'connect-by-code' ), 'product' ),
			array( 'description', __( 'Opis', 'connect-by-code' ), 'product' ),
			array( 'short_description', __( 'Kratki opis', 'connect-by-code' ), 'product' ),
			array( 'images', __( 'Slike', 'connect-by-code' ), 'product' ),
			array( 'gallery', __( 'Galerija', 'connect-by-code' ), 'product' ),
			array( 'warranty', __( 'Garancija', 'connect-by-code' ), 'product' ),
			array( 'specifications', __( 'Tablica specifikacija', 'connect-by-code' ), 'product' ),
			array( 'weight', __( 'Težina', 'connect-by-code' ), 'product' ),
			array( 'length', __( 'Duljina', 'connect-by-code' ), 'product' ),
			array( 'width', __( 'Širina', 'connect-by-code' ), 'product' ),
			array( 'height', __( 'Visina', 'connect-by-code' ), 'product' ),
			array( 'tags', __( 'Oznake', 'connect-by-code' ), 'product' ),
		);

		if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
			foreach ( wc_get_attribute_taxonomies() as $attribute ) {
				$slug = 'pa_' . $attribute->attribute_name;

				if ( preg_match( '/^[a-z0-9_-]{1,64}$/', $slug ) ) {
					$targets[] = array( $slug, (string) $attribute->attribute_label, 'attribute' );
				}
			}
		}

		return array_merge( $targets, self::taxonomy_targets(), self::acf_targets() );
	}

	/**
	 * Extra product taxonomies from other plugins (e.g. YITH Brands), Business plan only.
	 * Target key is tax_{taxonomy}. Fourth value is the plugin title for the dropdown group.
	 *
	 * @return list<array{0: string, 1: string, 2: string, 3?: string}>
	 */
	private static function taxonomy_targets(): array {
		if ( ! License::allows_plugin_taxonomies() ) {
			return array();
		}

		$skip = array(
			'product_cat'            => true,
			'product_tag'            => true,
			'product_type'           => true,
			'product_shipping_class' => true,
			'product_visibility'     => true,
			'product_brand'          => true,
		);
		$out  = array();

		foreach ( get_object_taxonomies( 'product', 'objects' ) as $taxonomy ) {
			$name = is_object( $taxonomy ) ? (string) ( $taxonomy->name ?? '' ) : '';
			$key  = 'tax_' . $name;

			if ( '' === $name || isset( $skip[ $name ] ) || str_starts_with( $name, 'pa_' ) ) {
				continue;
			}

			if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) ) {
				continue;
			}

			if ( empty( $taxonomy->public ) && empty( $taxonomy->show_ui ) ) {
				continue;
			}

			$label = '';

			if ( is_object( $taxonomy->labels ?? null ) ) {
				$label = (string) ( $taxonomy->labels->singular_name ?? '' );

				if ( '' === $label ) {
					$label = (string) ( $taxonomy->labels->name ?? '' );
				}
			}

			$out[] = array(
				$key,
				'' !== $label ? $label : $name,
				'taxonomy',
				self::taxonomy_plugin_title( $name, $taxonomy ),
			);
		}

		return $out;
	}

	/**
	 * Best-effort plugin title for a product taxonomy, so the dropdown can group by plugin.
	 *
	 * @param object $taxonomy WP_Taxonomy-like object from get_object_taxonomies().
	 */
	private static function taxonomy_plugin_title( string $name, object $taxonomy ): string {
		static $cache = array();

		if ( isset( $cache[ $name ] ) ) {
			return $cache[ $name ];
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$needle  = "'" . $name . "'";
		$alt     = '"' . $name . '"';
		$plugins = (array) get_option( 'active_plugins', array() );

		foreach ( $plugins as $plugin_file ) {
			$plugin_file = (string) $plugin_file;
			$main        = WP_PLUGIN_DIR . '/' . $plugin_file;
			$dir         = dirname( $main );
			$files       = is_readable( $main ) ? array( $main ) : array();

			if ( is_dir( $dir ) ) {
				foreach ( glob( $dir . '/*.php' ) ?: array() as $file ) {
					$files[] = $file;
				}

				foreach ( glob( $dir . '/*/*.php' ) ?: array() as $file ) {
					$files[] = $file;
				}
			}

			foreach ( array_slice( array_unique( $files ), 0, 50 ) as $path ) {
				$size = is_readable( $path ) ? filesize( $path ) : false;

				if ( false === $size || $size < 1 || $size > 750000 ) {
					continue;
				}

				$code = file_get_contents( $path );

				if ( false === $code || ( ! str_contains( $code, $needle ) && ! str_contains( $code, $alt ) ) ) {
					continue;
				}

				if ( ! str_contains( $code, 'register_taxonomy' ) ) {
					continue;
				}

				$data  = get_plugin_data( $main, false, false );
				$title = trim( (string) ( $data['Name'] ?? '' ) );

				if ( '' !== $title ) {
					return $cache[ $name ] = $title;
				}
			}
		}

		$fallback = '';

		if ( is_object( $taxonomy->labels ?? null ) ) {
			$fallback = (string) ( $taxonomy->labels->name ?? '' );
		}

		return $cache[ $name ] = '' !== $fallback ? $fallback : $name;
	}

	/**
	 * Simple ACF fields on the product, Business plan only. Target key is acf_{name}.
	 *
	 * @return list<array{0: string, 1: string, 2: string}>
	 */
	private static function acf_targets(): array {
		if ( ! License::allows_acf() || ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return array();
		}

		$groups = acf_get_field_groups( array( 'post_type' => 'product' ) );

		if ( ! is_array( $groups ) || array() === $groups ) {
			return array();
		}

		$allowed = array( 'text', 'textarea', 'wysiwyg', 'number', 'email', 'url', 'select', 'radio' );
		$seen    = array();
		$out     = array();

		foreach ( $groups as $group ) {
			$fields = acf_get_fields( $group );

			if ( ! is_array( $fields ) ) {
				continue;
			}

			foreach ( $fields as $field ) {
				$type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
				$name = is_array( $field ) ? sanitize_key( (string) ( $field['name'] ?? '' ) ) : '';
				$key  = 'acf_' . $name;

				if ( '' === $name || isset( $seen[ $name ] ) || ! in_array( $type, $allowed, true ) || ! preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) ) {
					continue;
				}

				if ( 'select' === $type && ! empty( $field['multiple'] ) ) {
					continue;
				}

				$seen[ $name ] = true;
				$out[]         = array( $key, (string) ( $field['label'] ?? $name ), 'acf' );
			}
		}

		return $out;
	}

	/**
	 * POST cbc_supplier, credentials[slug][field], file uploads.
	 */
	/**
	 * One saved password or PIN. The value is not written to the log.
	 */
	public function reveal(): void {
		$supplier = $this->supplier();
		$field    = isset( $_POST['field'] ) ? sanitize_key( wp_unslash( (string) $_POST['field'] ) ) : '';
		$value    = \ConnectByCode\Suppliers\Connections::secret( (string) $supplier['id'], $field );

		if ( is_wp_error( $value ) ) {
			$this->fail( $value );
		}

		wp_send_json_success( array( 'value' => $value ) );
	}

	public function connect(): void {
		$supplier = $this->supplier();

		if ( Sources::removing( $supplier['id'] ) ) {
			$this->fail( new \WP_Error( 'removing', __( 'Ovaj dobavljač se još briše iz trgovine. Pokušaj ponovo za minutu.', 'connect-by-code' ) ) );
		}

		$credentials = $this->collect( $supplier );

		if ( is_wp_error( $credentials ) ) {
			$this->fail( $credentials );
		}

		$connection = Connections::connect( $supplier['id'], $credentials );

		if ( is_wp_error( $connection ) ) {
			$this->fail( $connection );
		}

		if ( Custom::is( $supplier['id'] ) ) {
			$logo = Custom::store_logo( $supplier['id'] );

			if ( is_wp_error( $logo ) ) {
				$this->fail( $logo );
			}
		}

		if ( null !== Sources::get( $supplier['id'] ) ) {
			Log::add( 'supplier.login', $supplier['id'], __( 'Server provjerava nove pristupne podatke.', 'connect-by-code' ) );
		}

		wp_send_json_success( $this->view( $supplier, $connection ) );
	}

	/**
	 * POST cbc_supplier.
	 */
	public function status(): void {
		$supplier   = $this->supplier();
		$connection = Connections::status( $supplier['id'] );

		if ( is_wp_error( $connection ) ) {
			$this->fail( $connection );
		}

		wp_send_json_success( $this->view( $supplier, $connection ) );
	}

	/**
	 * POST cbc_supplier. Continues without an optional source that did not arrive.
	 */
	public function source_continue(): void {
		$supplier = $this->supplier();
		$body     = Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier['id'] ) . '/sources/continue', array(), 20 );

		if ( is_wp_error( $body ) ) {
			$this->fail( $body );
		}

		$connection = Connections::status( $supplier['id'] );

		if ( is_wp_error( $connection ) ) {
			$this->fail( $connection );
		}

		wp_send_json_success( $this->view( $supplier, $connection ) );
	}

	/**
	 * POST cbc_supplier, refresh=1 to download the catalog again.
	 */
	public function catalog(): void {
		$supplier = $this->supplier();

		if ( ! empty( $_POST['refresh'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().
			$state = Catalog::refresh( $supplier['id'] );

			if ( is_wp_error( $state ) ) {
				$this->fail( $state );
			}
		}

		$catalog = Catalog::get( $supplier['id'] );

		if ( is_wp_error( $catalog ) ) {
			$this->fail( $catalog );
		}

		$margins = Margins::get( $supplier['id'] );

		if ( isset( $catalog['settings'] ) && is_array( $catalog['settings'] ) ) {
			$catalog['settings']['woo'] = ( $catalog['settings']['woo'] ?? array() ) + Categories::remembered( $supplier['id'] );
		}

		wp_send_json_success(
			$catalog + array(
				'margins'       => $margins,
				'articles'      => License::allows_article_margin() ? Articles::find( $supplier['id'], array_map( 'strval', array_keys( $margins['articles'] ) ) ) : array(),
				'wooCategories' => self::woo_categories(),
			)
		);
	}

	/**
	 * POST cbc_category_field. Categories of one source field, prepared on the hub from the saved catalog.
	 */
	public function category_field(): void {
		$supplier = $this->supplier();
		$field    = isset( $_POST['field'] ) ? wp_unslash( $_POST['field'] ) : '';
		$field    = is_string( $field ) ? trim( $field ) : '';

		if ( 1 !== preg_match( '/^[A-Za-z0-9_@.\/\[\]=\-]{1,180}$/', $field ) ) {
			wp_send_json_error( array( 'message' => __( 'Odaberi polje kategorije.', 'connect-by-code' ) ) );
		}

		$tree = Catalog::field_tree( $supplier['id'], $field );

		if ( is_wp_error( $tree ) ) {
			$this->fail( $tree );
		}

		wp_send_json_success( $tree );
	}

	/**
	 * POST cbc_supplier, query: this supplier's products in the shop, for a margin per article.
	 */
	public function articles(): void {
		$supplier = $this->supplier();

		if ( ! License::allows_article_margin() ) {
			wp_send_json_error( array( 'message' => __( 'Marža po artiklu dolazi s Business planom.', 'connect-by-code' ) ) );
		}

		$query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		wp_send_json_success( array( 'articles' => Articles::search( $supplier['id'], $query ) ) );
	}

	/**
	 * POST cbc_supplier, categories as a JSON list. JSON keeps large choices under max_input_vars.
	 */
	public function brands(): void {
		$supplier = $this->supplier();
		$brands   = Catalog::brands( $supplier['id'], self::category_ids( $this->json( 'categories' ) ) );

		if ( is_wp_error( $brands ) ) {
			$this->fail( $brands );
		}

		wp_send_json_success( array( 'brands' => $brands ) );
	}

	/**
	 * POST cbc_supplier, settings as JSON: categories, woo, fields, import_quantity, and margins, which stay in the shop.
	 */
	public function save(): void {
		$supplier = $this->supplier();
		$raw      = $this->json( 'settings' );
		$targets  = array_column( self::woo_targets(), 0 );
		$woo      = array();
		$fields   = array();

		foreach ( is_array( $raw['woo'] ?? null ) ? $raw['woo'] : array() as $category => $term ) {
			$id = Catalog::category_id( $category );

			if ( '' !== $id && absint( $term ) > 0 && term_exists( absint( $term ), 'product_cat' ) ) {
				$woo[ $id ] = absint( $term );
			}
		}

		foreach ( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array() as $key => $target ) {
			$key = Catalog::field_key( $key );

			if ( '' === $key ) {
				continue;
			}

			$list = array();

			foreach ( is_array( $target ) ? $target : array( $target ) as $item ) {
				$item = sanitize_key( is_scalar( $item ) ? (string) $item : '' );

				if ( in_array( $item, $targets, true ) && ! in_array( $item, $list, true ) ) {
					$list[] = $item;
				}
			}

			$fields[ $key ] = count( $list ) > 1 ? $list : ( $list[0] ?? '' );
		}

		$settings = array(
			'categories' => self::category_ids( $raw['categories'] ?? array() ),
			'woo'        => $woo,
			'fields'     => $fields,
		);

		if ( Custom::is( $supplier['id'] ) ) {
			$settings['variations'] = Catalog::variations( $raw['variations'] ?? null );
			$message                = self::variation_message( $settings['variations'] );

			if ( '' !== $message ) {
				wp_send_json_error( array( 'message' => $message ) );
			}

			foreach ( array( $settings['variations']['list'], $settings['variations']['parent'] ) as $key ) {
				if ( '' !== $key ) {
					$settings['fields'][ $key ] = '';
				}
			}

			foreach ( array_keys( $settings['variations']['attributes'] ) as $key ) {
				$settings['fields'][ $key ] = '';
			}
		}

		$saved = Catalog::save( $supplier['id'], $settings );

		if ( is_wp_error( $saved ) ) {
			$this->fail( $saved );
		}

		$kept_source = Sources::get( $supplier['id'] );
		$added       = null === $kept_source;

		if ( $added ) {
			Schedule::save( $supplier['id'], Settings::get()['catalog_every'], Settings::get()['offers_every'] );
		}

		$logo = (string) $supplier['logo'];

		if ( Custom::is( $supplier['id'] ) ) {
			$logo = Custom::remembered( $supplier['id'] );

			if ( '' === $logo && ! $added ) {
				$kept_logo = Sources::get( $supplier['id'] );
				$logo      = is_array( $kept_logo ) ? (string) ( $kept_logo['logo'] ?? '' ) : '';
			}
		}

		$source = array(
			'label'              => self::kept_label( $supplier, $kept_source ),
			'logo'               => $logo,
			'connection'         => $supplier['connection'],
			'products'           => $saved['products'],
			'categories'         => $saved['categories'],
			'catalog_categories' => $saved['catalog_categories'],
			'saved_at'           => time(),
		);

		if ( array_key_exists( 'import_quantity', $raw ) ) {
			$source['import_quantity'] = ! empty( $raw['import_quantity'] );
		} elseif ( ! $added ) {
			$kept = Sources::get( $supplier['id'] );

			if ( is_array( $kept ) && array_key_exists( 'import_quantity', $kept ) ) {
				$source['import_quantity'] = (bool) $kept['import_quantity'];
			}
		}

		foreach ( array( 'import_images', 'import_gallery', 'import_stock' ) as $flag ) {
			if ( array_key_exists( $flag, $raw ) ) {
				$source[ $flag ] = ! empty( $raw[ $flag ] );
			} elseif ( ! $added ) {
				$kept_flag = Sources::get( $supplier['id'] );

				if ( is_array( $kept_flag ) && array_key_exists( $flag, $kept_flag ) ) {
					$source[ $flag ] = (bool) $kept_flag[ $flag ];
				}
			}
		}

		if ( is_array( $raw['availability'] ?? null ) ) {
			$kept_availability = Sources::get( $supplier['id'] );
			$source['availability'] = \ConnectByCode\Import\Availability::config( $raw['availability'] );
			$confirm                = ! empty( $raw['availability_confirm'] );
			$held                   = is_array( $kept_availability ) && array_key_exists( 'import_stock', $kept_availability ) && empty( $kept_availability['import_stock'] ) && empty( $kept_availability['availability_confirmed'] );

			if ( ! $held || $confirm ) {
				$source['import_stock']           = true;
				$source['availability_confirmed'] = true;
			} else {
				$source['import_stock'] = false;
			}
		}

		Sources::save( $supplier['id'], $source );

		if ( array_key_exists( 'import_images', $raw ) && empty( $raw['import_images'] ) && array_key_exists( 'import_gallery', $raw ) && empty( $raw['import_gallery'] ) ) {
			Media_Queue::settle( $supplier['id'], 'all' );
		} else {
			if ( array_key_exists( 'import_images', $raw ) && empty( $raw['import_images'] ) ) {
				Media_Queue::settle( $supplier['id'], 'featured' );
			}

			if ( array_key_exists( 'import_gallery', $raw ) && empty( $raw['import_gallery'] ) ) {
				Media_Queue::settle( $supplier['id'], 'gallery' );
			}
		}

		if ( ! $added && is_array( $saved['added'] ) && is_array( $saved['removed'] ) ) {
			if ( array() !== $saved['added'] || array() !== $saved['removed'] ) {
				Import::note_delta( $supplier['id'], $saved['added'], $saved['removed'] );
			}
		} elseif ( ! $added ) {
			Import::note_choice( $supplier['id'] );
		}

		$repriced   = Margins::save( $supplier['id'], is_array( $raw['margins'] ?? null ) ? $raw['margins'] : array() );
		$variations = is_array( $settings['variations'] ?? null ) ? $settings['variations'] : array();
		$remap      = ! $added && Import::content_mapping_changed( $supplier['id'], $settings['fields'], $settings['woo'], $variations );

		if ( $remap ) {
			Import::request_rewrite( $supplier['id'] );
		}

		Import::remember_content_fingerprint( $supplier['id'], $settings['fields'], $settings['woo'], $variations );

		$skip = isset( $_POST['skip_import'] ) && '1' === (string) wp_unslash( $_POST['skip_import'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		if ( $added ) {
			Import::reset_story( $supplier['id'] );

			Log::add(
				'supplier.added',
				$supplier['id'],
				sprintf(
					/* translators: 1: chosen categories, 2: products in them */
					$skip
						? __( 'Kategorija u odabiru: %1$s, artikala: %2$s. Prvi uvoz nije pokrenut.', 'connect-by-code' )
						: __( 'Kategorija u odabiru: %1$s, artikala: %2$s. Uvoz je pokrenut.', 'connect-by-code' ),
					number_format_i18n( (int) $saved['categories'] ),
					number_format_i18n( (int) $saved['products'] )
				)
			);

			if ( $skip ) {
				$rhythm = Settings::get();

				Import::wait( $supplier['id'], time() + min( (int) $rhythm['offers_every'], (int) $rhythm['catalog_every'] ) );
			} else {
				Import::start( $supplier['id'] );
			}
		} else {
			Log::add(
				'supplier.saved',
				$supplier['id'],
				sprintf(
					/* translators: 1: chosen categories, 2: products in them */
					$remap
						? __( 'Kategorija u odabiru: %1$s, artikala: %2$s. Sljedeća sinkronizacija ponovno upisuje postojeće artikle zbog novog mapiranja.', 'connect-by-code' )
						: __( 'Kategorija u odabiru: %1$s, artikala: %2$s.', 'connect-by-code' ),
					number_format_i18n( (int) $saved['categories'] ),
					number_format_i18n( (int) $saved['products'] )
				)
			);
		}

		if ( $repriced ) {
			Repricer::start();
		}

		wp_send_json_success(
			array(
				'products' => $saved['products'],
				'redirect' => add_query_arg(
					array(
						'cbc_saved'    => $supplier['id'],
						'cbc_products' => $saved['products'],
						'cbc_held'     => $skip ? '1' : '0',
					),
					admin_url( 'admin.php?page=connect-by-code-suppliers' )
				),
			)
		);
	}

	/**
	 * @param mixed $raw
	 * @return list<string>
	 */
	private static function category_ids( $raw ): array {
		return array_values( array_unique( array_filter( array_map( array( Catalog::class, 'category_id' ), is_array( $raw ) ? $raw : array() ) ) ) );
	}

	/**
	 * A POST field holding JSON.
	 *
	 * @return array<mixed>
	 */
	private function json( string $name ): array {
		$raw  = isset( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in supplier(); decoded values are sanitized by the caller.
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * The merchant's name. A later save keeps it when the form posts only the connection-method title.
	 *
	 * @param array<string, mixed>      $supplier
	 * @param array<string, mixed>|null $kept
	 */
	private static function kept_label( array $supplier, ?array $kept ): string {
		$label = trim( (string) ( $supplier['label'] ?? '' ) );

		if ( ! Custom::is( (string) ( $supplier['id'] ?? '' ) ) || Custom::named( $label ) ) {
			return $label;
		}

		$saved = trim( (string) ( is_array( $kept ) ? ( $kept['label'] ?? '' ) : '' ) );

		return Custom::named( $saved ) ? $saved : $label;
	}

	/**
	 * Checks rights and the nonce, then returns the chosen supplier.
	 *
	 * @return array<string, mixed>
	 */
	private function supplier(): array {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! License::is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Licenca nije aktivna.', 'connect-by-code' ) ) );
		}

		$id = isset( $_POST['cbc_supplier'] ) ? sanitize_key( wp_unslash( $_POST['cbc_supplier'] ) ) : '';

		if ( Custom::is( $id ) ) {
			return Custom::describe( $id );
		}

		$supplier = Suppliers::ready( $id );

		if ( null === $supplier ) {
			wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač još nije dostupan.', 'connect-by-code' ) ) );
		}

		return $supplier;
	}

	/**
	 * Choice values that are actually on screen. A hidden choice, such as prijava while FTP is selected, does not count.
	 *
	 * @param list<array<string, mixed>> $fields
	 * @param array<string, mixed>       $posted
	 * @return array<string, string>
	 */
	private function chosen( array $fields, array $posted ): array {
		$chosen = array();

		for ( $pass = 0; $pass < 5; $pass++ ) {
			$next = array();

			foreach ( $fields as $field ) {
				if ( 'choice' !== $field['type'] || ! $this->shown( (string) $field['show_when'], $chosen ) ) {
					continue;
				}

				$value = (string) ( $posted[ $field['name'] ] ?? '' );

				if ( isset( $field['options'][ $value ] ) ) {
					$next[ $field['name'] ] = $value;
				}
			}

			if ( $next === $chosen && $pass > 0 ) {
				break;
			}

			$chosen = $next;
		}

		return $chosen;
	}

	/**
	 * @param array<string, string> $chosen
	 */
	private function shown( string $when, array $chosen ): bool {
		if ( '' === $when ) {
			return true;
		}

		$values = array_values( $chosen );

		foreach ( explode( ',', $when ) as $part ) {
			if ( in_array( trim( $part ), $values, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Only the fields the server declared, and only those shown for the chosen option.
	 * Files travel as base64. Passwords stay exactly as typed.
	 *
	 * @param array<string, mixed> $supplier
	 * @return array<string, mixed>|\WP_Error
	 */
	private function collect( array $supplier ) {
		$id     = $supplier['id'];
		$bucket = Custom::is( $id ) ? 'custom' : $id;
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce checked in supplier(); values are validated per field below.
		$posted = isset( $_POST['credentials'][ $bucket ] ) && is_array( $_POST['credentials'][ $bucket ] ) ? wp_unslash( $_POST['credentials'][ $bucket ] ) : array();
		$files  = isset( $_FILES['credentials'] ) && is_array( $_FILES['credentials'] ) ? $_FILES['credentials'] : array();
		// phpcs:enable

		$chosen      = $this->chosen( $supplier['fields'], $posted );
		$credentials = $chosen;
		$filenames   = array();

		foreach ( $supplier['fields'] as $field ) {
			$name = $field['name'];

			if ( 'choice' === $field['type'] || 'note' === $field['type'] || 'logo' === $name ) {
				continue;
			}

			if ( ! $this->shown( (string) $field['show_when'], $chosen ) ) {
				continue;
			}

			if ( 'file' === $field['type'] ) {
				$file = $this->upload( $files, $bucket, $field );

				if ( is_wp_error( $file ) ) {
					return $file;
				}

				$credentials[ $name ] = $file;

				if ( '' !== $file ) {
					$original = sanitize_file_name( (string) ( $files['name'][ $bucket ][ $name ] ?? '' ) );

					if ( '' !== $original ) {
						$filenames[ $name ] = $original;
					}
				}

				continue;
			}

			$value = is_scalar( $posted[ $name ] ?? null ) ? (string) $posted[ $name ] : '';

			$credentials[ $name ] = 'password' === $field['type'] ? $value : sanitize_text_field( $value );
		}

		if ( array() !== $filenames ) {
			$credentials['filenames'] = $filenames;
		}

		return $credentials;
	}

	/**
	 * @param array<string, mixed> $files $_FILES['credentials'].
	 * @param array<string, mixed> $field
	 * @return string|\WP_Error Base64 contents, empty when no file was chosen.
	 */
	private function upload( array $files, string $id, array $field ) {
		$name  = $field['name'];
		$error = (int) ( $files['error'][ $id ][ $name ] ?? UPLOAD_ERR_NO_FILE );
		$tmp   = (string) ( $files['tmp_name'][ $id ][ $name ] ?? '' );
		$size  = (int) ( $files['size'][ $id ][ $name ] ?? 0 );

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return '';
		}

		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'upload', __( 'Datoteka se nije učitala. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		if ( $size <= 0 || $size > self::MAX_FILE ) {
			return new \WP_Error(
				'upload',
				sprintf(
					/* translators: %s: field label */
					__( '%s nije certifikat ili ključ. Provjeri datoteku.', 'connect-by-code' ),
					$field['label']
				)
			);
		}

		return base64_encode( (string) file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * @param array<string, mixed>                                                                    $supplier
	 * @param array{supplier: string, status: string, error: string, message: string, cert_expires_at: int, retry_at: int} $connection
	 * @return array<string, mixed>
	 */
	private function view( array $supplier, array $connection ): array {
		$message = $connection['message'];

		if ( 'connected' === $connection['status'] && ! empty( $connection['sources_ready'] ) ) {
			$name = (string) $supplier['label'];

			if ( Custom::is( (string) $supplier['id'] ) ) {
				$known = Sources::label( (string) $supplier['id'] );

				if ( ! Custom::named( $known ) ) {
					$known = (string) ( $connection['label'] ?? '' );
				}

				if ( Custom::named( $known ) ) {
					$name = $known;
				}
			}

			$message = sprintf(
				/* translators: %s: supplier name */
				__( 'Veza s dobavljačem %s je uspostavljena.', 'connect-by-code' ),
				$name
			);

			if ( $connection['cert_expires_at'] > 0 ) {
				$message .= ' ' . sprintf(
					/* translators: %s: date */
					__( 'Certifikat vrijedi do %s', 'connect-by-code' ),
					Format::day( $connection['cert_expires_at'] )
				);
			}
		}

		return array(
			'supplier' => (string) ( $connection['supplier'] ?? $supplier['id'] ),
			'status'   => $connection['status'],
			'error'    => $connection['error'],
			'message'  => $message,
			'progress'       => max( 0, min( 100, (int) ( $connection['progress'] ?? 0 ) ) ),
			'retry_at'       => (int) ( $connection['retry_at'] ?? 0 ),
			'sources_ready'  => ! empty( $connection['sources_ready'] ),
			'source_hold'    => (string) ( $connection['source_hold'] ?? '' ),
			'mapped'   => ! empty( $connection['mapped'] ),
			'probe'    => is_array( $connection['probe'] ?? null ) ? $connection['probe'] : null,
		);
	}

	/**
	 * POST cbc_supplier and the six column keys. Starts the catalog download.
	 */
	public function custom_keys(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač nema odabir ključeva.', 'connect-by-code' ) ) );
		}

		$map = array();

		foreach ( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ) as $role ) {
			$map[ $role ] = isset( $_POST[ $role ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $role ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().
		}

		$body = \ConnectByCode\Hub\Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier['id'] ) . '/keys', $map, 20 );

		if ( is_wp_error( $body ) ) {
			$this->fail( $body );
		}

		wp_send_json_success( array( 'ok' => true ) );
	}

	/**
	 * Profiles and sources already stored for this supplier.
	 */
	public function sources(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Predložak sam priprema svoje izvore.', 'connect-by-code' ) ) );
		}

		$id       = rawurlencode( $supplier['id'] );
		$profiles = Hub_Client::request( 'GET', '/v1/connections/' . $id . '/profiles', null, 15 );
		$sources  = Hub_Client::request( 'GET', '/v1/connections/' . $id . '/sources', null, 15 );

		if ( is_wp_error( $profiles ) ) {
			$this->fail( $profiles );
		}

		if ( is_wp_error( $sources ) ) {
			$this->fail( $sources );
		}

		wp_send_json_success(
			array(
				'profiles' => is_array( $profiles['profiles'] ?? null ) ? $profiles['profiles'] : array(),
				'sources'  => is_array( $sources['sources'] ?? null ) ? $sources['sources'] : array(),
			)
		);
	}

	/**
	 * Adds one source on an existing profile, or on a new profile posted with it.
	 */
	public function source_add(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Predložak sam priprema svoje izvore.', 'connect-by-code' ) ) );
		}
		$this->source_result(
			Hub_Client::request(
				'POST',
				'/v1/connections/' . rawurlencode( $supplier['id'] ) . '/sources',
				$this->source_input(),
				20
			)
		);
	}

	/**
	 * Updates one source the shop added.
	 */
	public function source_save(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Predložak sam priprema svoje izvore.', 'connect-by-code' ) ) );
		}
		$source   = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		if ( 1 !== preg_match( '/^s[a-f0-9]{15}$/', $source ) ) {
			wp_send_json_error( array( 'message' => __( 'Odaberi izvor.', 'connect-by-code' ) ) );
		}

		$this->source_result(
			Hub_Client::request(
				'POST',
				'/v1/connections/' . rawurlencode( $supplier['id'] ) . '/sources/' . rawurlencode( $source ),
				$this->source_input(),
				20
			)
		);
	}

	/**
	 * Removes one source the shop added.
	 */
	public function source_remove(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Predložak sam priprema svoje izvore.', 'connect-by-code' ) ) );
		}
		$source   = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( (string) $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		if ( 1 !== preg_match( '/^s[a-f0-9]{15}$/', $source ) ) {
			wp_send_json_error( array( 'message' => __( 'Odaberi izvor.', 'connect-by-code' ) ) );
		}

		$this->source_result(
			Hub_Client::request(
				'DELETE',
				'/v1/connections/' . rawurlencode( $supplier['id'] ) . '/sources/' . rawurlencode( $source ),
				null,
				20
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function source_input(): array {
		$purpose = isset( $_POST['purpose'] ) ? sanitize_key( wp_unslash( (string) $_POST['purpose'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().
		$format  = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( (string) $_POST['format'] ) ) : 'auto'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$locator = isset( $_POST['locator'] ) ? trim( wp_unslash( (string) $_POST['locator'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a supplier URL or path; the hub checks the host.
		$profile_id = isset( $_POST['profile_id'] ) ? sanitize_key( wp_unslash( (string) $_POST['profile_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$profile    = $this->profile_input();

		if ( strlen( $locator ) > 2000 ) {
			wp_send_json_error( array( 'message' => __( 'Adresa izvora je preduga.', 'connect-by-code' ) ) );
		}

		$input = array(
			'name'     => $name,
			'purpose'  => $purpose,
			'format'   => $format,
			'required' => ! empty( $_POST['required'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);

		if ( '' !== $locator ) {
			$input['locator'] = $locator;
		}

		if ( array() !== $profile ) {
			$input['profile'] = $profile;
		} else {
			$input['profile_id'] = $profile_id;
		}

		return $input;
	}

	/**
	 * A new login for one source. Secrets stay in this array and are not written to the log.
	 *
	 * @return array<string, string>
	 */
	private function profile_input(): array {
		$raw = isset( $_POST['profile'] ) ? wp_unslash( (string) $_POST['profile'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON checked below; the hub validates every field.

		if ( '' === $raw ) {
			return array();
		}

		if ( strlen( $raw ) > 400000 ) {
			wp_send_json_error( array( 'message' => __( 'Prijava izvora je prevelika.', 'connect-by-code' ) ) );
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( array( 'message' => __( 'Prijava izvora nije ispravna.', 'connect-by-code' ) ) );
		}

		$text   = array( 'mode', 'auth', 'host', 'port', 'user', 'header', 'cert_mode', 'host_key', 'host_key_next' );
		$secret = array( 'password', 'token', 'passphrase', 'p12', 'client_file', 'key_file', 'ca_file' );
		$out    = array();

		foreach ( $text as $key ) {
			$out[ $key ] = isset( $decoded[ $key ] ) ? sanitize_text_field( (string) $decoded[ $key ] ) : '';
		}

		foreach ( $secret as $key ) {
			$value = isset( $decoded[ $key ] ) ? (string) $decoded[ $key ] : '';

			if ( strlen( $value ) > 120000 ) {
				wp_send_json_error( array( 'message' => __( 'Datoteka prijave je prevelika.', 'connect-by-code' ) ) );
			}

			$out[ $key ] = wp_check_invalid_utf8( $value );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>|\WP_Error $body
	 * @return never
	 */
	private function source_result( $body ): void {
		if ( is_wp_error( $body ) ) {
			$this->fail( $body );
		}

		wp_send_json_success( $body );
	}

	/**
	 * @return never
	 */
	private function fail( \WP_Error $error ): void {
		$code    = (string) $error->get_error_code();
		$message = $error->get_error_message();

		if ( 'token' === $code ) {
			License::refresh( true );

			$message = License::message( 'dropped' );
		} elseif ( in_array( $code, array( 'hub_offline', 'hub_url' ), true ) ) {
			$message = License::message( $code );
		}

		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			)
		);
	}
}