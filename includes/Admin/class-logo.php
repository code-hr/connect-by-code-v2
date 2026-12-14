<?php
/**
 * An own supplier's logo (partials/logo.php, sources.js): an image of the media library, its id in
 * the profile (logo). The upload goes through WordPress (media_handle_upload) and takes only PNG, JPEG
 * or WebP, checked by its content, up to MAX_BYTES; it needs upload_files besides the plugin's access.
 * In the wizard the image is only uploaded and its id goes with the new supplier; on the tab
 * Povezivanje it is stored for the supplier at once. Replacing or removing a logo only changes the id:
 * the image stays in the media library, and nothing is fetched, read or imported.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Profile\Profiles;

defined( 'ABSPATH' ) || exit;

class Logo {

	/** The largest image taken. */
	public const MAX_BYTES = 2 * MB_IN_BYTES;

	/** What may be uploaded: extension => type. */
	private const MIMES = array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
	);

	public static function register(): void {
		add_action( 'wp_ajax_cbc_logo', array( self::class, 'ajax' ) );
	}

	/** The logo's address for an attachment id: an image of the media library, else ''. */
	public static function url( int $id ): string {
		if ( $id < 1 || ! wp_attachment_is_image( $id ) ) {
			return '';
		}

		return (string) ( wp_get_attachment_image_url( $id, 'medium' ) ?: wp_get_attachment_url( $id ) );
	}

	/** An own supplier: one not made from a template, so its logo is the user's. */
	public static function own( string $supplier ): bool {
		return isset( Profiles::all()[ $supplier ] ) && ! isset( Wizard::templates()[ $supplier ] );
	}

	/**
	 * cbc_logo: an image uploaded (logo), or with remove the supplier's logo unset. With supplier (an
	 * own supplier) the change is stored for it; without it (the wizard) the image is only uploaded.
	 * Answers id and url.
	 */
	public static function ajax(): void {
		Admin::ajax_guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$supplier = sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) );
		$remove   = ! empty( $_POST['remove'] );
		// phpcs:enable

		if ( '' !== $supplier && ! self::own( $supplier ) ) {
			Admin::fail( __( 'Logotip se postavlja samo vlastitom dobavljaču.', 'connect-by-code' ), 400 );
		}

		if ( $remove ) {
			if ( '' !== $supplier ) {
				Profiles::logo( $supplier, 0 );
			}

			wp_send_json_success( array( 'id' => 0, 'url' => '' ) );
		}

		if ( ! current_user_can( 'upload_files' ) ) {
			Admin::fail( __( 'Nemaš ovlasti za dodavanje slika u medijateku.', 'connect-by-code' ), 403 );
		}

		$id = self::upload();

		if ( '' !== $supplier ) {
			Profiles::logo( $supplier, $id );
		}

		wp_send_json_success( array( 'id' => $id, 'url' => self::url( $id ) ) );
	}

	/** The uploaded file (logo) as an attachment: PNG, JPEG or WebP by its content, not its name; ends the request otherwise. */
	private static function upload(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in ajax_guard(); the file is checked below.
		$file = isset( $_FILES['logo'] ) && is_array( $_FILES['logo'] ) ? $_FILES['logo'] : array();
		// phpcs:enable
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );

		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			Admin::fail( __( 'Slika nije primljena. Odaberi je ponovno.', 'connect-by-code' ), 400 );
		}

		if ( (int) filesize( $tmp ) > self::MAX_BYTES ) {
			/* translators: %s: largest size, e.g. 2 MB */
			Admin::fail( sprintf( __( 'Slika je veća od %s.', 'connect-by-code' ), size_format( self::MAX_BYTES ) ), 400 );
		}

		$check = wp_check_filetype_and_ext( $tmp, $name, self::MIMES );
		$image = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $tmp ) : getimagesize( $tmp );
		$types = array( IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP );

		if ( empty( $check['type'] ) || ! is_array( $image ) || ! in_array( (int) $image[2], $types, true ) || image_type_to_mime_type( (int) $image[2] ) !== $check['type'] ) {
			Admin::fail( __( 'Logotip mora biti slika PNG, JPG ili WebP.', 'connect-by-code' ), 400 );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$id = media_handle_upload(
			'logo',
			0,
			array(),
			array(
				'test_form' => false,
				'mimes'     => self::MIMES,
			)
		);

		if ( is_wp_error( $id ) ) {
			Admin::fail( $id->get_error_message(), 400 );
		}

		return (int) $id;
	}

	/** An id the wizard sent: an image of the media library the user may see, else 0. */
	public static function posted( string $value ): int {
		$id = absint( $value );

		return $id && wp_attachment_is_image( $id ) && current_user_can( 'read_post', $id ) ? $id : 0;
	}
}
