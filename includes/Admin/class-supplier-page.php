<?php
/**
 * Screen Dobavljač: tabs for one supplier. Summary (numbers, cycles, warnings, recent log, run
 * now), connection (variables, secrets never printed; per source format, record path, decimal
 * separator and how often it may be fetched), field mapping (the wizard's component on a sample
 * fetched by the wizard's probe), schedule, categories and margins
 * (brands and articles when the plan allows them), offer rule, and pause or delete. Every form
 * posts to cbc_supplier_save, which passes Admin::guard() and changes only what its section owns.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Links;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Source\Ftp;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Supplier_Page {

	public const TABS = array( 'summary', 'connection', 'mapping', 'schedule', 'categories', 'offer', 'settings' );

	/** Intervals offered for a schedule, in seconds; those below a source's min_interval are refused. */
	public const INTERVALS = array( 600, 900, 1800, 3600, 7200, 21600, 43200, 86400, 604800 );

	/** Error shown once after a refused save, per user. */
	private const ERROR = 'cbc_supplier_error_';

	/** Token of the user's sample of a supplier (a Probe draft), per user and supplier. */
	private const SAMPLE = 'cbc_sample_';

	public static function register(): void {
		add_action( 'admin_post_cbc_supplier_save', array( self::class, 'save' ) );
		add_action( 'wp_ajax_cbc_supplier_sample', array( self::class, 'sample' ) );
	}

	public static function url( string $id, string $tab = 'summary', array $args = array() ): string {
		return Admin::url( Admin::SUPPLIER_PAGE, array( 'supplier' => $id, 'tab' => $tab ) + $args );
	}

	/** @return array<string, string> Tab => label; the template draws each tab's icon from its name. */
	public static function tabs(): array {
		return array_combine(
			self::TABS,
			array(
				__( 'Pregled', 'connect-by-code' ),
				__( 'Povezivanje', 'connect-by-code' ),
				__( 'Mapiranje', 'connect-by-code' ),
				__( 'Raspored', 'connect-by-code' ),
				__( 'Kategorije i marže', 'connect-by-code' ),
				__( 'Ponuda', 'connect-by-code' ),
				__( 'Postavke', 'connect-by-code' ),
			)
		);
	}

	public static function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$cbc_supplier_id  = sanitize_key( wp_unslash( $_GET['supplier'] ?? '' ) );
		$cbc_supplier_tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'summary' ) );
		$cbc_saved        = sanitize_key( wp_unslash( $_GET['cbc_saved'] ?? '' ) );
		// phpcs:enable

		$cbc_supplier_tab = in_array( $cbc_supplier_tab, self::TABS, true ) ? $cbc_supplier_tab : 'summary';
		$cbc_rows         = array_values( array_filter( Supplier_List::rows(), static fn( $r ) => $r['id'] === $cbc_supplier_id ) );

		if ( ! $cbc_rows ) {
			wp_die( esc_html__( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), '', array( 'back_link' => true ) );
		}

		$cbc_profile = self::profile( $cbc_supplier_id );
		$cbc_rules   = $cbc_profile ? Rules::for( $cbc_profile ) : null;
		$cbc_error   = (string) get_transient( self::ERROR . get_current_user_id() );

		delete_transient( self::ERROR . get_current_user_id() );

		include CBC_PATH . 'templates/single-supplier.php';
	}

	/**
	 * @return array[] Variables of the connection form: name, label, secret, value (never a secret's), set.
	 */
	public static function variables( Profile $profile ): array {
		$out    = array();
		$values = Profiles::values( $profile->id );

		foreach ( $profile->vars as $name => $def ) {
			$value = (string) ( $values[ $name ] ?? '' );
			$out[] = array(
				'name'    => (string) $name,
				'label'   => (string) ( $def['label'] ?? $name ),
				'secret'  => ! empty( $def['secret'] ),
				'type'    => (string) ( $def['type'] ?? '' ),
				'value'   => empty( $def['secret'] ) ? $value : '',
				'set'     => '' !== $value,
				'default' => (string) ( $def['default'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * The tab Mapiranje: each source of the saved profile with the user's sample, if it is done.
	 * Without one the rows show what is saved and take no other field.
	 *
	 * @return array{0: array[], 1: string, 2: ?array} Field_Map::view() of each source, the sample's token, the sample draft.
	 */
	public static function mapping( Profile $profile ): array {
		[ $token, $draft ] = self::sample_draft( $profile->id );
		$sources           = (array) Profiles::all()[ $profile->id ]['sources'];

		return array( Wizard::views( $draft ?? array( 'probe' => array( 'status' => '' ) ), $sources, 'saved' ), $draft ? $token : '', $draft );
	}

	/** @return array{0: string, 1: ?array} The user's sample of the supplier (a Probe draft) and its token, or '' and null. */
	public static function sample_draft( string $id ): array {
		$token = (string) get_transient( self::SAMPLE . get_current_user_id() . '_' . $id );
		$draft = Probe::load( $token );

		return $draft && $id === ( $draft['supplier'] ?? '' ) ? array( $token, $draft ) : array( '', null );
	}

	/**
	 * A new sample of the supplier in place of the user's last one, its probe queued.
	 *
	 * @param array $extra More for the draft (the source form: built, pending).
	 * @return string Its token.
	 */
	public static function new_sample( string $id, array $data, array $values, array $extra = array() ): string {
		[ $old, $draft ] = self::sample_draft( $id );

		if ( $draft ) {
			Probe::forget( $old, $draft );
		}

		$token = Probe::start( $data, $values, false, $extra + array( 'supplier' => $id, 'at' => time() ) );

		set_transient( self::SAMPLE . get_current_user_id() . '_' . $id, $token, DAY_IN_SECONDS );

		return $token;
	}

	/** The template the supplier was made from (same id), or null. */
	public static function template( string $id ): ?array {
		return Wizard::templates()[ $id ] ?? null;
	}

	/**
	 * How often a source may be fetched at most: what the shop may choose. Never below the template's
	 * limit (the supplier's rule); 0 is "no limit" for a source without one.
	 *
	 * @return int[] Seconds.
	 */
	public static function limits( string $id, array $source ): array {
		$floor = 0;

		foreach ( (array) ( self::template( $id )['sources'] ?? array() ) as $tpl ) {
			$floor = $tpl['id'] === $source['id'] ? (int) ( $tpl['min_interval'] ?? 0 ) : $floor;
		}

		$out = array_merge( array( 0 ), self::INTERVALS, array( (int) ( $source['min_interval'] ?? 0 ) ) );
		$out = array_unique( array_filter( $out, static fn( $s ) => $s >= $floor ) );
		sort( $out );

		return $out;
	}

	/**
	 * AJAX: a new sample of the supplier for the tab Mapiranje, fetched by the wizard's probe (under
	 * the supplier's limit it reuses the kept download). The page follows it with cbc_wizard_poll.
	 */
	public static function sample(): void {
		Admin::ajax_guard();

		$id      = sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$profile = self::profile( $id );

		if ( ! $profile ) {
			Admin::fail( __( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), 400 );
		}

		wp_send_json_success( array( 'token' => self::new_sample( $id, Profiles::all()[ $id ], Profiles::values( $id ) ) ) );
	}

	/** Where a stored certificate stands: valid until when, or why it cannot be read. */
	public static function certificate( Profile $profile, string $name ): string {
		$values = Profiles::values( $profile->id );
		$pin    = '';

		foreach ( $profile->sources as $source ) {
			if ( '{' . $name . '}' === ( $source['cert']['file'] ?? '' ) ) {
				$pin = (string) ( $values[ trim( (string) $source['cert']['pin'], '{}' ) ] ?? '' );
			}
		}

		$end = Certs::expiry( (string) ( $values[ $name ] ?? '' ), $pin );

		return $end
			/* translators: %s: date */
			? sprintf( __( 'Spremljen šifrirano, vrijedi do %s. Odaberi datoteku samo ako ga mijenjaš.', 'connect-by-code' ), wp_date( 'j.n.Y.', $end ) )
			: __( 'Spremljeni certifikat se ne može pročitati. Učitaj ga ponovno.', 'connect-by-code' );
	}

	/** admin-post: saves one section of the supplier page and goes back to its tab. */
	public static function save(): void {
		Admin::guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$id      = sanitize_key( wp_unslash( $_POST['cbc_supplier'] ?? '' ) );
		$section = sanitize_key( wp_unslash( $_POST['cbc_section'] ?? '' ) );
		$post    = wp_unslash( $_POST );
		// phpcs:enable

		$profile = self::profile( $id );

		if ( ! $profile || ! in_array( $section, array( 'connection', 'mapping', 'schedule', 'categories', 'offer' ), true ) ) {
			wp_die( esc_html__( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), '', array( 'response' => 400 ) );
		}

		try {
			$saved = ( array( self::class, "save_{$section}" ) )( $profile, $post );
			Log::info( $id, 'settings', __( 'Postavke dobavljača su promijenjene u sučelju.', 'connect-by-code' ), array( 'section' => $section ) );
		} catch ( \InvalidArgumentException $e ) {
			set_transient( self::ERROR . get_current_user_id(), $e->getMessage(), MINUTE_IN_SECONDS );
			self::back( $id, $section, '' );
		}

		self::back( $id, $section, is_string( $saved ) ? $saved : 'saved' );
	}

	/**
	 * Field mapping from the tab Mapiranje (Field_Map), or the template's mapping back; and whether
	 * only products in stock are created. A changed mapping makes the next cycle read the whole
	 * feed again and write every product's content.
	 *
	 * @return string What the notice says: rewrite or saved.
	 */
	private static function save_mapping( Profile $profile, array $post ): string {
		$data = Profiles::all()[ $profile->id ];
		$old  = $data;
		$tpl  = self::template( $profile->id );

		if ( ! empty( $post['reset'] ) && $tpl ) {
			$keys = array_flip( array( 'fields', 'msrp_vat_included', 'format', 'record', 'decimal' ) );

			foreach ( $data['sources'] as &$source ) {
				foreach ( $tpl['sources'] as $from ) {
					if ( $from['id'] === $source['id'] ) {
						$source = array_merge( array_diff_key( $source, $keys ), array_intersect_key( $from, $keys ) );
					}
				}
			}
			unset( $source );
		} else {
			[ , $token, $draft ] = self::mapping( $profile );
			$posted              = json_decode( (string) ( $post['mapping'] ?? '' ), true );
			$sample              = (string) ( $post['sample'] ?? '' );
			$found               = $draft && '' !== $sample && $token === $sample && 'done' === $draft['probe']['status'] ? $draft['probe']['sources'] : null;

			// The keys are counted in the sample the form came from; without it they are only the saved ones.
			if ( '' !== $sample && null === $found ) {
				throw new \InvalidArgumentException( esc_html__( 'Uzorak više nije dostupan. Osvježi uzorak i ponovno odaberi ključeve.', 'connect-by-code' ) );
			}


			$data['sources']       = Field_Map::apply( $data['sources'], array_map( static fn( $s ) => $s['fields'] ?? array(), (array) $found ), is_array( $posted ) ? $posted : array() );
			$data['only_in_stock'] = ! empty( $post['only_in_stock'] );
		}

		if ( $data === $old ) {
			return 'saved';
		}

		Profiles::save( $data );

		if ( ! empty( $data['only_in_stock'] ) !== ! empty( $old['only_in_stock'] ) ) {
			Staging::reapply( $profile->id );
		}

		if ( $data['sources'] === $old['sources'] ) {
			return 'saved';
		}

		self::rewrite( $profile->id );

		return 'rewrite';
	}

	/** The next cycle fetches every source in full (no "not modified") and writes all content again. */
	public static function rewrite( string $id ): void {
		$state = Profiles::state( $id );

		foreach ( $state['sources'] as &$source ) {
			unset( $source['etag'], $source['modified'] );
		}
		unset( $source );

		Profiles::save_state( $id, $state );
		Staging::rewrite( $id );
	}

	/**
	 * Variables: an empty field keeps the stored value, so a secret never has to be shown. An address
	 * must suit its source's transport; a new certificate replaces the old file. Per source: format,
	 * record path and decimal separator (a change rewrites the content, as a new mapping does) and
	 * how often it may be fetched, never below the template's limit.
	 *
	 * @return string What the notice says: rewrite or saved.
	 */
	private static function save_connection( Profile $profile, array $post ): string {
		$data   = Profiles::all()[ $profile->id ];
		$read   = array_map( static fn( $s ) => array( $s['format'] ?? '', $s['record'] ?? '', $s['decimal'] ?? 'auto' ), $data['sources'] );

		if ( isset( $post['remove'] ) || isset( $post['main'] ) ) {
			return self::change_sources( $profile, $data, $post );
		}

		foreach ( $data['sources'] as &$source ) {
			$own = (array) ( $post['sources'][ $source['id'] ] ?? array() );

			if ( ! $own ) {
				continue;
			}

			$name = sanitize_text_field( (string) ( $own['name'] ?? '' ) );
			unset( $source['name'] );
			$source = array_slice( $source, 0, 1 ) + ( '' !== $name ? array( 'name' => $name ) : array() ) + $source;

			$every = (int) ( $own['min_interval'] ?? 0 );

			if ( ! in_array( $every, self::limits( $profile->id, $source ), true ) ) {
				/* translators: %s: source id */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'Izvor %s: dobavljač ne dopušta tako čest dohvat.', 'connect-by-code' ), $source['id'] ) ) );
			}

			$source = array_merge(
				$source,
				array(
					'format'       => sanitize_key( (string) ( $own['format'] ?? '' ) ),
					'record'       => sanitize_text_field( (string) ( $own['record'] ?? '' ) ),
					'decimal'      => sanitize_key( (string) ( $own['decimal'] ?? 'auto' ) ),
					'min_interval' => $every,
				)
			);
		}
		unset( $source );

		$stored = Profiles::values( $profile->id );
		$values = array();
		$raw    = array();

		foreach ( $profile->vars as $name => $def ) {
			if ( 'certificate' === $def['type'] ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in guard(); a file's bytes, checked by Certs.
				$tmp          = array_filter( (array) ( $_FILES['cbc_cert']['tmp_name'][ $name ] ?? array() ), static fn( $t ) => '' !== $t && is_uploaded_file( $t ) );
				$raw[ $name ] = array_map( static fn( $t ) => (string) file_get_contents( $t ), $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				continue;
			}

			$value   = trim( (string) ( $post['values'][ $name ] ?? '' ) );
			$schemes = self::schemes( $profile, $name );

			if ( '' === $value ) {
				// An empty field keeps the stored value; for a value with a default it goes back to the default.
				if ( '' !== $def['default'] ) {
					$values[ $name ] = '';
				}

				continue;
			}

			$values[ $name ] = $schemes ? esc_url_raw( $value, $schemes ) : sanitize_text_field( $value );

			if ( '' === $values[ $name ] ) {
				/* translators: 1: field label, 2: allowed address beginnings */
				throw new \InvalidArgumentException( esc_html( sprintf( __( '%1$s mora počinjati s %2$s.', 'connect-by-code' ), $def['label'], implode( ' ili ', array_map( static fn( $x ) => $x . '://', $schemes ) ) ) ) );
			}
		}

		foreach ( $profile->sources as $source ) {
			$pin = trim( (string) ( $source['cert']['pin'] ?? '' ), '{}' );

			if ( '' !== $pin && isset( $values[ $pin ] ) && empty( $raw[ trim( (string) $source['cert']['file'], '{}' ) ] ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Uz novi PIN ponovno učitaj i certifikat.', 'connect-by-code' ) );
			}
		}

		$values = Certs::accept( $data, $values, $raw, $stored );

		Profiles::save( $data, $values );

		$changed = $read !== array_map( static fn( $s ) => array( $s['format'] ?? '', $s['record'] ?? '', $s['decimal'] ?? 'auto' ), $data['sources'] );

		if ( $changed ) {
			self::rewrite( $profile->id );
		}

		foreach ( array_intersect_key( $stored, $values ) as $name => $old ) {
			if ( Certs::is_name( $old ) && $old !== $values[ $name ] ) {
				Certs::delete( $old );
			}
		}

		// New access data may point to a new server: its SFTP key is learned again.
		$hosts = array();

		foreach ( $profile->sources as $source ) {
			$url = wp_parse_url( strtr( $source['url'], array_combine( array_map( static fn( $n ) => '{' . $n . '}', array_keys( $stored ) ), $stored ) ?: array() ) );

			if ( 'sftp' === ( $url['scheme'] ?? '' ) && $values ) {
				$hosts[] = ( $url['host'] ?? '' ) . ':' . ( $url['port'] ?? 22 );
			}
		}

		Ftp::forget_keys( $hosts );

		return $changed ? 'rewrite' : 'saved';
	}

	/**
	 * Removes a source or makes another one the main source (Source_Edit::remove(), main()), never
	 * while the supplier's import runs. The main source decides the identity of the products: once
	 * the supplier has products it stays. A removed source's variables, certificates and state go;
	 * the next cycle reads every source again.
	 *
	 * @return string What the notice says: rewrite.
	 * @throws \InvalidArgumentException When the change is not allowed.
	 */
	private static function change_sources( Profile $profile, array $data, array $post ): string {
		$id = sanitize_key( (string) ( $post['remove'] ?? $post['main'] ?? '' ) );

		if ( Lock::until( $profile->id ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Uvoz ovog dobavljača je u tijeku. Izvore promijeni kad završi.', 'connect-by-code' ) );
		}

		if ( isset( $post['main'] ) && ! empty( Links::counts()[ $profile->id ] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Glavni izvor određuje koji su proizvodi ovog dobavljača, a dobavljač već ima uvezene proizvode. Da se ne promijene ni ne udvostruče, glavni izvor se ne mijenja; za drugi glavni izvor dodaj novog dobavljača.', 'connect-by-code' ) );
		}

		$stored = Profiles::values( $profile->id );
		$data   = isset( $post['main'] ) ? Source_Edit::main( $data, $id ) : Source_Edit::remove( $data, $id );

		Profiles::save( $data );

		if ( isset( $post['remove'] ) ) {
			array_map( array( Certs::class, 'delete' ), array_diff_key( $stored, $data['vars'] ) );

			$state = Profiles::state( $profile->id );

			if ( ! empty( $state['resume'][ $id ]['temporary'] ) ) {
				wp_delete_file( (string) $state['resume'][ $id ]['file'] );
			}

			unset( $state['sources'][ $id ], $state['resume'][ $id ] );
			Profiles::save_state( $profile->id, $state );
		}

		self::rewrite( $profile->id );

		return 'rewrite';
	}

	/** @return string[] Schemes a variable must use when a source's address starts with it; empty: not an address. */
	private static function schemes( Profile $profile, string $name ): array {
		foreach ( $profile->sources as $source ) {
			if ( isset( Profile::SCHEMES[ $source['transport'] ] ) && str_starts_with( (string) $source['url'], '{' . $name . '}' ) ) {
				return Profile::SCHEMES[ $source['transport'] ];
			}
		}

		return 'url' === $name ? Profile::SCHEMES['http'] : array();
	}

	private static function save_schedule( Profile $profile, array $post ): void {
		$changes = array( 'enabled' => ! empty( $post['enabled'] ) );

		foreach ( Scheduler::KINDS as $kind ) {
			$every = (int) ( $post[ $kind ] ?? 0 );

			if ( ! in_array( $every, self::INTERVALS, true ) || $every < Scheduler::minimum( $profile, $kind ) ) {
				/* translators: %d: minutes */
				throw new \InvalidArgumentException( esc_html( sprintf( __( 'Dobavljač dopušta dohvat najviše svakih %d min.', 'connect-by-code' ), ceil( Scheduler::minimum( $profile, $kind ) / 60 ) ) ) );
			}

			$changes[ "{$kind}_interval" ] = $every;
		}

		Scheduler::save_settings( $profile, $changes );
	}

	/** Default margin, unmapped rule, every category row (set or cleared), unticked categories, brands and articles. */
	private static function save_categories( Profile $profile, array $post ): void {
		$rules = Rules::for( $profile );
		$share = static fn( $v ) => '' === trim( (string) $v ) ? null : Rules::share( is_numeric( $v ) ? (float) $v / 100 : $v );
		$tree  = Categories::tree( $profile->id ) + $rules->data['categories'];
		$cats  = json_decode( (string) ( $post['categories'] ?? '[]' ), true );
		$off   = isset( $post['excluded'] ) ? json_decode( (string) $post['excluded'], true ) : null;

		$rules->set_default( $share( $post['margin'] ?? '' ) );
		$rules->set_unmapped( sanitize_key( $post['unmapped'] ?? 'skip' ) );

		foreach ( is_array( $cats ) ? $cats : array() as $cat ) {
			$node = $tree[ (string) ( $cat['key'] ?? '' ) ] ?? null;
			$term = absint( $cat['term'] ?? 0 );

			if ( $node ) {
				$path = is_array( $node['path'] ) ? $node['path'] : Rules::split( (string) $node['path'] );
				$rules->set_category( $path, array( 'term' => $term && term_exists( $term, 'product_cat' ) ? $term : null, 'margin' => $share( $cat['margin'] ?? '' ) ) );
			}
		}

		// Sent by the tree (category-tree.js); unticked categories the table no longer lists stay unticked.
		if ( is_array( $off ) ) {
			$paths = array_map( array( Rules::class, 'split' ), array_diff_key( $rules->data['excluded'], $tree ) );

			foreach ( $off as $key ) {
				if ( isset( $tree[ (string) $key ] ) ) {
					$path    = $tree[ (string) $key ]['path'];
					$paths[] = is_array( $path ) ? $path : Rules::split( (string) $path );
				}
			}

			$rules->set_excluded( array_values( $paths ) );
		}

		foreach ( array( 'brands' => 'brand', 'skus' => 'sku' ) as $field => $setter ) {
			if ( ( 'brand' === $setter ? $rules->brand_level : $rules->article_level ) && isset( $post[ $field ]['name'] ) ) {
				$rules->data[ $field ] = array();

				foreach ( (array) $post[ $field ]['name'] as $i => $name ) {
					$name   = sanitize_text_field( (string) $name );
					$margin = $share( $post[ $field ]['margin'][ $i ] ?? '' );

					if ( '' !== $name && null !== $margin ) {
						$rules->{"set_{$setter}"}( $name, $margin );
					}
				}
			}
		}

		$rules->save();
	}

	/** Which offer goes on a product shared with other suppliers; priority needs the plan. */
	private static function save_offer( Profile $profile, array $post ): void {
		$rules = Rules::for( $profile );
		$rule  = sanitize_key( $post['winner_rule'] ?? 'price' );

		$rules->data['winner_rule'] = in_array( $rule, Rules::WINNER_RULES, true ) && ( 'price' === $rule || Offers::licensed( License::allows_offers() ) ) ? $rule : 'price';
		$rules->data['priority']    = Offers::licensed( License::allows_offers() ) ? max( -100, min( 100, (int) ( $post['priority'] ?? 0 ) ) ) : $rules->data['priority'];
		$rules->save();
	}

	private static function profile( string $id ): ?Profile {
		try {
			return '' !== $id ? Profiles::get( $id ) : null;
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * @param string $saved What the notice says (saved, rewrite), or '' after a refused save.
	 */
	private static function back( string $id, string $tab, string $saved ): void {
		wp_safe_redirect( self::url( $id, $tab, '' !== $saved ? array( 'cbc_saved' => $saved ) : array() ) );
		exit;
	}
}
