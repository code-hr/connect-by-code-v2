#!/usr/bin/env bash
# Ručna provjera: vlastiti logotip dobavljača (Logo, partials/logo.php), uz UI/UX doradu Povezivanja.
#
#     bash tests/manual/korak-8-7-7-8-logo.sh
#
# Stvarni upload kroz admin-ajax lokalnog sitea (multipart, kao preglednik), s privremenim testnim
# korisnicima (administrator; korisnik s pristupom pluginu bez upload_files; korisnik bez pristupa)
# i privremenim vlastitim dobavljačem test-logo. Provjerava: PNG, JPG i WebP po sadržaju; odbijanje
# tekstualne datoteke s nastavkom .png, GIF-a i prevelike slike; ovlasti i nonce; spremanje,
# učitavanje, zamjenu i uklanjanje logotipa; da slike ostaju u medijateci; da promjena logotipa ne
# mijenja izvore, zadržane kopije i ograničenja poziva (cbc_recent) ni zakazane zadatke i da ništa
# ne dohvaća. Logotip nije moguće postaviti predlošku (muk) ni nepostojećem dobavljaču.
#
# Na kraju briše samo ono što je sama stvorila (korisnici, dobavljač test-logo, slike koje je
# učitala) i čitanjem iz baze potvrđuje da su stvarni dobavljači nepromijenjeni. Prije slanja
# provjerava da nijedan stvarni zadatak ne dospijeva u sljedećih 5 minuta (zahtjev na site
# pokreće WP-Cron kao svaki posjet). Bez --reset (nema polaznog stanja koje bi se vraćalo).

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d "${TMPDIR:-/tmp}/cbc-logo.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT
STARTED=$(date +%s)

cat > "$WORK/check.php" <<'PHP'
<?php
use ConnectByCode\Admin\Admin;
use ConnectByCode\Admin\Logo;
use ConnectByCode\Admin\Supplier_List;
use ConnectByCode\Profile\Profiles;

global $wpdb;

$work  = getenv( 'CBC_WORK' );
$ok    = 0;
$fail  = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$ok, &$fail ): void {
	$pass = (string) $expected === (string) $actual;
	$pass ? $ok++ : $fail++;
	echo ( $pass ? 'OK  ' : 'FAIL' ) . "  {$label}: očekivano {$expected}, dobiveno {$actual}\n";
};
// Fresh from the database, never from this process's cache (the site's requests change it).
$raw      = static fn( string $name ) => maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
$profiles = static fn() => (array) $raw( 'cbc_profiles' );
$real     = static fn() => md5( (string) wp_json_encode( array_diff_key( $profiles(), array( 'test-logo' => 1 ) ) ) );
$pending  = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT action_id, hook, status, scheduled_date_gmt, args FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE 'cbc%' AND status = 'pending' ORDER BY action_id" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$mine     = static fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE args LIKE '%test-logo%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

echo "== Priprema\n";
$due = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook LIKE 'cbc%' AND status = 'pending' AND scheduled_date_gmt < DATE_ADD( UTC_TIMESTAMP(), INTERVAL 5 MINUTE )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( $due ) {
	echo "FAIL  stvarni zadatak dobavljača dospijeva u sljedećih 5 minuta: provjera se ne izvršava (zahtjev na site bi ga pokrenuo). Pokreni je kasnije.\n";
	file_put_contents( "{$work}/result", "0 1\n" );
	return;
}

if ( isset( Profiles::all()['test-logo'] ) || get_user_by( 'login', 'cbc-test-logo-admin' ) ) {
	echo "FAIL  ostaci prethodne provjere (test-logo ili korisnici cbc-test-logo-*): ukloni ih prije nove provjere.\n";
	file_put_contents( "{$work}/result", "0 1\n" );
	return;
}

$before = array( 'real' => $real(), 'recent' => md5( (string) wp_json_encode( $raw( 'cbc_recent' ) ) ), 'pending' => $pending() );
$users  = array();
$made   = array();

