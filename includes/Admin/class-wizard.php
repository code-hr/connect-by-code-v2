<?php
/**
 * Screen Novi dobavljač: five steps that only write a profile and its rules. (1) a template from
 * profiles/ or a custom URL; (2) the test fetch (Probe); (3) field mapping (Field_Map), filled in
 * from the template or the suggestion; (4) category mapping and margins; (5) summary, save and the
 * first import (Cycle::run_now). Nothing of a template is fixed: every step shows what it sets.
 * Every AJAX action passes Admin::ajax_guard() and works only on the current user's draft.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Wizard {

	public static function register(): void {
		foreach ( array( 'start', 'poll', 'preview', 'join', 'save' ) as $action ) {
			add_action( "wp_ajax_cbc_wizard_{$action}", array( self::class, $action ) );
		}
	}

	public static function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		$cbc_blocked   = Profiles::can_add();
		$cbc_templates = self::templates();

		include CBC_PATH . 'templates/wizard.php';
	}

	/** @return array<string, array> Templates from profiles/*.json by id. */
	public static function templates(): array {
		$out = array();

		foreach ( (array) glob( CBC_PATH . 'profiles/*.json' ) as $file ) {
			$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin file.

			if ( is_array( $data ) && ! empty( $data['id'] ) ) {
				$out[ sanitize_key( $data['id'] ) ] = $data;
			}
		}

		return $out;
	}

	/** Step 1 → 2: builds the draft and queues the probe. */
	public static function start(): void {
		Admin::ajax_guard();

		$blocked = Profiles::can_add();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$pick   = sanitize_key( wp_unslash( $_POST['template'] ?? '' ) );
		$posted = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), wp_unslash( $_POST['values'] ) ) : array();
		// phpcs:enable

		if ( '' !== $blocked ) {
			Admin::fail( $blocked, 403 );
		}

		$data = self::templates()[ $pick ] ?? null;

		if ( 'custom' === $pick ) {
			[ $data, $values ] = self::custom( $posted );
		} elseif ( null === $data ) {
			Admin::fail( __( 'Odaberi dobavljača ili vlastiti izvor.', 'connect-by-code' ), 400 );
		} elseif ( isset( Profiles::all()[ $pick ] ) || isset( Withdrawal::pending()[ $pick ] ) ) {
			Admin::fail( __( 'Ovaj dobavljač je već dodan ili se još uklanja.', 'connect-by-code' ), 409 );
		} else {
			$values = array_filter( array_intersect_key( $posted, (array) ( $data['vars'] ?? array() ) ), 'strlen' );
			$needed = array_filter( (array) ( $data['vars'] ?? array() ), static fn( $v ) => '' === (string) ( $v['default'] ?? '' ) && empty( $v['optional'] ) );

			if ( array_diff_key( $needed, $values ) ) {
				Admin::fail( __( 'Upiši sve pristupne podatke.', 'connect-by-code' ), 400 );
			}
		}

		// Certificate files come in as base64, comma-separated (read in the browser), and leave as a stored file's name.
		$raw = array();

		foreach ( (array) ( $data['vars'] ?? array() ) as $name => $var ) {
			if ( 'certificate' === ( $var['type'] ?? '' ) ) {
				$raw[ $name ] = array_map( static fn( $b ) => (string) base64_decode( $b, true ), explode( ',', (string) ( $values[ $name ] ?? '' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				unset( $values[ $name ] );
			}
		}

		try {
			$values = Certs::accept( $data, $values, $raw );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		foreach ( array_keys( $raw ) as $name ) {
			if ( ! Certs::is_name( (string) ( $values[ $name ] ?? '' ) ) ) {
				Admin::fail( __( 'Odaberi datoteku klijentskog certifikata.', 'connect-by-code' ), 400 );
			}
		}

		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			if ( 'sftp' === ( $source['transport'] ?? '' ) && ! Ftp::sftp_supported() ) {
				Admin::fail( Ftp::no_sftp(), 400 );
			}
		}

		wp_send_json_success( array( 'token' => Probe::start( $data, $values, 'custom' === $pick ) ) );
	}

	/**
	 * Profile data and values of a custom source: one secret address, by URL, FTP, SFTP or HTTPS with
	 * a client certificate; a user name and password are optional (Basic auth, or the FTP login).
	 *
	 * @return array{0: array, 1: array}
	 */
	private static function custom( array $posted ): array {
		$transport = in_array( $posted['transport'] ?? '', array( 'http', 'ftp', 'sftp', 'cert' ), true ) ? (string) $posted['transport'] : 'http';
		$url       = esc_url_raw( $posted['url'] ?? '', Profile::SCHEMES[ $transport ] );
		$name      = sanitize_text_field( $posted['name'] ?? '' );
		$format    = in_array( $posted['format'] ?? '', Profile::FORMATS, true ) ? (string) ( $posted['format'] ?? '' ) : '';

		if ( '' === $url || '' === $name ) {
			/* translators: %s: allowed address beginnings, e.g. ftp:// ili ftps:// */
			Admin::fail( sprintf( __( 'Upiši naziv dobavljača i adresu koja počinje s %s.', 'connect-by-code' ), implode( ' ili ', array_map( static fn( $x ) => $x . '://', Profile::SCHEMES[ $transport ] ) ) ), 400 );
		}

		$source = array( 'id' => 'feed', 'role' => 'catalog', 'transport' => $transport, 'url' => '{url}', 'format' => $format, 'fields' => array() );
		$vars   = array( 'url' => array( 'secret' => true, 'label' => __( 'Adresa feeda', 'connect-by-code' ) ) );
		$values = array( 'url' => $url );

		if ( '' !== ( $posted['user'] ?? '' ) && 'cert' !== $transport ) {
			$source['auth'] = array( 'type' => 'basic', 'user' => '{user}', 'pass' => '{pass}' );
			$vars          += array( 'user' => array( 'label' => __( 'Korisničko ime', 'connect-by-code' ) ), 'pass' => array( 'secret' => true, 'label' => __( 'Lozinka', 'connect-by-code' ) ) );
			$values        += array( 'user' => $posted['user'], 'pass' => (string) ( $posted['pass'] ?? '' ) );
		}

		if ( 'cert' === $transport ) {
			$source['cert'] = array( 'file' => '{cert}', 'pin' => '{cert_pin}' );
			$vars          += array(
				'cert'     => array( 'secret' => true, 'type' => 'certificate', 'label' => __( 'Klijentski certifikat (.p12 ili PEM datoteke)', 'connect-by-code' ) ),
				'cert_pin' => array( 'secret' => true, 'optional' => true, 'label' => __( 'PIN certifikata ili zaporka ključa', 'connect-by-code' ) ),
			);
			$values        += array( 'cert' => (string) ( $posted['cert'] ?? '' ), 'cert_pin' => (string) ( $posted['cert_pin'] ?? '' ) );
		}

		return array( array( 'id' => self::new_id( $name ), 'name' => $name, 'vars' => $vars, 'sources' => array( $source ) ), $values );
	}

	/** A free id from the name: not a profile, a template or a supplier being removed. */
	private static function new_id( string $name ): string {
		$base  = substr( sanitize_key( sanitize_title( $name ) ), 0, 56 );
		$base  = '' !== $base ? $base : 'dobavljac';
		$taken = Profiles::all() + self::templates() + Withdrawal::pending();

		for ( $id = $base, $n = 2; isset( $taken[ $id ] ); $n++ ) {
			$id = "{$base}-{$n}";
		}

		return $id;
	}

	/** Step 2: where the probe is; once it is done, the mapping of every source for step 3. */
	public static function poll(): void {
		[ $token, $draft ] = self::draft();

		$map = 'done' === $draft['probe']['status'] ? Field_Map::html( self::views( $draft, self::sources( $draft ), isset( $draft['supplier'] ) ? 'saved' : ( $draft['custom'] ? 'suggestion' : 'template' ) ) ) : '';

		wp_send_json_success( array( 'custom' => $draft['custom'], 'name' => $draft['profile']['name'] ?? '', 'progress' => Progress::view( Probe::progress_key( $token ) ), 'map' => $map ) + $draft['probe'] );
	}

	/**
	 * Field_Map::view() of each source.
	 *
	 * @param array[] $sources The sources with the fields to show.
	 * @param string  $from    Where the fields come from: template, suggestion or saved.
	 * @return array[]
	 */
	public static function views( array $draft, array $sources, string $from ): array {
		$found = 'done' === $draft['probe']['status'] ? $draft['probe']['sources'] : array();
		$main  = Profile::main( $sources );

		return array_map( static fn( $s ) => Field_Map::view( $s, $found[ $s['id'] ] ?? array(), $s['id'] === $main, $from ), $sources );
	}

	/** Step 3 → 4: records and categories of the kept samples with the chosen mapping. */
	public static function preview(): void {
		[ , $draft ] = self::draft();

		try {
			$out = Probe::sample( $draft, array_merge( $draft['profile'], array( 'sources' => self::mapped( $draft ) ) ) );
		} catch ( \RuntimeException | \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), $e->getCode() ? $e->getCode() : 400 );
		}

		wp_send_json_success( array( 'sources' => $out ) );
	}

	/** Step 3: the main source's sku changed, so every other source looks for its join key again. */
	public static function join(): void {
		[ , $draft ] = self::draft();

		$key     = (int) ( $_POST['key'] ?? -1 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$sources = self::sources( $draft );
		$main    = Profile::main( $sources );
		$path    = $draft['probe']['sources'][ $main ]['fields'][ $key ]['path'] ?? null;

		if ( 'done' !== $draft['probe']['status'] || ! is_string( $path ) ) {
			Admin::fail( __( 'Odaberi šifru u glavnom izvoru.', 'connect-by-code' ), 400 );
		}

		foreach ( $sources as &$source ) {
			if ( $source['id'] === $main ) {
				$source['fields']['sku'] = $path;
			}
		}
		unset( $source );

		wp_send_json_success( array( 'joins' => Probe::join( $draft, $sources, true ) ) );
	}

	/** Step 5: profile, rules, schedule on, first import; the draft goes. */
	public static function save(): void {
		[ $token, $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$margin = sanitize_text_field( wp_unslash( $_POST['margin'] ?? '' ) );
		$cats   = json_decode( (string) wp_unslash( $_POST['categories'] ?? '[]' ), true );
		$off    = json_decode( (string) wp_unslash( $_POST['excluded'] ?? '[]' ), true );
		$run    = ! empty( $_POST['run'] );
		$mode   = sanitize_key( wp_unslash( $_POST['unmapped'] ?? 'skip' ) );
		// phpcs:enable

		if ( '' !== Profiles::can_add() || isset( Profiles::all()[ $draft['profile']['id'] ] ) ) {
			Admin::fail( __( 'Dobavljač se više ne može dodati (ograničenje plana ili je već dodan).', 'connect-by-code' ), 409 );
		}

		$data            = $draft['profile'];
		$data['sources'] = self::mapped( $draft );

		// Percent from the form as a share; Rules::share() refuses anything else.
		$share = static fn( $v ) => Rules::share( is_numeric( $v ) ? (float) $v / 100 : $v );
		$known = array_merge( array(), ...array_values( array_column( $draft['probe']['sources'], 'categories' ) ) );

		try {
			$default = $share( $margin );
			$changes = array();

			foreach ( is_array( $cats ) ? $cats : array() as $cat ) {
				$path = $known[ (string) ( $cat['key'] ?? '' ) ]['path'] ?? null;
				$term = absint( $cat['term'] ?? 0 );
				$own  = (string) ( $cat['margin'] ?? '' );

				if ( $path && ( $term || '' !== $own ) ) {
					$changes[] = array( $path, array( 'term' => $term && term_exists( $term, 'product_cat' ) ? $term : null, 'margin' => '' === $own ? null : $share( $own ) ) );
				}
			}

			$profile = Profiles::save( $data, array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		$rules = Rules::for( $profile );
		$rules->set_default( $default );

		foreach ( $changes as [ $path, $change ] ) {
			$rules->set_category( $path, $change );
		}

		$rules->set_unmapped( $mode );
		$rules->set_excluded( array_values( array_filter( array_map( static fn( $key ) => $known[ (string) $key ]['path'] ?? null, is_array( $off ) ? $off : array() ) ) ) );
		$rules->save();
		Scheduler::save_settings( $profile, array( 'enabled' => true ) );
		Log::info( $profile->id, 'created', __( 'Dobavljač je dodan kroz čarobnjak.', 'connect-by-code' ) );
		Probe::forget( $token, $draft );

		if ( $run ) {
			Cycle::run_now( $profile->id, 'content', 'offer' );
		}

		wp_send_json_success( array( 'redirect' => Admin::url( Admin::PAGE, array( 'cbc_done' => 'added', 'cbc_count' => 1 ) ) ) );
	}

	/** @return array{0: string, 1: array} Token and the current user's draft; ends the request without one. */
	private static function draft(): array {
		Admin::ajax_guard();

		$token = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$draft = Probe::load( $token );

		if ( null === $draft ) {
			Admin::fail( __( 'Čarobnjak je istekao. Počni ponovo.', 'connect-by-code' ), 410 );
		}

		return array( $token, $draft );
	}

	/**
	 * @return array[] The draft's sources with the fields step 3 starts from: the template's, or the
	 * suggestion; a sample of the supplier page starts from the supplier's saved sources.
	 */
	private static function sources( array $draft ): array {
		if ( isset( $draft['supplier'] ) ) {
			return (array) ( Profiles::all()[ $draft['supplier'] ]['sources'] ?? $draft['profile']['sources'] );
		}

		return array_map( static fn( $s ) => $draft['custom'] ? array_merge( $s, array( 'fields' => $draft['probe']['sources'][ $s['id'] ]['suggestion'] ?? array() ) ) : $s, $draft['profile']['sources'] );
	}

	/** @return array[] The draft's sources with the posted mapping (Field_Map); ends the request when it is not usable. */
	private static function mapped( array $draft ): array {
		$posted = json_decode( (string) wp_unslash( $_POST['mapping'] ?? '{}' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		try {
			return Field_Map::apply( self::sources( $draft ), array_map( static fn( $s ) => $s['fields'] ?? array(), $draft['probe']['sources'] ), is_array( $posted ) ? $posted : array() );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/** @return array<int, array{0: int, 1: string, 2: int}> Shop categories: id, name, depth; children under parents. */
	public static function shop_categories( int $parent = 0, int $depth = 0 ): array {
		$out = array();

		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $parent ) );

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$out[] = array( $term->term_id, $term->name, $depth );
			array_push( $out, ...self::shop_categories( $term->term_id, $depth + 1 ) );
		}

		return $out;
	}
}
