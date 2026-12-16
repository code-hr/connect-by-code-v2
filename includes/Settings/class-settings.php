<?php
/**
 * Shop-wide rules: who may open the plugin, what imports do with products, prices, whose offer goes on
 * a product several suppliers carry, the schedule a new supplier starts with, who gets notices, and
 * whether deleting the plugin takes its data along.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Settings;

use ConnectByCode\Import\Offers;
use ConnectByCode\Pricing\Calculator;

defined( 'ABSPATH' ) || exit;

class Settings {

	/** Granted on the fly to administrators and the chosen role, so no role is ever rewritten. */
	public const CAPABILITY = 'cbc_manage';

	public const LEAVE  = 'leave';
	public const DRAFT  = 'draft';
	public const TRASH  = 'trash';
	public const DELETE = 'delete';
	public const OUT    = 'outofstock';

	/** A product that was in the shop before the plugin takes the supplier price and stock. */
	public const PRIOR_PRICES = 'prices';

	/** A product that was in the shop before the plugin is led like one the plugin imported. */
	public const PRIOR_ADOPT = 'adopt';

	/** Seconds between full catalog refreshes on the server. */
	public const CATALOG_EVERY = array( 43200, 86400, 604800 );

	/** Seconds between price and stock refreshes on the server. */
	public const OFFERS_EVERY = array( 3600, 7200, 21600 );

	public const OPTION = 'cbc_settings';

	/** Set once the merchant saves the settings page, so the first-run notice can leave. */
	private const CONFIRMED = 'cbc_settings_confirmed';

	private const DEFAULTS = array(
		'role'           => 'administrator',
		'create_new'     => true,
		'product_status' => 'publish',
		'skip_no_stock'     => true,
		'stock_mode'        => 'status',
		'import_on_request' => false,
		'on_request_status' => 'instock',
		'skip_no_image'     => true,
		'out_of_stock'   => self::DRAFT,
		'missing'        => self::DRAFT,
		'excluded'       => self::DELETE,
		'paused'         => self::DRAFT,
		'margin'         => 15.0,
		'min_profit'     => 0.0,
		'vat'            => 25.0,
		'rounding'       => Calculator::NONE,
		'ean_rule'       => Offers::CHEAPEST,
		'prior'          => self::LEAVE,
		'catalog_every'  => 43200,
		'offers_every'   => 7200,
		'notify'         => true,
		'notify_email'   => '',
		'erase'          => false,
	);

	/** Addresses kept for notices. */
	private const MAX_RECIPIENTS = 10;

	private const PRICING = array( 'margin', 'min_profit', 'vat', 'rounding' );

	/** @var array<string, mixed>|null */
	private static ?array $cache = null;

	public static function register(): void {
		add_filter( 'user_has_cap', array( self::class, 'grant' ), 10, 4 );
	}

	/**
	 * @param array<string, bool> $allcaps
	 * @param array<int, string>  $caps
	 * @param array<int, mixed>   $args
	 * @param \WP_User            $user
	 * @return array<string, bool>
	 */
	public static function grant( $allcaps, $caps, $args, $user ): array {
		$allcaps = (array) $allcaps;

		if ( ! in_array( self::CAPABILITY, (array) $caps, true ) || ! $user instanceof \WP_User ) {
			return $allcaps;
		}

		if ( ! empty( $allcaps['manage_options'] ) || in_array( self::get()['role'], (array) $user->roles, true ) ) {
			$allcaps[ self::CAPABILITY ] = true;
		}

		return $allcaps;
	}

	/**
	 * @return array{role: string, create_new: bool, product_status: string, skip_no_stock: bool, stock_mode: string, import_on_request: bool, on_request_status: string, skip_no_image: bool, out_of_stock: string, missing: string, excluded: string, paused: string, margin: float, min_profit: float, vat: float, rounding: string, ean_rule: string, prior: string, catalog_every: int, offers_every: int, notify: bool, notify_email: string, erase: bool}
	 */
	public static function get(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::clean( is_array( $stored ) ? $stored : array() );
		}

		return self::$cache;
	}

	/**
	 * Read again on the next get() (a background job after a setting changed in another request).
	 */
	public static function reread(): void {
		self::$cache = null;
	}

	/**
	 * Rules the hub uses to decide which new products a shop has not linked yet are worth sending.
	 *
	 * @return array{create_new: bool, skip_no_stock: bool, import_on_request: bool}
	 */
	public static function intake(): array {
		$settings = self::get();

		return array(
			'create_new'        => ! empty( $settings['create_new'] ),
			'skip_no_stock'     => ! empty( $settings['skip_no_stock'] ),
			'import_on_request' => ! empty( $settings['import_on_request'] ),
		);
	}

	/**
	 * Keeps the keys that were not sent as they are.
	 *
	 * @param array<string, mixed> $changes
	 * @return bool Whether the price rules changed, the rule for the winning offer too.
	 */
	public static function save( array $changes ): bool {
		$before = self::get();
		$after  = self::clean( array_merge( $before, $changes ) );

		update_option( self::OPTION, $after );
		self::$cache = $after;
		update_option( self::CONFIRMED, 1, false );

		return self::pricing_of( $before ) !== self::pricing_of( $after ) || $before['ean_rule'] !== $after['ean_rule'];
	}

	/**
	 * @return array{margin: float, min_profit: float, vat: float, rounding: string}
	 */
	public static function pricing(): array {
		return self::pricing_of( self::get() );
	}

	/**
	 * The settings page was saved at least once.
	 */
	public static function confirmed(): bool {
		return '1' === (string) get_option( self::CONFIRMED, '' );
	}

	/**
	 * Where notices go: the saved addresses, or the site's admin e-mail.
	 *
	 * @return list<string>
	 */
	public static function recipients(): array {
		$saved = self::get()['notify_email'];

		if ( '' !== $saved ) {
			return explode( ', ', $saved );
		}

		$admin = (string) get_option( 'admin_email' );

		return is_email( $admin ) ? array( $admin ) : array();
	}

	/**
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			'publish' => __( 'Objavljeno', 'connect-by-code' ),
			'draft'   => __( 'Skica', 'connect-by-code' ),
		);
	}

	/**
	 * How Woo receives stock: status only, or quantity when the supplier sends pieces.
	 *
	 * @return array<string, string>
	 */
	public static function stock_modes(): array {
		return array(
			'status'   => __( 'Samo status', 'connect-by-code' ),
			'quantity' => __( 'Količinu zalihe', 'connect-by-code' ),
		);
	}

	/**
	 * Woo stock status for supplier products listed only on request.
	 *
	 * @return array<string, string>
	 */
	public static function on_request_statuses(): array {
		return array(
			'instock'     => __( 'Na zalihi', 'connect-by-code' ),
			'onbackorder' => __( 'U procesu nabave', 'connect-by-code' ),
		);
	}

	/**
	 * For products out of stock and products the supplier dropped.
	 *
	 * @return array<string, string>
	 */
	public static function hide_actions(): array {
		return array(
			self::LEAVE => __( 'Ostavi kako je', 'connect-by-code' ),
			self::DRAFT => __( 'Postavi kao skicu', 'connect-by-code' ),
			self::TRASH => __( 'Premjesti u smeće', 'connect-by-code' ),
		);
	}

	/**
	 * For products whose category or brand left the shop's choice.
	 *
	 * @return array<string, string>
	 */
	public static function excluded_actions(): array {
		return array(
			self::LEAVE  => __( 'Zadrži, bez ažuriranja', 'connect-by-code' ),
			self::DRAFT  => __( 'Prebaci u skicu', 'connect-by-code' ),
			self::DELETE => __( 'Trajno obriši', 'connect-by-code' ),
		);
	}

	/**
	 * For products of a supplier that is paused. They come back with the full import once it works again.
	 *
	 * @return array<string, string>
	 */
	public static function paused_actions(): array {
		return array(
			self::LEAVE => __( 'Ostavi kako je', 'connect-by-code' ),
			self::OUT   => __( 'Označi da nije na stanju', 'connect-by-code' ),
			self::DRAFT => __( 'Postavi kao skicu', 'connect-by-code' ),
			self::TRASH => __( 'Premjesti u smeće', 'connect-by-code' ),
		);
	}

	/**
	 * @return array<int, string>
	 */
	public static function catalog_intervals(): array {
		return array_combine(
			self::CATALOG_EVERY,
			array( __( '2× dnevno', 'connect-by-code' ), __( '1× dnevno', 'connect-by-code' ), __( 'Tjedno', 'connect-by-code' ) )
		);
	}

	/**
	 * @return array<int, string>
	 */
	public static function offer_intervals(): array {
		return array_combine(
			self::OFFERS_EVERY,
			array( __( 'Svaki sat', 'connect-by-code' ), __( 'Svaka 2 sata', 'connect-by-code' ), __( '4× dnevno', 'connect-by-code' ) )
		);
	}

	/**
	 * @return array<string, string> Role => name.
	 */
	/**
	 * What an import does with a product the shop already had. The lines are the text under each choice.
	 *
	 * @return array<string, array{label: string, lines: list<string>}>
	 */
	public static function prior_choices(): array {
		return array(
			self::LEAVE        => array(
				'label' => __( 'Ostavi ih', 'connect-by-code' ),
				'lines' => array(
					__( 'Isti SKU: stari proizvod ostaje kakav jest. Novi se ne stvara i ništa se na starom ne mijenja.', 'connect-by-code' ),
					__( 'Isti EAN, drugi SKU: isto. Stari ostaje, drugi proizvod s tim barkodom se ne otvara.', 'connect-by-code' ),
					__( 'Nema poklapanja: artikl dobavljača dobije svoj novi proizvod, ako je uključeno stvaranje novih.', 'connect-by-code' ),
				),
			),
			self::PRIOR_PRICES => array(
				'label' => __( 'Poveži cijenu i zalihu', 'connect-by-code' ),
				'lines' => array(
					__( 'Isti SKU: taj proizvod ostaje. Naziv, opisi, slike, kategorija i njegov SKU se ne mijenjaju. Cijena s maržom i zaliha od tada dolaze od dobavljača. Ostaje označeno „Ažuriraj samo zalihe i cijenu”.', 'connect-by-code' ),
					__( 'Isti EAN, drugi SKU: veže se taj stari proizvod. Njegov SKU ostaje, sadržaj se ne dira, a cijena i zaliha dolaze od dobavljača. Drugi proizvod se ne otvara.', 'connect-by-code' ),
					__( 'Nema poklapanja: artikl dobije svoj novi proizvod, ako je uključeno stvaranje novih.', 'connect-by-code' ),
				),
			),
			self::PRIOR_ADOPT  => array(
				'label' => __( 'Poveži i vodi kao uvezene', 'connect-by-code' ),
				'lines' => array(
					__( 'Isti SKU: taj proizvod dobije naziv, opise, slike, kategoriju, cijenu i zalihu od dobavljača. SKU koji već ima ostaje. Dalje vrijede pravila za nestanak iz kataloga i za zalihu.', 'connect-by-code' ),
					__( 'Isti EAN, drugi SKU: isto na tom starom proizvodu. Njegov SKU se ne zamjenjuje SKU-om dobavljača. Drugi proizvod se ne otvara.', 'connect-by-code' ),
					__( 'Nema poklapanja: artikl dobije svoj novi proizvod, sa SKU-om dobavljača, ako je uključeno stvaranje novih.', 'connect-by-code' ),
				),
			),
		);
	}

	public static function roles(): array {
		$roles = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[ (string) $slug ] = translate_user_role( (string) $name );
		}

		return $roles;
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function clean( array $raw ): array {
		$out = self::DEFAULTS;

		foreach ( array( 'create_new', 'skip_no_stock', 'import_on_request', 'skip_no_image', 'notify', 'erase' ) as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$out[ $key ] = (bool) $raw[ $key ];
			}
		}

		foreach ( array( 'margin', 'min_profit', 'vat' ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
				$out[ $key ] = round( min( 10000.0, max( 0.0, (float) str_replace( ',', '.', (string) $raw[ $key ] ) ) ), 4 );
			}
		}

		$out['role']           = self::pick( $raw['role'] ?? null, array_keys( self::roles() ), $out['role'] );
		$out['product_status']     = self::pick( $raw['product_status'] ?? null, array_keys( self::statuses() ), $out['product_status'] );
		$out['stock_mode']         = self::pick( $raw['stock_mode'] ?? null, array_keys( self::stock_modes() ), $out['stock_mode'] );
		$out['on_request_status']  = self::pick( $raw['on_request_status'] ?? null, array_keys( self::on_request_statuses() ), $out['on_request_status'] );
		$out['out_of_stock']   = self::pick( $raw['out_of_stock'] ?? null, array_keys( self::hide_actions() ), $out['out_of_stock'] );
		$out['missing']        = self::pick( $raw['missing'] ?? null, array_keys( self::hide_actions() ), $out['missing'] );
		$out['excluded']       = self::pick( $raw['excluded'] ?? null, array_keys( self::excluded_actions() ), $out['excluded'] );
		$out['paused']         = self::pick( $raw['paused'] ?? null, array_keys( self::paused_actions() ), $out['paused'] );
		$out['rounding']       = self::pick( $raw['rounding'] ?? null, array_keys( Calculator::roundings() ), $out['rounding'] );
		$out['ean_rule']       = self::pick( $raw['ean_rule'] ?? null, array_keys( Offers::rules() ), $out['ean_rule'] );
		$out['prior']          = self::pick( $raw['prior'] ?? null, array_keys( self::prior_choices() ), $out['prior'] );
		$out['catalog_every']  = (int) self::pick( (int) ( $raw['catalog_every'] ?? 0 ), self::CATALOG_EVERY, $out['catalog_every'] );
		$out['offers_every']   = (int) self::pick( (int) ( $raw['offers_every'] ?? 0 ), self::OFFERS_EVERY, $out['offers_every'] );
		$out['notify_email']   = self::emails( $raw['notify_email'] ?? '' );

		return $out;
	}

	/**
	 * Valid addresses from a list separated by commas, semicolons or spaces.
	 *
	 * @param mixed $raw
	 */
	private static function emails( $raw ): string {
		$emails = array();

		foreach ( preg_split( '/[\s,;]+/', is_string( $raw ) ? $raw : '', -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $part ) {
			$email = sanitize_email( $part );

			if ( is_email( $email ) ) {
				$emails[ strtolower( $email ) ] = $email;
			}
		}

		return implode( ', ', array_slice( array_values( $emails ), 0, self::MAX_RECIPIENTS ) );
	}

	/**
	 * @param mixed      $value
	 * @param list<mixed> $choices
	 * @param mixed      $fallback
	 * @return mixed
	 */
	private static function pick( $value, array $choices, $fallback ) {
		return in_array( $value, $choices, true ) ? $value : $fallback;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array{margin: float, min_profit: float, vat: float, rounding: string}
	 */
	private static function pricing_of( array $settings ): array {
		return array_intersect_key( $settings, array_flip( self::PRICING ) );
	}
}
