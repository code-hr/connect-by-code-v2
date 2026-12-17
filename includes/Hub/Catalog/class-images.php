<?php
/**
 * Product image addresses from the catalog, and the check that a fetched file really is an image.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Db;

defined( 'ABSPATH' ) || exit;

class Images {

	/** Images per product the feed passes on. */
	public const MAX = 12;

	/** Bytes the hub fetches for one image on a shop's behalf. */
	public const MAX_BYTES = 10485760;

	/**
	 * Absolute http(s) addresses from a catalog value, one address or a list, without duplicates.
	 *
	 * @return list<string>
	 */
	public static function urls( mixed $value ): array {
		$urls = array();

		foreach ( is_array( $value ) ? $value : self::split( $value ) as $url ) {
			$url = is_string( $url ) ? trim( $url ) : '';

			if ( 1 === preg_match( '#^https?://[^/\s]+/\S*$#i', $url ) && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}
		}

		return array_slice( $urls, 0, self::MAX );
	}

	/**
	 * A text value with several addresses ("a.jpg, b.jpg", one per line) as its parts; one address stays whole.
	 *
	 * @return list<string>
	 */
	private static function split( mixed $value ): array {
		if ( ! is_string( $value ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'trim', preg_split( '/[\s,;|]+(?=(?:https?:\/\/|\/|\.\.?\/|[\w.%-]+\/|[\w.%-]+\.(?:jpe?g|png|gif|webp)\b))/i', trim( $value ) ) ?: array() ) ) );
	}

	/**
	 * A catalog value whose parts are relative picture paths, with each part made absolute against $base.
	 * Anything else (text, numbers, absolute addresses) comes back as it was.
	 */
	public static function absolute( string $value, string $base ): string {
		$parts = self::split( $value );

		if ( array() === $parts || '' === $base ) {
			return $value;
		}

		$changed = false;

		foreach ( $parts as $index => $part ) {
			if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $part ) || 1 !== preg_match( '#^[^\s?\#]+\.(?:jpe?g|png|gif|webp)(?:[?\#]\S*)?$#i', $part ) ) {
				continue;
			}

			$parts[ $index ] = \WP_Http::make_absolute_url( $part, $base );
			$changed         = true;
		}

		return $changed ? implode( ', ', $parts ) : $value;
	}

	/**
	 * Feed entries. hub marks an image the shop gets through the hub, because its host wants the shop's credentials.
	 *
	 * @param list<string> $private_hosts
	 * @return list<array{url: string, hub: bool}>
	 */
	public static function entries( mixed $value, array $private_hosts ): array {
		return array_map(
			static fn ( string $url ): array => array(
				'url' => $url,
				'hub' => in_array( self::host( $url ), $private_hosts, true ),
			),
			self::urls( $value )
		);
	}

	/**
	 * Image addresses of one product in a connection's catalog.
	 *
	 * @return list<string>
	 */
	public static function of( int $connection, string $sku ): array {
		$content = Db::value( 'SELECT content FROM {catalog_products} WHERE connection_id = ? AND sku = ? AND active = 1', array( $connection, $sku ) );
		$content = is_string( $content ) ? json_decode( $content, true ) : null;

		$settings = json_decode( (string) Db::value( 'SELECT settings FROM {connections} WHERE id = ?', array( $connection ) ), true );
		$urls     = array();

		// Only the fields the shop mapped to pictures (Slika proizvoda, Slike, Galerija proizvoda) are photos of the product.
		foreach ( is_array( $settings['fields'] ?? null ) ? $settings['fields'] : array() as $key => $target ) {
			if ( array() !== array_intersect( array( 'image', 'images', 'gallery' ), array_map( 'strval', (array) $target ) ) ) {
				$urls = array_merge( $urls, Feed::pictures( $settings, is_array( $content ) ? $content : array(), (string) $key ) );
			}
		}

		return $urls;
	}

	public static function host( string $url ): string {
		return strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
	}

	/**
	 * MIME type from the first bytes; '' for anything other than JPEG, PNG, GIF or WebP.
	 */
	public static function type( string $path ): string {
		$head = (string) file_get_contents( $path, false, null, 0, 16 );

		return match ( true ) {
			str_starts_with( $head, "\xFF\xD8\xFF" ) => 'image/jpeg',
			str_starts_with( $head, "\x89PNG" ) => 'image/png',
			str_starts_with( $head, 'GIF8' ) => 'image/gif',
			str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) => 'image/webp',
			default => '',
		};
	}
}
