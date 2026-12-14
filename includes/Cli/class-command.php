<?php
/**
 * WP-CLI: detect a feed's structure, fetch a supplier into staging, apply it, show a product's offers.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Database\Schema;
use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Import\Resolver;
use ConnectByCode\Import\Identity;
use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Offer_Writer;
use ConnectByCode\Import\Offers;
use ConnectByCode\Migration\Gate;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Lock_Lost;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Http;
use ConnectByCode\Support\Budget;
use ConnectByCode\Support\Log;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class Command {

	public static function register(): void {
		WP_CLI::add_command( 'cbc', self::class );
		WP_CLI::add_command( 'cbc profile', Profile_Command::class );
		WP_CLI::add_command( 'cbc categories', Category_Command::class );
		WP_CLI::add_command( 'cbc margin', Margin_Command::class );
		Schedule_Command::register();
	}

	/**
	 * A budget that holds the supplier's lock, shared with the scheduled cycles, after what every
	 * job does first (Cycle::enter()): a read that died is undone. When another job holds the lock,
	 * or a cycle's read goes on between its tasks, the command logs it and stops with a warning.
	 */
	public static function locked( \ConnectByCode\Profile\Profile $profile, float $seconds = INF ): Budget {
		$budget       = new Budget( $seconds );
		$budget->lock = new Lock( $profile->id, is_finite( $seconds ) ? (int) max( 120, 2 * $seconds ) : 120 );
		$message      = $budget->lock->acquire() ? '' : ( Lock::unsupported() ?: __( 'Dobavljač je zauzet drugim zadatkom (lock); pokušajte kasnije.', 'connect-by-code' ) );

		if ( '' === $message ) {
			$message = Cycle::enter( $profile, '' );

			if ( '' !== $message ) {
				$budget->lock->release();
				$message .= ' ' . __( 'Pokušajte kasnije.', 'connect-by-code' );
			}
		}

		if ( '' !== $message ) {
			Log::info( $profile->id, 'lock_busy', $message );
			WP_CLI::warning( $message );
			WP_CLI::halt( 0 );
		}

		return $budget;
	}

	/** Stops the command when another job took the supplier's lock meanwhile: it wrote nothing more. */
	private static function lost( Lock_Lost $e ): void {
		Log::warning( $e->supplier, 'lock_lost', $e->getMessage() );
		WP_CLI::error( $e->getMessage() );
	}

	/**
	 * The profile, or the command stops with an error.
	 */
	public static function profile( string $id ): \ConnectByCode\Profile\Profile {
		try {
			$profile = Profiles::get( $id );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( ! $profile ) {
			/* translators: %s: profile id */
			WP_CLI::error( sprintf( __( 'Profil "%s" ne postoji.', 'connect-by-code' ), $id ) );
		}

		return $profile;
	}

	/**
	 * Finds the records and fields of a feed and suggests a mapping.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Local file or http(s) URL.
	 *
	 * [--type=<type>]
	 * : Feed format: xml, csv or json. Detected when left out.
	 *
	 * [--record=<path>]
	 * : Path to the records, e.g. /podjetje/izdelki/izdelek. Detected when left out.
	 *
	 * [--sample=<n>]
	 * : Records to read; 0 reads all of them.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--format=<format>]
	 * : Output: table, or json for the whole result.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc detect tests/fixtures/muk.xml
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function detect( array $args, array $assoc_args ): void {
		$fetched = preg_match( '#^https?://#i', $args[0] ) ? Http::get( $args[0] ) : File::open( $args[0] );

		if ( ! $fetched->ok() ) {
			WP_CLI::error( $fetched->error ? $fetched->error : __( 'Feed se ne može dohvatiti.', 'connect-by-code' ) );
		}

		try {
			$result = ( new Detector() )->detect( $fetched->file, (string) ( $assoc_args['type'] ?? '' ), (string) ( $assoc_args['record'] ?? '' ), max( 0, (int) $assoc_args['sample'] ) );
		} catch ( \Throwable $e ) {
			WP_CLI::error( Log::mask( $e->getMessage() ) );
		} finally {
			$fetched->cleanup();
		}

		if ( 'json' === $assoc_args['format'] ) {
			WP_CLI::line( self::json( $result ) );
			return;
		}

		WP_CLI::line( sprintf( 'Format: %s', $result['format'] ) );
		WP_CLI::line( sprintf( 'Zapis: %s', '' === $result['record'] ? '(svaki redak / vrh dokumenta)' : $result['record'] ) );
		WP_CLI::line( sprintf( 'Uzorak: %d zapisa, %d polja', $result['records'], count( $result['fields'] ) ) );

		$rows = array_map(
			static fn( $f ) => array(
				'polje'    => is_array( $f['path'] ) ? sprintf( '%s (%s → %s)', $f['path']['path'], $f['path']['name'], $f['path']['value'] ) : $f['path'],
				'vrsta'    => $f['kind'] . ( $f['list'] ? '[]' : '' ),
				'popunjeno' => $f['fill'] . '%',
				'primjeri' => implode( ' | ', $f['examples'] ),
			),
			$result['fields']
		);

		Utils\format_items( 'table', $rows, array( 'polje', 'vrsta', 'popunjeno', 'primjeri' ) );

		WP_CLI::line( 'Prijedlog mapiranja:' );
		WP_CLI::line( self::json( $result['suggestion'] ) );
	}

	/**
	 * Fetches a supplier's sources, normalizes them and writes them to cbc_feed.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--source=<id>]
	 * : Only this source.
	 *
	 * [--force]
	 * : Ignore the cached ETag and the kept download; the supplier's min_interval still holds.
	 *
	 * [--file=<files>]
	 * : Local files instead of the sources' URLs: source:path, comma separated.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc fetch muk --file=feed:tests/fixtures/muk.xml
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function fetch( array $args, array $assoc_args ): void {
		try {
			$profile = Profiles::get( $args[0] );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( ! $profile ) {
			/* translators: %s: profile id */
			WP_CLI::error( sprintf( __( 'Profil "%s" ne postoji. Uvezite ga s wp cbc profile import.', 'connect-by-code' ), $args[0] ) );
		}

		self::gated( $profile->id );

		$files = array();

		foreach ( array_filter( explode( ',', (string) ( $assoc_args['file'] ?? '' ) ) ) as $pair ) {
			[ $source, $path ] = array_pad( explode( ':', $pair, 2 ), 2, '' );
			$files[ $source ]  = $path;
		}

		if ( ! $files && $profile->missing_vars() ) {
			/* translators: %s: variable names */
			WP_CLI::error( sprintf( __( 'Profil nema vrijednosti za: %s. Postavite ih s wp cbc profile import … --vars=…', 'connect-by-code' ), implode( ', ', $profile->missing_vars() ) ) );
		}

		$started = microtime( true );
		$budget  = self::locked( $profile );

		try {
			$results = ( new Fetcher() )->run( $profile, (string) ( $assoc_args['source'] ?? '' ), isset( $assoc_args['force'] ), $files, $budget );

			// The linked sources' values reach the staged products (Resolver), once nothing is left to read.
			while ( ! in_array( 'partial', array_column( $results, 'status' ), true ) && ! Resolver::run( $profile, $budget ) ) {
				continue;
			}
		} catch ( Lock_Lost $e ) {
			self::lost( $e );
		} finally {
			$budget->lock->release();
		}

		if ( ! $results ) {
			WP_CLI::error( __( 'Nijedan izvor nije odabran.', 'connect-by-code' ) );
		}

		$rows = array_map(
			static fn( $r ) => array(
				'izvor'           => $r['source'],
				'status'          => $r['status'],
				'zapisa'          => $r['records'],
				'novi'            => $r['new'] ?? 0,
				'promijenjeni'    => sprintf( '%d (sadržaj %d, ponuda %d)', ( $r['content'] ?? 0 ) + ( $r['offer'] ?? 0 ), $r['content'] ?? 0, $r['offer'] ?? 0 ),
				'nepromijenjeni'  => $r['unchanged'] ?? 0,
				'bez šifre'       => $r['skipped'],
				'trajanje'        => isset( $r['seconds'] ) ? $r['seconds'] . ' s' : '',
				'vršna memorija'  => isset( $r['memory'] ) ? size_format( $r['memory'], 1 ) : '',
			),
			$results
		);

		Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );

		foreach ( $results as $r ) {
			if ( '' !== $r['message'] ) {
				WP_CLI::line( sprintf( '%s: %s', $r['source'], $r['message'] ) );
			}
		}

		WP_CLI::line( sprintf( 'Ukupno: %.2f s, vršna memorija procesa %s', microtime( true ) - $started, size_format( memory_get_peak_usage( true ), 1 ) ) );

		if ( in_array( 'failed', array_column( $results, 'status' ), true ) ) {
			WP_CLI::warning( __( 'Barem jedan izvor nije uspio; detalji su u cbc_log. Katalog nije mijenjan.', 'connect-by-code' ) );
		}
	}

	/**
	 * Applies staged changes to the shop: creates products, writes prices and stock, updates content.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--seconds=<n>]
	 * : Stop after this many seconds and continue from the cursor next time. 0 runs to the end.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--force]
	 * : Recalculate every product's price and category, overwriting prices changed in the shop by hand.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc apply muk
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function apply( array $args, array $assoc_args ): void {
		$profile         = self::profile( $args[0] );
		self::gated( $profile->id );
		$applier         = new Applier();
		$applier->budget = self::locked( $profile, (int) $assoc_args['seconds'] > 0 ? (int) $assoc_args['seconds'] : INF );

		try {
			// Never from half resolved rows: the local passes after a read are done first (no call).
			$ready = Cycle::ready( $profile, $applier->budget );
			$r     = $ready ? $applier->run( $profile, 0, isset( $assoc_args['force'] ) ) : null;
		} catch ( Lock_Lost $e ) {
			self::lost( $e );
		} finally {
			$applier->budget->lock->release();
		}

		if ( null === $r ) {
			WP_CLI::warning( __( 'Lokalna obrada nakon čitanja (veze izvora, stabla, pravila zalihe) još nije gotova; ništa nije primijenjeno. Ponovno pokretanje nastavlja je.', 'connect-by-code' ) );

			return;
		}

		if ( '' !== $r['error'] ) {
			WP_CLI::error( $r['error'] );
		}

		Utils\format_items(
			'table',
			array(
				array(
					'kreirano'           => $r['created'],
					'povezano'           => $r['linked'],
					'povezano s drugim dobavljačem' => $r['shared'],
					'promijenjen pobjednik' => $r['winner'],
					'cijena/zaliha'      => $r['offer'],
					'sadržaj'            => $r['content'],
					'nestalo'            => $r['gone'],
					'kategorizirano'     => $r['categorized'],
					'cijena preračunata' => $r['repriced'],
					'nove kategorije'    => $r['terms_created'],
					'greške'             => $r['failed'],
					'preskočeno'         => array_sum( $r['skipped'] ),
					'trajanje'           => $r['seconds'] . ' s',
					'vršna memorija'     => size_format( $r['memory'], 1 ),
				),
			),
			array( 'kreirano', 'povezano', 'povezano s drugim dobavljačem', 'promijenjen pobjednik', 'cijena/zaliha', 'sadržaj', 'nestalo', 'kategorizirano', 'cijena preračunata', 'nove kategorije', 'greške', 'preskočeno', 'trajanje', 'vršna memorija' )
		);

		$labels = array(
			'no_name'         => __( 'bez naziva', 'connect-by-code' ),
			'require_sources' => __( 'nije u svim obaveznim izvorima (require_sources)', 'connect-by-code' ),
			'no_cost'         => __( 'bez nabavne cijene (cost > 0)', 'connect-by-code' ),
			'no_margin'       => __( 'bez marže', 'connect-by-code' ),
			'no_rate'         => __( 'cijena u valuti bez upisanog tečaja', 'connect-by-code' ),
			'out_of_stock'    => __( 'nije na zalihi (pravilo: preskoči proizvode bez zalihe)', 'connect-by-code' ),
			'backorder'       => __( 'po narudžbi (pravilo: ne uvozi proizvode po narudžbi)', 'connect-by-code' ),
			'create_off'      => __( 'novi proizvodi se ne stvaraju (pravilo proizvoda)', 'connect-by-code' ),
			'exists'          => __( 'već postoji u shopu (pravilo: ne mijenjaj postojeće proizvode)', 'connect-by-code' ),
			'adopt_pending'   => __( 'postojeći proizvod trgovine čeka potvrdu povezivanja', 'connect-by-code' ),
			'other_supplier'  => __( 'isti SKU (šifru proizvoda) već ima proizvod drugog dobavljača, a plan licence ne dopušta dijeljenje', 'connect-by-code' ),
			'deleted_in_shop' => __( 'obrisan u shopu', 'connect-by-code' ),
			'excluded'        => __( 'kategorija nije označena za uvoz', 'connect-by-code' ),
			'manual'          => __( 'cijena ručno promijenjena u shopu (--force je prepisuje)', 'connect-by-code' ),
		);

		foreach ( $r['skipped'] as $reason => $count ) {
			WP_CLI::line( sprintf( '%s: %d zapisa preskočeno', $labels[ $reason ] ?? $reason, $count ) );
		}

		if ( isset( $assoc_args['force'] ) ) {
			/* translators: %d: number of products */
			WP_CLI::line( sprintf( __( 'Prepisano ručnih cijena: %d', 'connect-by-code' ), $r['overwritten'] ) );
		}

		if ( ! empty( $r['skipped']['no_margin'] ) ) {
			WP_CLI::warning( __( 'Za dio zapisa nema marže: ti se proizvodi ne kreiraju i cijene im se ne mijenjaju (wp cbc margin set).', 'connect-by-code' ) );
		}

		if ( ! $r['done'] ) {
			WP_CLI::line( __( 'Vremenski ili memorijski budžet je potrošen; ponovno pokretanje nastavlja od kursora.', 'connect-by-code' ) );
		}
	}

	/**
	 * Shows every supplier offer of a product, which one is in the shop, and why.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Supplier SKU, product id or EAN (the EAN only finds the products that carry it; each SKU is its own product).
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc offers 3838782040434
	 *
	 * @param array $args Positional arguments.
	 */
	public function offers( array $args ): void {
		global $wpdb;

		$value = trim( (string) $args[0] );
		$links = Schema::links();
		$ean   = Normalizer::gtin( $value );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is ours.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT product_id FROM {$links} WHERE sku = %s OR ( product_id = %d AND %d > 0 )", $value, (int) $value, (int) ctype_digit( $value ) ) );
		$ids = $ids || '' === $ean ? $ids : $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT product_id FROM {$links} WHERE ean = %s", $ean ) );
		// phpcs:enable

		if ( ! $ids ) {
			WP_CLI::error( __( 'Nijedan dobavljač ne nudi taj proizvod.', 'connect-by-code' ) );
		}

		$offers = new Offers( new Offer_Writer() );

		foreach ( array_map( 'intval', $ids ) as $id ) {
			/* translators: 1: product id, 2: product name */
			WP_CLI::line( sprintf( __( 'Proizvod %1$d: %2$s', 'connect-by-code' ), $id, get_the_title( $id ) ) );

			$rows = array_map(
				static fn( $o ) => array(
					'dobavljač' => $o['supplier'],
					'šifra'     => $o['sku'],
					'nabavna'   => $o['cost'] ?? '—',
					'zaliha'    => ( $o['stock'] ?? '—' ) . ( $o['_stock'] ? '' : ' (nema)' ),
					'cijena'    => $o['_price'] ?? '—',
					'prioritet' => $o['_priority'],
					'uloga'     => trim( ( (int) $o['winner'] ? 'winner ' : '' ) . ( (int) $o['owner'] ? 'owner' : '' ) ),
					'razlog'    => $o['_reason'],
				),
				$offers->explain( $id )
			);

			Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
		}
	}

	/**
	 * Links joined by the EAN under the old rule: what changes when they go (the mapped sku is the
	 * only identity), and with --apply, takes them out. Without --apply nothing is written.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Take the links out (the next offer run links each row by its SKU or makes its product).
	 *
	 * [--supplier=<ids>]
	 * : Only these suppliers' links, comma-separated.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc identity
	 *     wp cbc identity --apply
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function identity( array $args, array $assoc_args ): void {
		$only = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['supplier'] ?? '' ) ) ) );
		$plan = Identity::plan( $only );

		if ( $plan['detach'] ) {
			Utils\format_items( 'table', array_map( static fn( $r ) => array( 'dobavljač' => $r['supplier'], 'šifra' => $r['sku'], 'proizvod' => $r['product_id'], 'SKU proizvoda' => $r['product_sku'], 'stvorio' => '' !== $r['creator'] ? $r['creator'] : __( 'trgovina', 'connect-by-code' ), 'pobjednik' => (int) $r['winner'] ? __( 'da', 'connect-by-code' ) : '' ), $plan['detach'] ), array( 'dobavljač', 'šifra', 'proizvod', 'SKU proizvoda', 'stvorio', 'pobjednik' ) );
		}

		/* translators: 1: links, 2: products, 3: winners, 4: without offers, 5: new products, 6: linked by SKU, 7: orders, 8: own links kept */
		WP_CLI::line( sprintf( __( 'Veze prema EAN-u: %1$d na %2$d proizvoda (pobjednička ponuda se mijenja na %3$d, bez ijedne ponude ostaje %4$d). Sljedeći ciklus: novih proizvoda prema pravilima najviše %5$d, povezivanje s postojećim SKU-om %6$d. Narudžbi s tim proizvodima: %7$d. Vlastite veze s ručno promijenjenim SKU-om (ne diraju se): %8$d.', 'connect-by-code' ), count( $plan['detach'] ), $plan['products'], $plan['winners'], $plan['alone'], $plan['create'], $plan['join'], $plan['orders'], count( $plan['kept'] ) ) );

		if ( ! isset( $assoc_args['apply'] ) ) {
			WP_CLI::line( __( 'Ništa nije promijenjeno. Za primjenu: wp cbc identity --apply', 'connect-by-code' ) );

			return;
		}

		$done = Identity::apply( $only );

		if ( null === $done ) {
			WP_CLI::error( __( 'Dobavljač je zauzet drugim zadatkom (lock); pokušajte kasnije.', 'connect-by-code' ) );
		}

		/* translators: 1: links, 2: products */
		WP_CLI::success( sprintf( __( 'Uklonjeno veza: %1$d; proizvoda odlučeno ponovno: %2$d.', 'connect-by-code' ), $done['detached'], $done['products'] ) );
	}

	public static function json( $data ): string {
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/** A migrated supplier waits for the shop's confirmation here as in every cycle (Gate). */
	private static function gated( string $id ): void {
		$reasons = Gate::of( $id );

		if ( $reasons ) {
			WP_CLI::error( __( 'Migracija čeka potvrdu razlika na stranici dobavljača: ', 'connect-by-code' ) . implode( ' ', $reasons ) );
		}
	}
}
