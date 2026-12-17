<?php
/**
 * R15: a supplier's own CA reaches cURL (Net). WordPress Requests sets CURLOPT_CAINFO from 'sslcertificates'
 * after http_api_curl, which replaced the CA an adapter gave (MSAN's partner CA: every real MSAN call failed
 * with cURL 60). The supplier's host is pinned to a local TLS server of korak-r15-ca.sh; nothing leaves the machine.
 *
 * @package ConnectByCode
 */

use ConnectByCode\Hub\Calls;
use ConnectByCode\Hub\Net;

define( 'CBC_SANDBOX_STEP', 'korak-r15' );
require dirname( __DIR__ ) . '/r10/lib.php';

remove_all_filters( 'pre_http_request' );
add_action(
	'http_api_curl',
	static function ( $h ) {
		curl_setopt( $h, CURLOPT_RESOLVE, array( 'b2b.msan.hr:443:127.0.0.1' ) );
		curl_setopt( $h, CURLOPT_CONNECT_TO, array( 'b2b.msan.hr:443:127.0.0.1:' . getenv( 'R15_PORT' ) ) );
	},
	99
);

$get = static function ( string $ca ): array {
	$url = 'https://b2b.msan.hr/slike/r15-' . md5( $ca ) . '.jpg';

	return Calls::run( Calls::media( 'msan', $url, array() ), static fn () => Net::download( $url, get_temp_dir() . 'r15-ca.part', array( CURLOPT_CAINFO => $ca, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1 ), 10 ) );
};

$own = $get( (string) getenv( 'R15_CA' ) );
r10_check( 200 === $own['status'] && $own['bytes'] > 0, 'CA dobavljača stiže do cURL-a (poslužitelj s vlastitim CA)', $own['status'] . ' ' . $own['error'] );
$other = $get( (string) getenv( 'R15_OTHER_CA' ) );
r10_check( 60 === $other['errno'], 'tuđi CA i dalje odbija poslužitelj (provjera ostaje stroga)', $other['errno'] . ' ' . $other['error'] );
$row = (array) \ConnectByCode\Hub\Db::row( "SELECT last_errno, last_phase, last_error FROM {calls} WHERE method = 'image:b2b.msan.hr'" );
r10_check( 60 === (int) $row['last_errno'] && 'certificate' === $row['last_phase'] && '' !== $row['last_error'] && ! str_contains( (string) $row['last_error'], '/' ) && ! str_contains( (string) $row['last_error'], 'cURL error' ), 'stvarna TLS greška: faza certifikat i očišćena poruka cURL-a u retku regulatora', wp_json_encode( $row ) );
$wp = $get( ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
r10_check( 60 === $wp['errno'], 'paket WordPressa ne prihvaća poslužitelj privatnog CA (kao stvarni MSAN)', (string) $wp['errno'] );
r10_summary();
