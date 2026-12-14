#!/usr/bin/env bash
# Ručna provjera koraka 9 (glavna fotografija i galerija proizvoda), na testnom dobavljaču i lokalno
# izrađenim testnim fotografijama (lažirani HTTP, bez mreže):
#
#  1  prvi uvoz: proizvod nastaje bez čekanja fotografija, pozadinski zadatak (Images) postavlja glavnu
#     fotografiju i galeriju (redoslijed feeda, glavna nije i u galeriji), datoteke u medijateci;
#  2  ponovljena sinkronizacija: bez novih preuzimanja i bez duplikata (i isti URL na drugom proizvodu);
#  3  promjena: nova fotografija preuzeta, zastarjela uklonjena iz galerije (datoteka ostaje), ručno dodana
#     fotografija trgovca ostaje, ručno postavljena glavna fotografija ostaje;
#  4  neuspjelo preuzimanje (HTTP 500, HTML umjesto slike, prevelika datoteka): postojeće fotografije
#     ostaju, novi pokušaj kasnije, nakon zadnjeg pokušaja zapis u logu;
#  5  ista fotografija s drugog URL-a (SHA-256): postojeći privitak, bez nove datoteke;
#  6  postojeći proizvod bez zabilježenih fotografija (uvezen prije faze 9, sadržaj nepromijenjen):
#     sljedeći ciklus sadržaja ga stavlja u red; proizvod bez fotografija se ne pita ponovno.
#
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-9.sh            # provjera
#   bash wp-content/plugins/connect-by-code/tests/manual/korak-9.sh --reset    # ukloni ostatke, pa provjera

set -uo pipefail

PLUGIN="$(cd "$(dirname "$0")/../.." && pwd)"
WP_ROOT="$(cd "$PLUGIN/../../.." && pwd)"
RESET=0

while [ $# -gt 0 ]; do
	case "$1" in
		--reset) RESET=1 ;;
		*) echo "Nepoznat argument: $1 (dopušteno: --reset)" >&2; exit 2 ;;
	esac
	shift
done

if ! command -v wp >/dev/null 2>&1; then
	echo "FAIL  wp nije u PATH-u: pokreni iz Local \"Site shell\"-a." >&2
	exit 2
fi

WORK="$(mktemp -d -t cbc-korak9)"
STARTED=$(date +%s)
trap 'rm -rf "$WORK"' EXIT

cat > "$WORK/k9.php" <<'PHP'
<?php
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Images;
use ConnectByCode\Import\Product_Writer;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Alerts;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Settings;

global $wpdb;

[ $work, $reset ] = array_pad( $args, 2, '' );

$fails = 0;
$check = static function ( string $label, $expected, $actual ) use ( &$fails ): void {
	$pass   = (string) $expected === (string) $actual;
	$fails += $pass ? 0 : 1;
	printf( "%-5s %s: očekivano %s, dobiveno %s\n", $pass ? 'OK' : 'FAIL', $label, $expected, $actual );
};
$yn   = static fn( $v ) => $v ? 'da' : 'ne';
$sup  = 'test-k9';
$host = 'k9.example.com';
$url  = static fn( string $name ) => "https://{$host}/img/{$name}";
$k    = static fn( int $i ) => sprintf( 'CBC-TEST-K9-%02d', $i );

// Local test photos (GD), each with its own colour; the fake server answers by name.
$photo = static function ( string $type, int $shade ): string {
	$im = imagecreatetruecolor( 40, 30 );
	imagefill( $im, 0, 0, imagecolorallocate( $im, $shade, 255 - $shade, 128 ) );
	ob_start();
	'png' === $type ? imagepng( $im ) : imagejpeg( $im );
	imagedestroy( $im );
	return (string) ob_get_clean();
};
$serve = array();
$calls = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $u ) use ( &$serve, &$calls, $host ) {
		if ( (string) wp_parse_url( $u, PHP_URL_HOST ) !== $host ) {
			return new \WP_Error( 'http_request_failed', 'CBC test K9: bez HTTP zahtjeva' );
		}
		$name    = basename( (string) wp_parse_url( $u, PHP_URL_PATH ) );
		$calls[] = $name;
		$body    = $serve[ $name ] ?? null;
		$code    = null === $body ? 500 : 200;
		file_put_contents( $args['filename'], null === $body ? 'greška' : $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => $args['filename'] );
	},
	10,
	3
);

