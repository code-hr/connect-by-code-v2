<?php
/**
 * R16 must-use plugin of the isolated WordPress of korak-r16.sh (a copy of the V1 store's database).
 * Every HTTP request of every process goes through here and is written to R16_DIR/requests.log
 * (kind, host, path; never a query string, header or body):
 * - the test license site (lic.cbc-r16.invalid) answers a signed check for the key it is asked about,
 *   with the test's own Ed25519 key (CBC_LICENSE_PUBLIC_KEY in the sandbox wp-config);
 * - the copy of the old hub (php -S on 127.0.0.1, CBC_HUB_URL) is let through;
 * - supplier APIs are served from saved copies, and only while R16_DIR/suppliers-open exists; before,
 *   a supplier request is refused and logged, so the test sees any call during the switch;
 * - photos: a generated image while suppliers are open, else refused;
 * - anything else is refused.
 *
 * @package ConnectByCode
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'R16_DIR' ) || ! str_contains( (string) DB_HOST, '/cbc-sandbox/korak-r16.' ) ) {
	return;
}

add_filter( 'pre_wp_mail', '__return_false' );

function r16_log( string $kind, string $url ): void {
	$line = array(
		'kind' => $kind,
		'host' => (string) wp_parse_url( $url, PHP_URL_HOST ),
		'path' => (string) wp_parse_url( $url, PHP_URL_PATH ),
		'pid'  => getmypid(),
		'at'   => microtime( true ),
	);

	file_put_contents( R16_DIR . '/requests.log', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
}

/** @return array<string, mixed> */
function r16_answer( int $code, string $body, array $headers = array() ): array {
	return array( 'headers' => $headers, 'body' => $body, 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
}

/** @return array<string, mixed> Bytes as WordPress gives them: streamed into the file, or as the body. */
function r16_serve( string $bytes, array $args, array $headers = array() ): array {
	$out = r16_answer( 200, $bytes, $headers + array( 'content-length' => (string) strlen( $bytes ) ) );

	if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
		file_put_contents( $args['filename'], $bytes );
		$out['body']     = '';
		$out['filename'] = $args['filename'];
	}

	if ( 'HEAD' === ( $args['method'] ?? '' ) ) {
		$out['body'] = '';
	}

	return $out;
}

/** The saved copy a supplier request gets, or ''. */
function r16_feed( string $host, string $path, array $query ): string {
	$feeds = R16_DIR . '/feeds';

	if ( 'services.it4profit.com' === $host && preg_match( '#/((?:ProductList|PriceAvail)\.xml(?:\.zip)?)$#', $path, $m ) ) {
		return $feeds . '/asbis/' . $m[1];
	}

	if ( 'www.microline.hr' === $host && preg_match( '#[./](ItemListAndData|PriceList)\.ashx$#', $path, $m ) ) {
		return $feeds . '/microline/microline-' . $m[1] . '.xml';
	}

	if ( 'b2b.msan.hr' === $host && preg_match( '#/(Get\w+)\.aspx$#', $path, $m ) ) {
		return $feeds . '/msan/' . $m[1] . '.xml';
	}

	if ( 'b2b.also.com' === $host && str_ends_with( $path, '/receiveXML_API' ) && 'all' === ( $query['propertyId'] ?? '' ) ) {
		return $feeds . '/also/also-catalog.xml';
	}

	if ( is_file( R16_DIR . '/custom-host' ) && trim( (string) file_get_contents( R16_DIR . '/custom-host' ) ) === $host ) {
		return $feeds . '/muk/muk-katalog.xml';
	}

	return '';
}

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		if ( 'lic.cbc-r16.invalid' === $host ) {
			r16_log( 'license', $url );
			$key    = (string) ( $args['body']['key'] ?? '' );
			$rights = array( 'suppliers' => 'unlimited', 'shared' => true, 'offers' => true, 'brand_margin' => true, 'article_margin' => true, 'acf' => true, 'meta' => true, 'taxonomies' => true );
			$body   = array( 'ok' => true, 'plan' => 'business', 'lifetime' => false, 'expires_at' => time() + 30 * DAY_IN_SECONDS, 'status' => 'active', 'issued_at' => time(), 'rights' => $rights );
			$host   = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) );
			$secret = base64_decode( (string) file_get_contents( R16_DIR . '/license.key' ) );

			$body['signature_v2'] = sodium_bin2base64( sodium_crypto_sign_detached( ConnectByCode\License\License::text( $key, $host, 'business', $rights, false, (int) $body['expires_at'], (int) $body['issued_at'] ), $secret ), SODIUM_BASE64_VARIANT_ORIGINAL );

			return r16_answer( 200, (string) wp_json_encode( $body ) );
		}

		if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) && (int) wp_parse_url( $url, PHP_URL_PORT ) === (int) R16_HUB_PORT ) {
			r16_log( 'hub:' . strtoupper( (string) ( $args['method'] ?? 'GET' ) ), $url );

			return false;
		}

		// WordPress and WooCommerce's own outgoing requests (tracking pixel, updates): refused, not a supplier.
		if ( in_array( $host, array( 'pixel.wp.com', 'api.wordpress.org', 'woocommerce.com', 'public-api.wordpress.com' ), true ) ) {
			r16_log( 'wordpress-blocked', $url );

			return new WP_Error( 'http_request_failed', 'R16: no outgoing request' );
		}

		$open = is_file( R16_DIR . '/suppliers-open' );

		if ( preg_match( '#\.(jpe?g|png|gif|webp)$#i', $path ) || str_starts_with( $path, '/slike/' ) || str_starts_with( $path, '/catalogimg/' ) || str_starts_with( $path, '/pimg/' ) ) {
			r16_log( $open ? 'photo' : 'photo-blocked', $url );

			if ( ! $open ) {
				return new WP_Error( 'http_request_failed', 'R16: fotografija tijekom prijelaza' );
			}

			$img = imagecreatetruecolor( 640, 480 );
			imagefilledrectangle( $img, 0, 0, 639, 479, (int) hexdec( substr( md5( $url ), 0, 6 ) ) );
			ob_start();
			imagejpeg( $img );

			return r16_serve( (string) ob_get_clean(), $args, array( 'content-type' => 'image/jpeg' ) );
		}

		$file = r16_feed( $host, $path, $query );

		if ( '' !== $file ) {
			r16_log( $open ? 'supplier' : 'supplier-blocked', $url );

			if ( ! $open || ! is_file( $file ) ) {
				return new WP_Error( 'http_request_failed', 'R16: dobavljač tijekom prijelaza' );
			}

			return r16_serve( (string) file_get_contents( $file ), $args );
		}

		r16_log( 'refused', $url );

		return new WP_Error( 'http_request_failed', 'R16: zahtjev nije dopušten u testu' );
	},
	10,
	3
);
