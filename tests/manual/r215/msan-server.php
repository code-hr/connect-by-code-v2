<?php
/**
 * 2.1.5: a local TLS server in MSAN's place for korak-r215-msan.sh, on 127.0.0.1 only. It asks for the client
 * certificate, logs each request's line, headers, TLS version and client certificate name (JSON lines,
 * test data only) and answers as MSAN did on Megabajt:
 *   - a request with "Connection: close" gets the answer without a length and then a TCP reset instead of a
 *     TLS close_notify, so cURL ends with 56 however much arrived;
 *   - any other request gets the answer chunked, with a known end.
 * The mode file switches every answer: ok, reset (reset in the middle of the body), cut (Content-Length longer
 * than the body, then a clean close: cURL 18), garble (bytes outside TLS after the headers: the client's
 * TLS read fails, cURL 56 on every TLS library).
 *
 * php msan-server.php PORT SERVER_CERT SERVER_KEY CLIENT_CA LOG MODE_FILE
 */

[ , $port, $cert, $key, $client_ca, $log, $mode_file ] = $argv;

$context = stream_context_create(
	array(
		'ssl' => array(
			'local_cert'        => $cert,
			'local_pk'          => $key,
			'verify_peer'       => true,
			'verify_peer_name'  => false,
			'allow_self_signed' => true,
			'cafile'            => $client_ca,
			'capture_peer_cert' => true,
			'crypto_method'     => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
		),
	)
);

$server = stream_socket_server( 'tcp://127.0.0.1:' . $port, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context );

if ( false === $server ) {
	fwrite( STDERR, "listen: $error\n" );
	exit( 1 );
}

$body = static function ( string $path ): string {
	if ( str_contains( $path, '/slike/' ) ) {
		$img = imagecreatetruecolor( 64, 48 );
		ob_start();
		imagejpeg( $img );
		return (string) ob_get_clean();
	}

	$rows = '';
	for ( $i = 1; $i <= 400; $i++ ) {
		$rows .= '<Table><CategoryID>' . $i . '</CategoryID><CategoryName>R215 kategorija ' . $i . '</CategoryName><ProductCode>R215-' . $i . '</ProductCode></Table>';
	}

	return '<?xml version="1.0" encoding="utf-8"?><NewDataSet>' . $rows . '</NewDataSet>';
};

$reset = static function ( $socket ): void {
	// A TCP reset without a TLS close_notify: the socket closes under the TLS layer.
	socket_set_option( $socket, SOL_SOCKET, SO_LINGER, array( 'l_onoff' => 1, 'l_linger' => 0 ) );
	socket_close( $socket );
};

while ( true ) {
	$conn = stream_socket_accept( $server, 3600 );

	if ( false === $conn ) {
		continue;
	}

	// The plain socket is kept for a reset under TLS; TLS starts on the stream afterwards.
	$socket = socket_import_stream( $conn );

	if ( true !== @stream_socket_enable_crypto( $conn, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a refused handshake is logged.
		fclose( $conn );
		file_put_contents( $log, json_encode( array( 'handshake' => 'refused' ) ) . "\n", FILE_APPEND );
		continue;
	}

	$meta = stream_get_meta_data( $conn );
	$peer = stream_context_get_options( $conn )['ssl']['peer_certificate'] ?? null;
	$cn   = $peer ? ( openssl_x509_parse( $peer )['subject']['CN'] ?? '' ) : '';

	// Requests on this connection until the client closes it.
	while ( true ) {
		$line = fgets( $conn );

		if ( false === $line || '' === trim( $line ) ) {
			fclose( $conn );
			break;
		}

		$headers = array();
		while ( false !== ( $h = fgets( $conn ) ) && '' !== trim( $h ) ) {
			[ $name, $value ] = array_map( 'trim', explode( ':', $h, 2 ) + array( '', '' ) );
			$headers[ strtolower( $name ) ] = $value;
		}

		[ $method, $target, $version ] = explode( ' ', trim( $line ) ) + array( '', '', '' );
		$path = (string) parse_url( $target, PHP_URL_PATH );
		$mode = is_file( $mode_file ) ? trim( (string) file_get_contents( $mode_file ) ) : 'ok';
		$data = $body( $path );
		$type = str_contains( $path, '/slike/' ) ? 'image/jpeg' : 'text/xml; charset=utf-8';

		file_put_contents( $log, json_encode( array( 'method' => $method, 'path' => $path, 'version' => $version, 'headers' => $headers, 'protocol' => $meta['crypto']['protocol'] ?? '', 'client' => $cn, 'mode' => $mode ) ) . "\n", FILE_APPEND );

		if ( 'reset' === $mode ) {
			fwrite( $conn, "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nContent-Length: " . strlen( $data ) . "\r\n\r\n" . substr( $data, 0, intdiv( strlen( $data ), 2 ) ) );
			fflush( $conn );
			usleep( 100000 );
			$reset( $socket );
			break;
		}

		if ( 'garble' === $mode ) {
			fwrite( $conn, "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nContent-Length: " . strlen( $data ) . "\r\n\r\n" );
			fflush( $conn );
			socket_write( $socket, str_repeat( "\x17\x03\x03\x00\x20", 8 ) . random_bytes( 64 ) );
			usleep( 100000 );
			$reset( $socket );
			break;
		}

		if ( 'cut' === $mode ) {
			fwrite( $conn, "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nContent-Length: " . ( strlen( $data ) + 50000 ) . "\r\n\r\n" . $data );
			fclose( $conn );
			break;
		}

		if ( 'close' === strtolower( $headers['connection'] ?? '' ) ) {
			// MSAN on Megabajt: the whole answer, no length, then the connection drops without close_notify.
			fwrite( $conn, "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nConnection: close\r\n\r\n" . $data );
			fflush( $conn );
			usleep( 100000 );
			$reset( $socket );
			break;
		}

		$out = "HTTP/1.1 200 OK\r\nContent-Type: $type\r\nTransfer-Encoding: chunked\r\n\r\n";
		foreach ( str_split( $data, 8192 ) as $chunk ) {
			$out .= dechex( strlen( $chunk ) ) . "\r\n" . $chunk . "\r\n";
		}
		fwrite( $conn, $out . "0\r\n\r\n" );
		fflush( $conn );
	}
}
