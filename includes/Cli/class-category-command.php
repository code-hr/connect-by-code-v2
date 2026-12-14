<?php
/**
 * WP-CLI: a supplier's categories, their mapping to shop categories and margins per category.
 * Settings go into the supplier's rules; wp cbc apply writes them to the shop.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class Category_Command {

	/**
	 * The supplier's category tree from staging, with products per node, the shop category and the
	 * margin that applies (↑ inherited from a parent).
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc categories list microline
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		$rules  = Rules::for( Command::profile( $args[0] ) );
		$nodes  = Categories::tree( $rules->supplier );
		$rows   = array();
		$levels = array();

		foreach ( $nodes as $key => $node ) {
			$depth            = count( $node['path'] );
			$levels[ $depth ] = ( $levels[ $depth ] ?? 0 ) + 1;
			$rule             = $rules->category( $node['path'] );

			$rows[] = array(
				'kategorija dobavljača' => str_repeat( '  ', $depth - 1 ) . end( $node['path'] ),
				'proizvoda'             => $node['count'],
				'uvoz'                  => $rules->excluded( $node['path'] ) ? __( 'isključeno', 'connect-by-code' ) : __( 'da', 'connect-by-code' ),
				'kategorija shopa'      => $this->shop( $rules, $key, $rule ),
				'marža'                 => $this->margin( $rules, $key, $rule ),
			);
		}

		if ( 'json' === $assoc_args['format'] ) {
			WP_CLI::line( Command::json( $rows ) );
			return;
		}

		ksort( $levels );

		/* translators: 1: unmapped mode, 2: default margin */
		WP_CLI::line( sprintf( __( 'Nepreslikane kategorije: %1$s. Zadana marža: %2$s.', 'connect-by-code' ), $rules->data['unmapped'], $rules->default_margin() ?? '—' ) );
		/* translators: 1: number of nodes, 2: nodes per level */
		WP_CLI::line( sprintf( __( 'Čvorova: %1$d (po razini: %2$s)', 'connect-by-code' ), count( $nodes ), implode( ', ', array_map( static fn( $d, $n ) => "{$d}: {$n}", array_keys( $levels ), $levels ) ) ) );

		if ( $rows ) {
			Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );
		}
	}

	/**
	 * Maps a supplier category (any level; children inherit) to a shop category and/or sets its margin.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * <path>
	 * : Supplier category, levels separated by >, e.g. "Računala > Laptopi".
	 *
	 * [--term=<term>]
	 * : Shop category: id, or path such as "Računala > Prijenosna"; none removes the mapping.
	 *
	 * [--create]
	 * : Create the shop category path given in --term when it does not exist.
	 *
	 * [--margin=<share>]
	 * : Margin as a share, e.g. 0.3; none removes it (the parent's applies).
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc categories set microline "Monitori" --margin=0.30
	 *     wp cbc categories set microline "Monitori" --term="Računala > Monitori" --create
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$rules   = Rules::for( Command::profile( $args[0] ) );
		$path    = Rules::split( $args[1] );
		$changes = array();

		if ( ! $path ) {
			WP_CLI::error( __( 'Putanja kategorije je prazna.', 'connect-by-code' ) );
		}

		if ( isset( $assoc_args['term'] ) ) {
			$changes['term'] = $this->term( $rules, (string) $assoc_args['term'], isset( $assoc_args['create'] ) );
		}

		if ( isset( $assoc_args['margin'] ) ) {
			try {
				$changes['margin'] = 'none' === $assoc_args['margin'] ? null : Rules::share( $assoc_args['margin'] );
			} catch ( \InvalidArgumentException $e ) {
				WP_CLI::error( $e->getMessage() );
			}
		}

		if ( ! $changes ) {
			WP_CLI::error( __( 'Navedite --term i/ili --margin.', 'connect-by-code' ) );
		}

		$node = Categories::tree( $rules->supplier )[ Rules::key( $path ) ] ?? null;

		if ( ! $node ) {
			WP_CLI::warning( __( 'Dobavljač trenutno nema proizvoda u toj kategoriji; pravilo se ipak sprema.', 'connect-by-code' ) );
		}

		$rules->set_category( $node['path'] ?? $path, $changes );
		$rules->save();

		/* translators: %s: supplier id */
		WP_CLI::success( sprintf( __( 'Spremljeno. Primjena: wp cbc apply %s', 'connect-by-code' ), $rules->supplier ) );
	}

	/**
	 * What happens to categories without a mapping: mirror creates the supplier's tree in the shop,
	 * skip leaves the products without a category from the plugin.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * <mode>
	 * : mirror or skip.
	 *
	 * @param array $args Positional arguments.
	 */
	public function unmapped( array $args ): void {
		$rules = Rules::for( Command::profile( $args[0] ) );

		if ( ! in_array( $args[1], Rules::UNMAPPED, true ) ) {
			WP_CLI::error( __( 'Način mora biti mirror ili skip.', 'connect-by-code' ) );
		}

		$rules->set_unmapped( $args[1] );
		$rules->save();

		/* translators: %s: supplier id */
		WP_CLI::success( sprintf( __( 'Spremljeno. Primjena: wp cbc apply %s', 'connect-by-code' ), $rules->supplier ) );
	}

	private function term( Rules $rules, string $value, bool $create ): ?int {
		if ( 'none' === $value ) {
			return null;
		}

		if ( ctype_digit( $value ) ) {
			if ( ! term_exists( (int) $value, 'product_cat' ) ) {
				WP_CLI::error( __( 'Kategorija shopa s tim id-em ne postoji.', 'connect-by-code' ) );
			}

			return (int) $value;
		}

		$categories = new Categories( $rules );
		$id         = $categories->find( Rules::split( $value ), $create );

		if ( ! $id ) {
			WP_CLI::error( __( 'Kategorija shopa ne postoji. Dodajte --create za kreiranje.', 'connect-by-code' ) );
		}

		if ( $categories->created ) {
			/* translators: %d: number of categories */
			WP_CLI::line( sprintf( __( 'Kreirano kategorija shopa: %d', 'connect-by-code' ), $categories->created ) );
		}

		return $id;
	}

	private function shop( Rules $rules, string $key, array $rule ): string {
		if ( $rule['term'] ) {
			return ( $rule['term_from'] === $key ? '' : '↑ ' ) . self::name( $rule['term'] );
		}

		if ( 'mirror' !== $rules->data['unmapped'] ) {
			return '—';
		}

		$id = $rules->mirrored( $key );

		return 'mirror' . ( $id ? ': ' . self::name( $id ) : '' );
	}

	private function margin( Rules $rules, string $key, array $rule ): string {
		if ( null !== $rule['margin'] ) {
			return $rule['margin'] . ( $rule['margin_from'] === $key ? '' : ' ↑' );
		}

		$default = $rules->default_margin();

		return null === $default ? '—' : $default . ' (default)';
	}

	private static function name( int $id ): string {
		$term = get_term( $id, 'product_cat' );

		return ( $term instanceof \WP_Term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '?' ) . " (#{$id})";
	}
}