try {
	foreach ( array( 'admin' => 'administrator', 'noupload' => 'subscriber', 'none' => 'subscriber' ) as $who => $role ) {
		$users[ $who ] = (int) wp_insert_user(
			array(
				'user_login' => 'cbc-test-logo-' . $who,
				'user_pass'  => wp_generate_password( 32 ),
				'user_email' => 'cbc-test-logo-' . $who . '@example.invalid',
				'role'       => $role,
			)
		);
	}

	// Plugin access for this test user only (not for its role).
	( new WP_User( $users['noupload'] ) )->add_cap( Admin::CAPABILITY );
	$check( 'testni korisnici: administrator s pristupom i slikama, drugi s pristupom bez slika, treći bez pristupa', 'da/da/da/ne/ne', implode( '/', array( user_can( $users['admin'], Admin::CAPABILITY ) ? 'da' : 'ne', user_can( $users['admin'], 'upload_files' ) ? 'da' : 'ne', user_can( $users['noupload'], Admin::CAPABILITY ) ? 'da' : 'ne', user_can( $users['noupload'], 'upload_files' ) ? 'da' : 'ne', user_can( $users['none'], Admin::CAPABILITY ) ? 'da' : 'ne' ) ) );

	Profiles::save(
		array(
			'id'      => 'test-logo',
			'name'    => 'Test Logo',
			'vars'    => array(),
			'sources' => array(
				array(
					'id'           => 'feed',
					'role'         => 'catalog',
					'transport'    => 'http',
					'url'          => 'https://example.invalid/feed.xml',
					'format'       => 'xml',
					'record'       => '',
					'fields'       => array( 'sku' => 'sifra', 'name' => 'naziv', 'cost' => 'cijena', 'stock' => 'kolicina' ),
					'min_interval' => 600,
				),
			),
		)
	);
	$sources = md5( (string) wp_json_encode( $profiles()['test-logo']['sources'] ) );
	$state   = $raw( 'cbc_state_test-logo' );

	// A session and its cookies per user, as a signed-in browser has them, and the plugin's nonce for that session.
	$session = static function ( int $user ): array {
		$expire = time() + HOUR_IN_SECONDS;
		$token  = WP_Session_Tokens::get_instance( $user )->create( $expire );
		$auth   = wp_generate_auth_cookie( $user, $expire, 'auth', $token );
		$logged = wp_generate_auth_cookie( $user, $expire, 'logged_in', $token );

		$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
		wp_set_current_user( $user );

		return array( 'cookie' => AUTH_COOKIE . '=' . $auth . '; ' . LOGGED_IN_COOKIE . '=' . $logged, 'nonce' => wp_create_nonce( Admin::NONCE ) );
	};
	$as = array_map( $session, $users );

	// cbc_logo as the browser sends it: multipart, with the file when given ([ name, type, path ]).
	$send = static function ( string $who, array $fields, ?array $file = null ) use ( $as ): array {
		$b    = 'cbc' . wp_generate_password( 20, false );
		$body = '';

		foreach ( array_merge( array( 'action' => 'cbc_logo', 'nonce' => $as[ $who ]['nonce'] ), $fields ) as $k => $v ) {
			$body .= "--{$b}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
		}

		if ( $file ) {
			$body .= "--{$b}\r\nContent-Disposition: form-data; name=\"logo\"; filename=\"{$file[0]}\"\r\nContent-Type: {$file[1]}\r\n\r\n" . file_get_contents( $file[2] ) . "\r\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		$r = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'body'    => $body . "--{$b}--\r\n",
				'headers' => array(
					'Content-Type' => "multipart/form-data; boundary={$b}",
					'Cookie'       => $as[ $who ]['cookie'],
				),
				'timeout' => 30,
			)
		);
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );

		return array( (int) wp_remote_retrieve_response_code( $r ), is_array( $json ) ? $json : array() );
	};

	// Images made here: transparent PNG, JPEG, WebP, GIF; text named .png; a PNG over 2 MB.
	$image = imagecreatetruecolor( 120, 40 );
	imagesavealpha( $image, true );
	imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 0, 0, 0, 127 ) );
	imagefilledrectangle( $image, 10, 10, 60, 30, imagecolorallocate( $image, 248, 69, 37 ) );
	imagepng( $image, "{$work}/logo.png" );
	imagejpeg( $image, "{$work}/logo.jpg" );
	imagewebp( $image, "{$work}/logo.webp" );
	imagegif( $image, "{$work}/logo.gif" );
	file_put_contents( "{$work}/tekst.png", "Ovo nije slika.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	file_put_contents( "{$work}/velika.png", file_get_contents( "{$work}/logo.png" ) . str_repeat( "\0", Logo::MAX_BYTES + 1024 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$logo = static fn() => (int) ( $profiles()['test-logo']['logo'] ?? 0 );
	$kept = static fn( int $id ): string => $id && get_post( $id ) && is_file( (string) get_attached_file( $id ) ) ? 'da' : 'ne';

	echo "== Upload, spremanje i učitavanje\n";
	[ $code, $json ] = $send( 'admin', array( 'supplier' => 'test-logo' ), array( 'logo.png', 'image/png', "{$work}/logo.png" ) );
	$png             = (int) ( $json['data']['id'] ?? 0 );
	$made[]          = $png;
	wp_cache_delete( 'cbc_profiles', 'options' );
	$check( 'PNG s prozirnom pozadinom: primljen, slika u medijateci, spremljen uz dobavljača', '200/image/png/' . $png, $code . '/' . get_post_mime_type( $png ) . '/' . $logo() );
	$check( 'učitavanje: zajednička logika prikaza (popis, zaglavlje, kartice) daje ovu sliku', 'da/da', ( '' !== Supplier_List::logo( 'test-logo' ) && Supplier_List::logo( 'test-logo' ) === ( $json['data']['url'] ?? '-' ) ? 'da' : 'ne' ) . '/' . ( str_starts_with( Supplier_List::mark( 'test-logo', 'Test Logo' ), '<img' ) ? 'da' : 'ne' ) );

	[ $code, $json ] = $send( 'admin', array( 'supplier' => 'test-logo' ), array( 'logo.jpg', 'image/jpeg', "{$work}/logo.jpg" ) );
	$jpg             = (int) ( $json['data']['id'] ?? 0 );
	$made[]          = $jpg;
	wp_cache_delete( 'cbc_profiles', 'options' );
	$check( 'zamjena (JPG): novi logotip spremljen, prijašnja slika ostaje u medijateci', '200/' . $jpg . '/da', $code . '/' . $logo() . '/' . $kept( $png ) );

	[ $code, $json ] = $send( 'admin', array(), array( 'logo.webp', 'image/webp', "{$work}/logo.webp" ) );
	$webp            = (int) ( $json['data']['id'] ?? 0 );
	$made[]          = $webp;
	wp_set_current_user( $users['admin'] );
	$check( 'čarobnjak (bez dobavljača): WebP samo učitan, logotip dobavljača nepromijenjen; id za novog dobavljača prihvaćen', '200/image/webp/' . $jpg . '/' . $webp . '/0', $code . '/' . get_post_mime_type( $webp ) . '/' . $logo() . '/' . Logo::posted( (string) $webp ) . '/' . Logo::posted( '999999999' ) );

	echo "== Odbijene datoteke\n";
	foreach ( array( array( 'tekstualna datoteka s nastavkom .png', array( 'tekst.png', 'image/png', "{$work}/tekst.png" ) ), array( 'GIF (nije podržan)', array( 'logo.gif', 'image/gif', "{$work}/logo.gif" ) ), array( 'GIF preimenovan u .png', array( 'skriveni.png', 'image/png', "{$work}/logo.gif" ) ), array( 'slika veća od 2 MB', array( 'velika.png', 'image/png', "{$work}/velika.png" ) ) ) as [ $label, $file ] ) {
		$count           = (int) wp_count_posts( 'attachment' )->inherit;
		[ $code, $json ] = $send( 'admin', array( 'supplier' => 'test-logo' ), $file );
		wp_cache_delete( 'cbc_profiles', 'options' );
		wp_cache_delete( _count_posts_cache_key( 'attachment' ), 'counts' );
		$check( "odbijeno: {$label} (razlog, ništa u medijateci, logotip isti)", '400/da/' . $count . '/' . $jpg, $code . '/' . ( '' !== (string) ( $json['data']['message'] ?? '' ) ? 'da' : 'ne' ) . '/' . (int) wp_count_posts( 'attachment' )->inherit . '/' . $logo() );
	}

	echo "== Ovlasti\n";
	[ $code ] = $send( 'noupload', array( 'supplier' => 'test-logo' ), array( 'logo.png', 'image/png', "{$work}/logo.png" ) );
	$check( 'pristup pluginu bez prava na slike (upload_files): odbijeno', '403', $code );
	[ $code ] = $send( 'none', array( 'supplier' => 'test-logo', 'remove' => '1' ) );
	$check( 'korisnik bez pristupa pluginu: odbijeno i uklanjanje', '403', $code );
	[ $code ] = $send( 'admin', array( 'supplier' => 'test-logo', 'remove' => '1', 'nonce' => 'pogresan' ) );
	wp_cache_delete( 'cbc_profiles', 'options' );
	$check( 'pogrešan nonce: odbijeno, logotip ostaje', '403/' . $jpg, $code . '/' . $logo() );
	foreach ( array( 'muk' => 'predložak (nije dodan)', 'nema-takvog-dobavljaca' => 'nepostojeći dobavljač' ) as $id => $label ) {
		[ $code ] = $send( 'admin', array( 'supplier' => $id, 'remove' => '1' ) );
		$check( "logotip se ne postavlja: {$label}", '400', $code );
	}

	echo "== Uklanjanje\n";
	[ $code, $json ] = $send( 'admin', array( 'supplier' => 'test-logo', 'remove' => '1' ) );
	wp_cache_delete( 'cbc_profiles', 'options' );
	$check( 'ukloni: poveznica uklonjena, prikaz bez slike (inicijali), slike ostaju u medijateci', '200/0/ne/monogram/da/da', $code . '/' . $logo() . '/' . ( array_key_exists( 'logo', $profiles()['test-logo'] ) ? 'da' : 'ne' ) . '/' . ( str_contains( Supplier_List::mark( 'test-logo', 'Test Logo' ), 'monogram' ) ? 'monogram' : 'slika' ) . '/' . $kept( $png ) . '/' . $kept( $jpg ) );

	echo "== Bez dohvata i sinkronizacije\n";
	$check( 'izvori dobavljača nepromijenjeni', $sources, md5( (string) wp_json_encode( $profiles()['test-logo']['sources'] ) ) );
	$check( 'stanje dohvata dobavljača nije nastalo ni promijenjeno', wp_json_encode( $state ), wp_json_encode( $raw( 'cbc_state_test-logo' ) ) );
	$check( 'zadržane kopije i ograničenja poziva (cbc_recent) nepromijenjeni', $before['recent'], md5( (string) wp_json_encode( $raw( 'cbc_recent' ) ) ) );
	$check( 'nema zadataka za test-logo; zakazani zadaci dobavljača nepromijenjeni', '0/' . $before['pending'], $mine() . '/' . $pending() );

	echo "== Novi dobavljač iz čarobnjaka zadržava logotip\n";
	$data         = $profiles()['test-logo'];
	$data['logo'] = $webp;
	Profiles::save( $data );
	wp_cache_delete( 'cbc_profiles', 'options' );
	$check( 'spremanje profila (kao na kraju čarobnjaka) čuva logotip', (string) $webp, $logo() );
} finally {
	echo "== Čišćenje\n";
	if ( isset( Profiles::all()['test-logo'] ) ) {
		Profiles::delete( 'test-logo' );
	}

	foreach ( array_filter( $made ) as $id ) {
		wp_delete_attachment( $id, true );
	}

	require_once ABSPATH . 'wp-admin/includes/user.php';

	foreach ( $users as $id ) {
		WP_Session_Tokens::get_instance( $id )->destroy_all();
		wp_delete_user( $id );
	}

	echo "      uklonjeno: dobavljač test-logo, slike koje je provjera učitala i korisnici cbc-test-logo-*\n";
}

