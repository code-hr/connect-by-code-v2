<?php
/**
 * Remote license. A stored row counts only when connect.code.hr signed it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\License;

use ConnectByCode\Logs\Log_Store;
use ConnectByCode\Support\Crypto;

defined( 'ABSPATH' ) || exit;

class License_Service {

	public const OPTION = 'cbc_license';
	public const PLAN   = 'Pro';

	/**
	 * Ed25519 public key. The private key stays on connect.code.hr.
	 */
	public const PUBLIC_KEY = 'cuqYcW0gUA3SfSl5DyzxNfRtOEdhSfWWht9QZhcF31w=';

	public const SITES_LIMIT     = 1;
	public const SKU_LIMIT       = 50000;
	public const SUPPLIERS_LIMIT = 4;

	public const STATUS_NONE    = 'none';
	public const STATUS_ACTIVE  = 'active';
	public const STATUS_EXPIRED = 'expired';

	private const POSTED_TRANSIENT = 'cbc_license_posted_';

	private const MONTHS = array(
		1  => 'siječnja',
		2  => 'veljače',
		3  => 'ožujka',
		4  => 'travnja',
		5  => 'svibnja',
		6  => 'lipnja',
		7  => 'srpnja',
		8  => 'kolovoza',
		9  => 'rujna',
		10 => 'listopada',
		11 => 'studenoga',
		12 => 'prosinca',
	);

	/**
	 * @return array{key: string, status: string, activated_at: int, expires_at: int, plan: string}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$key = self::plain_key( $stored );

		if ( '' === $key ) {
			return array();
		}

		return array(
			'key'             => $key,
			'status'          => self::STATUS_EXPIRED === ( $stored['status'] ?? '' ) ? self::STATUS_EXPIRED : self::STATUS_ACTIVE,
			'activated_at'    => (int) ( $stored['activated_at'] ?? 0 ),
			'expires_at'      => (int) ( $stored['expires_at'] ?? 0 ),
			'plan'            => '' !== (string) ( $stored['plan'] ?? '' ) ? (string) $stored['plan'] : self::PLAN,
			'suppliers_limit' => (int) ( $stored['suppliers_limit'] ?? self::SUPPLIERS_LIMIT ),
			'allows_ean'      => ! empty( $stored['allows_ean'] ),
			'allows_offers'   => ! empty( $stored['allows_offers'] ),
			'checked_at'      => (int) ( $stored['checked_at'] ?? 0 ),
			'last_ok_at'      => (int) ( $stored['last_ok_at'] ?? 0 ),
			'host'            => (string) ( $stored['host'] ?? '' ),
			'issued_at'       => (int) ( $stored['issued_at'] ?? 0 ),
			'signature'       => (string) ( $stored['signature'] ?? '' ),
		);
	}

	public static function has_license(): bool {
		return array() !== self::get();
	}

	public static function is_expired(): bool {
		$data = self::get();

		if ( array() === $data ) {
			return false;
		}

		$expires = (int) $data['expires_at'];

		return $expires > 0 && $expires < time();
	}

	public static function is_active(): bool {
		$data = self::get();

		if ( array() === $data || self::STATUS_ACTIVE !== $data['status'] || self::is_expired() ) {
			return false;
		}

		return self::signature_ok( $data );
	}

	public static function plan_slug(): string {
		if ( ! self::is_active() ) {
			return '';
		}

		return strtolower( (string) ( self::get()['plan'] ?? '' ) );
	}

	public static function allows_brand_margin(): bool {
		return in_array( self::plan_slug(), array( 'pro', 'business' ), true );
	}

	public static function allows_article_margin(): bool {
		return 'business' === self::plan_slug();
	}

	public static function lock_message(): string {
		if ( self::is_expired() ) {
			return __( 'Licenca je istekla.', 'connect-by-code' );
		}

		return __( 'Upiši licencni ključ prije nastavka.', 'connect-by-code' );
	}

	public static function status(): string {
		if ( ! self::has_license() ) {
			return self::STATUS_NONE;
		}

		return self::is_active() ? self::STATUS_ACTIVE : self::STATUS_EXPIRED;
	}

	public static function normalize( string $key ): string {
		$key = strtoupper( trim( $key ) );
		$key = (string) preg_replace( '/\s+/', '', $key );

		return $key;
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function activate( string $key ) {
		$key = self::normalize( $key );

		if ( '' === $key ) {
			return new \WP_Error( 'cbc_license_empty', __( 'Unesi licencni ključ.', 'connect-by-code' ) );
		}

		$remote = self::remote( 'activate', $key );

		if ( is_wp_error( $remote ) ) {
			return $remote;
		}

		if ( ! self::signature_ok( self::signed_view( $key, $remote ) ) ) {
			return new \WP_Error( 'cbc_license_offline', __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		self::store_remote( $key, $remote, time() );

		return true;
	}

	public static function deactivate(): void {
		delete_option( self::OPTION );
	}

	public static function remember_posted_key( string $key ): void {
		set_transient( self::POSTED_TRANSIENT . get_current_user_id(), $key, MINUTE_IN_SECONDS );
	}

	public static function take_posted_key(): string {
		$name  = self::POSTED_TRANSIENT . get_current_user_id();
		$value = get_transient( $name );

		delete_transient( $name );

		return is_string( $value ) ? $value : '';
	}

	public static function mask_key( string $key, int $visible = 8 ): string {
		$length = strlen( $key );

		if ( $length <= $visible ) {
			return $key;
		}

		return substr( $key, 0, $visible ) . str_repeat( '•', $length - $visible );
	}

	public static function format_day( int $ts ): string {
		if ( $ts <= 0 ) {
			return '—';
		}

		$dt    = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( wp_timezone() );
		$month = self::MONTHS[ (int) $dt->format( 'n' ) ] ?? $dt->format( 'F' );

		return (int) $dt->format( 'j' ) . '. ' . $month . ' ' . $dt->format( 'Y' ) . '.';
	}

	public static function site_host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && '' !== $host ? $host : '—';
	}

	public static function page_url( array $args = array() ): string {
		$args['page'] = 'connect-by-code-license';

		return admin_url( 'admin.php?' . http_build_query( $args ) );
	}

	/**
	 * @param array{force_new_key?: bool, error?: string, flash?: bool, posted_key?: string, supplier_count?: int} $flags
	 * @return array<string, mixed>
	 */
	public static function view( array $flags = array() ): array {
		self::refresh_if_due( true );

		$data           = self::get();
		$has_license    = array() !== $data;
		$is_expired     = self::is_expired();
		$is_active      = self::is_active();
		$force_new_key  = ! empty( $flags['force_new_key'] );
		$error          = isset( $flags['error'] ) ? (string) $flags['error'] : '';
		$posted_key     = isset( $flags['posted_key'] ) ? (string) $flags['posted_key'] : '';
		$flash          = ! empty( $flags['flash'] );
		$key            = $has_license ? (string) $data['key'] : '';
		$activated_at   = $has_license ? (int) $data['activated_at'] : 0;
		$expires_at     = $has_license ? (int) $data['expires_at'] : 0;
		$activate_state = 'empty';
		$activate_alert = '';
		$activate_field = '';

		if ( 'empty' === $error ) {
			$activate_state = 'invalid';
			$activate_field = __( 'Unesi licencni ključ.', 'connect-by-code' );
		} elseif ( 'expired' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Licenca je istekla.', 'connect-by-code' );
			$activate_field = __( 'Licenca je istekla.', 'connect-by-code' );
		} elseif ( 'site' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Ključ je već vezan uz drugi webshop.', 'connect-by-code' );
			$activate_field = __( 'Ključ je već vezan uz drugi webshop.', 'connect-by-code' );
		} elseif ( 'local' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Licenca je već aktivna na drugom lokalnom serveru.', 'connect-by-code' );
			$activate_field = __( 'Licenca je već aktivna na drugom lokalnom serveru.', 'connect-by-code' );
		} elseif ( 'public' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Licenca radi samo na javnoj domeni.', 'connect-by-code' );
			$activate_field = __( 'Licenca radi samo na javnoj domeni.', 'connect-by-code' );
		} elseif ( 'offline' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' );
			$activate_field = __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' );
		} elseif ( 'invalid' === $error ) {
			$activate_state = 'invalid';
			$activate_alert = __( 'Licenca nije valjana. Provjeri licencni ključ i pokušaj ponovno.', 'connect-by-code' );
			$activate_field = __( 'Neispravan ili nepostojeći licencni ključ.', 'connect-by-code' );
		}

		$expires_label = '—';
		$days_left     = 0;

		if ( $is_expired ) {
			$expires_label = $expires_at > 0 ? self::format_day( $expires_at ) : '—';
		} elseif ( $expires_at > 0 ) {
			$expires_label = self::format_day( $expires_at );
			$days_left     = max( 0, (int) ceil( ( $expires_at - time() ) / DAY_IN_SECONDS ) );
		} elseif ( $has_license ) {
			$expires_label = __( 'Ne istječe', 'connect-by-code' );
		}

		$suppliers_used  = isset( $flags['supplier_count'] ) ? max( 0, (int) $flags['supplier_count'] ) : 0;
		$suppliers_limit = self::suppliers_limit();
		$plan_name       = $has_license ? strtolower( (string) $data['plan'] ) : '';
		$includes        = array(
			__( 'Automatska sinkronizacija kataloga, cijena i zaliha', 'connect-by-code' ),
			__( 'Odabir kategorija za uvoz', 'connect-by-code' ),
			__( 'Zadana marža i marža po kategorijama', 'connect-by-code' ),
		);

		if ( self::allows_brand_margin() ) {
			$includes[] = __( 'Postavljanje marže po brendu', 'connect-by-code' );
		}

		if ( self::allows_article_margin() ) {
			$includes[] = __( 'Postavljanje marže na pojedinačnom artiklu', 'connect-by-code' );
		}

		if ( 4 === $suppliers_limit ) {
			$includes[] = __( 'Uvoz sa sva 4 dobavljača', 'connect-by-code' );
		} elseif ( $suppliers_limit > 0 ) {
			$includes[] = sprintf(
				/* translators: %d: number of suppliers in the plan */
				__( 'Uvoz s %d dobavljača', 'connect-by-code' ),
				$suppliers_limit
			);
		}

		if ( $has_license && ! empty( $data['allows_ean'] ) ) {
			$includes[] = __( 'Isti barkod ostaje jedan artikl', 'connect-by-code' );
		}

		if ( $has_license && ! empty( $data['allows_offers'] ) ) {
			$includes[] = __( 'Odabir pobjednika za uvoz po EAN-u', 'connect-by-code' );
		}

		if ( 'business' === $plan_name ) {
			$includes[] = __( 'Prioritetna podrška', 'connect-by-code' );
		}

		if ( $suppliers_limit <= 0 ) {
			$suppliers_note = __( 'Neograničeno', 'connect-by-code' );
		} elseif ( $suppliers_used >= $suppliers_limit ) {
			$suppliers_note = __( 'Limit je dosegnut', 'connect-by-code' );
		} else {
			$suppliers_note = sprintf(
				/* translators: %d: supplier limit */
				_n( 'Limit: %d dobavljač', 'Limit: %d dobavljača', $suppliers_limit, 'connect-by-code' ),
				$suppliers_limit
			);
		}

		return array(
			'status'             => self::status(),
			'has_license'        => $has_license,
			'is_active'          => $is_active,
			'is_expired'         => $is_expired,
			'show_activate_form' => ! $has_license || $force_new_key,
			'force_new_key'      => $force_new_key,
			'new_key_url'        => self::page_url( array( 'cbc_new_key' => '1' ) ),
			'renew_url'          => self::renew_url(),
			'renew_error'        => 'renew' === $error ? __( 'Obnova nije uspjela. Pokušaj ponovo ili javi se na info@code.hr.', 'connect-by-code' ) : '',
			'license_url'        => self::page_url(),
			'key'                => $key,
			'key_masked'         => '' !== $key ? self::mask_key( $key ) : '',
			'plan'               => $has_license ? (string) $data['plan'] : self::PLAN,
			'activated_label'    => $activated_at > 0 ? self::format_day( $activated_at ) : '—',
			'expires_label'      => $expires_label,
			'days_left'          => $days_left,
			'site_host'          => self::site_host(),
			'activate_state'     => $activate_state,
			'activate_alert'     => $activate_alert,
			'activate_field'     => $activate_field,
			'posted_key'         => $posted_key,
			'license_flash'      => $flash && $is_active,
			'sites_used'         => 1,
			'sites_limit'        => self::SITES_LIMIT,
			'sku_used'           => self::product_count(),
			'sku_limit'          => self::SKU_LIMIT,
			'suppliers_used'     => $suppliers_used,
			'suppliers_limit'    => $suppliers_limit,
			'suppliers_note'     => $suppliers_note,
			'sync_30d'           => Log_Store::count_since( 30, array( 'catalog.ok', 'catalog.error' ) ),
			'includes'           => $includes,
		);
	}

	public static function format_usage( int $used, int $limit ): string {
		$used_label = number_format_i18n( $used );

		if ( $limit > 0 ) {
			return sprintf( '%s / %s', $used_label, number_format_i18n( $limit ) );
		}

		return sprintf( '%s / %s', $used_label, __( 'bez limita', 'connect-by-code' ) );
	}

	public static function format_usage_ratio( int $used, int $limit ): string {
		$used_label = number_format_i18n( $used );

		if ( $limit > 0 ) {
			return sprintf( '%s / %s', $used_label, number_format_i18n( $limit ) );
		}

		return sprintf( '%s / ∞', $used_label );
	}

	public static function sku_limit_reached(): bool {
		static $reached = null;

		if ( null === $reached ) {
			$reached = self::product_count() >= self::SKU_LIMIT;
		}

		return $reached;
	}

	private static function product_count(): int {
		if ( ! post_type_exists( 'product' ) ) {
			return 0;
		}

		$counts = wp_count_posts( 'product' );

		if ( ! $counts ) {
			return 0;
		}

		return (int) $counts->publish + (int) $counts->private;
	}

	public static function suppliers_limit(): int {
		$data = self::get();

		if ( array() === $data ) {
			return 0;
		}

		return max( 0, (int) ( $data['suppliers_limit'] ?? self::SUPPLIERS_LIMIT ) );
	}

	public static function supplier_limit_message(): string {
		return sprintf(
			/* translators: %d: supplier limit */
			__( 'Plan dopušta %d dobavljača. Viši plan ili dodatni dobavljač dogovara se na connect.code.hr.', 'connect-by-code' ),
			self::suppliers_limit()
		);
	}

	public static function allows_shared_barcode(): bool {
		$data = self::get();

		return array() !== $data && ! empty( $data['allows_ean'] ) && self::sync_allowed();
	}

	public static function allows_offer_rule(): bool {
		$data = self::get();

		return array() !== $data && ! empty( $data['allows_offers'] ) && self::sync_allowed();
	}

	public static function sync_allowed(): bool {
		if ( ! self::is_active() ) {
			return false;
		}

		$issued = (int) ( self::get()['issued_at'] ?? 0 );

		return $issued > 0 && ( time() - $issued ) <= 7 * DAY_IN_SECONDS;
	}

	/**
	 * One remote check when a sync is about to start and the signed stamp is stale.
	 */
	public static function refresh_for_sync(): void {
		self::refresh_if_due();
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function sync_block() {
		if ( self::sync_allowed() ) {
			return true;
		}

		if ( ! self::has_license() ) {
			return new \WP_Error( 'cbc_license_none', __( 'Upiši licencni ključ prije sinkronizacije.', 'connect-by-code' ) );
		}

		return new \WP_Error( 'cbc_license_expired', __( 'Licenca nije aktivna. Osvježavanje cijena stoji, artikli u shopu ostaju.', 'connect-by-code' ) );
	}

	private static function refresh_if_due( bool $force = false ): void {
		static $attempted = false;

		$data = self::get();

		if ( array() === $data ) {
			return;
		}

		$signed = self::signature_ok( $data );
		$issued = (int) ( $data['issued_at'] ?? 0 );

		if ( ! $force && $signed && $issued > 0 && ( time() - $issued ) < DAY_IN_SECONDS ) {
			return;
		}

		if ( ! $force && get_transient( 'cbc_license_refresh_hold' ) ) {
			return;
		}

		if ( ! $force && $attempted ) {
			return;
		}

		$attempted = true;
		$remote    = self::remote( 'check', (string) $data['key'] );

		if ( is_wp_error( $remote ) ) {
			$code = $remote->get_error_code();

			if ( 'cbc_license_invalid' === $code || 'cbc_license_expired' === $code || 'cbc_license_site' === $code || 'cbc_license_local' === $code ) {
				self::revoke();
			} else {
				set_transient( 'cbc_license_refresh_hold', 1, 15 * MINUTE_IN_SECONDS );
			}

			return;
		}

		if ( ! self::signature_ok( self::signed_view( (string) $data['key'], $remote ) ) ) {
			set_transient( 'cbc_license_refresh_hold', 1, 15 * MINUTE_IN_SECONDS );

			return;
		}

		delete_transient( 'cbc_license_refresh_hold' );

		self::store_remote( (string) $data['key'], $remote, (int) ( $data['activated_at'] ?? time() ) );
	}

	public static function renew_url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=cbc_license_renew' ), 'cbc_wizard', 'cbc_nonce' );
	}

	public static function hub_url( string $path = '/' ): string {
		return untrailingslashit( self::license_base() ) . '/' . ltrim( $path, '/' );
	}

	public static function portal_url(): string {
		return self::account_url();
	}

	public static function account_url(): string {
		$data = self::get();
		$key  = (string) ( $data['key'] ?? '' );

		if ( '' === $key ) {
			return self::hub_url( '/cjenik/' );
		}

		$response = wp_remote_post(
			self::hub_url( '/wp-json/cbc/v1/license/renew' ),
			array(
				'timeout' => 15,
				'body'    => array(
					'key'    => $key,
					'site'   => home_url( '/' ),
					'return' => self::page_url(),
				),
			)
		);

		if ( ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$url  = is_array( $body ) ? (string) ( $body['url'] ?? '' ) : '';

			if ( 200 === $code && '' !== $url ) {
				return $url;
			}
		}

		return self::hub_url( '/racun/?prikaz=licence' );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function remote( string $action, string $key ) {
		$url = self::license_base() . '/wp-json/cbc/v1/license/' . ( 'activate' === $action ? 'activate' : 'check' );

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'body'    => array(
					'key'  => $key,
					'site' => home_url( '/' ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'cbc_license_offline', __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( 404 === $code ) {
			return new \WP_Error( 'cbc_license_invalid', __( 'Licenca nije valjana. Provjeri licencni ključ i pokušaj ponovno.', 'connect-by-code' ) );
		}

		if ( 409 === $code && 'local' === (string) ( $data['error'] ?? '' ) ) {
			return new \WP_Error( 'cbc_license_local', __( 'Licenca je već aktivna na drugom lokalnom serveru.', 'connect-by-code' ) );
		}

		if ( 409 === $code && 'public' === (string) ( $data['error'] ?? '' ) ) {
			return new \WP_Error( 'cbc_license_public', __( 'Licenca radi samo na javnoj domeni.', 'connect-by-code' ) );
		}

		if ( 409 === $code ) {
			return new \WP_Error( 'cbc_license_site', __( 'Ključ je već vezan uz drugi webshop.', 'connect-by-code' ) );
		}

		if ( 403 === $code ) {
			return new \WP_Error( 'cbc_license_expired', __( 'Licenca je istekla.', 'connect-by-code' ) );
		}

		if ( 200 !== $code || empty( $data['ok'] ) ) {
			return new \WP_Error( 'cbc_license_offline', __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' ) );
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $remote
	 */
	private static function store_remote( string $key, array $remote, int $activated ): void {
		update_option(
			self::OPTION,
			array(
				'key'             => Crypto::encrypt( $key ),
				'status'          => self::STATUS_ACTIVE,
				'activated_at'    => $activated,
				'expires_at'      => (int) ( $remote['expires_at'] ?? 0 ),
				'plan'            => ucfirst( (string) ( $remote['plan'] ?? self::PLAN ) ),
				'suppliers_limit' => (int) ( $remote['suppliers'] ?? 1 ),
				'allows_ean'      => ! empty( $remote['ean'] ),
				'allows_offers'   => ! empty( $remote['offers'] ),
				'checked_at'      => time(),
				'last_ok_at'      => time(),
				'host'            => self::normalized_host(),
				'issued_at'       => (int) ( $remote['issued_at'] ?? 0 ),
				'signature'       => (string) ( $remote['signature'] ?? '' ),
			),
			false
		);
	}

	/**
	 * @param array<string, mixed> $stored
	 */
	private static function plain_key( array $stored ): string {
		$key = trim( (string) ( $stored['key'] ?? '' ) );

		if ( '' === $key ) {
			return '';
		}

		if ( str_starts_with( strtoupper( $key ), 'CC-' ) ) {
			return self::normalize( $key );
		}

		return self::normalize( Crypto::decrypt( $key ) );
	}

	/**
	 * @param array<string, mixed> $remote
	 * @return array<string, mixed>
	 */
	private static function signed_view( string $key, array $remote ): array {
		return array(
			'key'             => self::normalize( $key ),
			'host'            => self::normalized_host(),
			'plan'            => (string) ( $remote['plan'] ?? '' ),
			'suppliers_limit' => (int) ( $remote['suppliers'] ?? 0 ),
			'allows_ean'      => ! empty( $remote['ean'] ),
			'allows_offers'   => ! empty( $remote['offers'] ),
			'expires_at'      => (int) ( $remote['expires_at'] ?? 0 ),
			'issued_at'       => (int) ( $remote['issued_at'] ?? 0 ),
			'signature'       => (string) ( $remote['signature'] ?? '' ),
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function signature_ok( array $data ): bool {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		$signature = (string) ( $data['signature'] ?? '' );
		$key       = self::normalize( (string) ( $data['key'] ?? '' ) );
		$host      = self::normalized_host();

		if ( '' === $signature || '' === $key || '' === $host || $host !== (string) ( $data['host'] ?? '' ) ) {
			return false;
		}

		$message = implode(
			"\n",
			array(
				'v1',
				$key,
				$host,
				strtolower( (string) ( $data['plan'] ?? '' ) ),
				(string) (int) ( $data['suppliers_limit'] ?? 0 ),
				! empty( $data['allows_ean'] ) ? '1' : '0',
				! empty( $data['allows_offers'] ) ? '1' : '0',
				(string) (int) ( $data['expires_at'] ?? 0 ),
				(string) (int) ( $data['issued_at'] ?? 0 ),
			)
		);

		try {
			$raw = sodium_base642bin( $signature, SODIUM_BASE64_VARIANT_ORIGINAL );
			$pub = sodium_base642bin( self::PUBLIC_KEY, SODIUM_BASE64_VARIANT_ORIGINAL );

			return sodium_crypto_sign_verify_detached( $raw, $message, $pub );
		} catch ( \SodiumException $e ) {
			return false;
		}
	}

	private static function revoke(): void {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return;
		}

		$stored['status']     = self::STATUS_EXPIRED;
		$stored['signature']  = '';
		$stored['checked_at'] = time();

		update_option( self::OPTION, $stored, false );
	}

	private static function license_base(): string {
		$default = 'https://connect.code.hr';

		if ( ! defined( 'CBC_LICENSE_URL' ) || ! self::is_dev_host( self::normalized_host() ) ) {
			return $default;
		}

		$base = untrailingslashit( (string) CBC_LICENSE_URL );

		return '' !== $base ? $base : $default;
	}

	private static function normalized_host(): string {
		$host = strtolower( self::site_host() );

		return strtolower( preg_replace( '/^www\./', '', $host ) ?? '' );
	}

	private static function is_dev_host( string $host ): bool {
		$host = strtolower( $host );

		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		return 1 === preg_match( '/\.(local|test|localhost)$/', $host );
	}
}
