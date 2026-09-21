<?php
/**
 * Hardcoded local license storage. Swap later for a remote validator.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\License;

use ConnectByCode\Logs\Log_Store;

defined( 'ABSPATH' ) || exit;

class License_Service {

	public const OPTION    = 'cbc_license';
	public const VALID_KEY = 'CC-1234-5678-ABCD';
	public const PLAN      = 'Pro';
	public const EXPIRES   = '2028-01-01 00:00:00';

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

		if ( ! is_array( $stored ) || '' === trim( (string) ( $stored['key'] ?? '' ) ) ) {
			return array();
		}

		return array(
			'key'           => (string) $stored['key'],
			'status'        => self::STATUS_EXPIRED === ( $stored['status'] ?? '' ) ? self::STATUS_EXPIRED : self::STATUS_ACTIVE,
			'activated_at'  => (int) ( $stored['activated_at'] ?? 0 ),
			'expires_at'    => (int) ( $stored['expires_at'] ?? 0 ),
			'plan'          => '' !== (string) ( $stored['plan'] ?? '' ) ? (string) $stored['plan'] : self::PLAN,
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
		return self::has_license() && ! self::is_expired();
	}

	public static function status(): string {
		if ( ! self::has_license() ) {
			return self::STATUS_NONE;
		}

		return self::is_expired() ? self::STATUS_EXPIRED : self::STATUS_ACTIVE;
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

		if ( self::VALID_KEY !== $key ) {
			return new \WP_Error(
				'cbc_license_invalid',
				__( 'Licenca nije valjana. Provjeri licencni ključ i pokušaj ponovno.', 'connect-by-code' )
			);
		}

		$activated = time();
		$expires   = self::expires_timestamp();

		update_option(
			self::OPTION,
			array(
				'key'          => $key,
				'status'       => self::STATUS_ACTIVE,
				'activated_at' => $activated,
				'expires_at'   => $expires,
				'plan'         => self::PLAN,
			),
			false
		);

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
		$data           = self::get();
		$has_license    = array() !== $data;
		$is_expired     = self::is_expired();
		$is_active      = $has_license && ! $is_expired;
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
		$suppliers_limit = self::SUPPLIERS_LIMIT;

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
			'includes'           => array(
				__( 'Sinkronizacija kataloga, cijena i zaliha', 'connect-by-code' ),
				__( 'Mapiranje polja i kategorija', 'connect-by-code' ),
				__( 'Automatske periodičke sinkronizacije', 'connect-by-code' ),
				__( 'Pristup svim konektorima', 'connect-by-code' ),
				__( 'Prioritetna podrška', 'connect-by-code' ),
			),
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

	private static function expires_timestamp(): int {
		$dt = date_create( self::EXPIRES, wp_timezone() );

		return $dt ? $dt->getTimestamp() : strtotime( self::EXPIRES );
	}
}
