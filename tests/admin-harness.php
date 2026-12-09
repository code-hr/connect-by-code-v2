<?php
/**
 * Calls admin handlers (admin-post and AJAX) from WP-CLI as a given user and returns what the
 * browser would get, without ending the process: wp_die(), wp_send_json_*() and redirects are
 * turned into a result. Used by tests/run.php and tests/manual/korak-7.sh.
 *
 *     $r = cbc_test_call( array( Supplier_List::class, 'run' ), array( 'supplier' => 'x' ), $admin, true );
 *     // $r: status (HTTP), json (decoded body or null), redirect (URL or ''), body (raw output).
 *
 * @package ConnectByCode
 */

defined( 'WP_CLI' ) || exit;

if ( ! class_exists( 'CBC_Test_Exit' ) ) {
	/**
	 * Thrown in place of wp_die() and redirects.
	 */
	class CBC_Test_Exit extends \Exception {

		public function __construct( public int $status, public string $redirect = '' ) {
			parent::__construct( 'exit' );
		}
	}
}

if ( ! defined( 'DOING_AJAX' ) ) {
	// wp_send_json_*() ends with wp_die() (catchable here) only while an AJAX request runs.
	define( 'DOING_AJAX', true );
}

/**
 * @param callable $handler   The hooked handler.
 * @param array    $post      $_POST fields; nonce fields as given.
 * @param int      $user      User id (0: logged out).
 * @param bool     $add_nonce Adds a valid nonce for that user (nonce and cbc_nonce).
 */
function cbc_test_call( callable $handler, array $post, int $user, bool $add_nonce = false ): array {
	$status = 200;

	wp_set_current_user( $user );

	if ( $add_nonce ) {
		$post += array(
			'nonce'     => wp_create_nonce( \ConnectByCode\Admin\Admin::NONCE ),
			'cbc_nonce' => wp_create_nonce( \ConnectByCode\Admin\Admin::NONCE ),
		);
	}

	$_POST    = wp_slash( $post );
	$_REQUEST = $_POST;

	// wp_send_json_*() dies with response null after setting its status; any other wp_die() is an error page.
	$handler_die = static function ( $message, $title = '', $args = array() ) use ( &$status ) {
		$args = is_array( $args ) ? $args : array();

		throw new CBC_Test_Exit( array_key_exists( 'response', $args ) && null === $args['response'] ? $status : (int) ( $args['response'] ?? 500 ) );
	};
	$die = static fn() => $handler_die;
	$code     = static function ( $header, $code ) use ( &$status ) {
		$status = (int) $code;

		return $header;
	};
	$redirect = static function ( $location ) {
		throw new CBC_Test_Exit( 302, (string) $location );
	};

	add_filter( 'wp_die_ajax_handler', $die, 999 );
	add_filter( 'wp_die_handler', $die, 999 );
	add_filter( 'status_header', $code, 999, 2 );
	add_filter( 'wp_redirect', $redirect, PHP_INT_MIN );

	ob_start();
	$exit = null;

	try {
		$handler();
	} catch ( CBC_Test_Exit $e ) {
		$exit = $e;
	} finally {
		$body = (string) ob_get_clean();

		remove_filter( 'wp_die_ajax_handler', $die, 999 );
		remove_filter( 'wp_die_handler', $die, 999 );
		remove_filter( 'status_header', $code, 999 );
		remove_filter( 'wp_redirect', $redirect, PHP_INT_MIN );

		$_POST    = array();
		$_REQUEST = array();
	}

	$json = json_decode( $body, true );

	// From WP-CLI the headers are already sent, so an AJAX error's status comes from its body (Admin::fail).
	if ( is_array( $json ) && false === ( $json['success'] ?? null ) && isset( $json['data']['status'] ) ) {
		$status = (int) $json['data']['status'];
	} elseif ( null !== $exit ) {
		$status = $exit->status;
	}

	return array(
		'status'   => $status,
		'json'     => $json,
		'redirect' => null !== $exit ? $exit->redirect : '',
		'body'     => $body,
	);
}

/**
 * Forgets the calls a test supplier's sources made (Recent), before the supplier is deleted: the
 * records of real suppliers stay.
 */
function cbc_test_forget_calls( string $id ): void {
	$profile = \ConnectByCode\Profile\Profiles::get( $id );
	$recent  = get_option( 'cbc_recent', array() );

	if ( ! $profile || ! is_array( $recent ) ) {
		return;
	}

	foreach ( $profile->sources as $source ) {
		unset( $recent[ \ConnectByCode\Source\Recent::key( $source, $profile ) ] );
	}

	update_option( 'cbc_recent', $recent, false );
}
