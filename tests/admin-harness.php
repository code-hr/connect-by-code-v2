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

require_once __DIR__ . '/recent-guard.php';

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
 * @param int      $tries     Times a pending request was sent again.
 */
function cbc_test_call( callable $handler, array $post, int $user, bool $add_nonce = false, int $tries = 0 ): array {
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

	// A request the probe answers once it has read its sources again (pending): as admin.js settled(),
	// the probe runs to its end (here, in place of Action Scheduler) and the request is sent again.
	if ( ! empty( $json['data']['pending'] ) && isset( $post['token'] ) && $tries < 3 ) {
		cbc_test_probe( (string) $post['token'] );

		return cbc_test_call( $handler, $post, $user, false, $tries + 1 );
	}

	return array(
		'status'   => $status,
		'json'     => $json,
		'redirect' => null !== $exit ? $exit->redirect : '',
		'body'     => $body,
	);
}

/**
 * Runs a draft's probe to its end in this process, task after task, as Action Scheduler would.
 */
function cbc_test_probe( string $token ): void {
	for ( $i = 0; $i < 1000 && as_next_scheduled_action( \ConnectByCode\Admin\Probe::HOOK, array( $token ) ); $i++ ) {
		as_unschedule_all_actions( \ConnectByCode\Admin\Probe::HOOK, array( $token ) );
		\ConnectByCode\Admin\Probe::handle( $token );
	}
}

/**
 * Forgets the calls a test supplier's sources made (Recent), before the supplier is deleted: the
 * records of real suppliers stay.
 */
function cbc_test_forget_calls( string $id ): void {
	$profile = \ConnectByCode\Profile\Profiles::get( $id );

	if ( $profile ) {
		cbc_test_recent_forget( array_map( static fn( $source ) => \ConnectByCode\Source\Recent::key( $source, $profile ), $profile->sources ) );
	}
}

/**
 * Makes this test process see only the test suppliers (test-*), so a check does not depend on which
 * real suppliers the shop has or how many: the supplier limit, "already added" and the order count
 * the test suppliers only. Nothing is written: the real profiles stay in the database, every save of
 * the profiles keeps them, other processes (scheduled syncs) see them as always, and the license
 * code is not touched.
 *
 * @return callable Ends the isolation.
 */
