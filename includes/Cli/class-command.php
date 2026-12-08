<?php
/**
 * WP-CLI: detect a feed's structure and fetch a supplier into staging.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Import\Applier;
use ConnectByCode\Import\Detector;
use ConnectByCode\Import\Fetcher;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Source\File;
use ConnectByCode\Source\Http;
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
	 * : Records to read.
	 * ---
	 * default: 200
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
			$result = ( new Detector() )->detect( $fetched->file, (string) ( $assoc_args['type'] ?? '' ), (string) ( $assoc_args['record'] ?? '' ), max( 1, (int) $assoc_args['sample'] ) );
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
	 * : Ignore min_interval and the cached ETag.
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
		$results = ( new Fetcher() )->run( $profile, (string) ( $assoc_args['source'] ?? '' ), isset( $assoc_args['force'] ), $files );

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
		$profile = self::profile( $args[0] );
		$r       = ( new Applier() )->run( $profile, max( 0, (int) $assoc_args['seconds'] ), isset( $assoc_args['force'] ) );

		if ( '' !== $r['error'] ) {
			WP_CLI::error( $r['error'] );
		}

		Utils\format_items(
			'table',
			array(
				array(
					'kreirano'           => $r['created'],
					'povezano'           => $r['linked'],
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
			array( 'kreirano', 'povezano', 'cijena/zaliha', 'sadržaj', 'nestalo', 'kategorizirano', 'cijena preračunata', 'nove kategorije', 'greške', 'preskočeno', 'trajanje', 'vršna memorija' )
		);

		$labels = array(
			'no_name'         => __( 'bez naziva', 'connect-by-code' ),
			'require_sources' => __( 'nije u svim obaveznim izvorima (require_sources)', 'connect-by-code' ),
			'no_cost'         => __( 'bez nabavne cijene (cost > 0)', 'connect-by-code' ),
			'no_margin'       => __( 'bez marže', 'connect-by-code' ),
			'out_of_stock'    => __( 'nije na zalihi (only_in_stock)', 'connect-by-code' ),
			'exists'          => __( 'već postoji u shopu (adopt_existing isključen)', 'connect-by-code' ),
			'other_supplier'  => __( 'isti SKU/EAN već ima proizvod drugog dobavljača (korak 5)', 'connect-by-code' ),
			'deleted_in_shop' => __( 'obrisan u shopu', 'connect-by-code' ),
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

	public static function json( $data ): string {
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
