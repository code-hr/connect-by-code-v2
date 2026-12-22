<?php
/**
 * New supplier wizard: AJAX actions for connecting a supplier and following the check.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Targets;
use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sku_Apply;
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

	public function register(): void {
		add_action( 'wp_ajax_cbc_connect_supplier', array( $this, 'connect' ) );
		add_action( 'wp_ajax_cbc_connection_status', array( $this, 'status' ) );
		add_action( 'wp_ajax_cbc_catalog', array( $this, 'catalog' ) );
		add_action( 'wp_ajax_cbc_catalog_brands', array( $this, 'brands' ) );
		add_action( 'wp_ajax_cbc_article_search', array( $this, 'articles' ) );
		add_action( 'wp_ajax_cbc_save_supplier', array( $this, 'save' ) );
		add_action( 'wp_ajax_cbc_custom_keys', array( $this, 'custom_keys' ) );
		add_action( 'wp_ajax_cbc_custom_sources', array( $this, 'custom_sources' ) );
		add_action( 'wp_ajax_cbc_wizard_sku_review', array( $this, 'sku_review' ) );
		add_action( 'wp_ajax_cbc_wizard_stock_preview', array( $this, 'stock_preview' ) );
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
		return array(
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'nonce'         => wp_create_nonce( self::NONCE ),
			'resume'        => self::resume(),
			'wooCategories' => self::woo_categories(),
			'wooTargets'    => Targets::menu(),
			'margin'        => Settings::pricing()['margin'],
			'brandMargin'   => License::allows_brand_margin(),
			'articleMargin' => License::allows_article_margin(),
			'articleTerm'    => Articles::MIN_TERM,
			'customKeys'     => self::saved_custom_keys(),
			'texts'          => array(
				'sending'        => __( 'Šaljem podatke na server…', 'connect-by-code' ),
				'checking'       => __( 'Provjeravam vezu s dobavljačem…', 'connect-by-code' ),
				'required'       => __( 'Ispuni označena polja.', 'connect-by-code' ),
				'network'        => __( 'Veza sa serverom je prekinuta. Pokušaj ponovo.', 'connect-by-code' ),
				'timeout'        => __( 'Provjera još traje na serveru. Možeš zatvoriti stranicu, dohvat se nastavlja sam.', 'connect-by-code' ),
				/* translators: 1: supplier name, 2: time */
				'waitDown'       => __( '%1$s trenutačno nije dostupan. Sljedeći pokušaj povezivanja u %2$s.', 'connect-by-code' ),
				/* translators: 1: supplier name, 2: time */
				'waitTurn'       => __( '%1$s prima sljedeći poziv u %2$s. Povezivanje tada kreće samo.', 'connect-by-code' ),
				'waitLeave'      => __( 'Stranicu možeš napustiti, povezivanje se nastavlja u pozadini. Stanje je i pod „Nedovršene veze”.', 'connect-by-code' ),
				'alsoWait'       => __( 'ALSO prima jedan pokušaj povezivanja unutar sat vremena. Pokušajte ponovo za %d min.', 'connect-by-code' ),
				'catalogQueued'  => __( 'Server priprema preuzimanje kataloga…', 'connect-by-code' ),
				'retry'          => __( 'Pokušaj ponovo', 'connect-by-code' ),
				'redownload'     => __( 'Preuzmi ponovo', 'connect-by-code' ),
				'catalogSlow'    => __( 'Preuzimanje traje dulje nego obično. Možeš zatvoriti stranicu i vratiti se kasnije, server nastavlja sam.', 'connect-by-code' ),
				'itemFieldsLoading' => __( 'Učitavam polja detalja artikla…', 'connect-by-code' ),
				'itemFieldsMissing' => __( 'Polja detalja artikla trenutačno nisu dostupna. Možeš nastaviti s ostalim poljima; pojavit će se nakon sljedećeg osvježavanja kataloga.', 'connect-by-code' ),
				'itemFieldsSlow'    => __( 'Polja detalja artikla još se učitavaju u pozadini. Možeš nastaviti; pojavit će se kad ponovno otvoriš polja.', 'connect-by-code' ),
				'auto'           => __( 'Automatski', 'connect-by-code' ),
				'autoHint'       => __( 'Stvara istu kategoriju u WooCommerceu', 'connect-by-code' ),
				'available'      => __( 'dostupno', 'connect-by-code' ),
				'on_request'     => __( 'na upit', 'connect-by-code' ),
				'noBrand'        => __( 'Bez brenda', 'connect-by-code' ),
				'noCategories'   => __( 'Odaberi barem jednu kategoriju s artiklima.', 'connect-by-code' ),
				'noMatches'      => __( 'Nijedna kategorija ne odgovara pretrazi.', 'connect-by-code' ),
				'noBrandMatches' => __( 'Nijedan brend ne odgovara pretrazi.', 'connect-by-code' ),
				'loadingBrands'  => __( 'Učitavam brendove iz odabranih kategorija…', 'connect-by-code' ),
				'skip'           => __( '— Ne preuzimaj —', 'connect-by-code' ),
				/* translators: %s: list of destinations */
				'createNeeds'    => __( 'Novi proizvodi se neće stvarati dok nisu mapirani: %s. Proizvodi koji su već u trgovini i dalje se ažuriraju.', 'connect-by-code' ),
				'identityNeeded' => __( 'Mapiraj polje na SKU: po njemu se proizvodi ovog dobavljača razlikuju. Kasnije SKU možeš preuzimati i iz drugog polja.', 'connect-by-code' ),
				'priceCatalog'   => __( 'Osvježava se s katalogom, ne u prolazu cijena i zaliha.', 'connect-by-code' ),
				'skuChecking'    => __( 'Provjeravam SKU proizvoda u trgovini…', 'connect-by-code' ),
				'productFields'  => __( 'Polja proizvoda', 'connect-by-code' ),
				'attributes'     => __( 'Atributi', 'connect-by-code' ),
				'taxonomies'     => __( 'Taksonomije', 'connect-by-code' ),
				'acf'            => __( 'ACF', 'connect-by-code' ),
				/* translators: %s: name of a WooCommerce destination whose plugin or license right is gone. */
				'unavailable'    => __( '%s (nedostupno)', 'connect-by-code' ),
				'searchTargets'  => __( 'Pretraži polja...', 'connect-by-code' ),
				'noTargets'      => __( 'Nema polja.', 'connect-by-code' ),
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
	 * POST cbc_supplier, credentials[slug][field], file uploads.
	 */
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
	 * POST cbc_supplier, key: what SKU from that field would change on the products in the shop. Reads only.
	 */
	public function sku_review(): void {
		$supplier = $this->supplier();
		$key      = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		try {
			$review = \ConnectByCode\Hub\Api\Catalog::sku_review( $supplier['id'], $key );
		} catch ( \ConnectByCode\Hub\Http_Error $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		wp_send_json_success( $review + array( 'admin' => current_user_can( Admin::ADMIN ) ) );
	}

	/**
	 * POST cbc_supplier, fields, rules and categories as JSON: what stock rules not saved yet would give.
	 * Reads only; the saved settings stay as they are.
	 */
	public function stock_preview(): void {
		$supplier = $this->supplier();
		$fields   = $this->json( 'fields' );

		try {
			$preview = \ConnectByCode\Hub\Api\Catalog::stock_preview(
				$supplier['id'],
				is_array( $fields ) ? $fields : array(),
				$this->json( 'rules' ),
				self::category_ids( $this->json( 'categories' ) )
			);
		} catch ( \ConnectByCode\Hub\Http_Error $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}

		wp_send_json_success( $preview );
	}

	/**
	 * POST cbc_supplier, categories as a JSON list. JSON keeps large choices under max_input_vars.
	 */
	public function brands(): void {
		$supplier = $this->supplier();
		// The field mapped to Brand on the Polja tab, also before the first save (2.1.8).
		$field    = isset( $_POST['brand_field'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['brand_field'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().
		$brands   = Catalog::brands( $supplier['id'], self::category_ids( $this->json( 'categories' ) ), $field );

		if ( is_wp_error( $brands ) ) {
			$this->fail( $brands );
		}

		wp_send_json_success( array( 'brands' => $brands ) );
	}

	/**
	 * POST cbc_supplier, settings as JSON: categories, woo, fields, and margins, which stay in the shop.
	 */
	public function save(): void {
		$supplier = $this->supplier();
		$raw      = $this->json( 'settings' );
		// Destinations the mapping has now: one whose plugin or license right is gone stays saved (Targets::accepts()).
		$current  = Catalog::get( $supplier['id'] );
		$saved    = array();

		foreach ( is_array( $current ) ? (array) ( $current['settings']['fields'] ?? array() ) : array() as $target ) {
			$saved = array_merge( $saved, array_map( 'strval', (array) $target ) );
		}

		$woo    = array();
		$fields = array();

		foreach ( is_array( $raw['woo'] ?? null ) ? $raw['woo'] : array() as $category => $term ) {
			$id = Catalog::category_id( $category );

			if ( '' !== $id && absint( $term ) > 0 && term_exists( absint( $term ), 'product_cat' ) ) {
				$woo[ $id ] = absint( $term );
			}
		}

		foreach ( is_array( $raw['fields'] ?? null ) ? $raw['fields'] : array() as $key => $target ) {
			$key  = sanitize_key( (string) $key );
			$list = array();

			foreach ( is_array( $target ) ? $target : array( $target ) as $item ) {
				$item = sanitize_key( is_scalar( $item ) ? (string) $item : '' );

				if ( Targets::accepts( $item, $saved ) && ! in_array( $item, $list, true ) ) {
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

		// Stock rules (2.1.7): checked and normalized by the catalog (Stock_Rules::clean()), kept when not sent.
		if ( is_array( $raw['stock_rules'] ?? null ) ) {
			$settings['stock_rules'] = $raw['stock_rules'];
		}

		// VAT and rounding of the selling and sale price (2.1.8), kept when not sent.
		if ( is_array( $raw['price_options'] ?? null ) ) {
			$settings['price_options'] = \ConnectByCode\Pricing\Price_Way::options( $raw['price_options'] );
		}

		// Names of the attributes "Atribut proizvoda" makes (2.1.8), kept when not sent.
		$names = \ConnectByCode\Suppliers\Catalog::attribute_names( $raw['attribute_names'] ?? null );

		if ( null !== $names ) {
			$settings['attribute_names'] = $names;
		}

		// New SKUs on the products already in the shop: only an administrator confirms it (after the review).
		if ( ! empty( $raw['sku_apply'] ) && current_user_can( Admin::ADMIN ) ) {
			$settings['sku_apply'] = true;
		}

		// The shop confirmed the new source of same-named catalog and joined-source fields (2.1.8).
		if ( ! empty( $raw['confirm_sources'] ) ) {
			$settings['confirm_sources'] = true;
		}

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

		// The mapping before this save: a change of where stock goes alone writes price and stock again, not content.
		$hub    = \ConnectByCode\Hub\Connections::find( $supplier['id'] );
		$before = null === $hub ? array() : json_decode( (string) ( $hub['settings'] ?? '' ), true );
		$before = is_array( $before ) ? $before : array();

		$saved = Catalog::save( $supplier['id'], $settings );

		if ( is_wp_error( $saved ) ) {
			$this->fail( $saved );
		}

		$added = null === Sources::get( $supplier['id'] );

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
			'label'              => $supplier['label'],
			'logo'               => $logo,
			'connection'         => $supplier['connection'],
			'products'           => $saved['products'],
			'categories'         => $saved['categories'],
			'catalog_categories' => $saved['catalog_categories'],
			'saved_at'           => time(),
		);

		Sources::save( $supplier['id'], $source );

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

		$hub   = \ConnectByCode\Hub\Connections::find( $supplier['id'] );
		$after = null === $hub ? array() : json_decode( (string) ( $hub['settings'] ?? '' ), true );

		// A confirmed new SKU for the products in the shop: only their SKU changes, in the background (Sku_Apply).
		$applied = ! $added && is_array( $after ) && '' !== (string) ( $after['sku_apply'] ?? '' ) && (string) ( $before['sku_apply'] ?? '' ) !== (string) $after['sku_apply'];

		if ( $applied ) {
			Sku_Apply::start( $supplier['id'] );
		}

		if ( $remap && array() !== $before && is_array( $after ) && Import::stock_mapping_only( $before, $after ) ) {
			Import::request_offers_rewrite( $supplier['id'] );
		} elseif ( $remap ) {
			Import::request_rewrite( $supplier['id'] );
		}

		Import::remember_content_fingerprint( $supplier['id'], $settings['fields'], $settings['woo'], $variations );

		// Stock mapped again after the removed "Zaliha" (2.1.7): prices owed meanwhile are worked out now. A
		// supplier the shop paused waits for "Nastavi rad".
		if ( ! $added && \ConnectByCode\Suppliers\Slots::active( $supplier['id'] ) ) {
			\ConnectByCode\Pricing\Repricer::resume( $supplier['id'] );
		}

		$skip = isset( $_POST['skip_import'] ) && '1' === (string) wp_unslash( $_POST['skip_import'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		if ( $added ) {
			Import::reset_story( $supplier['id'] );

			Log::add(
				'supplier.added',
				$supplier['id'],
				sprintf(
					/* translators: 1: chosen categories, 2: products in them */
					$skip
						? __( 'Kategorija u odabiru: %1$s, artikala: %2$s. Uvoz čeka raspored.', 'connect-by-code' )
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

		// Other VAT or rounding of the supplier's own selling or sale price: its prices are worked out again from
		// the stored offers (2.1.8), with no request to the supplier.
		$options = static fn ( array $settings ): string => (string) wp_json_encode( \ConnectByCode\Pricing\Price_Way::options( $settings['price_options'] ?? null ) );

		if ( ! $added && is_array( $after ) && $options( $before ) !== $options( $after ) ) {
			$repriced = true;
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

			// The list of sources (2.1.8) goes as JSON, checked source by source by the catalog (Custom::prepare()).
			if ( 'sources' === $field['type'] ) {
				$value = is_scalar( $posted[ $name ] ?? null ) ? (string) $posted[ $name ] : '';

				if ( strlen( $value ) > 4 * MB_IN_BYTES ) {
					return new \WP_Error( 'sources', __( 'Izvori podataka su preveliki.', 'connect-by-code' ) );
				}

				$credentials[ $name ] = $value;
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

		if ( 'connected' === $connection['status'] ) {
			$message = sprintf(
				/* translators: %s: supplier name */
				__( 'Veza s dobavljačem %s je uspostavljena.', 'connect-by-code' ),
				$supplier['label']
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
			'progress' => max( 0, min( 100, (int) ( $connection['progress'] ?? 0 ) ) ),
			'retry_at' => (int) ( $connection['retry_at'] ?? 0 ),
			'waiting'  => (int) ( $connection['waiting_until'] ?? 0 ),
			'at'       => (int) ( $connection['waiting_until'] ?? 0 ) > 0 ? wp_date( 'H:i', (int) $connection['waiting_until'] ) : '',
			'label'    => (string) $supplier['label'],
			'detail'   => (string) ( $connection['detail'] ?? '' ),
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

		// Only the roles sent change (2.1.8: the Kategorije tab sends the categories field alone).
		foreach ( array( 'sku', 'name', 'price', 'category', 'brand', 'stock' ) as $role ) {
			if ( isset( $_POST[ $role ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().
				$map[ $role ] = sanitize_key( wp_unslash( (string) $_POST[ $role ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}

		$body = \ConnectByCode\Hub\Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier['id'] ) . '/keys', $map, 20 );

		if ( is_wp_error( $body ) ) {
			$this->fail( $body );
		}

		wp_send_json_success( array( 'ok' => true ) );
	}

	/**
	 * POST cbc_supplier, optional check=<source id>: the saved sources of an own supplier and whether its
	 * catalog is being prepared; with check, that one source is downloaded again first (2.1.8).
	 */
	public function custom_sources(): void {
		$supplier = $this->supplier();

		if ( ! Custom::is( $supplier['id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač nema izvore.', 'connect-by-code' ) ) );
		}

		$check = isset( $_POST['check'] ) ? sanitize_key( wp_unslash( (string) $_POST['check'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in supplier().

		if ( '' !== $check ) {
			$body = \ConnectByCode\Hub\Hub_Client::request( 'POST', '/v1/connections/' . rawurlencode( $supplier['id'] ) . '/sources/' . rawurlencode( $check ) . '/check', array(), 20 );

			if ( is_wp_error( $body ) ) {
				$this->fail( $body );
			}
		}

		$hub = \ConnectByCode\Hub\Connections::find( $supplier['id'] );

		wp_send_json_success(
			array(
				'sources' => Custom::sources_view( $supplier['id'] ) ?? array(),
				'busy'    => null !== $hub && \ConnectByCode\Hub\Catalog\Catalogs::busy( (int) $hub['id'] ),
			)
		);
	}

	/**
	 * @return never
	 */
	private function fail( \WP_Error $error ): void {
		wp_send_json_error(
			array(
				'code'    => (string) $error->get_error_code(),
				'message' => $error->get_error_message(),
			)
		);
	}
}