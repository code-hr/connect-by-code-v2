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
 * every key with its example, the selected "Uvozi kao" (value and text), the offered choices and
 * the settings; the join of another source than the main one.
 *
 * @return array<string, array> By source id: main, keys (by index; label is the path, name what the row shows), by (label → index), join, joined, ask, pick, name, vat, search, count.
 */
function cbc_test_field_map( string $html ): array {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
	libxml_clear_errors();

	$xp   = new DOMXPath( $doc );
	$out  = array();
	$text = static fn( $node ) => trim( preg_replace( '/\s+/u', ' ', (string) $node?->textContent ) );

	foreach ( $xp->query( '//section[@data-fieldmap-source]' ) as $section ) {
		$keys = array();

		foreach ( $xp->query( './/tr[@data-fieldmap-key]', $section ) as $tr ) {
			$select = $xp->query( './/select[@data-fieldmap-as]', $tr )->item( 0 );
			$option = $xp->query( './/option[@selected]', $select )->item( 0 ) ?? $xp->query( './/option', $select )->item( 0 );
			// The settings wait in the next row (data-fieldmap-extra), opened by the gear or not.
			$extra  = $xp->query( 'following-sibling::tr[1][@data-fieldmap-extra]', $tr )->item( 0 );
			$input  = static fn( string $hook ) => $xp->query( ".//input[@{$hook}]", $extra )->item( 0 )?->getAttribute( 'value' );
			$opts   = static function ( $tr ) use ( $xp ) {
				$out = array();

				foreach ( $xp->query( './/*[@data-fieldmap-opt][not(ancestor::*[@data-fieldmap-setting][@hidden])]', $tr ) as $node ) {
					$value = 'select' === $node->nodeName ? ( $xp->query( './/option[@selected]', $node )->item( 0 ) ?? $xp->query( './/option', $node )->item( 0 ) )->getAttribute( 'value' ) : ( 'textarea' === $node->nodeName ? $node->textContent : $node->getAttribute( 'value' ) );

					$out[ $node->getAttribute( 'data-fieldmap-opt' ) ] = $value;
				}

				return $out;
			};

			$keys[ (int) $tr->getAttribute( 'data-fieldmap-key' ) ] = array(
				'label'   => $tr->getAttribute( 'data-fieldmap-path' ),
				'name'    => $text( $xp->query( './th', $tr )->item( 0 ) ),
				'example' => $text( $xp->query( './td', $tr )->item( 0 ) ),
				'as'      => $option->getAttribute( 'value' ),
				'text'    => $text( $option ),
				'options' => array_map( static fn( $o ) => $o->getAttribute( 'value' ), iterator_to_array( $xp->query( './/option', $select ) ) ),
				'split'   => $input( 'data-fieldmap-opt="split"' ),
				'stock'   => $input( 'data-fieldmap-opt="stock"' ),
				// Settings shown with the choice, as the form sends them (field-map.js read()).
				'opts'    => $opts( $extra ),
				'levels'  => $text( $xp->query( './/p[@data-fieldmap-setting="keep:stock"]', $extra )->item( 0 ) ),
				// The choice's own settings, without the engine's rules (fallback, map, template, …).
				'shown'   => array_map( static fn( $n ) => $n->getAttribute( 'data-fieldmap-setting' ), iterator_to_array( $xp->query( './/div[contains(@class,"fieldmap__settings")]/*[@data-fieldmap-setting][not(@hidden)][not(.//*[@data-fieldmap-opt="fallback" or @data-fieldmap-opt="map" or @data-fieldmap-opt="template" or @data-fieldmap-opt="prefix" or @data-fieldmap-opt="out" or @data-fieldmap-opt="levels" or @data-fieldmap-opt="unknown"])]', $extra ) ) ),
				'gear'    => (bool) $xp->query( './/*[@data-fieldmap-gear]', $tr )->length,
			);
		}

		$join = $xp->query( './/select[@data-fieldmap-join-select]/option[@selected]', $section )->item( 0 );
		$vat  = $xp->query( './/label[@data-fieldmap-setting="msrp"][not(@hidden)]//option[@selected]', $section )->item( 0 );

		$out[ $section->getAttribute( 'data-fieldmap-source' ) ] = array(
			'main'   => $section->hasAttribute( 'data-fieldmap-main' ),
			'keys'   => $keys,
			'order'  => array_keys( $keys ),
			'by'     => array_combine( array_column( $keys, 'label' ), array_keys( $keys ) ),
			'join'   => $join ? $join->getAttribute( 'value' ) : ( $xp->query( './/select[@data-fieldmap-join-select]', $section )->length ? '' : null ),
			'joined' => (bool) $xp->query( './/*[@data-fieldmap-joined][not(@hidden)]', $section )->length,
			'ask'    => (bool) $xp->query( './/*[@data-fieldmap-join-ask][not(@hidden)]', $section )->length,
			'pick'   => (bool) $xp->query( './/*[@data-fieldmap-join-pick][not(@hidden)]', $section )->length,
			'name'   => $text( $xp->query( './/*[@data-fieldmap-join-name]', $section )->item( 0 ) ),
			'vat'    => $vat ? $vat->getAttribute( 'value' ) : '1',
			'search' => (bool) $xp->query( './/*[@data-fieldmap-search]', $section )->length,
			'count'  => $text( $xp->query( './/*[contains(@class,"fieldmap__count")]', $section )->item( 0 ) ),
		);
	}

	return $out;
}

/**
 * What field-map.js read() sends for these tables, with changes by source: a key's label → its
 * choice (or as, split, stock; '' empties it), and join.
 */
function cbc_test_field_map_post( array $map, array $change = array() ): string {
	$out = array();

	foreach ( $map as $id => $source ) {
		$keys = array();

		foreach ( $source['keys'] as $i => $key ) {
			$keys[ $i ] = array( 'key' => $key['label'], 'as' => $key['as'] ) + $key['opts'];
		}

		foreach ( $change[ $id ] ?? array() as $label => $to ) {
			if ( 'join' !== $label ) {
				$keys[ $source['by'][ $label ] ] = array_merge( array( 'key' => $label ), is_array( $to ) ? $to : array( 'as' => $to ) );
			}
		}

		$out[ $id ] = array(
			'keys' => array_filter( $keys, static fn( $k ) => '' !== $k['as'] ),
			'vat'  => (int) $source['vat'],
			'join' => (string) ( $change[ $id ]['join'] ?? $source['join'] ?? '' ),
		);
	}

	return (string) wp_json_encode( $out );
}
