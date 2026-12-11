<?php
/**
 * WP-CLI: a supplier's default margin and margins per brand and article. Brand and article
 * margins are stored on any plan but count only when the license allows them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Import\Rules;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class Margin_Command {

	/**
	 * Lists the margins that are set.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * @subcommand list
	 *
	 * @param array $args Positional arguments.
	 */
	public function list_( array $args ): void {
		$rules = Rules::for( Command::profile( $args[0] ) );
		$off   = __( 'neaktivno: plan licence ne dopušta', 'connect-by-code' );
		$rows  = array(
			array(
				'razina' => 'default',
				'za'     => null === $rules->data['default_margin'] ? __( '(iz profila)', 'connect-by-code' ) : '',
				'marža'  => $rules->default_margin() ?? '—',
				'stanje' => '',
			),
		);

		foreach ( $rules->data['brands'] as $brand ) {
			$rows[] = array(
				'razina' => 'brand',
				'za'     => $brand['name'],
				'marža'  => $brand['margin'] ?? '—',
				'stanje' => $rules->brand_level ? '' : $off,
			);

			foreach ( $brand['categories'] ?? array() as $category ) {
				$rows[] = array(
					'razina' => 'brand_category',
					'za'     => $brand['name'] . Rules::SEPARATOR . $category['path'],
					'marža'  => $category['margin'],
					'stanje' => $rules->brand_level ? '' : $off,
				);
			}
		}

		foreach ( $rules->data['skus'] as $sku => $margin ) {
			$rows[] = array(
				'razina' => 'sku',
				'za'     => $sku,
				'marža'  => $margin,
				'stanje' => $rules->article_level ? '' : $off,
			);
		}

		Utils\format_items( 'table', $rows, array( 'razina', 'za', 'marža', 'stanje' ) );
		WP_CLI::line( __( 'Marže po kategoriji: wp cbc categories list', 'connect-by-code' ) );
	}

	/**
	 * Sets a margin: the default one, or one brand's or article's.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * <share>
	 * : Margin as a share, e.g. 0.25.
	 *
	 * [--brand=<brand>]
	 * : For this brand (needs a plan with brand margins).
	 *
	 * [--sku=<sku>]
	 * : For this supplier sku (needs a plan with article margins).
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc margin set microline 0.25
	 *     wp cbc margin set microline 0.15 --brand=Acer
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		try {
			$margin = Rules::share( $args[1] );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		$this->store( $args[0], $assoc_args, $margin );
	}

	/**
	 * Removes a margin. Without --brand or --sku the profile's default margin applies again.
	 *
	 * ## OPTIONS
	 *
	 * <supplier>
	 * : Profile id.
	 *
	 * [--brand=<brand>]
	 * : This brand's margin.
	 *
	 * [--sku=<sku>]
	 * : This sku's margin.
	 *
	 * @subcommand unset
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function unset_( array $args, array $assoc_args ): void {
		$this->store( $args[0], $assoc_args, null );
	}

	private function store( string $supplier, array $assoc_args, ?float $margin ): void {
		$rules = Rules::for( Command::profile( $supplier ) );

		if ( isset( $assoc_args['brand'] ) ) {
			$rules->set_brand( (string) $assoc_args['brand'], $margin );
			$allowed = $rules->brand_level;
		} elseif ( isset( $assoc_args['sku'] ) ) {
			$rules->set_sku( (string) $assoc_args['sku'], $margin );
			$allowed = $rules->article_level;
		} else {
			$rules->set_default( $margin );
			$allowed = true;
		}

		$rules->save();

		if ( ! $allowed && null !== $margin ) {
			WP_CLI::warning( __( 'Spremljeno, ali plan licence ne dopušta ovu razinu marže pa se ne primjenjuje.', 'connect-by-code' ) );
		}

		/* translators: %s: supplier id */
		WP_CLI::success( sprintf( __( 'Spremljeno. Primjena: wp cbc apply %s', 'connect-by-code' ), $rules->supplier ) );
	}
}
