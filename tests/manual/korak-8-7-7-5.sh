#!/usr/bin/env bash
# Ručna provjera koraka 8.7.7 (spremanje formi u pozadini, cbc_keep): admin.js šalje formu na njezinu
# adresu iz atributa action. Ne na form.action: skriveno polje name="action" svake forme zasjenjuje to
# svojstvo, pa je zahtjev išao na „[object HTMLInputElement]” (404 HTML) i svako spremanje
# završavalo s „Zahtjev nije uspio”.
#
# Provjera ide stvarnim HTTP-om prema ovoj trgovini (nijedan dobavljač): učita se svaki ekran, forma
# se pošalje točno kako je nacrtana (uz cbc_keep kao admin.js) i provjerava se status, JSON i spremljeno.
# Globalne Postavke (Proizvodi, Cijene, Sinkronizacija, Općenito, Napredno): nepromijenjeno i promijenjeno
# spremanje (JSON s preusmjeravanjem i cbc_saved), odbijeno spremanje (400, razlog, polje, ništa
# spremljeno), zastarjeli nonce (403, ništa spremljeno). Stranica dobavljača: isto na privremenom
# dobavljaču test-k8775. Na kraju se postavke, ovlasti uloga i log vraćaju, a dobavljač i sesija brišu.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-5.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-8-7-7-5.sh --reset    # ukloni ostatke prekinutog pokretanja, pa provjera
#
# Pokreće se iz Local "Site shell"-a (wp mora biti u PATH-u). Bez interakcije; svaka provjera ispisuje
# OK ili FAIL s očekivanim i dobivenim; izlazni kod je 0 samo ako su sve OK.

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

for arg in "$@"; do
	case "$arg" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $arg (dopušteno: --reset)" >&2; exit 2 ;;
	esac
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak8775)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Settings_Page;
use ConnectByCode\Admin\Supplier_Page;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Settings;

global $wpdb;

$reset = getenv( 'CBC_RESET' );
$work  = getenv( 'CBC_WORK' );
$log   = getenv( 'CBC_PHP_LOG' );
$lines = is_file( $log ) ? count( file( $log ) ) : 0;
$ok    = 0;
$fail  = 0;
$check = static function ( string $what, string $expected, string $got ) use ( &$ok, &$fail ): void {
	$pass = $expected === $got;
	$pass ? ++$ok : ++$fail;
	printf( "%s  %s: očekivano %s, dobiveno %s\n", $pass ? 'OK  ' : 'FAIL', $what, $expected, $got );
};

$id    = 'test-k8775';
$none  = "\0none";
// The pages write in other processes: every read here goes to the database, never to this process's cache.
$fresh = static function (): void {
	wp_cache_flush();
	wp_roles()->for_site();
};
$roles = static fn() => array_keys( array_filter( wp_roles()->role_objects, static fn( $r ) => $r->has_cap( Admin::CAPABILITY ) ) );
$fresh();
$opt  = get_option( Settings::OPTION, $none );
$caps = $roles();
$last = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}cbc_log" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$user = (int) ( get_users( array( 'capability' => Admin::ADMIN, 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );

$clean = static function () use ( $wpdb, $id ): void {
	if ( Profiles::get( $id ) ) {
		Profiles::delete( $id );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}{$table} WHERE supplier = %s", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	Rules::delete( $id );
	Alerts::forget( $id );
	Scheduler::forget( $id );
	delete_option( 'cbc_rules_' . $id );
};

if ( Profiles::get( $id ) ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
}

// A session of an administrator, as the browser has it (cookies), ended at the end.
$tokens  = WP_Session_Tokens::get_instance( $user );
$expires = time() + 15 * MINUTE_IN_SECONDS;
$token   = $tokens->create( $expires );
$cookie  = AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user, $expires, 'auth', $token ) ) . '; ' . LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user, $expires, 'logged_in', $token ) );

