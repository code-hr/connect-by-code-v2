<?php
/**
 * WP-CLI: supplier profiles, until the wizard writes them.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Cli;

use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profiles;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

class Profile_Command {

	/**
	 * Imports a profile from a JSON file. Secret variables not given are asked for, hidden.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Profile JSON, e.g. profiles/muk.json.
	 *
	 * [--id=<id>]
	 * : Store under another id.
	 *
	 * [--vars=<vars>]
	 * : Variable values: name=value, comma separated. Better left out for secrets.
	 *
	 * [--margin=<share>]
	 * : Default margin as a share, e.g. 0.2 for 20 %. Stored in the supplier's rules (as wp cbc margin
	 * set), so importing the template again keeps it.
	 *
	 * [--no-prompt]
	 * : Do not ask for missing variables; they stay empty.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cbc profile import profiles/muk.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function import( array $args, array $assoc_args ): void {
		$path = path_is_absolute( $args[0] ) ? $args[0] : getcwd() . '/' . $args[0];

		if ( ! is_readable( $path ) ) {
			$path = CBC_PATH . ltrim( $args[0], '/' );
		}

		$data = is_readable( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.

		if ( ! is_array( $data ) ) {
			WP_CLI::error( __( 'Datoteka ne postoji ili nije ispravan JSON.', 'connect-by-code' ) );
		}

		if ( ! empty( $assoc_args['id'] ) ) {
			$data['id'] = $assoc_args['id'];
		}

		try {
			$margin = isset( $assoc_args['margin'] ) ? Rules::share( $assoc_args['margin'] ) : null;
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		$values = array();

		foreach ( array_filter( explode( ',', (string) ( $assoc_args['vars'] ?? '' ) ) ) as $pair ) {
			[ $name, $value ]         = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$values[ trim( $name ) ] = $value;
		}

		$stored = Profiles::all()[ sanitize_key( (string) ( $data['id'] ?? '' ) ) ] ?? null;

		// WP-CLI takes --no-prompt as its own global flag and never passes it on, so it is read from argv.
		$no_prompt = in_array( '--no-prompt', (array) ( $GLOBALS['argv'] ?? array() ), true );

		// Asked only on a terminal, and only for a new profile: a stored one keeps its values.
		if ( $no_prompt || null !== $stored || ! stream_isatty( STDIN ) ) {
			$ask = array();
		} else {
			$ask = (array) ( $data['vars'] ?? array() );
		}

		foreach ( $ask as $name => $var ) {
			if ( ! isset( $values[ $name ] ) ) {
				$label            = (string) ( $var['label'] ?? $name );
				$values[ $name ] = (string) \cli\prompt( $label, '', ': ', ! empty( $var['secret'] ) );
			}
		}

		try {
			$profile = Profiles::save( $data, $values );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}

		if ( null !== $margin ) {
			$rules = Rules::for( $profile );
			$rules->set_default( $margin );
			$rules->save();
		}

		/* translators: 1: profile id, 2: number of sources */
		WP_CLI::success( sprintf( __( 'Profil %1$s spremljen (%2$d izvora).', 'connect-by-code' ), $profile->id, count( $profile->sources ) ) );
	}

	/**
	 * Lists profiles with their sources and state.
	 *
	 * @subcommand list
	 */
	public function list_(): void {
		$rows = array();

		foreach ( array_keys( Profiles::all() ) as $id ) {
			$state = Profiles::state( (string) $id );

			try {
				$profile = Profiles::get( (string) $id );
			} catch ( \InvalidArgumentException $e ) {
				$rows[] = array(
					'id'      => $id,
					'izvori'  => $e->getMessage(),
					'run'     => '',
					'blokiran' => '',
				);
				continue;
			}

			$rows[] = array(
				'id'       => $id,
				'izvori'   => implode( ', ', array_map( static fn( $s ) => $s['id'] . ' (' . $s['role'] . ')', $profile->sources ) ),
				'run'      => $state['run'] . ' / dobar ' . $state['good_run'],
				'blokiran' => implode( ', ', array_keys( array_filter( $state['sources'], static fn( $s ) => ! empty( $s['blocked'] ) ) ) ),
			);
		}

		Utils\format_items( 'table', $rows, array( 'id', 'izvori', 'run', 'blokiran' ) );
	}

	/**
	 * Deletes a profile, its variables and state. Staged rows stay.
	 *
	 * <id>
	 * : Profile id.
	 *
	 * @param array $args Positional arguments.
	 */
	public function delete( array $args ): void {
		Profiles::delete( $args[0] );

		WP_CLI::success( __( 'Profil obrisan.', 'connect-by-code' ) );
	}
}