wp_cache_flush();
$check( 'nakon čišćenja: dobavljač, slike i korisnici provjere uklonjeni', '0/0/0', ( isset( $profiles()['test-logo'] ) ? 1 : 0 ) . '/' . count( array_filter( $made, static fn( $id ) => $id && get_post( $id ) ) ) . '/' . count( array_filter( array( 'admin', 'noupload', 'none' ), static fn( $w ) => get_user_by( 'login', 'cbc-test-logo-' . $w ) ) ) );
$check( 'stvarni dobavljači u bazi nepromijenjeni', $before['real'], $real() );

file_put_contents( "{$work}/result", "{$ok} {$fail}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
PHP

cd "$WP_ROOT" || exit 2
LOG="$(cd "$WP_ROOT/../.." && pwd)/logs/php/error.log"
LINES=$( [ -f "$LOG" ] && wc -l < "$LOG" || echo 0 )
CBC_WORK="$WORK" wp eval-file "$WORK/check.php"
read -r OK FAIL < "$WORK/result" 2>/dev/null || { echo "FAIL  provjera se nije izvršila do kraja"; exit 1; }

NOW=$( [ -f "$LOG" ] && wc -l < "$LOG" || echo 0 )
if [ "$NOW" -eq "$LINES" ]; then
	echo "OK    PHP log bez novih zapisa: očekivano $LINES, dobiveno $NOW"; OK=$(( OK + 1 ))
else
	echo "FAIL  PHP log bez novih zapisa: očekivano $LINES, dobiveno $NOW"; FAIL=$(( FAIL + 1 )); tail -n $(( NOW - LINES )) "$LOG"
fi

if [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi

echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
