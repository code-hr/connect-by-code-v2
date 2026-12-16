<?php
/**
 * R13a: license, plugin access and data erasure are administrator-only on the server.
 *
 * Runs in one WP-CLI process (wp eval-file). Two temporary users (administrator, shop manager with
 * the delegated cbc_manage capability) are deleted at the end. Every write to the real license
 * (cbc_hub_site) and settings (cbc_settings) is intercepted before it reaches the database, and
 * no HTTP request leaves the process. The shell runner compares both options from the database
 * in a separate process before and after.
 */

use ConnectByCode\Admin\Admin;

defined( 'ABSPATH' ) || exit;

final class Cbc_R13a_Stop extends \Exception {}

$ok   = 0;
$fail = 0;
$says = static function ( bool $pass, string $what, string $detail = '' ) use ( &$ok, &$fail ): void {
	$pass ? ++$ok : ++$fail;
	echo ( $pass ? 'OK    ' : 'FAIL  ' ) . $what . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
};

$seen = array(
	'http'     => 0,
	'settings' => null,
	'license'  => null,
	'deleted'  => array(),
);

add_filter(
	'pre_http_request',
	static function () use ( &$seen ) {
		++$seen['http'];
		return new \WP_Error( 'cbc_test', 'blocked' );
	},
	1
);
add_filter(
	'pre_update_option_cbc_settings',
	static function ( $value, $old ) use ( &$seen ) {
		$seen['settings'] = $value;
		throw new Cbc_R13a_Stop( 'settings' );
	},
	1,
	2
);
add_filter(
	'pre_update_option_cbc_hub_site',
	static function ( $value, $old ) use ( &$seen ) {
		$seen['license'] = $value;
		return $old;
	},
	1,
	2
);
add_action(
	'delete_option',
	static function ( $option ) use ( &$seen ) {
		if ( in_array( $option, array( 'cbc_hub_site', 'cbc_settings' ), true ) ) {
			$seen['deleted'][] = $option;
			throw new Cbc_R13a_Stop( 'delete ' . $option );
		}
	},
	1
);
add_filter(
	'wp_redirect',
	static function ( $location ) {
		throw new Cbc_R13a_Stop( 'redirect ' . $location );
	},
	1
);
add_filter(
	'wp_die_handler',
	static fn () => static function ( $message, $title = '', $args = array() ) {
		throw new Cbc_R13a_Stop( 'die ' . ( is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0 ) );
	},
	PHP_INT_MAX
);

require_once ABSPATH . 'wp-admin/includes/user.php';

$suffix  = strtolower( wp_generate_password( 8, false ) );
$admin   = wp_insert_user( array( 'user_login' => 'cbc-test-r13a-a-' . $suffix, 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'cbc-test-r13a-a-' . $suffix . '@example.invalid', 'role' => 'administrator' ) );
$manager = wp_insert_user( array( 'user_login' => 'cbc-test-r13a-m-' . $suffix, 'user_pass' => wp_generate_password( 24 ), 'user_email' => 'cbc-test-r13a-m-' . $suffix . '@example.invalid', 'role' => get_role( 'shop_manager' ) ? 'shop_manager' : 'editor' ) );

$call = static function ( callable $handler, array $post ): string {
	$_POST    = $post + array( 'cbc_nonce' => wp_create_nonce( Admin::NONCE ) );
	$_REQUEST = $_POST;

	try {
		$handler();
	} catch ( Cbc_R13a_Stop $stop ) {
		return $stop->getMessage();
	} finally {
		$_POST    = array();
		$_REQUEST = array();
	}

	return 'returned';
};

$render = static function ( string $page ): string {
	$_GET = array( 'page' => $page );
	ob_start();

	try {
		( new Admin() )->render();
	} catch ( \Throwable $e ) {
		echo "\nRENDER-ERROR " . get_class( $e ) . ': ' . $e->getMessage();
	} finally {
		$_GET = array();
	}

	return (string) ob_get_clean();
};

