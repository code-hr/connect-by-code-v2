<?php
/**
 * Calls admin handlers (admin-post and AJAX) from WP-CLI as a given user and returns what the
 * browser would get, without ending the process: wp_die(), wp_send_json_*() and redirects are
 * turned into a result. Used by tests/run.php and tests/manual/korak-*.sh. Also reads the field
 * mapping tables as the browser shows them and sends what field-map.js would.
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

// A handler that starts work (run now, the wizard's probe) dispatches Action Scheduler's async runner;
// in a test it would take the temporary suppliers' tasks before the test runs them itself.
add_filter( 'action_scheduler_allow_async_request_runner', '__return_false' );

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

/**
 * The field mapping tables (partials/field-map-sources.php) as the browser shows them: per source
 * the selected feed fields of every row (value and text), the conversions, examples and VAT choice.
 *
 * @return array<string, array{rows: array, vat: string, options: array<string, string>}> By source id;
 *         options: field label → value, from the first row.
 */
function cbc_test_field_map( string $html ): array {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
	libxml_clear_errors();

	$xp  = new DOMXPath( $doc );
	$out = array();

	foreach ( $xp->query( '//section[@data-fieldmap-source]' ) as $section ) {
		$rows = array();

		foreach ( $xp->query( './/tr[@data-fieldmap-target]', $section ) as $tr ) {
			$picks = array();

			foreach ( $xp->query( './/select[@data-fieldmap-pick]', $tr ) as $select ) {
				$option  = $xp->query( './/option[@selected]', $select )->item( 0 ) ?? $xp->query( './/option', $select )->item( 0 );
				$picks[] = array( $option->getAttribute( 'value' ), trim( preg_replace( '/\s+/u', ' ', $option->textContent ) ) );
			}

			$input = static function ( string $hook ) use ( $xp, $tr ): ?string {
				$node = $xp->query( ".//input[@{$hook}]", $tr )->item( 0 );

				return $node ? $node->getAttribute( 'value' ) : null;
			};

			$convert = $xp->query( './/*[@data-fieldmap-convert]', $tr )->item( 0 );

			$rows[ $tr->getAttribute( 'data-fieldmap-target' ) ] = array(
				'picks'    => $picks,
				'split'    => $input( 'data-fieldmap-split' ),
				'stock'    => $input( 'data-fieldmap-stock' ),
				'examples' => trim( (string) $xp->query( './/td[@data-fieldmap-examples]', $tr )->item( 0 )?->textContent ),
				'required' => (bool) $xp->query( './th/span', $tr )->length,
				'more'     => (bool) $xp->query( 'ancestor::details', $tr )->length,
				'convert'  => $convert ? ! $convert->hasAttribute( 'hidden' ) : null,
				'levels'   => trim( (string) $xp->query( './/*[@data-fieldmap-convert]/p', $tr )->item( 0 )?->textContent ),
			);
		}

		$unused = array();

		foreach ( $xp->query( './/li[@data-fieldmap-field][not(@hidden)]', $section ) as $li ) {
			$unused[ $li->getAttribute( 'data-fieldmap-field' ) ] = trim( (string) $xp->query( './strong', $li )->item( 0 )?->textContent );
		}

		$options = array();

		foreach ( $xp->query( './/tr[@data-fieldmap-target][1]//select[@data-fieldmap-pick][1]/option', $section ) as $option ) {
			$options[ preg_replace( '/ \(\d+ %\)$/', '', trim( $option->textContent ) ) ] = $option->getAttribute( 'value' );
		}

		$vat = $xp->query( './/select[@data-fieldmap-vat]/option[@selected]', $section )->item( 0 );

		$out[ $section->getAttribute( 'data-fieldmap-source' ) ] = array(
			'rows'    => $rows,
			'vat'     => $vat ? $vat->getAttribute( 'value' ) : '0',
			'options' => $options,
			'unused'  => $unused,
			'count'   => trim( (string) $xp->query( './/*[@data-fieldmap-unused-count]', $section )->item( 0 )?->textContent ),
			'records' => trim( preg_replace( '/\s+/u', ' ', (string) $xp->query( './/*[@data-fieldmap-records]', $section )->item( 0 )?->textContent ) ),
		);
	}

	return $out;
}

/**
 * What field-map.js read() sends for these tables, with changes merged in by source and field.
 */
function cbc_test_field_map_post( array $map, array $change = array() ): string {
	$out = array();

	foreach ( $map as $id => $source ) {
		$fields = array();

		foreach ( $source['rows'] as $target => $row ) {
			$picks = array_values( array_filter( array_column( $row['picks'], 0 ), 'strlen' ) );

			if ( $picks ) {
				$fields[ $target ] = ( 'keep' === $picks[0] ? array( 'keep' => 1 ) : array( 'paths' => array_map( 'intval', $picks ) ) )
					+ array_filter( array( 'split' => $row['split'], 'stock' => $row['stock'] ), static fn( $v ) => null !== $v );
			}
		}

		$out[ $id ] = array( 'fields' => array_replace_recursive( $fields, $change[ $id ] ?? array() ), 'vat' => (int) $source['vat'] );
	}

	return (string) wp_json_encode( $out );
}
