<?php
/**
 * The shop's license, straight from connect.code.hr (no other server).
 *
 * Activation and each check ask the site's license API (POST /wp-json/cbc/v1/license/activate,
 * /check: key and the shop's address). The site binds the key to the domain of the purchase, refuses
 * another, and signs its answer (Ed25519, signature_v2 over text(): the plan, every effective right
 * of this license (RIGHTS, the site's individual grants included), lifetime and end); the answer is
 * taken only with a valid signature for this shop's host, issued recently, and every limit comes
 * only from those signed rights. The plugin checks again every 12 hours (WP-Cron), on the license
 * page and on "Osvježi"; while the site does not answer the last valid answer stays, never past its
 * own end and at most OFFLINE after the last answer verified here (then the license waits for the
 * site). A key the site no longer knows (404), a revoked or replaced key (403 revoked) and another
 * domain (409) are dropped; expired, suspended and a blocked domain (403) leave the license inactive
 * at once (an answer, not an outage). "Ukloni licencu" removes the key from this shop only: the
 * domain stays bound to the key (only the site's admin unbinds it). Each check reports technical
 * data (report()): versions, counts, last sync; never credentials, prices or products.
 *
 * The option keeps V1's name and form: a V1 shop updated to V2 keeps its key, checked with the site
 * at once, and the suppliers it paused (paused()). A change of the rights is logged as in V1 and
 * fires cbc_plan_changed (offers and prices are settled again). Outside production a development copy of the site (CBC_LICENSE_URL, http only for local
 * hosts) and its key (CBC_LICENSE_PUBLIC_KEY) may stand in. CBC_HUB_URL is V1's hub address and is
 * never read here, so a V1 wp-config.php changes nothing.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\License;

use ConnectByCode\Import\Schema;
use ConnectByCode\Logs\Log;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Format;
use ConnectByCode\Wake\Beat;
use ConnectByCode\Wake\Keys;

defined( 'ABSPATH' ) || exit;

class License {

	public const ACCOUNT_URL = 'https://connect.code.hr/racun/?prikaz=licence';

	/** The license site. */
	private const SITE_URL = 'https://connect.code.hr';

	/** Its public key: verifies every answer (Ed25519, base64). */
	private const PUBLIC_KEY = 'cuqYcW0gUA3SfSl5DyzxNfRtOEdhSfWWht9QZhcF31w=';

	/** The check, twice a day (WP-Cron). */
	public const HOOK = 'cbc_license_check';

	private const OPTION        = 'cbc_hub_site';
	private const DROPPED       = 'cbc_license_dropped';
	private const POSTED        = 'cbc_license_posted_';
	private const REFRESH_AFTER = 12 * HOUR_IN_SECONDS;

	/** An answer signed longer ago than this (or ahead of the clock) is not taken. */
	public const FRESH = DAY_IN_SECONDS;

	/** While the site does not answer, the last verified answer holds this long at most. */
	public const OFFLINE = 7 * DAY_IN_SECONDS;

	/** Rights in the signed text, in the site's order (CBC_LICENSE_RIGHTS), after the supplier count. */
	private const RIGHTS = array( 'shared', 'offers', 'brand_margin', 'article_margin', 'acf', 'meta', 'taxonomies' );

	/** No supplier limit, as the site signs it (CBC_LICENSE_UNLIMITED); null in the rights. */
	private const UNLIMITED = 'unlimited';

	/** Answers that end the license at once: the key is dropped (DROPPED keeps why). */
	private const DROP = array( 'invalid', 'revoked', 'site', 'local', 'public' );

	/** Answers that keep the key but leave the license inactive until the site says otherwise. */
	private const HOLD = array( 'expired', 'suspended', 'blocked' );

	/**
	 * Activates the key for this shop (the site binds it to this domain the first time).
	 *
	 * @return true|\WP_Error
	 */
	public static function connect( string $key ) {
		$key = strtoupper( (string) preg_replace( '/\s+/', '', $key ) );

		if ( '' === $key ) {
			return new \WP_Error( 'empty', self::message( 'empty' ) );
		}

		$license = self::ask( 'activate', $key );

		if ( is_wp_error( $license ) ) {
			return $license;
		}

		self::store( $key, $license, time() );
		delete_transient( self::DROPPED );
		Keys::take( $license['wake_keys'] );

		if ( self::is_active() ) {
			Log::add( 'license.ok', '', self::plan_text() );
		}

		return true;
	}

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'refresh' ) );

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', self::HOOK );
		}
	}

	/**
	 * Checks the key with the site every 12 hours (an answer not yet verified by V2 at once; $force:
	 * "Osvježi"). Keeps the last valid answer while the site does not answer. Returns why the license
	 * is not active after the check ('' when it is or was not asked: dropped, a refusal, offline).
	 */
	public static function refresh( bool $force = false ): string {
		$before = self::grade();
		$why    = self::check( $force );
		$after  = self::grade();

		if ( $before !== $after ) {
			if ( '' === $after ) {
				Log::add( 'license.error', '', __( 'Sinkronizacija stoji dok licencu ne obnoviš.', 'connect-by-code' ) );
			} else {
				Log::add( '' === $before ? 'license.ok' : 'license.plan', '', self::plan_text() );
			}
		}

		// Other rights count other margins and offers. Without an active license prices stay as they are.
		if ( '' !== $before && '' !== $after && $before !== $after ) {
			do_action( 'cbc_plan_changed' );
		}

		return $why;
	}

	/** The plan and every right while the license is active ('' when it is not). */
	private static function grade(): string {
		return self::is_active() ? self::license()['plan'] . '|' . wp_json_encode( self::license()['rights'] ) : '';
	}

	private static function check( bool $force ): string {
		$stored = self::stored();

		if ( null === $stored ) {
			return 'dropped';
		}

		if ( ! $force && $stored['signed'] && ! self::unverified() && time() - $stored['checked_at'] < self::REFRESH_AFTER ) {
			return '';
		}

		$key     = self::secret( 'key' );
		$license = self::ask( 'check', $key );
		$code    = is_wp_error( $license ) ? $license->get_error_code() : '';

		if ( in_array( $code, self::DROP, true ) ) {
			delete_option( self::OPTION );
			Keys::forget();
			set_transient( self::DROPPED, $code, DAY_IN_SECONDS );

			return $code;
		}

		if ( in_array( $code, self::HOLD, true ) ) {
			// The site refused: inactive at once (not an outage), the rights of the last answer kept.
			$stored['license']    = array( 'status' => $code ) + self::clean( $stored['license'] );
			$stored['checked_at'] = time();
			update_option( self::OPTION, $stored, false );

			return $code;
		}

		if ( is_wp_error( $license ) ) {
			// The site does not answer: the last answer stays, asked again at the next check.
			$stored['checked_at'] = time();
			update_option( self::OPTION, $stored, false );

			return 'offline';
		}

		// New rights apply from here: margins and targets read them per request, prices follow at the next sync (Rules::hash()).
		self::store( $key, $license, $stored['activated_at'] ?: time() );
		// The trigger keys after the license, apart: a bad set never changes the license.
		Keys::take( $license['wake_keys'] );

		return '';
	}

	/** Removes the key from this shop; the domain stays bound to it on the site. */
	public static function disconnect(): void {
		delete_option( self::OPTION );
		Keys::forget();

		Log::add( 'license.off', '', __( 'Trgovina više nije spojena na server.', 'connect-by-code' ) );
	}

	/**
	 * Suppliers that do not work, as Slots keeps them: Slots::MANUAL (the shop paused it) or Slots::PLAN.
	 *
	 * @return array<string, string>
	 */
	public static function paused(): array {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) && is_array( $stored['paused'] ?? null ) ? $stored['paused'] : array();
	}

	/**
	 * @param array<string, string> $paused
	 */
	public static function save_paused( array $paused ): void {
		$stored = get_option( self::OPTION );

		if ( null === self::stored() || ! is_array( $stored ) ) {
			return;
		}

		$stored['paused'] = $paused;

		update_option( self::OPTION, $stored, false );
	}

	/**
	 * E.g. Plan Pro, do 2 dobavljača.
	 */
	private static function plan_text(): string {
		$limit = self::suppliers_limit();

		return null !== $limit
			/* translators: 1: plan name, 2: supplier slots */
			? sprintf( __( 'Plan %1$s, do %2$s dobavljača.', 'connect-by-code' ), ucfirst( self::plan() ), number_format_i18n( $limit ) )
			/* translators: %s: plan name */
			: sprintf( __( 'Plan %s, bez ograničenja dobavljača.', 'connect-by-code' ), ucfirst( self::plan() ) );
	}

	public static function has_license(): bool {
		return null !== self::stored();
	}

	public static function is_active(): bool {
		$license = self::license();

		if ( 'active' !== $license['status'] || self::unverified() || self::moved() ) {
			return false;
		}

		return $license['lifetime'] || $license['expires_at'] > time();
	}

	/** The site suspended the license or blocked this domain: inactive, the key stays. */
	public static function state(): string {
		$status = self::has_license() ? self::license()['status'] : '';

		return in_array( $status, array( 'suspended', 'blocked' ), true ) ? $status : '';
	}

	public static function is_expired(): bool {
		return self::has_license() && ! self::is_active();
	}

	/**
	 * The site has not confirmed the license for longer than OFFLINE (it did not answer): it waits
	 * for the site, however far its end is.
	 */
	/**
	 * A copy of the database on another domain (staging, a restored backup elsewhere): the license was
	 * verified for the host it was stored on, so nothing runs here until the site confirms this host. An
	 * answer stored before 2.1.0 has no host: the next check records it.
	 */
	public static function moved(): bool {
		$stored = self::stored();

		return null !== $stored && '' !== $stored['host'] && $stored['host'] !== self::site_host();
	}

	/**
	 * Whether the stored license is confirmed for this installation's domain: stored with this host by
	 * an answer of the site. An answer stored before 2.1.0 has no host and is not confirmed until checked.
	 */
	public static function bound(): bool {
		$stored = self::stored();

		return null !== $stored && $stored['host'] === self::site_host();
	}

	/**
	 * Before a supplier request: confirms the license belongs here, asking the site at most once in five
	 * minutes when it does not yet (an older answer without a host, or a copy on another domain, which the
	 * site then refuses). An outage of the site keeps the request waiting, it never drops the license.
	 */
	public static function confirm(): bool {
		if ( self::bound() ) {
			return true;
		}

		if ( null === self::stored() ) {
			// Only an isolated test WordPress without any license (tests/lib/wp-sandbox.sh): a shop with a
			// license never reaches this, and nothing outside a local install does.
			return defined( 'CBC_TEST_CALLS' ) && true === CBC_TEST_CALLS && 'local' === wp_get_environment_type();
		}

		if ( false === get_transient( 'cbc_license_bind' ) ) {
			set_transient( 'cbc_license_bind', 1, 5 * MINUTE_IN_SECONDS );
			self::refresh( true );
		}

		return self::bound();
	}

	public static function unverified(): bool {
		$stored = self::stored();

		return null !== $stored && abs( time() - $stored['verified_at'] ) > self::OFFLINE;
	}

	/**
	 * Plan slug while active: starter, pro or business.
	 */
	public static function plan(): string {
		return self::is_active() ? self::license()['plan'] : '';
	}

	/**
	 * Suppliers the license allows: a number, or null for no limit (inactive: 0).
	 */
	public static function suppliers_limit(): ?int {
		return self::is_active() ? self::license()['rights']['suppliers'] : 0;
	}

	/**
	 * Whether the license allows this many suppliers.
	 */
	public static function allows_suppliers( int $count ): bool {
		$limit = self::suppliers_limit();

		return null === $limit || $count <= $limit;
	}

	public static function allows_brand_margin(): bool {
		return self::right( 'brand_margin' );
	}

	public static function allows_article_margin(): bool {
		return self::right( 'article_margin' );
	}

	/** Map a supplier field onto an ACF product field. */
	public static function allows_acf(): bool {
		return self::right( 'acf' );
	}

	/** Map a supplier field onto a product meta key a plugin registers. */
	public static function allows_meta(): bool {
		return self::right( 'meta' );
	}

	/** Map a supplier field onto a product taxonomy from another plugin. */
	public static function allows_plugin_taxonomies(): bool {
		return self::right( 'taxonomies' );
	}

	/**
	 * Suppliers with the same EAN share one product (the site's right "shared", V1's "ean").
	 */
	public static function allows_ean(): bool {
		return self::right( 'shared' );
	}

	/**
	 * The shop picks the rule for the offer that goes on a shared product.
	 */
	public static function allows_offers(): bool {
		return self::right( 'offers' );
	}

	/** A right of the signed answer, while the license is active. */
	private static function right( string $name ): bool {
		return self::is_active() && ! empty( self::license()['rights'][ $name ] );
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
	 * Croatian text for an error code of the license check.
	 */
	public static function message( string $code, string $fallback = '' ): string {
		$messages = array(
			'empty'       => __( 'Unesi licencni ključ.', 'connect-by-code' ),
			'invalid'     => __( 'Licenca nije valjana. Provjeri licencni ključ i pokušaj ponovno.', 'connect-by-code' ),
			'expired'     => __( 'Licenca je istekla.', 'connect-by-code' ),
			'suspended'   => __( 'Licenca je suspendirana. Za pomoć se javi na info@code.hr.', 'connect-by-code' ),
			'blocked'     => __( 'Licenca ne vrijedi za ovu domenu. Za pomoć se javi na info@code.hr.', 'connect-by-code' ),
			'revoked'     => __( 'Licencni ključ više ne vrijedi (opozvan ili zamijenjen novim). Unesi važeći ključ.', 'connect-by-code' ),
			'site'        => __( 'Ključ je već vezan uz drugi webshop.', 'connect-by-code' ),
			'local'       => __( 'Licenca je već aktivna na drugom lokalnom serveru.', 'connect-by-code' ),
			'public'      => __( 'Licenca radi samo na javnoj domeni.', 'connect-by-code' ),
			'offline'     => __( 'Poslužitelj licence ne odgovara. Pokušaj ponovo.', 'connect-by-code' ),
			'dropped'     => __( 'Licenca više ne vrijedi za ovaj webshop. Unesi ključ ponovno.', 'connect-by-code' ),
			'admin'       => __( 'Licencu može mijenjati samo administrator.', 'connect-by-code' ),
		);

		if ( isset( $messages[ $code ] ) ) {
			return $messages[ $code ];
		}

		return '' !== $fallback ? $fallback : __( 'Server je vratio grešku. Pokušaj ponovo.', 'connect-by-code' );
	}

	/**
	 * Everything the license page and the overview card show.
	 *
	 * @param array{error?: string, posted_key?: string, force_new_key?: bool, flash?: bool, refreshed?: bool} $flags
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

		$dropped = get_transient( self::DROPPED );

		if ( '' === $error && ! $has_license && false !== $dropped ) {
			$error = in_array( $dropped, array( 'revoked', 'site' ), true ) ? $dropped : 'dropped';
		}

		if ( ! $has_license ) {
			$expires_label = '—';
		} elseif ( $license['lifetime'] ) {
			$expires_label = __( 'Ne istječe', 'connect-by-code' );
		} else {
			$expires_label = $expires_at > 0 ? Format::day( $expires_at ) : '—';
			$days_left     = $is_active ? max( 0, (int) ceil( ( $expires_at - time() ) / DAY_IN_SECONDS ) ) : 0;
		}

		$rights   = $license['rights'];
		$limit    = $rights['suppliers'];
		$includes = array(
			__( 'Automatska sinkronizacija kataloga, cijena i zaliha', 'connect-by-code' ),
			__( 'Odabir kategorija za uvoz', 'connect-by-code' ),
			__( 'Zadana marža i marža po kategorijama', 'connect-by-code' ),
		);

		if ( $rights['brand_margin'] ) {
			$includes[] = __( 'Postavljanje marže po brendu', 'connect-by-code' );
		}

		if ( $rights['article_margin'] ) {
			$includes[] = __( 'Postavljanje marže na pojedinačnom artiklu', 'connect-by-code' );
		}

		if ( $rights['acf'] || $rights['taxonomies'] ) {
			$includes[] = __( 'Mapiranje u ACF polja i taksonomije plugina', 'connect-by-code' );
		}

		if ( null === $limit ) {
			$includes[] = __( 'Uvoz s neograničenim brojem dobavljača', 'connect-by-code' );
		} elseif ( 4 === $limit ) {
			$includes[] = __( 'Uvoz sa sva 4 dobavljača', 'connect-by-code' );
		} elseif ( $limit > 0 ) {
			$includes[] = sprintf(
				/* translators: %d: number of suppliers in the plan */
				__( 'Uvoz s %d dobavljača', 'connect-by-code' ),
				$limit
			);
		}

		if ( $rights['shared'] ) {
			$includes[] = __( 'Isti barkod ostaje jedan artikl', 'connect-by-code' );
		}

		if ( $rights['offers'] ) {
			$includes[] = __( 'Odabir pobjednika za uvoz po EAN-u', 'connect-by-code' );
		}

		if ( 'business' === $license['plan'] ) {
			$includes[] = __( 'Prioritetna podrška', 'connect-by-code' );
		}

		$suppliers_used = Slots::used();

		if ( null === $limit ) {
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
		$key_error = in_array( $error, array( 'empty', 'invalid', 'expired', 'suspended', 'blocked', 'revoked', 'site', 'local', 'public' ), true );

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
			'unverified'         => self::unverified(),
			'state'              => self::state(),
			'lifetime'           => $has_license && $license['lifetime'],
			'show_activate_form' => ! $has_license || ! empty( $flags['force_new_key'] ),
			'force_new_key'      => $has_license && ! empty( $flags['force_new_key'] ),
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
			'refreshed'          => ! empty( $flags['refreshed'] ) && $is_active,
			'refresh_alert'      => $has_license && '' !== $error ? self::message( $error ) : '',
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
	 * @return array{plan: string, rights: array<string, int|bool>, lifetime: bool, expires_at: int, status: string}
	 */
	private static function license(): array {
		$stored = self::stored();

		return self::clean( null !== $stored ? $stored['license'] : array() );
	}

	/**
	 * A stored answer. A V2 answer carries the signed rights; a V1 answer (until its first check,
	 * which is at once) has them derived from its plan, as V1 counted them, and 0 as no end.
	 *
	 * @param mixed $raw
	 * @return array{plan: string, rights: array<string, int|bool>, lifetime: bool, expires_at: int, status: string}
	 */
	private static function clean( $raw ): array {
		$raw     = is_array( $raw ) ? $raw : array();
		$plan    = sanitize_key( (string) ( $raw['plan'] ?? '' ) );
		$expires = max( 0, (int) ( $raw['expires_at'] ?? 0 ) );
		$status  = (string) ( $raw['status'] ?? '' );

		if ( is_array( $raw['rights'] ?? null ) ) {
			$rights   = self::rights( $raw['rights'] );
			$lifetime = ! empty( $raw['lifetime'] );
		} else {
			$wide     = ! empty( $raw['extended'] ) || 'business' === $plan;
			$rights   = self::rights(
				array(
					'suppliers'      => $raw['suppliers'] ?? 0,
					'shared'         => ! empty( $raw['ean'] ),
					'offers'         => ! empty( $raw['offers'] ),
					'brand_margin'   => in_array( $plan, array( 'pro', 'business' ), true ),
					'article_margin' => 'business' === $plan,
					'acf'            => $wide,
					'meta'           => $wide,
					'taxonomies'     => $wide,
				)
			);
			$lifetime = 0 === $expires;
		}

		return array(
			'plan'       => $plan,
			'rights'     => $rights,
			'lifetime'   => $lifetime,
			'expires_at' => $expires,
			'status'     => in_array( $status, array_merge( array( 'active' ), self::HOLD ), true ) ? $status : 'expired',
		);
	}

	/**
	 * @param array<string, mixed> $raw
	 * @return array<string, int|bool|null> suppliers (null: no limit) and every right of RIGHTS (missing is off).
	 */
	private static function rights( array $raw ): array {
		$suppliers = array_key_exists( 'suppliers', $raw ) ? $raw['suppliers'] : 0;
		$out       = array( 'suppliers' => null === $suppliers || self::UNLIMITED === $suppliers ? null : max( 0, (int) $suppliers ) );

		foreach ( self::RIGHTS as $right ) {
			$out[ $right ] = ! empty( $raw[ $right ] );
		}

		return $out;
	}

	/**
	 * The stored license, or null when there is none or its key can no longer be decrypted. signed:
	 * an answer verified here (V1's stored answer is not, so it is checked at once); verified_at: when
	 * the site last answered (V1's last check until then).
	 *
	 * @return array{secret: string, license: array<string, mixed>, activated_at: int, checked_at: int, verified_at: int, signed: bool, host: string}|null
	 */
	private static function stored(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || '' === self::decode_secret( (string) ( $stored['secret'] ?? '' ) ) ) {
			return null;
		}

		return array(
			'secret'       => (string) $stored['secret'],
			'license'      => is_array( $stored['license'] ?? null ) ? $stored['license'] : array(),
			'activated_at' => (int) ( $stored['activated_at'] ?? 0 ),
			'checked_at'   => (int) ( $stored['checked_at'] ?? 0 ),
			'verified_at'  => (int) ( $stored['verified_at'] ?? $stored['checked_at'] ?? 0 ),
			'signed'       => ! empty( $stored['signed'] ),
			'host'         => (string) ( $stored['host'] ?? '' ),
		);
	}

	/** @param array<string, mixed> $license A verified answer (ask()). */
	private static function store( string $key, array $license, int $activated ): void {
		$paused = self::paused();
		$secret = array( 'key' => $key );

		// V1's hub token stays until the one-time move from the old hub no longer needs it (V1_Hub).
		if ( '' !== self::legacy_token() ) {
			$secret['token'] = self::legacy_token();
		}

		update_option(
			self::OPTION,
			array(
				'secret'       => Crypto::encrypt( (string) wp_json_encode( $secret ) ),
				'license'      => self::clean( $license ),
				'activated_at' => $activated,
				'checked_at'   => time(),
				'verified_at'  => time(),
				'signed'       => true,
				'paused'       => $paused,
				'host'         => self::site_host(),
			),
			false
		);
	}

	private static function secret( string $field ): string {
		$stored = get_option( self::OPTION );

		return 'key' === $field && is_array( $stored ) ? self::decode_secret( (string) ( $stored['secret'] ?? '' ) ) : '';
	}

	/**
	 * V1's token for the old hub, kept beside the key only for the one-time move (Migration\V1_Hub)
	 * and a return to V1 before it is confirmed. Nothing else talks to the old hub.
	 */
	public static function legacy_token(): string {
		$stored = get_option( self::OPTION );
		$data   = is_array( $stored ) ? json_decode( Crypto::decrypt( (string) ( $stored['secret'] ?? '' ) ), true ) : null;

		return is_array( $data ) ? (string) ( $data['token'] ?? '' ) : '';
	}

	/** Drops V1's hub token once the move from the old hub is final. */
	public static function forget_legacy_token(): void {
		$stored = get_option( self::OPTION );
		$key    = self::secret( 'key' );

		if ( ! is_array( $stored ) || '' === $key || '' === self::legacy_token() ) {
			return;
		}

		$stored['secret'] = Crypto::encrypt( (string) wp_json_encode( array( 'key' => $key ) ) );
		update_option( self::OPTION, $stored, false );
	}

	/** The key in the encrypted secret (V1 kept a hub token beside it: legacy_token()). */
	private static function decode_secret( string $encrypted ): string {
		$data = json_decode( Crypto::decrypt( $encrypted ), true );

		return is_array( $data ) ? (string) ( $data['key'] ?? '' ) : '';
	}

	/**
	 * Asks the site about the key for this shop (activate or check) and verifies the answer.
	 * Error codes: invalid (404), expired, suspended, blocked, revoked (403), site, local, public
	 * (409), offline (no valid answer).
	 *
	 * @return array<string, mixed>|\WP_Error The license: plan, rights, lifetime, expires_at, status.
	 */
	private static function ask( string $action, string $key ) {
		$fail = static fn( string $code ) => new \WP_Error( $code, self::message( $code ) );
		$base = self::site();

		if ( '' === $base ) {
			return $fail( 'offline' );
		}

		$response = wp_remote_post(
			$base . '/wp-json/cbc/v1/license/' . $action,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'ConnectByCode/' . CBC_VERSION . '; ' . home_url( '/' ),
				),
				'body'    => array(
					'key'    => $key,
					'site'   => home_url( '/' ),
					'report' => self::report(),
				),
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		$said = sanitize_key( (string) ( $body['error'] ?? '' ) );

		// Only the license API's own answer ends or holds the key: any other 404, 403 or 409 (a wrong
		// address, a proxy, a firewall) is an outage.
		$known = array(
			404 => array( 'invalid' ),
			403 => array( 'expired', 'suspended', 'blocked', 'revoked' ),
			409 => array( 'site', 'local', 'public' ),
		);

		if ( isset( $known[ $code ] ) ) {
			return $fail( in_array( $said, $known[ $code ], true ) ? $said : 'offline' );
		}

		if ( 200 !== $code || empty( $body['ok'] ) || ! self::verified( $key, $body ) ) {
			return $fail( 'offline' );
		}

		return array(
			'plan'       => (string) $body['plan'],
			'rights'     => self::rights( (array) $body['rights'] ),
			'lifetime'   => ! empty( $body['lifetime'] ),
			'expires_at' => (int) $body['expires_at'],
			'status'     => 'active',
			// The trigger keys' own signed block (Keys::take()), never part of the stored license.
			'wake_keys'  => $body['wake_keys'] ?? null,
		);
	}

	/**
	 * The site's signature over its answer for this key and this shop's host, issued recently.
	 *
	 * @param array<string, mixed> $body
	 */
	private static function verified( string $key, array $body ): bool {
		$issued = (int) ( $body['issued_at'] ?? 0 );

		if ( abs( time() - $issued ) > self::FRESH || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		if ( ! is_array( $body['rights'] ?? null ) ) {
			return false;
		}

		$text = self::text( $key, self::host( home_url( '/' ) ), (string) ( $body['plan'] ?? '' ), self::rights( $body['rights'] ), ! empty( $body['lifetime'] ), (int) ( $body['expires_at'] ?? 0 ), $issued );

		return self::signed( $text, (string) ( $body['signature_v2'] ?? '' ) );
	}

	/**
	 * Whether the site signed $text (base64 Ed25519 signature) with its license key: the V2 answer and the
	 * trigger keys (Keys), each with its own leading word, so one can never pass for the other.
	 */
	public static function signed( string $text, string $signature ): bool {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		try {
			$public    = sodium_base642bin( self::public_key(), SODIUM_BASE64_VARIANT_ORIGINAL );
			$signature = sodium_base642bin( $signature, SODIUM_BASE64_VARIANT_ORIGINAL );

			return SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $public ) && SODIUM_CRYPTO_SIGN_BYTES === strlen( $signature ) && sodium_crypto_sign_verify_detached( $signature, $text, $public );
		} catch ( \SodiumException $e ) {
			return false;
		}
	}

	/**
	 * The signed V2 text, field by field as the site writes it (cbc_license_message_v2(), rights as
	 * cbc_license_rights_text()).
	 *
	 * @param array<string, int|bool> $rights
	 */
	public static function text( string $key, string $host, string $plan, array $rights, bool $lifetime, int $expires, int $issued ): string {
		$suppliers = array_key_exists( 'suppliers', $rights ) ? $rights['suppliers'] : 0;
		$parts     = array( 'suppliers=' . ( null === $suppliers || self::UNLIMITED === $suppliers ? self::UNLIMITED : (int) $suppliers ) );

		foreach ( self::RIGHTS as $right ) {
			$parts[] = $right . '=' . ( empty( $rights[ $right ] ) ? '0' : '1' );
		}

		return implode( "\n", array( 'v2', $key, $host, $plan, implode( ';', $parts ), $lifetime ? '1' : '0', (string) $expires, (string) $issued ) );
	}

	/**
	 * What each check tells the site about this installation: versions, counts and the last sync.
	 * Never credentials, prices, orders, customers or products; never a condition of the answer.
	 *
	 * @return array<string, int|string>
	 */
	private static function report(): array {
		$usage = self::usage();
		$last  = $usage['last'];

		return array(
			'plugin'      => CBC_VERSION,
			'wp'          => (string) get_bloginfo( 'version' ),
			'wc'          => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
			'php'         => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
			'suppliers'   => (int) $usage['suppliers'],
			'products'    => (int) $usage['products'],
			'sync_at'     => null !== $last ? (int) $last['at'] : 0,
			'sync_result' => null !== $last ? (string) $last['result'] : 'none',
			'wake'        => Beat::summary(),
		);
	}

	/**
	 * Suppliers, products the plugin linked and the last import (ok or failed), from V1's tables.
	 *
	 * @return array{suppliers: int, products: int, last: array{at: int, result: string}|null}
	 */
	private static function usage(): array {
		global $wpdb;

		$usage = array(
			'suppliers' => 0,
			'products'  => 0,
			'last'      => null,
		);

		try {
			$usage['suppliers'] = count( Sources::all() );
			$products           = Schema::products();
			$logs               = Schema::logs();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table names.
			$usage['products'] = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT product_id) FROM {$products} WHERE product_id > 0" );
			$row               = $wpdb->get_row( "SELECT event, created_at FROM {$logs} WHERE event IN ('import.full','import.changes','import.error') ORDER BY id DESC LIMIT 1", ARRAY_A );
			// phpcs:enable

			if ( is_array( $row ) ) {
				$usage['last'] = array(
					'at'     => (int) strtotime( (string) $row['created_at'] . ' UTC' ),
					'result' => 'import.error' === $row['event'] ? 'failed' : 'ok',
				);
			}
		} catch ( \Throwable $e ) {
			// Counts are only shown and reported: a fault here never stops the check.
			unset( $e );
		}

		return $usage;
	}

	/**
	 * This shop's host as the site binds the license to it.
	 */
	public static function site_host(): string {
		return self::host( home_url( '/' ) );
	}

	/**
	 * HMAC-SHA256 of a text with the license key, so the site can tell a message comes from this shop
	 * without the key leaving it ('' without a key). For the wake protocol (Wake, Beat); the key itself
	 * is never shown.
	 */
	public static function mac( string $text ): string {
		$key = self::secret( 'key' );

		return '' === $key ? '' : hash_hmac( 'sha256', $text, $key );
	}

	/**
	 * Address of the site's API for a path under /wp-json/cbc/v1/ ('' when no site is allowed).
	 */
	public static function endpoint( string $path ): string {
		$base = self::site();

		return '' === $base ? '' : $base . '/wp-json/cbc/v1/' . ltrim( $path, '/' );
	}

	/** A host as the site reads it (cbc_license_host()): lower case, without www. */
	private static function host( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return (string) preg_replace( '/^www\./', '', strtolower( trim( is_string( $host ) && '' !== $host ? $host : $url, ". \t" ) ) );
	}

	/** The license site: connect.code.hr; outside production a development copy (CBC_LICENSE_URL, http only on a local host). */
	private static function site(): string {
		if ( 'production' === wp_get_environment_type() || ! defined( 'CBC_LICENSE_URL' ) ) {
			return self::SITE_URL;
		}

		$url    = untrailingslashit( (string) CBC_LICENSE_URL );
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$local  = in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || (bool) preg_match( '/\.(local|test|localhost)$/', $host );

		return 'https' === $scheme || ( 'http' === $scheme && $local ) ? $url : '';
	}

	/** The site's public key; outside production a development copy's (CBC_LICENSE_PUBLIC_KEY). */
	private static function public_key(): string {
		return 'production' !== wp_get_environment_type() && defined( 'CBC_LICENSE_PUBLIC_KEY' ) ? trim( (string) CBC_LICENSE_PUBLIC_KEY ) : self::PUBLIC_KEY;
	}

	private static function mask_key( string $key ): string {
		return strlen( $key ) > 8 ? substr( $key, 0, 8 ) . str_repeat( '•', strlen( $key ) - 8 ) : $key;
	}
}