$ours  = static fn() => array_map( 'intval', $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE 'CBC-TEST-K9-%'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$files = static fn() => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", Images::SOURCE, 'https://' . $host . '/%' ) ) );
$tmp   = array();
$hand  = array();
$clean = static function () use ( $wpdb, $sup, $ours, $files, &$tmp, &$hand ): void {
	foreach ( array_merge( $files(), $hand ) as $attachment ) {
		wp_delete_attachment( $attachment, true );
	}
	foreach ( $ours() as $product ) {
		wp_delete_post( $product, true );
	}
	foreach ( array( 'cbc_links', 'cbc_feed', 'cbc_log' ) as $table ) {
		$wpdb->delete( $wpdb->prefix . $table, array( 'supplier' => $sup ) );
	}
	if ( isset( Profiles::all()[ $sup ] ) ) {
		Profiles::delete( $sup );
	}
	Rules::delete( $sup );
	Alerts::forget( $sup );
	Scheduler::forget( $sup );
	delete_option( 'cbc_state_' . $sup );
	$cat = get_term_by( 'slug', 'cbc-test-k9', 'product_cat' );
	if ( $cat ) {
		wp_delete_term( $cat->term_id, 'product_cat' );
	}
	array_map( 'wp_delete_file', $tmp );
};

if ( isset( Profiles::all()[ $sup ] ) || $ours() || $files() ) {
	if ( '1' !== $reset ) {
		$check( 'ostatak prethodnog pokretanja (pokreni s --reset)', 'nema', 'postoji' );
		exit( 1 );
	}
	$clean();
	echo "      reset: uklonjen ostatak prethodnog pokretanja\n";
}

// The task takes every product waiting: with a real one waiting it would download it, so the check stops.
$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", Images::DUE ) );
if ( $waiting ) {
	$check( 'fotografije stvarnih proizvoda ne čekaju preuzimanje (inače provjera ne smije pokrenuti zadatak)', 0, $waiting );
	exit( 1 );
}
$queued   = as_has_scheduled_action( Images::HOOK, array(), Scheduler::GROUP );
$log_file = ini_get( 'error_log' );
$log_size = $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0;
$profiles = get_option( 'cbc_profiles' );
$real     = static fn() => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT supplier, sku, product_id, cost, stock, in_stock, price, winner FROM {$wpdb->prefix}cbc_links WHERE supplier NOT LIKE 'test-%' ORDER BY id", ARRAY_A ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$before   = $real();

try {
	$custom = array_map( static fn( $v ) => is_bool( $v ) ? ( $v ? '1' : '' ) : $v, Settings::PRODUCT );
	Profiles::save(
		array(
			'id'             => $sup,
			'name'           => 'CBC test K9',
			'default_margin' => 0.2,
			'sources'        => array(
				array(
					'id'        => 'feed',
					'transport' => 'file',
					'format'    => 'xml',
					'record'    => '/r/p',
					'decimal'   => 'dot',
					'fields'    => array( 'sku' => 'sku', 'name' => 'name', 'cost' => 'cost', 'stock' => 'stock', 'category_path' => 'cat', 'image' => 'img', 'gallery' => 'gal/url' ),
				),
			),
		)
	);
	Settings::save_custom( $sup, true, array_merge( $custom, array( 'adopt' => 'none' ) ) );

	// Products: sku index => [main photo, gallery photos].
	$feed = static function ( array $products ) use ( &$tmp, $k, $url ): string {
		$xml = '';
		foreach ( $products as $i => [ $img, $gal ] ) {
			$xml .= sprintf( '<p><sku>%s</sku><name>CBC test K9 %d</name><cost>10</cost><stock>5</stock><cat>cbc-test K9</cat>%s<gal>%s</gal></p>', $k( $i ), $i, '' === $img ? '' : '<img>' . esc_html( $url( $img ) ) . '</img>', implode( '', array_map( static fn( $g ) => '<url>' . esc_html( $url( $g ) ) . '</url>', $gal ) ) );
		}
		$file  = wp_tempnam( 'cbc-k9' );
		$tmp[] = $file;
		file_put_contents( $file, "<r>{$xml}</r>" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $file;
	};
	$sync = static function ( array $products ) use ( $sup, $feed ): void {
		( new Fetcher() )->run( Profiles::get( $sup ), '', true, array( 'feed' => $feed( $products ) ) );
		( new Applier() )->run( Profiles::get( $sup ) );
	};
	$prod  = static function ( int $i ) use ( $k ): \WC_Product {
		wp_cache_flush();
		return wc_get_product( (int) wc_get_product_id_by_sku( $k( $i ) ) );
	};
	$src   = static fn( int $a ) => basename( (string) get_post_meta( $a, Images::SOURCE, true ) );
	$shown = static fn( \WC_Product $p ) => $src( (int) $p->get_image_id() ) . '|' . implode( ',', array_map( $src, $p->get_gallery_image_ids() ) );
	$due   = static fn( \WC_Product $p ) => metadata_exists( 'post', $p->get_id(), Images::DUE );
	$run   = static fn() => Images::run( new Budget( 20 ) );

	echo "== 1. Prvi uvoz\n";
	$serve = array( 'a.jpg' => $photo( 'jpg', 10 ), 'b.png' => $photo( 'png', 60 ), 'c.jpg' => $photo( 'jpg', 110 ), 'd.jpg' => $photo( 'jpg', 160 ) );
	$sync( array( 1 => array( 'a.jpg', array( 'a.jpg', 'b.png', 'c.jpg', 'b.png' ) ), 2 => array( '', array( 'c.jpg', 'd.jpg' ) ) ) );
	$p1 = $prod( 1 );
	$check( 'proizvod nastaje bez čekanja fotografija (u redu za pozadinski zadatak, bez preuzimanja)', 'da|0|0|da', $yn( $p1->get_id() > 0 ) . '|' . (int) $p1->get_image_id() . '|' . count( $calls ) . '|' . $yn( $due( $p1 ) && as_has_scheduled_action( Images::HOOK, array(), Scheduler::GROUP ) ) );
	$run();
	$p1 = $prod( 1 );
	$p2 = $prod( 2 );
	$check( 'glavna fotografija i galerija redom feeda, glavna nije u galeriji, isti URL jednom', 'a.jpg|b.png,c.jpg', $shown( $p1 ) );
	$check( 'samo galerija: prva je glavna, ostale galerija; isti URL drugog proizvoda je ista datoteka', 'c.jpg|d.jpg|da', $shown( $p2 ) . '|' . $yn( (int) $p2->get_image_id() === (int) $p1->get_gallery_image_ids()[1] ) );
	$a = (int) $p1->get_image_id();
	$check( 'medijateka: privitak proizvoda, stvarni format (PNG), veličine izrađene, red prazan', 'da|image/png|da|ne', $yn( (int) get_post_field( 'post_parent', $a ) === $p1->get_id() ) . '|' . get_post_mime_type( (int) $p1->get_gallery_image_ids()[0] ) . '|' . $yn( ! empty( wp_get_attachment_metadata( $a )['width'] ) ) . '|' . $yn( $due( $p1 ) || $due( $p2 ) ) );
	$check( 'preuzimanja: svaki URL jednom', 'a.jpg,b.png,c.jpg,d.jpg', implode( ',', $calls ) );

	echo "== 2. Ponovljena sinkronizacija\n";
	$n     = count( $files() );
	$calls = array();
	$sync( array( 1 => array( 'a.jpg', array( 'a.jpg', 'b.png', 'c.jpg', 'b.png' ) ), 2 => array( '', array( 'c.jpg', 'd.jpg' ) ) ) );
	$run();
	$check( 'bez preuzimanja, bez novih datoteka, iste fotografije', "0|{$n}|a.jpg|b.png,c.jpg", count( $calls ) . '|' . count( $files() ) . '|' . $shown( $prod( 1 ) ) );

	echo "== 3. Promjena fotografija i fotografije trgovca\n";
	$serve['e.jpg'] = $photo( 'jpg', 210 );
	$hand_file      = wp_tempnam( 'cbc-k9-hand' );
	file_put_contents( $hand_file, $photo( 'jpg', 250 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$p1     = $prod( 1 );
	$hand[] = (int) media_handle_sideload( array( 'name' => 'cbc-k9-rucna.jpg', 'tmp_name' => $hand_file ), $p1->get_id() );
	$p1->set_gallery_image_ids( array_merge( $p1->get_gallery_image_ids(), array( $hand[0] ) ) );
	$p1->save();
	$p2     = $prod( 2 );
	$hand[] = (int) media_handle_sideload( array( 'name' => 'cbc-k9-glavna.jpg', 'tmp_name' => ( static function () use ( $photo ) { $f = wp_tempnam( 'cbc-k9-hand' ); file_put_contents( $f, $photo( 'jpg', 5 ) ); return $f; } )() ), $p2->get_id() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$p2->set_image_id( $hand[1] );
	$p2->save();
	$old_c  = (int) $prod( 1 )->get_gallery_image_ids()[1];
	$calls  = array();
	$sync( array( 1 => array( 'a.jpg', array( 'e.jpg', 'b.png' ) ), 2 => array( '', array( 'd.jpg', 'e.jpg' ) ) ) );
	$run();
	$p1 = $prod( 1 );
	$p2 = $prod( 2 );
	$check( 'nova preuzeta jednom, redoslijed feeda, zastarjela izvan galerije, ručna fotografija trgovca na kraju', 'e.jpg|a.jpg|e.jpg,b.png,|da', implode( ',', $calls ) . '|' . $shown( $p1 ) . '|' . $yn( (int) end( $p1->get_gallery_image_ids() ) === $hand[0] ) );
	$check( 'zastarjela datoteka ostaje u medijateci', 'da', $yn( 'attachment' === get_post_type( $old_c ) ) );
	$check( 'ručno postavljena glavna fotografija ostaje; galerija prema feedu (bez glavne iz feeda)', 'da|e.jpg', $yn( (int) $p2->get_image_id() === $hand[1] ) . '|' . implode( ',', array_map( $src, $p2->get_gallery_image_ids() ) ) );

	echo "== 4. Neuspjelo preuzimanje\n";
	$serve['html.jpg'] = '<html>nije slika</html>';
	$serve['big.jpg']  = str_repeat( 'x', Images::MAX_BYTES + 1 );
	$calls             = array();
	$sync( array( 1 => array( 'f.jpg', array( 'b.png', 'html.jpg', 'big.jpg' ) ), 2 => array( '', array( 'd.jpg', 'e.jpg' ) ) ) );
	$run();
	$p1    = $prod( 1 );
	$state = get_post_meta( $p1->get_id(), Images::STATE, true );
	$check( 'HTTP 500, HTML i prevelika datoteka: postojeće ostaju (glavna i ranije fotografije plugina), bez novih datoteka', 'a.jpg|b.png,e.jpg,|da|0', $shown( $p1 ) . '|' . $yn( in_array( $hand[0], $p1->get_gallery_image_ids(), true ) ) . '|' . count( array_filter( $files(), static fn( $f ) => in_array( basename( (string) get_post_meta( $f, Images::SOURCE, true ) ), array( 'f.jpg', 'html.jpg', 'big.jpg' ), true ) ) ) );
	$check( 'novi pokušaj za sat vremena (pokušaj 1)', 'da|1', $yn( (int) get_post_meta( $p1->get_id(), Images::DUE, true ) > time() + 3000 ) . '|' . ( $state['tries'] ?? '-' ) );
	$serve['f.jpg'] = $photo( 'jpg', 90 );
	foreach ( array( 2, 3 ) as $try ) {
		update_post_meta( $p1->get_id(), Images::DUE, time() );
		$run();
	}
	$p1  = $prod( 1 );
	$log = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cbc_log WHERE supplier = %s AND event = %s", $sup, 'images_failed' ) );
	$check( 'nakon zadnjeg pokušaja: glavna je nova (uspjela), neuspjele izostavljene, ranije zadržane, zapis u logu, red prazan', 'f.jpg|b.png,e.jpg,|1|ne', $shown( $p1 ) . '|' . $log . '|' . $yn( $due( $p1 ) ) );

	echo "== 5. Ista fotografija s drugog URL-a (SHA-256)\n";
	$feed4                 = array( 1 => array( 'f.jpg', array( 'b.png', 'html.jpg', 'big.jpg' ) ), 2 => array( '', array( 'd.jpg', 'e.jpg' ) ), 3 => array( 'a-kopija.jpg', array() ), 4 => array( '', array() ) );
	$serve['a-kopija.jpg'] = $serve['a.jpg'];
	$n                     = count( $files() );
	$calls                 = array();
	$sync( $feed4 );
	$run();
	$a_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Images::SOURCE, $url( 'a.jpg' ) ) );
	$p3   = $prod( 3 );
	$check( 'preuzeta jednom, isti privitak kao a.jpg, bez nove datoteke', "a-kopija.jpg|da|{$n}", implode( ',', $calls ) . '|' . $yn( $a_id && (int) $p3->get_image_id() === $a_id ) . '|' . count( $files() ) );
	$calls = array();
	$sync( array( 5 => array( 'a-kopija.jpg', array() ) ) + $feed4 );
	$run();
	$check( 'drugi URL istog sadržaja više se ne preuzima (zapamćen uz privitak)', '0|da', count( $calls ) . '|' . $yn( (int) $prod( 5 )->get_image_id() === $a_id ) );

	echo "== 6. Postojeći proizvodi u ciklusu sadržaja\n";
	foreach ( array( 3, 4 ) as $i ) {
		$p = $prod( $i );
		foreach ( array( Images::WANT, Images::STATE, Images::DUE ) as $meta ) {
			delete_post_meta( $p->get_id(), $meta );
		}
		$p->set_image_id( 0 );
		$p->save();
	}
	$content       = new Applier();
	$content->mode = 'content';
	$content->run( Profiles::get( $sup ) );
	$p3 = $prod( 3 );
	$p4 = $prod( 4 );
	$check( 'ciklus sadržaja bez promjene: proizvod bez zabilježenih fotografija u redu; bez fotografija samo zabilježen', 'da|ne|da', $yn( $due( $p3 ) ) . '|' . $yn( $due( $p4 ) ) . '|' . $yn( metadata_exists( 'post', $p4->get_id(), Images::WANT ) ) );
	$calls = array();
	$run();
	$check( 'fotografija vraćena iz postojećeg privitka, bez preuzimanja; sljedeći ciklus nikoga ne pita ponovno', 'da|0|0', $yn( (int) $prod( 3 )->get_image_id() === $a_id ) . '|' . count( $calls ) . '|' . ( new Product_Writer( Profiles::get( $sup ) ) )->photos() );
} finally {
	$clean();
	if ( ! $queued ) {
		as_unschedule_all_actions( Images::HOOK, array(), Scheduler::GROUP );
	}
	echo "      uklonjeno: dobavljač test-k9, proizvodi CBC-TEST-K9-*, testne fotografije, staging, veze, log\n";
	$check( 'profili pravih dobavljača nepromijenjeni', md5( serialize( array_diff_key( (array) $profiles, array( $sup => 1 ) ) ) ), md5( serialize( array_diff_key( (array) get_option( 'cbc_profiles' ), array( $sup => 1 ) ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$check( 'veze pravih dobavljača nepromijenjene', $before, $real() );
	$check( 'testne fotografije uklonjene iz medijateke', 0, count( $files() ) );
	$check( 'PHP log bez novih zapisa', $log_size, $log_file && is_file( $log_file ) ? filesize( $log_file ) : 0 );
}

echo $fails ? "NEUSPJEŠNO: {$fails} FAIL\n" : "SVE OK\n";
exit( $fails ? 1 : 0 );
PHP

cd "$WP_ROOT" || exit 2
OUT="$(wp eval-file "$WORK/k9.php" "$WORK" "$RESET" 2>&1)"
CODE=$?
OK=$(printf '%s\n' "$OUT" | grep -c '^OK ')
FAIL=$(printf '%s\n' "$OUT" | grep -c '^FAIL ')
printf '%s\n' "$OUT" | grep -v '^SVE OK$\|^NEUSPJEŠNO:'
if [ "$CODE" -eq 0 ] && [ "$FAIL" -eq 0 ]; then
	echo "SVE OK: $OK OK, 0 FAIL ($(( $(date +%s) - STARTED )) s)"
	exit 0
fi
echo "NEUSPJEŠNO: $OK OK, $FAIL FAIL ($(( $(date +%s) - STARTED )) s)"
exit 1
