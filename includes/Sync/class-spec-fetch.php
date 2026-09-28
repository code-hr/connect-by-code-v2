<?php
/**
 * Specifications for products that are written.
 *
 * Microline and ALSO are fetched per product. MSAN is one full list, at most once an hour,
 * then read locally by product code. A failed fetch is not cached. Price sync never calls this.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Sync;

use ConnectByCode\Catalog\Indexer;
use ConnectByCode\Plugin;
use ConnectByCode\Suppliers\Microline_Client;
use ConnectByCode\Suppliers\Msan;
use ConnectByCode\Support\Http;

defined( 'ABSPATH' ) || exit;

class Spec_Fetch {

	public const BATCH = 20;

	/**
	 * @param array<string, mixed> $row
	 */
	/**
	 * Pairs for one product that will be written. Uses the hour cache. A failed call is not cached.
	 *
	 * @param array<string, mixed> $row
	 * @return array{ok: bool, pairs: array<int, array{name: string, value: string}>}
	 */
	public static function pairs_for( array $row, string $sku ): array {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$sku  = trim( $sku );

		if ( '' === $sku || ! self::needed( $row ) ) {
			return array(
				'ok'    => true,
				'pairs' => array(),
			);
		}

		if ( Spec_Store::fresh( $slug, $sku ) ) {
			return array(
				'ok'    => true,
				'pairs' => Spec_Store::read( $slug, $sku ),
			);
		}

		$credentials = Plugin::instance()->repository()->credentials( (int) ( $row['id'] ?? 0 ) );
		$pulled      = self::pull( $slug, is_array( $credentials ) ? $credentials : array(), $sku, $row );

		if ( ! $pulled['ok'] ) {
			return $pulled;
		}

		Spec_Store::write( $slug, $sku, $pulled['pairs'] );

		return $pulled;
	}

	public static function needed( array $row ): bool {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );

		if ( ! in_array( $slug, array( 'microline', 'msan', 'also' ), true ) ) {
			return false;
		}

		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();
		$map      = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();
		$spec     = $map['Specifikacije'] ?? null;

		$woo = is_array( $spec ) ? sanitize_key( (string) ( $spec['woo'] ?? '' ) ) : '';

		if ( ! is_array( $spec ) || empty( $spec['enabled'] ) || ! in_array( $woo, array( 'specifications', 'description' ), true ) ) {
			return false;
		}

		if ( 'also' === $slug ) {
			$credentials = Plugin::instance()->repository()->credentials( (int) ( $row['id'] ?? 0 ) );

			return '' !== trim( (string) ( is_array( $credentials ) ? ( $credentials['sci_id'] ?? '' ) : '' ) );
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function begin( array $row ): int {
		$path = self::queue_path( $row );
		$skus = self::skus( $row );

		if ( '' === $path ) {
			return 0;
		}

		file_put_contents( $path, implode( "\n", $skus ) );
		file_put_contents( $path . '.stamp', self::queue_stamp( $row ) );

		return count( $skus );
	}

	/**
	 * Fetch the next batch. Cursor is the number of SKUs already visited.
	 *
	 * @param array<string, mixed> $row
	 * @return array{cursor: int, total: int, done: bool}
	 */
	public static function step( array $row, int $cursor, ?callable $on_progress = null ): array {
		$path   = self::queue_path( $row );
		$cursor = self::align_queue( $row, $path, $cursor );
		$lines  = ( '' !== $path && is_readable( $path ) ) ? file( $path, FILE_IGNORE_NEW_LINES ) : array();
		$lines = is_array( $lines ) ? $lines : array();
		$total = count( $lines );

		if ( $cursor < 0 ) {
			$cursor = 0;
		}

		if ( $cursor >= $total ) {
			return array(
				'cursor' => $total,
				'total'  => $total,
				'done'   => true,
			);
		}

		$slug        = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$credentials = Plugin::instance()->repository()->credentials( (int) ( $row['id'] ?? 0 ) );
		$slice       = array_slice( $lines, $cursor, self::BATCH );
		$last        = count( $slice ) - 1;

		foreach ( $slice as $index => $sku ) {
			$sku = trim( (string) $sku );

			if ( '' !== $sku && ! Spec_Store::fresh( $slug, $sku ) ) {
				$pulled = self::pull( $slug, is_array( $credentials ) ? $credentials : array(), $sku, $row );

				if ( $pulled['ok'] ) {
					Spec_Store::write( $slug, $sku, $pulled['pairs'] );
				}
			}

			++$cursor;

			if ( null !== $on_progress ) {
				$on_progress( $cursor, $total );
			}

			if ( $index < $last ) {
				usleep( 150000 );
			}
		}

		return array(
			'cursor' => $cursor,
			'total'  => $total,
			'done'   => $cursor >= $total,
		);
	}

	/**
	 * One itemData call so the mapping row has a real sample.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<int, array{name: string, value: string}>
	 */
	/**
	 * One datasheet so the mapping row has a real sample.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<int, array{name: string, value: string}>
	 */
	public static function also_sample( array $credentials, string $sku, string $template ): array {
		$sku = trim( $sku );

		if ( '' === $sku || '' === trim( (string) ( $credentials['sci_id'] ?? '' ) ) ) {
			return array();
		}

		if ( Spec_Store::fresh( 'also', $sku ) ) {
			return Spec_Store::read( 'also', $sku );
		}

		$pulled = self::also_pull( $credentials, $sku, $template );

		if ( ! $pulled['ok'] ) {
			return array();
		}

		Spec_Store::write( 'also', $sku, $pulled['pairs'] );

		return $pulled['pairs'];
	}

	public static function microline_sample( array $credentials, string $sku ): array {
		$sku = trim( $sku );

		if ( '' === $sku ) {
			return array();
		}

		if ( Spec_Store::fresh( 'microline', $sku ) ) {
			return Spec_Store::read( 'microline', $sku );
		}

		$pulled = self::pull( 'microline', $credentials, $sku );

		if ( ! $pulled['ok'] ) {
			return array();
		}

		Spec_Store::write( 'microline', $sku, $pulled['pairs'] );

		return $pulled['pairs'];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<int, string>
	 */
	private static function skus( array $row ): array {
		$slug = sanitize_key( (string) ( $row['slug'] ?? '' ) );
		$skus = Feed::selected_skus( $row );

		if ( 'also' !== $slug ) {
			return $skus;
		}

		$meta = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$cnet = (string) ( $meta['cnet_file'] ?? '' );
		$with = array();

		foreach ( $skus as $sku ) {
			if ( '' !== Indexer::also_datasheet_template( $cnet, $sku ) ) {
				$with[] = $sku;
			}
		}

		return $with;
	}

	/**
	 * The queue on disk must be the selected products. A running import that
	 * queued the whole catalog is replaced and its cursor starts over.
	 */
	private static function align_queue( array $row, string $path, int $cursor ): int {
		if ( '' === $path ) {
			return $cursor;
		}

		$stamp = self::queue_stamp( $row );
		$mark  = $path . '.stamp';
		$have  = is_readable( $mark ) ? trim( (string) file_get_contents( $mark ) ) : '';

		if ( $have === $stamp && is_readable( $path ) ) {
			return $cursor;
		}

		$skus = self::skus( $row );
		file_put_contents( $path, implode( "\n", $skus ) );
		file_put_contents( $mark, $stamp );

		return 0;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function queue_stamp( array $row ): string {
		$meta  = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
		$parts = array( sanitize_key( (string) ( $row['slug'] ?? '' ) ) );

		foreach ( array( 'cache_file', 'products_file', 'cnet_file', 'price_file' ) as $key ) {
			$file = (string) ( $meta[ $key ] ?? '' );
			$parts[] = $key . ':' . ( is_file( $file ) ? (string) filemtime( $file ) : '0' );
		}

		$ids = array();
		$selections = is_array( $meta['selections'] ?? null ) ? $meta['selections'] : array();

		foreach ( $selections as $id => $sel ) {
			if ( ! is_array( $sel ) ) {
				continue;
			}

			if ( ! empty( $sel['enabled'] ) || ! empty( $sel['selected'] ) ) {
				$ids[] = (string) $id;
			}
		}

		sort( $ids );
		$parts[] = implode( ',', $ids );

		$settings = is_array( $row['settings'] ?? null ) ? $row['settings'] : array();
		$map      = is_array( $settings['field_map'] ?? null ) ? $settings['field_map'] : array();
		$spec     = is_array( $map['Specifikacije'] ?? null ) ? $map['Specifikacije'] : array();
		$parts[]  = ! empty( $spec['enabled'] ) ? (string) ( $spec['woo'] ?? '' ) : '';

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @param array<string, mixed> $row
	 * @return array{ok: bool, pairs: array<int, array{name: string, value: string}>}
	 */
	private static function pull( string $slug, array $credentials, string $sku, array $row = array() ): array {
		if ( 'also' === $slug ) {
			$meta     = is_array( $row['catalog_meta'] ?? null ) ? $row['catalog_meta'] : array();
			$template = Indexer::also_datasheet_template( (string) ( $meta['cnet_file'] ?? '' ), $sku );

			return self::also_pull( $credentials, $sku, $template );
		}

		if ( 'microline' === $slug ) {
			$client = new Microline_Client( $credentials );
			$body   = $client->call(
				'itemData',
				array(
					'itemKey'   => $sku,
					'quantity'  => '0',
					'extraInfo' => 'true',
					'termsKey'  => '1',
				),
				12
			);

			if ( is_wp_error( $body ) ) {
				return array(
					'ok'    => false,
					'pairs' => array(),
				);
			}

			return array(
				'ok'    => true,
				'pairs' => Indexer::microline_property_pairs( (string) $body ),
			);
		}

		$supplier = Plugin::instance()->registry()->get( 'msan' );

		if ( ! $supplier instanceof Msan ) {
			return array(
				'ok'    => false,
				'pairs' => array(),
			);
		}

		return $supplier->specification_pairs( $credentials, $sku );
	}

	/**
	 * @param array<string, mixed> $credentials
	 * @return array{ok: bool, pairs: array<int, array{name: string, value: string}>}
	 */
	private static function also_pull( array $credentials, string $sku, string $template ): array {
		unset( $sku );

		$sci = trim( (string) ( $credentials['sci_id'] ?? '' ) );
		$url = Indexer::also_fill_sci( $template, $sci );

		if ( '' === $sci || '' === $url || false !== stripos( $url, '<SCI>' ) ) {
			return array(
				'ok'    => false,
				'pairs' => array(),
			);
		}

		$body = Http::get(
			$url,
			array(
				'timeout' => 12,
				'headers' => array(
					'User-Agent' => 'Mozilla/5.0',
					'Accept'     => 'text/html',
				),
			)
		);

		if ( is_wp_error( $body ) || '' === $body ) {
			return array(
				'ok'    => false,
				'pairs' => array(),
			);
		}

		if ( false !== stripos( $body, 'Invalid customer value' ) || false !== stripos( $body, 'No static resource' ) ) {
			return array(
				'ok'    => false,
				'pairs' => array(),
			);
		}

		return array(
			'ok'    => true,
			'pairs' => Indexer::also_datasheet_pairs( (string) $body ),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function queue_path( array $row ): string {
		$dir = Spec_Store::dir();
		$id  = (int) ( $row['id'] ?? 0 );

		if ( '' === $dir || $id < 1 ) {
			return '';
		}

		return $dir . '/' . sanitize_key( (string) ( $row['slug'] ?? '' ) ) . '-' . $id . '.skus';
	}
}