function cbc_test_isolate_suppliers(): callable {
	global $wpdb;

	$test = static fn( $all ) => is_array( $all ) ? array_filter( $all, static fn( $id ) => str_starts_with( (string) $id, 'test-' ), ARRAY_FILTER_USE_KEY ) : $all;
	$keep = static function ( $value ) use ( $wpdb ) {
		$raw  = maybe_unserialize( (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cbc_profiles'" ) );
		$real = is_array( $raw ) ? array_filter( $raw, static fn( $id ) => ! str_starts_with( (string) $id, 'test-' ), ARRAY_FILTER_USE_KEY ) : array();

		// The real suppliers first, in their order, whatever the test saves.
		return is_array( $value ) ? $real + array_diff_key( $value, $real ) : $value;
	};

	add_filter( 'option_cbc_profiles', $test, PHP_INT_MAX );
	add_filter( 'pre_update_option_cbc_profiles', $keep, PHP_INT_MAX );

	return static function () use ( $test, $keep ): void {
		remove_filter( 'option_cbc_profiles', $test, PHP_INT_MAX );
		remove_filter( 'pre_update_option_cbc_profiles', $keep, PHP_INT_MAX );
	};
}

/**
 * The plugin's global settings (Settings::OPTION) live only in this test process: saving them runs
 * every check of the real code but never writes the database, so a scheduled sync of a real supplier
 * running meanwhile reads the shop's settings as they are, and a fatal error leaves nothing behind.
 *
 * @return callable Ends the isolation.
 */
function cbc_test_isolate_settings(): callable {
	$option = \ConnectByCode\Support\Settings::OPTION;
	$store  = get_option( $option, array() );
	$store  = is_array( $store ) ? $store : array();
	$read   = static function () use ( &$store ) {
		return $store;
	};
	// The new value stays here; returning the old one makes update_option() write nothing.
	$write = static function ( $value, $old ) use ( &$store ) {
		$store = is_array( $value ) ? $value : array();

		return $old;
	};

	add_filter( "pre_option_{$option}", $read, PHP_INT_MAX );
	add_filter( "pre_update_option_{$option}", $write, PHP_INT_MAX, 2 );

	return static function () use ( $option, $read, $write ): void {
		remove_filter( "pre_option_{$option}", $read, PHP_INT_MAX );
		remove_filter( "pre_update_option_{$option}", $write, PHP_INT_MAX );
	};
}

/**
 * The field mapping tables (partials/field-map-sources.php) as the browser shows them: per source
 * every key with its example, the selected "Uvozi kao" (value and text) and the offered choices;
 * the product identifier of another source than the main one; the warnings.
 *
 * @return array<string, array> By source id: main, keys (by index; label is the path, name what the row shows), more (rows added under the table), add, by (label → index), join, label (the identifier's), name (the chosen key), ask, rules, search, count.
 */
function cbc_test_field_map( string $html ): array {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
	libxml_clear_errors();

	$xp     = new DOMXPath( $doc );
	$out    = array();
	$text   = static fn( $node ) => trim( preg_replace( '/\s+/u', ' ', (string) $node?->textContent ) );
	$picked = static fn( $select ) => $xp->query( './/option[@selected]', $select )->item( 0 ) ?? $xp->query( './/option', $select )->item( 0 );

	// One table of every source's rows (data-fieldmap-of), each source's link in Napredne postavke (8.9.4).
	foreach ( $xp->query( '//*[@data-fieldmap-source]' ) as $section ) {
		$keys = array();
		$of   = '[@data-fieldmap-of="' . $section->getAttribute( 'data-fieldmap-source' ) . '"]';

		foreach ( $xp->query( '//tr[@data-fieldmap-key]' . $of ) as $tr ) {
			$select = $xp->query( './/select[@data-fieldmap-as]', $tr )->item( 0 );
			$option = $picked( $select );

			$keys[ (int) $tr->getAttribute( 'data-fieldmap-key' ) ] = array(
				'label'   => $tr->getAttribute( 'data-fieldmap-path' ),
				'name'    => $text( $xp->query( './th/*[contains(@class,"fieldmap__key")]', $tr )->item( 0 ) ?? $xp->query( './th', $tr )->item( 0 ) ),
				'example' => $text( $xp->query( './td', $tr )->item( 0 ) ),
				'as'      => $option->getAttribute( 'value' ),
				'text'    => $text( $option ),
				'options' => array_map( static fn( $o ) => $o->getAttribute( 'value' ), iterator_to_array( $xp->query( './/option', $select ) ) ),
				// The row shows only the key, its example and the choice: nothing under the menu.
				'cells'   => $xp->query( './*', $tr )->length,
				// The gear (Postavke mapiranja, 8.8.3) and an added row's remove button are the row's own, no note (since 8.9.4 in div.fieldmap__choice).
				'extra'   => $xp->query( './td[last()]/*[not(contains(@class,"fieldmap__choice"))] | ./td[last()]/div[contains(@class,"fieldmap__choice")]/*[not(self::select)][not(@data-fieldmap-gear)][not(contains(@class,"btn--trash"))]', $tr )->length,
				// The row's record rules as saved (field-map.js rulesOf(): sent with the row).
				'rules'   => (array) json_decode( $tr->getAttribute( 'data-fieldmap-records' ) ?: '[]', true ),
			);
		}

		// Rows added under the table: a key's further choices (the template of a new one apart).
		$more = array();

		foreach ( $xp->query( '//tr[@data-fieldmap-more][not(@data-fieldmap-template)]' . $of ) as $tr ) {
			$key    = $picked( $xp->query( './/select[@data-fieldmap-more-key]', $tr )->item( 0 ) );
			$option = $picked( $xp->query( './/select[@data-fieldmap-as]', $tr )->item( 0 ) );
			$more[] = array(
				'i'       => (int) $key->getAttribute( 'value' ),
				'label'   => $key->getAttribute( 'data-fieldmap-path' ),
				'example' => $text( $xp->query( './td', $tr )->item( 0 ) ),
				'as'      => $option->getAttribute( 'value' ),
				'text'    => $text( $option ),
				'rules'   => (array) json_decode( $tr->getAttribute( 'data-fieldmap-records' ) ?: '[]', true ),
			);
		}

		$join = $xp->query( './/select[@data-fieldmap-join-select]/option[@selected]', $section )->item( 0 );

		// The stock block (field-map.js reads it the same way): mode, rules, the keys with values.
		$box   = $xp->query( '//*[@data-fieldmap-stock]' . $of )->item( 0 );
		$rules = array();

		foreach ( $box ? $xp->query( './/tr[@data-fieldmap-rule][not(@data-fieldmap-template)]', $box ) : array() as $tr ) {
			$rules[] = array(
				'op'     => $picked( $xp->query( './/select[@data-fieldmap-rule-op]', $tr )->item( 0 ) )->getAttribute( 'value' ),
				'value'  => $xp->query( './/input[@data-fieldmap-rule-value]', $tr )->item( 0 )->getAttribute( 'value' ),
				'status' => $picked( $xp->query( './/select[@data-fieldmap-rule-status]', $tr )->item( 0 ) )->getAttribute( 'value' ),
			);
		}

		$suggest = array();

		foreach ( $box ? $xp->query( './/*[@data-fieldmap-values]', $box ) : array() as $node ) {
			$suggest[ $node->getAttribute( 'data-fieldmap-values' ) ] = array(
				'suggest' => json_decode( $node->getAttribute( 'data-fieldmap-suggest' ), true ),
				'text'    => $text( $node ),
			);
		}

		// The source's link as admin.js cbcLink() reads its component: source, own key, linked key (a
		// composite key's parts for a tree's full path) and the tree when it is on.
		$box_l = $xp->query( './/*[@data-link]', $section )->item( 0 );
		$link  = null;

		if ( $box_l ) {
			$sel   = static fn( $select ) => $select ? ( $xp->query( './/option[@selected]', $select )->item( 0 ) ?? $xp->query( './/option', $select )->item( 0 ) ) : null;
			$path  = static fn( $select ) => (string) $sel( $select )?->getAttribute( 'data-link-path' );
			$one   = static fn( string $q ) => $xp->query( $q, $box_l )->item( 0 );
			$from  = (string) $sel( $one( './/select[@data-link-source]' ) )?->getAttribute( 'value' );
			$own   = $path( $one( './/select[@data-link-key]' ) );
			$parts = '' !== $from ? $one( './/*[@data-link-parts="' . $from . '"]' ) : null;
			$on    = $one( './/input[@data-link-tree-on]' );
			$link  = array(
				'source' => $from,
				'to'     => '' === $from ? '' : ( '#path' === $own && $parts ? array_values( array_filter( array_map( $path, iterator_to_array( $xp->query( './/select[@data-link-part-key]', $parts ) ) ) ) ) : $path( $one( './/select[@data-link-to="' . $from . '"]' ) ) ),
				'key'    => $own,
				'tree'   => '' !== $from && $on && $on->hasAttribute( 'checked' ) ? array(
					'id'     => $path( $one( './/select[@data-link-tree-key="id"]' ) ),
					'parent' => $path( $one( './/select[@data-link-tree-key="parent"]' ) ),
					'name'   => $path( $one( './/select[@data-link-tree-key="name"]' ) ),
					'root'   => (string) $sel( $one( './/select[@data-link-tree-root]' ) )?->getAttribute( 'value' ),
					'drop'   => (bool) $one( './/input[@data-link-tree-drop][@checked]' ),
					'label'  => (bool) $one( './/input[@data-link-tree-label][@checked]' ),
				) : null,
			);
		}

		$out[ $section->getAttribute( 'data-fieldmap-source' ) ] = array(
			'main'   => $section->hasAttribute( 'data-fieldmap-main' ),
			'link'   => $link,
			'keys'   => $keys,
			'more'   => $more,
			'add'    => (bool) $xp->query( '//*[@data-fieldmap-more-add]' )->length,
			'order'  => array_keys( $keys ),
			'by'     => array_combine( array_column( $keys, 'label' ), array_keys( $keys ) ),
			'join'   => $join ? $join->getAttribute( 'value' ) : ( $xp->query( './/select[@data-fieldmap-join-select]', $section )->length ? '' : null ),
			'label'  => $text( $xp->query( './/label[.//select[@data-fieldmap-join-select]]/span', $section )->item( 0 ) ),
			'name'   => $join ? $text( $join ) : '',
			'ask'    => (bool) $xp->query( './/*[@data-fieldmap-join-ask][not(@hidden)]', $section )->length,
			// Anything else about the identifier: an explanation, an edit button, a template's rule.
			'rule'   => $text( $xp->query( './/*[@data-fieldmap-join]//*[@data-tooltip or self::button or contains(@class,"fieldmap__note")]', $section )->item( 0 ) ),
			// Warnings are over the table, with the source's name when there are more.
			'rules'  => (string) preg_replace( '/^' . preg_quote( $text( $xp->query( './/h3', $section )->item( 0 ) ), '/' ) . ': /u', '', $text( $xp->query( '//*[@data-fieldmap-rules]' )->item( 0 ) ) ),
			'search' => (bool) $xp->query( '//*[@data-fieldmap-search]' )->length,
			'count'  => $text( $xp->query( './/summary/*[contains(@class,"fieldmap__meta")]', $section )->item( 0 ) ),
			'stock'  => $box ? array(
				'mode'  => $picked( $xp->query( './/select[@data-fieldmap-stock-mode]', $box )->item( 0 ) )->getAttribute( 'value' ),
				'rules' => $rules,
			) : null,
			'old'    => $box ? $text( $xp->query( './/*[@data-fieldmap-stock-old]', $box )->item( 0 ) ) : '',
			'values' => $suggest,
		);
	}

	return $out;
}

/**
 * What field-map.js read() sends for these tables, with changes by source: a key's label → its
 * choice (or as; '' empties it), join, more (rows added under the table: key (label),
 * as and settings; they follow the ones shown), category (as posted from Kategorije i marže) and
 * stock (mode, rules: the stock block; sent with "Količina", as the tables show it unless given).
 */
function cbc_test_field_map_post( array $map, array $change = array() ): string {
	$out = array();

	foreach ( $map as $id => $source ) {
		$keys = array();

		foreach ( $source['keys'] as $i => $key ) {
			$keys[ $i ] = array( 'key' => $key['label'], 'as' => $key['as'] ) + array_filter( array( 'rules' => $key['rules'] ?? array() ) );
		}

		foreach ( $change[ $id ] ?? array() as $label => $to ) {
			if ( ! in_array( $label, array( 'join', 'more', 'category', 'stock', 'link' ), true ) ) {
				$keys[ $source['by'][ $label ] ] = array_merge( array( 'key' => $label ), is_array( $to ) ? $to : array( 'as' => $to ) );
			}
		}

		$more = array_map( static fn( $m ) => array( 'i' => $m['i'], 'key' => $m['label'], 'as' => $m['as'] ) + array_filter( array( 'rules' => $m['rules'] ?? array() ) ), $source['more'] ?? array() );

		foreach ( $change[ $id ]['more'] ?? array() as $row ) {
			$more[] = array( 'i' => $source['by'][ $row['key'] ] ) + $row;
		}

		// As field-map.js: the stock block goes with "Količina"; on another key its rules start again
		// (a status from the key's suggestion, a quantity without rules).
		$was   = array_search( 'stock', array_merge( array_column( $source['keys'], 'as', 'label' ), array_column( $source['more'] ?? array(), 'as', 'label' ) ), true );
		$now   = array_search( 'stock', array_merge( array_column( $keys, 'as', 'key' ), array_column( $more, 'as', 'key' ) ), true );
		$stock = $source['stock'] ?? null;

		if ( null !== $stock && false !== $now && $now !== $was ) {
			$stock['rules'] = 'status' === $stock['mode'] ? (array) ( $source['values'][ $now ]['suggest'] ?? array() ) : array();
		}

		$out[ $id ] = array_filter(
			array(
				'keys'     => array_filter( $keys, static fn( $k ) => '' !== $k['as'] ),
				'more'     => array_values( array_filter( $more, static fn( $k ) => '' !== $k['as'] ) ),
				'join'     => (string) ( $change[ $id ]['join'] ?? $source['join'] ?? '' ),
				'category' => $change[ $id ]['category'] ?? null,
				'stock'    => false === $now ? null : ( $change[ $id ]['stock'] ?? $stock ),
				// The link goes with every source that has its component, as field-map.js read() sends it.
				'link'     => $change[ $id ]['link'] ?? $source['link'] ?? null,
			),
			static fn( $v ) => null !== $v
		);
	}

	return (string) wp_json_encode( $out );
}
