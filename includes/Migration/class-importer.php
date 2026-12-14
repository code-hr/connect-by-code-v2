<?php
/**
 * Postavke → Napredno: upload a sealed V1 file, show what it contains, then store it
 * after an administrator confirms. The file stays encrypted on disk until then.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\License\License;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Invalid_Field;

defined( 'ABSPATH' ) || exit;

class Importer {

	private const TRANSIENT = 'cbc_v1_import_';

	public static function register(): void {
		add_action( 'admin_post_cbc_v1_preview', array( self::class, 'preview' ) );
		add_action( 'admin_post_cbc_v1_import', array( self::class, 'confirm' ) );
		add_action( 'admin_post_cbc_v1_cancel', array( self::class, 'cancel' ) );
	}

	public static function preview(): void {
		Admin::guard( Admin::ADMIN );

		$file = $_FILES['cbc_v1_file'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().

		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) ( $file['tmp_name'] ?? '' ) ) ) {
			self::refuse( __( 'Odaberi datoteku izvoza iz V1.', 'connect-by-code' ) );
		}

		$bytes = (string) file_get_contents( (string) $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- uploaded file, read once.

		if ( '' === $bytes || strlen( $bytes ) > 32 * 1024 * 1024 ) {
			self::refuse( __( 'Datoteka izvoza je prazna ili je prevelika.', 'connect-by-code' ) );
		}

		try {
			Bundle::open( $bytes, self::key(), self::host() );
		} catch ( \InvalidArgumentException $error ) {
			self::refuse( self::why( $error->getMessage() ) );
		}

		self::store( $bytes );
		Admin::done( Settings_Page::url( 'advanced', array( 'cbc_v1' => 'preview' ) ) );
	}

	public static function confirm(): void {
		Admin::guard( Admin::ADMIN );

		$bytes = self::stored();

		if ( null === $bytes ) {
			self::refuse( __( 'Pregled je istekao. Učitaj datoteku ponovno.', 'connect-by-code' ) );
		}

		try {
			$payload = Bundle::open( $bytes, self::key(), self::host() );
			$result  = Apply::run( $payload, self::license(), self::shop() );
		} catch ( \InvalidArgumentException $error ) {
			self::forget();
			self::refuse( self::why( $error->getMessage() ) );
		}

		self::forget();
		Admin::done( Settings_Page::url( 'advanced', array( 'cbc_imported' => (string) count( $result['created'] ) ) ) );
	}

	public static function cancel(): void {
		Admin::guard( Admin::ADMIN );
		self::forget();
		Admin::done( Settings_Page::url( 'advanced' ) );
	}

	/**
	 * @return array{preview: ?array<string, mixed>, imported: string}
	 */
	public static function view(): array {
		$preview  = null;
		$imported = isset( $_GET['cbc_imported'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['cbc_imported'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display after a redirect.

		if ( isset( $_GET['cbc_v1'] ) && 'preview' === sanitize_key( wp_unslash( (string) $_GET['cbc_v1'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
			$bytes = self::stored();

			if ( null !== $bytes ) {
				try {
					$open    = Bundle::open( $bytes, self::key(), self::host() );
					$preview = Apply::summary( $open );
					$note    = Apply::vat_note( is_array( $open['settings'] ?? null ) ? $open['settings'] : array(), self::shop() );
					$stop    = Apply::vat_reason( is_array( $open['settings'] ?? null ) ? $open['settings'] : array(), self::shop() );

					if ( '' !== $stop ) {
						$preview['vat'] = $stop;
					} elseif ( '' !== $note ) {
						$preview['vat'] = $note;
					}
				} catch ( \InvalidArgumentException $error ) {
					$preview = array( 'error' => self::why( $error->getMessage() ) );
				}
			}
		}

		return array(
			'preview'  => $preview,
			'imported' => $imported,
		);
	}

	private static function store( string $bytes ): void {
		$dir  = Certs::dir( true );
		$name = 'mig-' . bin2hex( random_bytes( 16 ) ) . '.bin';

		if ( false === file_put_contents( $dir . '/' . $name, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::refuse( __( 'Datoteka se ne može privremeno spremiti.', 'connect-by-code' ) );
		}

		chmod( $dir . '/' . $name, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		set_transient( self::TRANSIENT . get_current_user_id(), $name, HOUR_IN_SECONDS );
	}

	private static function stored(): ?string {
		$name = (string) get_transient( self::TRANSIENT . get_current_user_id() );

		if ( ! preg_match( '/^mig-[a-f0-9]{32}\.bin$/', $name ) ) {
			return null;
		}

		$file = Certs::dir() . '/' . $name;

		if ( ! is_readable( $file ) ) {
			return null;
		}

		$bytes = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- private file this import stored.

		return '' === $bytes ? null : $bytes;
	}

	private static function forget(): void {
		$name = (string) get_transient( self::TRANSIENT . get_current_user_id() );
		delete_transient( self::TRANSIENT . get_current_user_id() );

		if ( preg_match( '/^mig-[a-f0-9]{32}\.bin$/', $name ) ) {
			wp_delete_file( Certs::dir() . '/' . $name );
		}
	}

	/**
	 * @return array{active: bool, limit: int|null, brand: bool, article: bool}
	 */
	private static function license(): array {
		return array(
			'active'  => License::is_active(),
			'limit'   => License::suppliers_limit(),
			'brand'   => License::allows_brand_margin(),
			'article' => License::allows_article_margin(),
		);
	}

	/**
	 * @return array{currency: string, taxes: string}
	 */
	private static function shop(): array {
		$taxes = 'yes' === get_option( 'woocommerce_calc_taxes' )
			? ( 'yes' === get_option( 'woocommerce_prices_include_tax' ) ? 'gross' : 'net' )
			: 'off';

		return array(
			'currency' => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '',
			'taxes'    => $taxes,
		);
	}

	private static function key(): string {
		return Bundle::key( wp_salt( 'auth' ) );
	}

	private static function host(): string {
		return (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	}

	private static function why( string $code ): string {
		if ( str_contains( $code, 'Uvoz nije dovršen' ) || str_contains( $code, 'Licenca' ) || str_contains( $code, 'više dobavljača' ) ) {
			return $code;
		}

		$messages = array(
			'format'    => __( 'Datoteka nije izvoz za V2 ili je starijeg oblika.', 'connect-by-code' ),
			'integrity' => __( 'Datoteka je oštećena ili nije izvezena na ovoj instalaciji.', 'connect-by-code' ),
			'host'      => __( 'Datoteka nije za ovu domenu.', 'connect-by-code' ),
			'token'     => __( 'Datoteka sadrži podatak koji se ne prenosi. Izvezi je ponovno iz V1.', 'connect-by-code' ),
			'key'       => __( 'Datoteka se ne može otvoriti na ovoj instalaciji.', 'connect-by-code' ),
		);

		return $messages[ $code ] ?? __( 'Datoteka se ne može pročitati.', 'connect-by-code' );
	}

	private static function refuse( string $message ): void {
		Admin::refuse( new Invalid_Field( $message, 'cbc_v1_file' ), 'cbc_settings_error_' . get_current_user_id(), Settings_Page::url( 'advanced' ) );
	}
}
