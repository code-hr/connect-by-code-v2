<?php
/**
 * The shop's license as the server reports it, plus the token for server calls.
 *
 * The server checks the key on connect.code.hr and enforces the plan. This
 * class keeps the last answer for the admin screens.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\License;

use ConnectByCode\Hub\Hub_Client;
use ConnectByCode\Logs\Log;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class License {

	public const ACCOUNT_URL = 'https://connect.code.hr/racun/?prikaz=licence';

	private const OPTION        = 'cbc_hub_site';
	private const DROPPED       = 'cbc_license_dropped';
	private const POSTED        = 'cbc_license_posted_';
	private const REFRESH_AFTER = 10 * MINUTE_IN_SECONDS;

	/**
	 * @return true|\WP_Error
	 */
	public static function connect( string $key ) {
		$key = strtoupper( (string) preg_replace( '/\s+/', '', $key ) );

		if ( '' === $key ) {
			return new \WP_Error( 'empty', self::message( 'empty' ) );
		}

		$body = Hub_Client::request(
			'POST',
			'/v1/sites/connect',
			array(
				'key'  => $key,
				'site' => home_url( '/' ),
			),
			30
		);

		if ( is_wp_error( $body ) ) {
			return new \WP_Error( $body->get_error_code(), self::message( $body->get_error_code(), $body->get_error_message() ) );
		}

		$token = (string) ( $body['token'] ?? '' );

		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return new \WP_Error( 'hub_status', self::message( 'hub_status' ) );
		}

		update_option(
			self::OPTION,
			array(
				'secret'       => Crypto::encrypt(
					(string) wp_json_encode(
						array(
							'token' => $token,
							'key'   => $key,
						)
					)
				),
				'host'         => sanitize_text_field( (string) ( $body['site']['host'] ?? '' ) ),
				'license'      => self::clean( $body['license'] ?? array() ),
				'activated_at' => time(),
				'checked_at'   => time(),
			),
			false
		);

		delete_transient( self::DROPPED );

		if ( self::is_active() ) {
			Log::add( 'license.ok', '', self::plan_text() );
		}

		return true;
	}

	/**
	 * The hub calls this when a plan change has been saved, so the shop does not wait for the next check.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	public static function route(): void {
		register_rest_route(
			'connect-by-code/v1',
			'/license/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'refresh_ping' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function refresh_ping(): \WP_REST_Response {
		if ( null === self::stored() ) {
			return new \WP_REST_Response( array( 'ok' => false ), 404 );
		}

		if ( get_transient( 'cbc_license_ping' ) ) {
			return new \WP_REST_Response( array( 'ok' => true ), 200 );
		}

		set_transient( 'cbc_license_ping', 1, 20 );
		self::refresh( true );

		return new \WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Asks the server for the current license. Keeps the last answer while the server is unreachable.
	 */
	public static function refresh( bool $force = false ): void {
		$stored = self::stored();

		if ( null === $stored || ( ! $force && time() - (int) $stored['checked_at'] < self::REFRESH_AFTER ) ) {
			return;
		}

		$body = Hub_Client::request( 'GET', $force ? '/v1/site?fresh=1' : '/v1/site', null, 10 );

		if ( is_wp_error( $body ) && 'token' === $body->get_error_code() ) {
			delete_option( self::OPTION );
			set_transient( self::DROPPED, 1, DAY_IN_SECONDS );

			return;
		}

		$before = self::plan();

		if ( ! is_wp_error( $body ) ) {
			$stored['license'] = self::clean( $body['license'] ?? array() );
		}

		$stored['checked_at'] = time();

		update_option( self::OPTION, $stored, false );

		$after = self::plan();

		if ( $before !== $after ) {
			if ( '' === $after ) {
				Log::add( 'license.error', '', __( 'Sinkronizacija stoji dok licencu ne obnoviš.', 'connect-by-code' ) );
			} else {
				Log::add( '' === $before ? 'license.ok' : 'license.plan', '', self::plan_text() );
			}
		}

		// A smaller plan pauses the suppliers it has no slot for; a bigger one lets them work again.
		if ( ! is_wp_error( $body ) && is_array( $body['connections'] ?? null ) ) {
			Slots::update( $body['connections'] );
		}

		// Another plan counts other margins. Without an active plan prices stay as they are.
		if ( '' !== $before && '' !== $after && $before !== $after ) {
			do_action( 'cbc_plan_changed' );
		}
	}

	/**
	 * Suppliers the server pauses, as it last said, without reading the secret.
	 *
	 * @return array<string, string> Supplier => Slots::MANUAL or Slots::PLAN.
	 */
	public static function paused(): array {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) && is_array( $stored['paused'] ?? null ) ? $stored['paused'] : array();
	}

	/**
	 * @param array<string, string> $paused
	 */
	public static function save_paused( array $paused ): void {
		$stored = self::stored();

		if ( null === $stored ) {
			return;
		}

		$stored['paused'] = $paused;

		update_option( self::OPTION, $stored, false );
	}

	public static function disconnect(): void {
		Hub_Client::request( 'POST', '/v1/site/disconnect', array(), 10 );

		delete_option( self::OPTION );

		Log::add( 'license.off', '', __( 'Trgovina više nije spojena na server.', 'connect-by-code' ) );
	}

	/**
	 * E.g. Plan Pro, do 2 dobavljača.
	 */
	private static function plan_text(): string {
		$limit = self::suppliers_limit();

		return $limit > 0
			/* translators: 1: plan name, 2: supplier slots */
			? sprintf( __( 'Plan %1$s, do %2$s dobavljača.', 'connect-by-code' ), ucfirst( self::plan() ), number_format_i18n( $limit ) )
			/* translators: %s: plan name */
			: sprintf( __( 'Plan %s, bez ograničenja dobavljača.', 'connect-by-code' ), ucfirst( self::plan() ) );
	}

	public static function token(): string {
		return self::secret( 'token' );
	}

	/**
	 * The hub signs a wake with the license key. The key stays in this class.
	 */
	public static function wake_signature( string $time, string $sign ): bool {
		$key = self::secret( 'key' );

		if ( '' === $key || 1 !== preg_match( '/^\d{10}$/', $time ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $sign ) ) {
			return false;
		}

		if ( abs( time() - (int) $time ) > 60 ) {
			return false;
		}

		return hash_equals( hash_hmac( 'sha256', $time, $key ), $sign );
	}

	public static function has_license(): bool {
		return null !== self::stored();
	}

	public static function is_active(): bool {
		$license = self::license();

		if ( 'active' !== $license['status'] ) {
			return false;
		}

		return 0 === $license['expires_at'] || $license['expires_at'] > time();
	}

	public static function is_expired(): bool {
		return self::has_license() && ! self::is_active();
	}

	/**
	 * Plan slug while active: starter, pro or business.
	 */
	public static function plan(): string {
		return self::is_active() ? self::license()['plan'] : '';
	}

	public static function suppliers_limit(): int {
		return self::is_active() ? self::license()['suppliers'] : 0;
	}

	public static function allows_brand_margin(): bool {
		return in_array( self::plan(), array( 'pro', 'business' ), true );
	}

	public static function allows_article_margin(): bool {
		return 'business' === self::plan();
	}

	/**
	 * Map onto ACF fields and third-party product taxonomies (Business, or an admin raise).
	 */
	public static function allows_extended_targets(): bool {
		return self::is_active() && ( ! empty( self::license()['extended'] ) || 'business' === self::plan() );
	}

	/**
	 * Map a supplier field onto an ACF product field.
	 */
	public static function allows_acf(): bool {
		return self::allows_extended_targets();
	}

	/**
	 * Map a supplier field onto a product taxonomy from another plugin.
	 */
	public static function allows_plugin_taxonomies(): bool {
		return self::allows_extended_targets();
	}

	/**
	 * Suppliers with the same EAN share one product.
	 */
	public static function allows_ean(): bool {
		return self::is_active() && self::license()['ean'];
	}

	/**
	 * The shop picks the rule for the offer that goes on a shared product.
	 */
	public static function allows_offers(): bool {
		return self::is_active() && self::license()['offers'];
	}

	/**
	 * @param array<string, string> $args
	 */
	public static function page_url( array $args = array() ): string {
		return add_query_arg( array( 'page' => 'connect-by-code-license' ) + $args, admin_url( 'admin.php' ) );
	}

	public static function remember_posted_key( string $key ): void {
		set_transient( self::POSTED . get_current_user_id(), $key, MINUTE_IN_SECONDS );
	}

	public static function take_posted_key(): string {
		$name  = self::POSTED . get_current_user_id();
		$value = get_transient( $name );

		delete_transient( $name );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Croatian text for an error code from the server or the license check.
	 */
	public static function message( string $code, string $fallback = '' ): string {
		$messages = array(
			'empty'       => __( 'Unesi licencni ključ.', 'connect-by-code' ),
			'invalid'     => __( 'Licenca nije valjana. Provjeri licencni ključ i pokušaj ponovno.', 'connect-by-code' ),
			'expired'     => __( 'Licenca je istekla.', 'connect-by-code' ),
			'site'        => __( 'Ključ je već vezan uz drugi webshop.', 'connect-by-code' ),
			'local'       => __( 'Licenca je već aktivna na drugom lokalnom serveru.', 'connect-by-code' ),
			'public'      => __( 'Licenca radi samo na javnoj domeni.', 'connect-by-code' ),
			'offline'     => __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' ),
			'site_url'    => __( 'Adresa webshopa nije ispravna. Provjeri adresu u Postavke → Općenito.', 'connect-by-code' ),
			'hub_offline' => __( 'Server za sinkronizaciju se ne javlja. Pokušaj ponovo za minutu.', 'connect-by-code' ),
			'hub_url'     => __( 'Adresa servera nije postavljena (CBC_HUB_URL).', 'connect-by-code' ),
			'dropped'     => __( 'Licenca više ne vrijedi za ovaj webshop. Unesi ključ ponovno.', 'connect-by-code' ),
		);

		if ( isset( $messages[ $code ] ) ) {
			return $messages[ $code ];
		}

		return '' !== $fallback ? $fallback : __( 'Server je vratio grešku. Pokušaj ponovo.', 'connect-by-code' );
	}

	/**
	 * Everything the license page and the overview card show.
	 *
	 * @param array{error?: string, posted_key?: string, force_new_key?: bool, flash?: bool} $flags
	 * @return array<string, mixed>
	 */
	public static function view( array $flags = array() ): array {
		$stored      = self::stored();
		$has_license = null !== $stored;
		$license     = self::license();
		$is_active   = self::is_active();
		$is_expired  = self::is_expired();
		$error       = (string) ( $flags['error'] ?? '' );
		$key         = self::secret( 'key' );
		$expires_at  = $license['expires_at'];
		$days_left   = 0;

		if ( '' === $error && ! $has_license && false !== get_transient( self::DROPPED ) ) {
			$error = 'dropped';
		}

		if ( ! $has_license ) {
			$expires_label = '—';
		} elseif ( $expires_at > 0 ) {
			$expires_label = Format::day( $expires_at );
			$days_left     = $is_active ? max( 0, (int) ceil( ( $expires_at - time() ) / DAY_IN_SECONDS ) ) : 0;
		} else {
			$expires_label = __( 'Ne istječe', 'connect-by-code' );
		}

		$limit    = $license['suppliers'];
		$includes = array(
			__( 'Automatska sinkronizacija kataloga, cijena i zaliha', 'connect-by-code' ),
			__( 'Odabir kategorija za uvoz', 'connect-by-code' ),
			__( 'Zadana marža i marža po kategorijama', 'connect-by-code' ),
		);

		if ( in_array( $license['plan'], array( 'pro', 'business' ), true ) ) {
			$includes[] = __( 'Postavljanje marže po brendu', 'connect-by-code' );
		}

		if ( 'business' === $license['plan'] ) {
			$includes[] = __( 'Postavljanje marže na pojedinačnom artiklu', 'connect-by-code' );
		}

		if ( ! empty( $license['extended'] ) || 'business' === $license['plan'] ) {
			$includes[] = __( 'Mapiranje u ACF polja i taksonomije plugina', 'connect-by-code' );
		}

		if ( 4 === $limit ) {
			$includes[] = __( 'Uvoz sa sva 4 dobavljača', 'connect-by-code' );
		} elseif ( $limit > 0 ) {
			$includes[] = sprintf(
				/* translators: %d: number of suppliers in the plan */
				__( 'Uvoz s %d dobavljača', 'connect-by-code' ),
				$limit
			);
		}

		if ( $license['ean'] ) {
			$includes[] = __( 'Isti barkod ostaje jedan artikl', 'connect-by-code' );
		}

		if ( $license['offers'] ) {
			$includes[] = __( 'Odabir pobjednika za uvoz po EAN-u', 'connect-by-code' );
		}

		if ( 'business' === $license['plan'] ) {
			$includes[] = __( 'Prioritetna podrška', 'connect-by-code' );
		}

		$suppliers_used = Slots::used();

		if ( $limit <= 0 ) {
			$suppliers_note  = __( 'Neograničeno', 'connect-by-code' );
			$suppliers_usage = sprintf( '%s / ∞', number_format_i18n( $suppliers_used ) );
		} else {
			$suppliers_note  = $suppliers_used >= $limit
				? __( 'Limit je dosegnut', 'connect-by-code' )
				: sprintf(
					/* translators: %d: supplier limit */
					_n( 'Limit: %d dobavljač', 'Limit: %d dobavljača', $limit, 'connect-by-code' ),
					$limit
				);
			$suppliers_usage = sprintf( '%s / %s', number_format_i18n( $suppliers_used ), number_format_i18n( $limit ) );
		}

		$alert     = '';
		$field     = '';
		$key_error = in_array( $error, array( 'empty', 'invalid', 'expired', 'site', 'local', 'public' ), true );

		if ( '' !== $error ) {
			$alert = 'empty' === $error ? '' : self::message( $error );
		}

		if ( $key_error ) {
			$field = 'invalid' === $error ? __( 'Neispravan ili nepostojeći licencni ključ.', 'connect-by-code' ) : self::message( $error );
		}

		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		$sku_used = 0;

		foreach ( array_keys( Sources::all() ) as $id ) {
			$sku_used += Sources::imported( $id );
		}

		return array(
			'has_license'        => $has_license,
			'is_active'          => $is_active,
			'is_expired'         => $is_expired,
			'show_activate_form' => ! $has_license || ! empty( $flags['force_new_key'] ),
			'new_key_url'        => self::page_url( array( 'cbc_new_key' => '1' ) ),
			'renew_url'          => self::ACCOUNT_URL,
			'license_url'        => self::page_url(),
			'key'                => $key,
			'key_masked'         => self::mask_key( $key ),
			'plan'               => '' !== $license['plan'] ? ucfirst( $license['plan'] ) : '—',
			'activated_label'    => $has_license ? Format::day( (int) $stored['activated_at'] ) : '—',
			'expires_label'      => $expires_label,
			'days_left'          => $days_left,
			'site_host'          => is_string( $host ) && '' !== $host ? $host : '—',
			'activate_state'     => $key_error ? 'invalid' : 'empty',
			'activate_alert'     => $alert,
			'activate_field'     => $field,
			'posted_key'         => (string) ( $flags['posted_key'] ?? '' ),
			'license_flash'      => ! empty( $flags['flash'] ) && $is_active,
			'sku_used'           => $sku_used,
			'sync_30d'           => Log::imports_since( 30 ),
			'suppliers_used'     => $suppliers_used,
			'suppliers_limit'    => $limit,
			'suppliers_note'     => $suppliers_note,
			'suppliers_usage'    => $suppliers_usage,
			'includes'           => $includes,
		);
	}

	/**
	 * @return array{plan: string, suppliers: int, ean: bool, offers: bool, extended: bool, expires_at: int, status: string}
	 */
	private static function license(): array {
		$stored = self::stored();

		return self::clean( null !== $stored ? $stored['license'] : array() );
	}

	/**
	 * @param mixed $raw
	 * @return array{plan: string, suppliers: int, ean: bool, offers: bool, extended: bool, expires_at: int, status: string}
	 */
	private static function clean( $raw ): array {
		$raw  = is_array( $raw ) ? $raw : array();
		$plan = sanitize_key( (string) ( $raw['plan'] ?? '' ) );

		return array(
			'plan'       => $plan,
			'suppliers'  => max( 0, (int) ( $raw['suppliers'] ?? 0 ) ),
			'ean'        => ! empty( $raw['ean'] ),
			'offers'     => ! empty( $raw['offers'] ),
			'extended'   => ! empty( $raw['extended'] ) || 'business' === $plan,
			'expires_at' => max( 0, (int) ( $raw['expires_at'] ?? 0 ) ),
			'status'     => 'active' === ( $raw['status'] ?? '' ) ? 'active' : 'expired',
		);
	}

	/**
	 * Stored connection, or null when there is none or it can no longer be decrypted.
	 *
	 * @return array{secret: string, host: string, license: array<string, mixed>, activated_at: int, checked_at: int, paused: array<string, string>}|null
	 */
	private static function stored(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || '' === self::decode_secret( (string) ( $stored['secret'] ?? '' ) )['token'] ) {
			return null;
		}

		return array(
			'secret'       => (string) $stored['secret'],
			'host'         => (string) ( $stored['host'] ?? '' ),
			'license'      => is_array( $stored['license'] ?? null ) ? $stored['license'] : array(),
			'activated_at' => (int) ( $stored['activated_at'] ?? 0 ),
			'checked_at'   => (int) ( $stored['checked_at'] ?? 0 ),
			'paused'       => is_array( $stored['paused'] ?? null ) ? $stored['paused'] : array(),
		);
	}

	private static function secret( string $field ): string {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) ? self::decode_secret( (string) ( $stored['secret'] ?? '' ) )[ $field ] : '';
	}

	/**
	 * @return array{token: string, key: string}
	 */
	private static function decode_secret( string $encrypted ): array {
		$data = json_decode( Crypto::decrypt( $encrypted ), true );

		return array(
			'token' => is_array( $data ) ? (string) ( $data['token'] ?? '' ) : '',
			'key'   => is_array( $data ) ? (string) ( $data['key'] ?? '' ) : '',
		);
	}

	private static function mask_key( string $key ): string {
		return strlen( $key ) > 8 ? substr( $key, 0, 8 ) . str_repeat( '•', strlen( $key ) - 8 ) : $key;
	}
}
