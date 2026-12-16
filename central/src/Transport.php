<?php
/**
 * Sends wake requests in parallel (curl_multi): at most $parallel at once, a short connect and total
 * timeout, HTTPS only (HTTP only for a test target), the address pinned by the Guard, no redirects, no
 * proxy, at most 2 KB of each answer read. A slow or dead shop costs at most the timeout and never holds
 * the others.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Central;

class Transport {

	public const READ = 2048;

	public function __construct( private int $parallel = 20, private int $connect = 3, private int $total = 5 ) {
	}

	/**
	 * @param array<string, array{url: string, pin: string, body: string}> $requests By key.
	 * @return array<string, array{code: int, body: string, retry: int, error: string, ms: int}>
	 */
	public function send( array $requests ): array {
		$results = array();
		$queue   = $requests;
		$multi   = curl_multi_init();
		$active  = array();

		$add = function () use ( &$queue, &$active, $multi, &$results ): void {
			while ( count( $active ) < $this->parallel && array() !== $queue ) {
				$key     = (string) array_key_first( $queue );
				$request = $queue[ $key ];
				unset( $queue[ $key ] );

				$handle = curl_init( $request['url'] );
				$buffer = '';
				$retry  = 0;
				$test   = str_starts_with( $request['url'], 'http://' );

				curl_setopt_array(
					$handle,
					array(
						CURLOPT_POST             => true,
						CURLOPT_POSTFIELDS       => $request['body'],
						CURLOPT_HTTPHEADER       => array( 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: ConnectByCode-Trigger/1' ),
						CURLOPT_RESOLVE          => array( $request['pin'] ),
						CURLOPT_PROTOCOLS        => $test ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
						CURLOPT_FOLLOWLOCATION   => false,
						CURLOPT_MAXREDIRS        => 0,
						CURLOPT_NOPROXY          => '*',
						CURLOPT_CONNECTTIMEOUT   => $this->connect,
						CURLOPT_TIMEOUT          => $this->total,
						CURLOPT_SSL_VERIFYPEER   => true,
						CURLOPT_SSL_VERIFYHOST   => 2,
						CURLOPT_RETURNTRANSFER   => false,
						CURLOPT_HEADERFUNCTION   => static function ( $h, string $line ) use ( &$retry ): int {
							if ( 0 === stripos( $line, 'Retry-After:' ) ) {
								$retry = (int) trim( substr( $line, 12 ) );
							}

							return strlen( $line );
						},
						CURLOPT_WRITEFUNCTION    => static function ( $h, string $data ) use ( &$buffer ): int {
							$buffer .= $data;

							// Past the limit the transfer ends (curl reports a write error); the answer is never larger.
							return strlen( $buffer ) > self::READ ? 0 : strlen( $data );
						},
					)
				);

				curl_multi_add_handle( $multi, $handle );
				$active[ (int) $handle ] = array( $key, $handle, &$buffer, &$retry, microtime( true ) );
				unset( $buffer, $retry );
				$results[ $key ] = array( 'code' => 0, 'body' => '', 'retry' => 0, 'error' => 'pending', 'ms' => 0 );
			}
		};

		$add();

		do {
			curl_multi_exec( $multi, $running );
			curl_multi_select( $multi, 0.2 );

			while ( false !== ( $info = curl_multi_info_read( $multi ) ) ) {
				$handle = $info['handle'];
				[ $key, , $buffer, $retry, $started ] = $active[ (int) $handle ];

				$results[ $key ] = array(
					'code'  => CURLE_OK === $info['result'] ? (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE ) : 0,
					'body'  => substr( $buffer, 0, self::READ ),
					'retry' => $retry,
					'error' => CURLE_OK === $info['result'] ? '' : 'net',
					'ms'    => (int) round( ( microtime( true ) - $started ) * 1000 ),
				);

				curl_multi_remove_handle( $multi, $handle );
				curl_close( $handle );
				unset( $active[ (int) $handle ] );
				$add();
			}
		} while ( array() !== $active );

		curl_multi_close( $multi );

		return $results;
	}
}
