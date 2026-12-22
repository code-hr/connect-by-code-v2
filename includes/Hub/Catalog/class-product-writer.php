<?php
/**
 * Upserts normalized products in batches. A change time moves only when its hash changes, and it is the
 * time of the write, so a shop that read the catalog earlier picks the row up as a change.
 * Inside a refresh that runs in slices (Run) it skips the records an earlier slice wrote, saves the
 * count after every batch and hands over when the slice is used up.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Hub\Catalog;

use ConnectByCode\Hub\Connections;
use ConnectByCode\Hub\Db;
use ConnectByCode\Hub\Worker;

defined( 'ABSPATH' ) || exit;

class Product_Writer {

	private const BATCH = 500;

	private const BYTES = 4194304;

	private const COLUMNS = array(
		'connection_id',
		'sku',
		'name',
		'brand',
		'category_id',
		'ean',
		'price',
		'retail_price',
		'stock',
		'availability',
		'on_sale',
		'available',
		'on_request',
		'stock_state',
		'offer_fields',
		'content',
		'content_hash',
		'offer_hash',
		'active',
		'seen_at',
		'offer_at',
	);

	/**
	 * The row holds a price list read after this refresh's data: its price and stock stay. Price, stock
	 * and their hash change together, so a row never mixes the two; offer_at is set last (MySQL assigns
	 * left to right), so every test sees the row's own time.
	 */
	private const OLDER = '(offer_at IS NOT NULL AND offer_at > VALUES(offer_at))';

	/** @var list<list<mixed>> */
	private array $rows = array();

	private int $count = 0;

	/** Bytes of the rows waiting, so one statement stays far below max_allowed_packet. */
	private int $bytes = 0;

	private int $connection;

	private string $seen_at;

	/** Records an earlier slice of this refresh already wrote (refreshes without snapshots). */
	private int $skip;

	/** When the price data was downloaded, microseconds: a price list read later is never overwritten. */
	private int $offer_at;

	private Field_Registry $fields;

	/** @var array<string, mixed>|null The connection's stock rules (Stock_Rules), read with each writer. */
	private ?array $rules;

	/** @var array<string, true> Content keys that do not count as a change of the product (volatile()). */
	private array $volatile = array();

	/**
	 * @param string $seen_at UTC time of this refresh. Rows not seen in it go inactive afterwards.
	 */
	public function __construct( int $connection, string $seen_at ) {
		$this->connection = $connection;
		$this->seen_at    = $seen_at;
		$start            = Run::start( $connection );
		$this->skip       = $start['skip'];
		$this->count      = $start['count'];
		$this->offer_at   = (int) round( Run::data_time( $connection ) * 1000000 );
		$this->fields     = new Field_Registry( $connection );
		$this->rules      = Stock_Rules::of( $connection, true );

		Run::writer( $this );
	}

	/**
	 * Content fields a supplier rewrites on every export without the product changing (ALSO stock.txt's
	 * export date and time): they stay in the content, for the field list and for mapping, but do not
	 * mark the row as changed, so the shop does not read the whole catalog again for them. A field the
	 * connection maps counts as usual, so its value still reaches the product.
	 *
	 * @param list<string> $keys Content keys.
	 */
	public function volatile( array $keys ): void {
		$row      = Connections::by_id( $this->connection );
		$settings = json_decode( (string) ( $row['settings'] ?? '' ), true );
		$mapped   = array_keys( array_filter( (array) ( $settings['fields'] ?? array() ), static fn ( $target ): bool => is_string( $target ) && '' !== $target ) );

		$this->volatile = array_fill_keys( array_diff( $keys, array_map( 'strval', $mapped ) ), true );
	}

	/**
	 * Writes what it holds, before a snapshot of the refresh.
	 *
	 * @return int Products written in all.
	 */
	public function settle(): int {
		$this->flush( true );

		return $this->count;
	}

	/**
	 * @param array{sku: string, name: string, brand: string, category: string, ean: string, price: ?float, retail_price: ?float, stock: ?int, availability: ?int, on_sale: bool, on_request?: bool, content: array<string, mixed>} $product
	 */
	public function add( array $product ): void {
		if ( $this->skip > 0 ) {
			--$this->skip;
			++$this->count;

			return;
		}

		$this->fields->see( $product['content'] );

		// The shop's stock rules read the catalog's own fields; a newer price list keeps its result (OLDER).
		if ( null !== $this->rules ) {
			$product['stock_state'] = Stock_Rules::state( $this->rules, $product, null, $product['content'] );
		}

		$content = (string) json_encode( $product['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$hashed  = array() === $this->volatile ? $content : (string) json_encode( array_diff_key( $product['content'], $this->volatile ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

		$this->rows[] = array(
			$this->connection,
			mb_substr( $product['sku'], 0, 64 ),
			mb_substr( $product['name'], 0, 255 ),
			mb_substr( $product['brand'], 0, 190 ),
			mb_substr( '' === $product['category'] ? Store::NO_CATEGORY : $product['category'], 0, 64 ),
			mb_substr( $product['ean'], 0, 14 ),
			$product['price'],
			$product['retail_price'],
			$product['stock'],
			$product['availability'],
			$product['on_sale'] ? 1 : 0,
			self::available( $product ) ? 1 : 0,
			self::on_request( $product ) ? 1 : 0,
			$product['stock_state'] ?? null,
			null,
			$content,
			md5( $product['name'] . "\n" . $product['brand'] . "\n" . $product['category'] . "\n" . $product['ean'] . "\n" . $hashed ),
			self::offer_hash( $product ),
			1,
			$this->seen_at,
			$this->offer_at,
		);

		$this->bytes += strlen( $content );

		if ( count( $this->rows ) >= self::BATCH || $this->bytes >= self::BYTES ) {
			$this->flush();
		}
	}

	/**
	 * @return int Products written.
	 */
	public function finish(): int {
		$this->flush( true );

		return $this->count;
	}

	/**
	 * Hash of price and stock. The price list refresh compares against the same hash.
	 *
	 * @param array{price: ?float, retail_price: ?float, stock: ?int, availability: ?int, on_sale: bool, on_request?: bool} $offer
	 */
	public static function offer_hash( array $offer ): string {
		$parts = array( $offer['price'], $offer['retail_price'], $offer['stock'], $offer['availability'], $offer['on_sale'], self::on_request( $offer ) );

		// With stock rules their result is part of the offer; without them the hash stays as 2.1.6 wrote it.
		if ( array_key_exists( 'stock_state', $offer ) ) {
			$parts[] = null === $offer['stock_state'] ? 'u' : (int) $offer['stock_state'];
			// Only the values the rules read: a price list field they ignore is no change of the offer.
			$parts[] = array_key_exists( 'offer_used', $offer ) ? $offer['offer_used'] : ( $offer['offer_fields'] ?? null );
		}

		// Mapped selling and sale price fields (2.1.8); only then, so every other hash stays.
		if ( array_key_exists( 'price_used', $offer ) ) {
			$parts[] = array( 'p' => $offer['price_used'] );
		}

		return md5( (string) json_encode( $parts ) );
	}

	/**
	 * Stock above zero, or an availability level above zero when the supplier gives no quantities.
	 *
	 * @param array{stock: ?int, availability: ?int} $offer
	 */
	public static function available( array $offer ): bool {
		return ( null === $offer['stock'] ? (int) $offer['availability'] : $offer['stock'] ) > 0;
	}

	/**
	 * Listed without pieces: ALSO Na upit, Microline order-only. Never together with available.
	 *
	 * @param array{stock: ?int, availability: ?int, on_request?: bool} $offer
	 */
	public static function on_request( array $offer ): bool {
		return ! empty( $offer['on_request'] ) && ! self::available( $offer );
	}

	private function flush( bool $last = false ): void {
		Worker::alive();

		if ( array() === $this->rows ) {
			return;
		}

		$row  = '(' . implode( ', ', array_fill( 0, count( self::COLUMNS ), '?' ) ) . ', UTC_TIMESTAMP(), UTC_TIMESTAMP())';
		$sql  = 'INSERT INTO {catalog_products} (' . implode( ', ', self::COLUMNS ) . ', content_changed_at, offer_changed_at) VALUES '
			. implode( ', ', array_fill( 0, count( $this->rows ), $row ) )
			. ' ON DUPLICATE KEY UPDATE
				content_changed_at = IF(content_hash = VALUES(content_hash) AND active = 1, content_changed_at, UTC_TIMESTAMP()),
				offer_changed_at = IF((offer_hash = VALUES(offer_hash) OR ' . self::OLDER . ') AND active = 1, offer_changed_at, UTC_TIMESTAMP()),
				name = VALUES(name), brand = VALUES(brand), category_id = VALUES(category_id), ean = VALUES(ean),
				price = IF(' . self::OLDER . ', price, VALUES(price)), retail_price = IF(' . self::OLDER . ', retail_price, VALUES(retail_price)),
				stock = IF(' . self::OLDER . ', stock, VALUES(stock)), availability = IF(' . self::OLDER . ', availability, VALUES(availability)),
				on_sale = IF(' . self::OLDER . ', on_sale, VALUES(on_sale)), available = IF(' . self::OLDER . ', available, VALUES(available)),
				on_request = IF(' . self::OLDER . ', on_request, VALUES(on_request)),
				stock_state = IF(' . self::OLDER . ', stock_state, VALUES(stock_state)), offer_fields = IF(' . self::OLDER . ', offer_fields, VALUES(offer_fields)), content = VALUES(content),
				content_hash = VALUES(content_hash), offer_hash = IF(' . self::OLDER . ', offer_hash, VALUES(offer_hash)), active = 1, seen_at = VALUES(seen_at),
				offer_at = IF(' . self::OLDER . ', offer_at, VALUES(offer_at))';

		Db::run( $sql, array_merge( ...$this->rows ) );
		$this->fields->save();

		$this->count += count( $this->rows );
		$this->rows   = array();
		$this->bytes  = 0;

		Run::advance( $this->connection, $this->count );

		if ( ! $last ) {
			Run::yield( $this->connection );
		}
	}
}