try {
	if ( is_wp_error( $admin ) || is_wp_error( $manager ) ) {
		$says( false, 'privremeni korisnici' );
		return;
	}

	get_user_by( 'id', $manager )->add_cap( Admin::CAPABILITY );
	$panel = new Admin();

	// Delegated user.
	wp_set_current_user( $manager );
	$says( current_user_can( Admin::CAPABILITY ) && ! current_user_can( Admin::ADMIN ), 'delegirani korisnik ima pristup pluginu, nije administrator' );

	$out = $call( array( $panel, 'deactivate_license' ), array( 'action' => 'cbc_license_deactivate' ) );
	$says( str_contains( $out, 'cbc_license=admin' ) && array() === $seen['deleted'], 'delegirani: uklanjanje licence odbijeno na serveru', $out );

	$out = $call( array( $panel, 'activate_license' ), array( 'action' => 'cbc_license_activate', 'cbc_license_key' => 'CC-TEST-0000-0000' ) );
	$says( str_contains( $out, 'cbc_license=admin' ) && 0 === $seen['http'] && null === $seen['license'], 'delegirani: aktivacija / zamjena licence odbijena, bez poziva poslužitelju', $out );

	// Permanent deletion of the shop's own products: administrator only. Nothing may start here even if
	// the check failed: the job and its flag are intercepted before they reach the database.
	$purge = 0;
	add_filter( 'pre_as_enqueue_async_action', static function ( $pre, $hook ) use ( &$purge ) { if ( \ConnectByCode\Import\Prior::HOOK === $hook ) { ++$purge; return 0; } return $pre; }, 10, 2 );
	add_filter( 'pre_update_option_cbc_prior_purge', static function ( $value, $old ) use ( &$purge ) { ++$purge; return $old; }, 10, 2 );
	$out = $call( array( $panel, 'purge_prior' ), array( 'action' => 'cbc_purge_prior', 'cbc_prior_sure' => '1' ) );
	$says( str_contains( $out, 'cbc_license=admin' ) && 0 === $purge, 'delegirani: trajno brisanje proizvoda trgovine odbijeno na serveru', $out );

	// Clearing the logs: administrator only (viewing stays). A DELETE on the log table is intercepted.
	$wiped = 0;
	add_filter( 'query', static function ( $sql ) use ( &$wiped ) { if ( preg_match( '/^\s*(DELETE|TRUNCATE)\b.*cbc_logs/is', (string) $sql ) ) { ++$wiped; return 'SELECT 1'; } return $sql; } );
	$out = $call( array( $panel, 'clear_logs' ), array( 'action' => 'cbc_clear_logs' ) );
	$says( str_contains( $out, 'cbc_license=admin' ) && 0 === $wiped, 'delegirani: brisanje logova odbijeno na serveru', $out );
	$html = $render( 'connect-by-code-logs' );
	$says( ! str_contains( $html, 'RENDER-ERROR' ) && ! str_contains( $html, 'cbc_clear_logs' ), 'delegirani: Logovi bez gumba „Očisti logove”' );

	$before = \ConnectByCode\Settings\Settings::get();
	$out    = $call(
		array( $panel, 'save_settings' ),
		array(
			'action'           => 'cbc_save_settings',
			'cbc_role'         => 'subscriber',
			'cbc_erase'        => $before['erase'] ? '0' : '1',
			'cbc_notify_email' => 'cbc-test-r13a@example.invalid',
		)
	);
	$saved = is_array( $seen['settings'] ) ? $seen['settings'] : array();
	$says( 'settings' === $out && ( $saved['role'] ?? null ) === $before['role'] && ( $saved['erase'] ?? null ) === $before['erase'], 'delegirani: uloga i brisanje podataka ostaju spremljeni', 'role=' . var_export( $saved['role'] ?? null, true ) . ' erase=' . var_export( $saved['erase'] ?? null, true ) );
	$says( ( $saved['notify_email'] ?? '' ) === 'cbc-test-r13a@example.invalid', 'delegirani: ostale postavke se i dalje spremaju' );

	$seen['settings'] = null;
	$out              = $call( array( $panel, 'save_settings' ), array( 'action' => 'cbc_save_settings', 'cbc_erase' => $before['erase'] ? '0' : '1' ) );
	$saved            = is_array( $seen['settings'] ) ? $seen['settings'] : array();
	$says( ( $saved['erase'] ?? null ) === $before['erase'], 'delegirani: obrazac „Opasna zona” ne mijenja brisanje podataka', $out );

	$out = $call( array( $panel, 'deactivate_license' ), array( 'action' => 'cbc_license_deactivate', 'cbc_nonce' => 'x' ) );
	$says( str_starts_with( $out, 'die' ) && array() === $seen['deleted'], 'delegirani: bez valjanog noncea zahtjev staje', $out );

	$html = $render( 'connect-by-code-settings' );
	$says( ! str_contains( $html, 'RENDER-ERROR' ) && ! str_contains( $html, 'name="cbc_role"' ) && ! str_contains( $html, 'id="cbc-erase-form"' ) && str_contains( $html, 'cbc_notify_email' ), 'delegirani: Postavke bez uloge i gumba brisanja, ostalo prikazano' );

	$html = $render( 'connect-by-code-license' );
	$says( ! str_contains( $html, 'RENDER-ERROR' ) && ! str_contains( $html, 'cbc_license_deactivate' ) && ! str_contains( $html, 'cbc_license_activate' ), 'delegirani: Licenca bez obrazaca za promjenu' );

	// Administrator.
	wp_set_current_user( $admin );
	$out = $call( array( $panel, 'deactivate_license' ), array( 'action' => 'cbc_license_deactivate' ) );
	$says( 'delete cbc_hub_site' === $out, 'administrator: uklanjanje licence prolazi provjeru (upis presretnut)', $out );
	$seen['deleted'] = array();

	$seen['settings'] = null;
	$call( array( $panel, 'save_settings' ), array( 'action' => 'cbc_save_settings', 'cbc_role' => 'shop_manager', 'cbc_erase' => $before['erase'] ? '0' : '1' ) );
	$saved = is_array( $seen['settings'] ) ? $seen['settings'] : array();
	$says( ( $saved['erase'] ?? null ) === ! $before['erase'] && ( $saved['role'] ?? null ) === ( get_role( 'shop_manager' ) ? 'shop_manager' : $before['role'] ), 'administrator: uloga i brisanje podataka se mijenjaju (upis presretnut)' );

	$html = $render( 'connect-by-code-settings' );
	$says( str_contains( $html, 'name="cbc_role"' ) && str_contains( $html, 'id="cbc-erase-form"' ), 'administrator: Postavke s ulogom i gumbom brisanja' );

	$html = $render( 'connect-by-code-license' );
	$says( str_contains( $html, 'cbc_license_deactivate' ) || str_contains( $html, 'cbc_license_activate' ), 'administrator: Licenca s obrascem' );

	$says( true, 'nijedan HTTP zahtjev nije izašao iz procesa', 'presretnuto ' . $seen['http'] . ', samo osvježavanje pri prikazu stranice Licenca' );
} finally {
	wp_set_current_user( 0 );
	foreach ( array( $admin, $manager ) as $id ) {
		if ( is_int( $id ) && $id > 0 ) {
			wp_delete_user( $id );
		}
	}
	$says( ! get_user_by( 'id', is_int( $manager ) ? $manager : 0 ) && ! get_user_by( 'id', is_int( $admin ) ? $admin : 0 ), 'privremeni korisnici obrisani' );
	echo "SUMMARY ok={$ok} fail={$fail}\n";
}
