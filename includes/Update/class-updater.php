<?php
/**
 * Tells WordPress about a newer plugin zip on connect.code.hr (the same site as the license).
 *
 * V2 asks for its own channel (channel=2) and takes only a V2 version (MAJOR and later): V1 shops,
 * which ask without a channel, never get V2 on their own, and a V2 shop is never offered V1.
 * Does not send the license key.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Update;

defined( 'ABSPATH' ) || exit;

class Updater {

	private const TRANSIENT = 'cbc_plugin_update';

	private const ENDPOINT = 'https://connect.code.hr/wp-json/cbc/v1/plugin';

	/** The channel V2 asks for, and the first version it takes. */
	private const CHANNEL = '2';
	private const MAJOR   = '2.0.0';

	private const ICON = 'https://connect.code.hr/wp-content/themes/connect-by-code/assets/images/plugin-icon.svg';

	/** @var array{version: string, download: string, requires: string, requires_php: string, tested: string, homepage: string, icon: string}|null */
	private static ?array $fetched = null;

	private static bool $did_fetch = false;

	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'inject' ) );
		add_filter( 'plugins_api', array( self::class, 'info' ), 20, 3 );
	}

	/**
	 * @param object $transient
	 * @return object
	 */
	public static function inject( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$remote = self::remote( true );
		$plugin = plugin_basename( CBC_FILE );

		// The constant is the version from the start of this request. After an upgrade the
		// files on disk are already newer, so the offer is decided from the header there.
		if ( null === $remote || version_compare( self::installed(), $remote['version'], '>=' ) ) {
			if ( isset( $transient->response ) && is_array( $transient->response ) ) {
				unset( $transient->response[ $plugin ] );
			}

			return $transient;
		}

		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}

		$transient->response[ $plugin ] = (object) array(
			'slug'         => 'connect-by-code',
			'plugin'       => $plugin,
			'new_version'  => $remote['version'],
			'url'          => $remote['homepage'],
			'package'      => $remote['download'],
			'tested'       => $remote['tested'],
			'requires'     => $remote['requires'],
			'requires_php' => $remote['requires_php'],
			'icons'        => array(
				'svg' => self::icon( $remote ),
			),
		);

		return $transient;
	}

	/**
	 * @param mixed  $result
	 * @param string $action
	 * @param object $args
	 * @return mixed
	 */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'connect-by-code' !== $args->slug ) {
			return $result;
		}

		$remote = self::remote();

		if ( null === $remote ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Connect by CODE.',
			'slug'          => 'connect-by-code',
			'version'       => $remote['version'],
			'author'        => 'CODE. d.o.o.',
			'homepage'      => $remote['homepage'],
			'download_link' => $remote['download'],
			'requires'      => $remote['requires'],
			'requires_php'  => $remote['requires_php'],
			'tested'        => $remote['tested'],
			'icons'         => array(
				'svg' => self::icon( $remote ),
			),
			'sections'      => array(
				'description' => 'Ažuriranje Connect by CODE. plugina.',
			),
		);
	}

	/**
	 * Version written in the plugin file now, not the constant loaded when the request started.
	 */
	private static function installed(): string {
		$headers = get_file_data( CBC_FILE, array( 'Version' => 'Version' ), 'plugin' );
		$version = trim( (string) ( $headers['Version'] ?? '' ) );

		return '' !== $version ? $version : CBC_VERSION;
	}

	/**
	 * @return array{version: string, download: string, requires: string, requires_php: string, tested: string, homepage: string, icon: string}|null
	 */
	private static function remote( bool $refresh = false ): ?array {
		if ( self::$did_fetch ) {
			return self::$fetched;
		}

		if ( ! $refresh ) {
			$cached = get_site_transient( self::TRANSIENT );

			if ( is_array( $cached ) ) {
				$cached_version = (string) ( $cached['version'] ?? '' );

				if ( '' === $cached_version ) {
					return null;
				}

				if ( self::package_allowed( (string) ( $cached['download'] ?? '' ) ) ) {
					return $cached;
				}
			}
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'version' => rawurlencode( CBC_VERSION ),
					'channel' => self::CHANNEL,
				),
				self::ENDPOINT
			),
			array( 'timeout' => 10 )
		);

		$empty = array(
			'version'      => '',
			'download'     => '',
			'requires'     => '6.5',
			'requires_php' => '8.0',
			'tested'       => '',
			'homepage'     => 'https://connect.code.hr/',
			'icon'         => '',
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::TRANSIENT, $empty, HOUR_IN_SECONDS );
			self::$did_fetch = true;
			self::$fetched   = null;

			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = $empty;

		if ( is_array( $body ) ) {
			$data['version']      = sanitize_text_field( (string) ( $body['version'] ?? '' ) );
			$data['download']     = esc_url_raw( (string) ( $body['download'] ?? '' ) );
			$data['requires']     = sanitize_text_field( (string) ( $body['requires'] ?? '6.5' ) );
			$data['requires_php'] = sanitize_text_field( (string) ( $body['requires_php'] ?? '8.0' ) );
			$data['tested']       = sanitize_text_field( (string) ( $body['tested'] ?? '' ) );
			$data['homepage']     = esc_url_raw( (string) ( $body['homepage'] ?? 'https://connect.code.hr/' ) );
			$data['icon']         = esc_url_raw( (string) ( $body['icon'] ?? '' ) );
		}

		if ( '' === $data['version'] || version_compare( $data['version'], self::MAJOR, '<' ) || ! self::package_allowed( $data['download'] ) ) {
			set_site_transient( self::TRANSIENT, $empty, HOUR_IN_SECONDS );
			self::$did_fetch = true;
			self::$fetched   = null;

			return null;
		}

		set_site_transient( self::TRANSIENT, $data, 12 * HOUR_IN_SECONDS );
		self::$did_fetch = true;
		self::$fetched   = $data;

		return $data;
	}

	/**
	 * @param array{icon?: string} $remote
	 */
	private static function icon( array $remote ): string {
		$icon = (string) ( $remote['icon'] ?? '' );

		if ( '' === $icon || ! self::package_allowed( $icon ) ) {
			return self::ICON;
		}

		return $icon;
	}

	private static function package_allowed( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$host = strtolower( preg_replace( '/^www\./', '', strtolower( $host ) ) ?? '' );

		return 'connect.code.hr' === $host;
	}
}