$http = static function ( string $url, ?array $pairs = null ) use ( $cookie ): array {
	$c = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- test of the shop's own pages.
	curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array
		$c,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_COOKIE         => $cookie,
			CURLOPT_TIMEOUT        => 60,
			CURLOPT_HTTPHEADER     => array( 'Accept: */*' ),
		)
	);
	if ( null !== $pairs ) {
		curl_setopt( $c, CURLOPT_POSTFIELDS, implode( '&', array_map( static fn( $p ) => rawurlencode( $p[0] ) . '=' . rawurlencode( $p[1] ), $pairs ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
	}
	$body = (string) curl_exec( $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec
	$code = (int) curl_getinfo( $c, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo
	curl_close( $c ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close

	return array( $code, $body );
};

// The forms of a page that admin.js sends in the background, each as FormData would send it.
$forms = static function ( string $html ): array {
	$dom = new DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	libxml_clear_errors();
	$x   = new DOMXPath( $dom );
	$out = array();
	foreach ( $x->query( '//form[.//input[@name="action"][@data-cbc-keep]]' ) as $form ) {
		$pairs = array();
		foreach ( $x->query( './/input|.//select|.//textarea', $form ) as $el ) {
			$name = $el->getAttribute( 'name' );
			$type = strtolower( $el->getAttribute( 'type' ) );
			if ( '' === $name || $el->hasAttribute( 'disabled' ) || in_array( $type, array( 'submit', 'button', 'file', 'image', 'reset' ), true ) ) {
				continue;
			}
			if ( 'select' === $el->nodeName ) {
				$options  = iterator_to_array( $x->query( './/option', $el ) );
				$selected = array_filter( $options, static fn( $o ) => $o->hasAttribute( 'selected' ) );
				$selected = $selected ? $selected : ( $el->hasAttribute( 'multiple' ) ? array() : array_slice( $options, 0, 1 ) );
				foreach ( $selected as $o ) {
					$pairs[] = array( $name, $o->hasAttribute( 'value' ) ? $o->getAttribute( 'value' ) : $o->textContent );
				}
			} elseif ( 'textarea' === $el->nodeName ) {
				$pairs[] = array( $name, $el->textContent );
			} elseif ( ! in_array( $type, array( 'checkbox', 'radio' ), true ) || $el->hasAttribute( 'checked' ) ) {
				$pairs[] = array( $name, $el->hasAttribute( 'value' ) ? $el->getAttribute( 'value' ) : ( in_array( $type, array( 'checkbox', 'radio' ), true ) ? 'on' : '' ) );
			}
		}
		$selects = array();
		foreach ( $x->query( './/select[not(@multiple)]', $form ) as $el ) {
			$selects[ $el->getAttribute( 'name' ) ] = array_map( static fn( $o ) => $o->getAttribute( 'value' ), iterator_to_array( $x->query( './/option', $el ) ) );
		}
		$out[] = array(
			'action'  => $form->getAttribute( 'action' ),
			'pairs'   => $pairs,
			'selects' => $selects,
		);
	}

	return $out;
};
$get   = static fn( array $pairs, string $name ) => array_values( array_filter( $pairs, static fn( $p ) => $p[0] === $name ) )[0][1] ?? null;
$set   = static function ( array $pairs, string $name, string $value ): array {
	$pairs = array_values( array_filter( $pairs, static fn( $p ) => $p[0] !== $name ) );
	$pairs[] = array( $name, $value );

	return $pairs;
};
// What admin.js sends (cbc_keep) and what came back: status/success/redirect or message/field.
$send = static function ( array $form, array $pairs ) use ( $http ): array {
	[ $code, $body ] = $http( $form['action'], array_merge( $pairs, array( array( 'cbc_keep', '1' ) ) ) );
	$json            = json_decode( $body, true );

	return array( $code, is_array( $json ) ? $json : null, $body );
};
$page_forms = static function ( string $url, string $field, string $value ) use ( $http, $forms, $get ): array {
	[ $code, $html ] = $http( $url );

	return array( $code, array_values( array_filter( $forms( $html ), static fn( $f ) => $get( $f['pairs'], $field ) === $value ) ) );
};
$stored  = static function () use ( $fresh ): string {
	$fresh();

	return (string) wp_json_encode( get_option( Settings::OPTION, null ) );
};
$restore = static function () use ( $opt, $none, $caps, $fresh ): void {
	$fresh();
	$none === $opt ? delete_option( Settings::OPTION ) : update_option( Settings::OPTION, $opt, false );
	\ConnectByCode\Admin\Access::save( $caps );
	$fresh();
};

try {
	echo "== 1. Uzrok: forma ima polje name=\"action\", pa form.action nije adresa\n";
	[ $code, $all ] = $page_forms( Settings_Page::url( 'products' ), 'cbc_tab', 'products' );
	$form           = $all[0] ?? null;
	$check( 'stranica Postavke se otvara s formom za spremanje u pozadini', '200/1', $code . '/' . count( $all ) );
	$check( 'atribut action forme je admin-post.php', admin_url( 'admin-post.php' ), (string) ( $form['action'] ?? '' ) );
	[ $old ] = $http( admin_url( '%5Bobject%20HTMLInputElement%5D' ), array_merge( $form['pairs'] ?? array(), array( array( 'cbc_keep', '1' ) ) ) );
	$check( 'stari zahtjev (adresa „[object HTMLInputElement]”) nije JSON nego 404', '404', (string) $old );
	$js = (string) file_get_contents( WP_PLUGIN_DIR . '/connect-by-code/assets/js/admin.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$check( 'admin.js šalje na getAttribute( \'action\' ), nigdje na form.action', 'da/0', ( str_contains( $js, "fetch( form.getAttribute( 'action' )" ) ? 'da' : 'ne' ) . '/' . preg_match_all( '/fetch\(\s*form\.action/', $js ) );

	echo "== 2. Globalne Postavke: svih pet tabova\n";
	// An invalid value per tab, where the tab has one (Općenito and Napredno accept every value they show).
	$invalid = array(
		'products' => 'select',
		'prices'   => 'margin',
		'sync'     => 'select',
		'general'  => '',
		'advanced' => '',
	);
	foreach ( Settings::TABS as $tab ) {
		$restore();
		$before         = $stored();
		[ $code, $all ] = $page_forms( Settings_Page::url( $tab ), 'cbc_tab', $tab );
		$form           = $all[0] ?? null;
		if ( ! $form ) {
			$check( "{$tab}: forma", '1', (string) count( $all ) );
			continue;
		}

		[ $code, $json ] = $send( $form, $form['pairs'] );
		$check( "{$tab}: spremanje bez promjene: JSON uspjeh, preusmjeravanje na tab s cbc_saved, postavke iste", '200/1/da/da', $code . '/' . (int) ( $json['success'] ?? 0 ) . '/' . ( str_contains( (string) ( $json['data']['redirect'] ?? '' ), "cbc_tab={$tab}" ) || str_contains( (string) ( $json['data']['redirect'] ?? '' ), "tab={$tab}" ) ? 'da' : 'ne' ) . '/' . ( str_contains( (string) ( $json['data']['redirect'] ?? '' ), 'cbc_saved=1' ) ? 'da' : 'ne' ) ); // phpcs:ignore Generic.Files.LineLength

		// A changed value: the first select with another option, the roles of Općenito, the switch of Napredno.
		$pairs = $form['pairs'];
		$what  = '';
		if ( 'general' === $tab ) {
			$extra = array_diff( array_keys( wp_roles()->role_objects ), $caps, array( 'administrator' ) );
			$extra = reset( $extra );
			$pairs[] = array( 'roles[]', (string) $extra );
			$what    = "uloga {$extra} dobiva pristup";
		} elseif ( 'prices' === $tab ) {
			$margin = (float) $get( $pairs, 'margin' ) + 1;
			$pairs  = $set( $pairs, 'margin', (string) $margin );
			$what   = "margin = {$margin}";
		} elseif ( 'advanced' === $tab ) {
			$on    = null !== $get( $pairs, 'erase' );
			$pairs = $on ? array_values( array_filter( $pairs, static fn( $p ) => 'erase' !== $p[0] ) ) : array_merge( $pairs, array( array( 'erase', '1' ) ) );
			$what  = 'brisanje pri deinstalaciji ' . ( $on ? 'isključeno' : 'uključeno' );
		} else {
			foreach ( $form['selects'] as $name => $values ) {
				$other = array_values( array_diff( $values, array( (string) $get( $pairs, $name ) ) ) );
				if ( $other ) {
					$pairs = $set( $pairs, $name, $other[0] );
					$what  = "{$name} = {$other[0]}";
					break;
				}
			}
		}
		[ $code, $json ] = $send( $form, $pairs );
		$changed         = 'general' === $tab ? in_array( (string) $extra, $stored() ? $roles() : array(), true ) : $stored() !== $before;
		$check( "{$tab}: promjena ({$what}) je spremljena", '200/1/da', $code . '/' . (int) ( $json['success'] ?? 0 ) . '/' . ( $changed ? 'da' : 'ne' ) );
		$restore();

		if ( '' !== $invalid[ $tab ] ) {
			$name            = 'select' === $invalid[ $tab ] ? (string) array_key_first( $form['selects'] ) : $invalid[ $tab ];
			[ $code, $json ] = $send( $form, $set( $form['pairs'], $name, 'select' === $invalid[ $tab ] ? 'cbc-nepostojece' : '-5' ) );
			$check( "{$tab}: neispravno ({$name}) odbijeno: 400, razlog, označeno polje, ništa spremljeno", "400/0/da/{$name}/da", $code . '/' . (int) ( $json['success'] ?? 1 ) . '/' . ( '' !== (string) ( $json['data']['message'] ?? '' ) ? 'da' : 'ne' ) . '/' . ( $json['data']['field'] ?? '-' ) . '/' . ( $stored() === $before ? 'da' : 'ne' ) );
		}

		[ $code, $json ] = $send( $form, $set( $form['pairs'], 'cbc_nonce', 'zastarjelo' ) );
		$check( "{$tab}: zastarjeli nonce: 403, ništa spremljeno (admin.js: „Zahtjev nije uspio…”)", '403/da', $code . '/' . ( $stored() === $before ? 'da' : 'ne' ) );
	}
	$restore();

	echo "== 3. Stranica dobavljača (privremeni test-k8775)\n";
	file_put_contents( "{$work}/feed.xml", '<?xml version="1.0"?><r><p><sku>CBC-TEST-K8775-1</sku><name>A</name><cost>1</cost><stock>2</stock><cat>K</cat></p></r>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	Profiles::save(
		array(
			'id'             => $id,
			'name'           => 'CBC test K8775',
			'default_margin' => 0.2,
			'sources'        => array( array( 'id' => 'feed', 'transport' => 'file', 'path' => "{$work}/feed.xml", 'format' => 'xml', 'record' => '/r/p', 'decimal' => 'dot', 'fields' => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => 'cat' ) ) ),
		)
	);
	$profile = static fn() => $stored() . wp_json_encode( array( Profiles::all()[ $id ] ?? null, get_option( 'cbc_rules_' . $id ), Profiles::state( $id ), Rules::for( Profiles::get( $id ) ) ) );
	foreach ( array( 'schedule' => 'schedule', 'settings' => 'products', 'offer' => 'offer', 'categories' => 'categories', 'mapping' => 'mapping' ) as $tab => $section ) {
		[ $code, $all ] = $page_forms( Supplier_Page::url( $id, $tab ), 'cbc_section', $section );
		$form           = $all[0] ?? null;
		if ( ! $form ) {
			$check( "{$tab}: forma {$section}", '1', $code . '/' . count( $all ) );
			continue;
		}
		// Mapiranje: the JSON that field-map.js read() builds from the tables, as drawn.
		if ( 'mapping' === $section ) {
			$read          = static function ( string $html, bool $sku = true ): string {
				$dom = new DOMDocument();
				libxml_use_internal_errors( true );
				$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
				libxml_clear_errors();
				$x   = new DOMXPath( $dom );
				$out = array();
				foreach ( $x->query( '//*[@data-fieldmap-source]' ) as $section ) {
					$keys = array();
					foreach ( $x->query( './/tr[@data-fieldmap-key]', $section ) as $tr ) {
						$as = $x->query( './/select[@data-fieldmap-as]//option[@selected]', $tr )->item( 0 );
						$as = $as ? $as->getAttribute( 'value' ) : '';
						if ( '' !== $as && ( $sku || 'sku' !== $as ) ) {
							$keys[ $tr->getAttribute( 'data-fieldmap-key' ) ] = array( 'key' => $tr->getAttribute( 'data-fieldmap-path' ), 'as' => $as );
						}
					}
					$join = $x->query( './/select[@data-fieldmap-join-select]//option[@selected]', $section )->item( 0 );
					$out[ $section->getAttribute( 'data-fieldmap-source' ) ] = array( 'keys' => $keys, 'more' => array(), 'join' => $join ? $join->getAttribute( 'value' ) : '' );
				}

				return (string) wp_json_encode( $out );
			};
			[ , $html ]      = $http( Supplier_Page::url( $id, $tab ) );
			$form['pairs']   = $set( $form['pairs'], 'mapping', $read( $html ) );
			$before          = $profile();
			[ $code, $json ] = $send( $form, $set( $form['pairs'], 'mapping', $read( $html, false ) ) );
			$check( "{$tab}: bez šifre odbijeno: 400, razlog, ništa spremljeno", '400/0/da/da', $code . '/' . (int) ( $json['success'] ?? 1 ) . '/' . ( str_contains( (string) ( $json['data']['message'] ?? '' ), 'šifru' ) ? 'da' : 'ne' ) . '/' . ( $profile() === $before ? 'da' : 'ne' ) );
		}

		[ $code, $json ] = $send( $form, $form['pairs'] );
		$check( "{$tab}: spremanje bez promjene: JSON uspjeh, preusmjeravanje na tab s cbc_saved", '200/1/da', $code . '/' . (int) ( $json['success'] ?? 0 ) . '/' . ( str_contains( (string) ( $json['data']['redirect'] ?? '' ), 'cbc_saved=' ) ? 'da' : 'ne' . ( isset( $json['data']['message'] ) ? ' (' . $json['data']['message'] . ' / ' . ( $json['data']['field'] ?? '' ) . ')' : '' ) ) );

		$bad = array(
			'schedule' => array( (string) Scheduler::KINDS[0], '7' ),
			'products' => array( 'status', 'cbc-nepostojece' ),
		)[ $section ] ?? null;
		if ( $bad ) {
			$before          = $profile();
			$pairs           = $set( $form['pairs'], $bad[0], $bad[1] );
			$pairs           = 'products' === $section ? $set( $pairs, 'rules', 'custom' ) : $pairs;
			[ $code, $json ] = $send( $form, $pairs );
			$check( "{$tab}: neispravno ({$bad[0]}) odbijeno: 400, razlog, označeno polje, ništa spremljeno", "400/0/da/{$bad[0]}/da", $code . '/' . (int) ( $json['success'] ?? 1 ) . '/' . ( '' !== (string) ( $json['data']['message'] ?? '' ) ? 'da' : 'ne' ) . '/' . ( $json['data']['field'] ?? '-' ) . '/' . ( $profile() === $before ? 'da' : 'ne' ) );
		}
	}
} finally {
	$restore();
	$clean();
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}cbc_log WHERE id > %d", $last ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$tokens->destroy( $token );
	echo "      uklonjeno: dobavljač {$id}, zapisi loga ove provjere, sesija; postavke i ovlasti uloga vraćene\n";
}

$check( 'globalne postavke kao prije provjere', md5( wp_json_encode( $none === $opt ? null : $opt ) ), md5( $stored() ) );
$fresh();
$check( 'ovlast pristupa na istim ulogama', implode( ',', $caps ), implode( ',', $roles() ) );
$check( 'PHP log bez novih zapisa', (string) $lines, (string) ( is_file( $log ) ? count( file( $log ) ) : 0 ) );

file_put_contents( "{$work}/result", "{$ok} {$fail}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

cd "$WP_ROOT" || exit 2
CBC_RESET=$RESET CBC_WORK="$WORK" CBC_PHP_LOG="$(cd "$WP_ROOT/../.." && pwd)/logs/php/error.log" wp eval-file "$WORK/check.php"
read -r OK FAIL < "$WORK/result" 2>/dev/null || { echo "FAIL  provjera se nije izvršila do kraja"; exit 1; }

if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
