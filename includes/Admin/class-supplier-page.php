<?php
/**
 * Screen Dobavljač: tabs for one supplier. Summary (numbers, cycles, warnings, recent log, run
 * now), connection (variables, secrets never printed; per source format, record path, decimal
 * separator and how often it may be fetched), field mapping (the wizard's component on a sample
 * fetched by the wizard's probe), schedule, categories and margins (articles when the plan allows
 * them), margins per brand (a tab of its own when the plan allows them), offer rule, and on Postavke
 * the product rules (global or its own), their effect on existing products, pause and delete. Every
 * form posts to cbc_supplier_save, which passes Admin::guard() and changes only what its section owns.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Links;
use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Staging;
use ConnectByCode\Import\Stock;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Lock;
use ConnectByCode\Schedule\Restock;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Sweep;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Invalid_Field;
use ConnectByCode\Support\Log;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Supplier_Page {

	public const TABS = array( 'summary', 'connection', 'mapping', 'schedule', 'categories', 'brands', 'offer', 'settings' );

	/** Error shown once after a refused save, per user. */
	private const ERROR = 'cbc_supplier_error_';

	/** The last preview of the product rules' effect (Sweep::preview), per supplier. */
	public const PREVIEW = 'cbc_preview_';

	/** Sections that save on another tab than their own name: the forms of Postavke. */
	private const ON_SETTINGS = array( 'products', 'preview', 'apply', 'adopt' );

	/** Token of the user's sample of a supplier (a Probe draft), per user and supplier. */
	private const SAMPLE = 'cbc_sample_';

	public static function register(): void {
		add_action( 'admin_post_cbc_supplier_save', array( self::class, 'save' ) );
		add_action( 'admin_post_cbc_migration_release', array( self::class, 'release' ) );
		add_action( 'wp_ajax_cbc_supplier_sample', array( self::class, 'sample' ) );
		add_action( 'wp_ajax_cbc_supplier_categories', array( self::class, 'categories' ) );
	}

	/** The shop confirmed the listed differences. The schedule stays as it is. */
	public static function release(): void {
		Admin::guard( Admin::ADMIN );

		$id = sanitize_key( wp_unslash( $_POST['cbc_supplier'] ?? '' ) );

		if ( Profiles::get( $id ) ) {
			\ConnectByCode\Migration\Gate::clear( $id );
		}

		Admin::done( self::url( $id, 'summary', array( 'cbc_done' => 'released' ) ) );
	}

	public static function url( string $id, string $tab = 'summary', array $args = array() ): string {
		return Admin::url( Admin::SUPPLIER_PAGE, array( 'supplier' => $id, 'tab' => $tab ) + $args );
	}

	/** @return array<string, string> Tab => label; the template draws each tab's icon from its name. */
	public static function tabs(): array {
		$tabs = array_combine(
			self::TABS,
			array(
				__( 'Pregled', 'connect-by-code' ),
				__( 'Povezivanje', 'connect-by-code' ),
				__( 'Mapiranje', 'connect-by-code' ),
				__( 'Raspored', 'connect-by-code' ),
				__( 'Kategorije i marže', 'connect-by-code' ),
				__( 'Marže po brendu', 'connect-by-code' ),
				__( 'Ponuda', 'connect-by-code' ),
				__( 'Postavke', 'connect-by-code' ),
			)
		);

		// Margins per brand only when the licence includes them.
		return Offers::licensed( License::allows_brand_margin() ) ? $tabs : array_diff_key( $tabs, array( 'brands' => 1 ) );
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

		$cbc_supplier_tab = isset( self::tabs()[ $cbc_supplier_tab ] ) ? $cbc_supplier_tab : 'summary';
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
	 * @return array[] Variables of the connection form: name, label, hint, secret, value (never a secret's), set.
	 */
	public static function variables( Profile $profile ): array {
		$out    = array();
		$values = Profiles::values( $profile->id );

		foreach ( $profile->vars as $name => $def ) {
			$value = (string) ( $values[ $name ] ?? '' );
			$out[] = array(
				'name'    => (string) $name,
				'label'   => (string) ( $def['label'] ?? $name ),
				'hint'    => (string) ( $def['hint'] ?? '' ),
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

		return array( Wizard::views( $draft ?? array( 'probe' => array( 'status' => '' ) ), $sources ), $draft ? $token : '', $draft );
	}

	/** @return array{0: string, 1: ?array} The user's sample of the supplier (a Probe draft) and its token, or '' and null. */
	public static function sample_draft( string $id ): array {
		$token = (string) get_transient( self::SAMPLE . get_current_user_id() . '_' . $id );
		$draft = Probe::load( $token );

		$kept = self::SAMPLE . 'kept_' . get_current_user_id() . '_' . $id;
		$last = (string) get_transient( $kept );

		// "Osvježi uzorak" keeps the last valid sample until the new one is done: a failed one gives it back, a done one lets it go.
		if ( '' !== $last && $last !== $token && ( ! $draft || 'failed' === $draft['probe']['status'] || 'done' === $draft['probe']['status'] ) ) {
			$back = Probe::load( $last );
			delete_transient( $kept );

			if ( $draft && 'done' === $draft['probe']['status'] ) {
				$back && Probe::forget( $last, $back );
			} elseif ( $back ) {
				$draft && Probe::forget( $token, $draft );
				$token = $last;
				$draft = $back;
			}
		}

		if ( ! $draft || $id !== ( $draft['supplier'] ?? '' ) ) {
			return array( '', null );
		}

		// A sample in use stays as long as its draft (Probe::store()): sources tested but not saved yet are not lost while the user works.
		set_transient( self::SAMPLE . get_current_user_id() . '_' . $id, $token, DAY_IN_SECONDS );

		if ( 'done' === $draft['probe']['status'] ) {
			Probe::store( $token, $draft );
		}

		return array( $token, $draft );
	}

	/**
	 * A new sample of the supplier in place of the user's last one, its probe queued. Sources the
	 * last one tested and the user has not saved yet (pending) are in the new one too, tested again
	 * with the others: a new sample never loses them.
	 *
	 * @param array $extra More for the draft (the source form: built, pending).
	 * @return string Its token.
	 */
	public static function new_sample( string $id, array $data, array $values, array $extra = array() ): string {
		[ $old, $draft ] = self::sample_draft( $id );
		$keep            = ! $extra && $draft && 'done' === $draft['probe']['status'];
		$kept            = self::SAMPLE . 'kept_' . get_current_user_id() . '_' . $id;

		if ( $draft ) {
			if ( ! $extra && ! empty( $draft['pending'] ) ) {
				$draft  = Source_Edit::rebase( $draft, $id );
				$data   = $draft['profile'];
				$values = array_map( array( Crypto::class, 'decrypt' ), $draft['values'] );
				$extra  = array(
					'pending' => array_values( (array) $draft['pending'] ),
					'built'   => array_values( (array) ( $draft['built'] ?? array() ) ),
				);
			}

			if ( $keep ) {
				set_transient( $kept, $old, DAY_IN_SECONDS );
			} else {
				Probe::forget( $old, $draft );
			}
		}

		// A sample with sources the user is adding is never swapped for an older one.
		if ( ! $keep && get_transient( $kept ) ) {
			$back = Probe::load( (string) get_transient( $kept ) );
			$back && Probe::forget( (string) get_transient( $kept ), $back );
			delete_transient( $kept );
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

		$out = array_merge( array( 0 ), Scheduler::INTERVALS, array( (int) ( $source['min_interval'] ?? 0 ) ) );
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

	/**
	 * AJAX (tab Kategorije i marže): saves "Postavke kategorija" (Field_Map::settle(), the sample's
	 * keys when it is done, else the saved ones). Only the category levels and the posted links and
	 * trees change; rules, margins, exclusions and shop categories stay stored by their keys. The
	 * kept downloads are read again locally (Cycle::refresh()), with no fetch.
	 */
	public static function categories(): void {
		Admin::ajax_guard();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) );
		$posted = json_decode( (string) wp_unslash( $_POST['categories'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, checked in Field_Map::settle().
		// phpcs:enable

		if ( ! self::profile( $id ) ) {
			Admin::fail( __( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), 400 );
		}

		if ( Lock::until( $id ) ) {
			Admin::fail( __( 'Uvoz ovog dobavljača je u tijeku. Postavke promijeni kad završi.', 'connect-by-code' ), 409 );
		}

		[ , $draft ] = self::sample_draft( $id );
		$data        = Profiles::all()[ $id ];
		$old         = $data['sources'];

		try {
			$found           = $draft && 'done' === $draft['probe']['status'] ? Probe::scans( $draft ) : array();
			$data['sources'] = Field_Map::settle( $data['sources'], array_map( static fn( $s ) => $s['fields'] ?? array(), $found ), is_array( $posted ) ? $posted : array() );

			if ( $data['sources'] !== $old ) {
				Profiles::save( $data );
			}
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		// Nothing changed: the modal only closes.
		if ( $data['sources'] === $old ) {
			wp_send_json_success( array( 'redirect' => '' ) );
		}

		Cycle::refresh( $id );
		self::rewrite( $id );
		Log::info( $id, 'settings', __( 'Postavke kategorija su promijenjene u sučelju.', 'connect-by-code' ) );

		wp_send_json_success( array( 'redirect' => self::url( $id, 'categories', array( 'cbc_saved' => 'categories_setup' ) ) ) );
	}

	/**
	 * A stored certificate as the tab shows it: whether it can be read and is valid now (expired, or
	 * ending within 30 days: soon), and when it ends.
	 *
	 * @return array{0: string, 1: int} State (ok, soon, expired, unreadable), end (0 when unreadable).
	 */
	public static function certificate( Profile $profile, string $name ): array {
		$values = Profiles::values( $profile->id );
		$pin    = '';

		foreach ( $profile->sources as $source ) {
			if ( '{' . $name . '}' === ( $source['cert']['file'] ?? '' ) ) {
				$pin = (string) ( $values[ trim( (string) $source['cert']['pin'], '{}' ) ] ?? '' );
			}
		}

		$end = Certs::expiry( (string) ( $values[ $name ] ?? '' ), $pin );

		if ( ! $end ) {
			return array( 'unreadable', 0 );
		}

		return array( $end < time() ? 'expired' : ( $end < time() + 30 * DAY_IN_SECONDS ? 'soon' : 'ok' ), $end );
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
		$tab     = in_array( $section, self::ON_SETTINGS, true ) ? 'settings' : $section;

		if ( ! $profile || ! in_array( $section, array_merge( array( 'connection', 'mapping', 'schedule', 'categories', 'brands', 'offer' ), self::ON_SETTINGS ), true ) || ! isset( self::tabs()[ $tab ] ) ) {
			wp_die( esc_html__( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), '', array( 'response' => 400 ) );
		}

		try {
			$saved = ( array( self::class, "save_{$section}" ) )( $profile, $post );

			if ( 'preview' !== $section ) {
				Log::info( $id, 'settings', __( 'Postavke dobavljača su promijenjene u sučelju.', 'connect-by-code' ), array( 'section' => $section ) );
			}
		} catch ( \InvalidArgumentException $e ) {
			Admin::refuse( $e, self::ERROR . get_current_user_id(), self::url( $id, $tab ) );
		}

		Admin::done( self::url( $id, $tab, array( 'cbc_saved' => is_string( $saved ) ? $saved : 'saved' ) ) );
	}

	/**
	 * Product rules: the global ones, or the supplier's own (first time on: a copy of the global ones;
	 * back to global: the copy stays). Nothing changes on products until the next cycle or Primijeni.
	 */
	private static function save_products( Profile $profile, array $post ): string {
		$custom = 'custom' === ( $post['rules'] ?? '' );

		// The fields come only when they were open: otherwise the copy stays as it is.
		Settings::save_custom( $profile->id, $custom, $custom && isset( $post['status'] ) ? $post : null );
		delete_transient( self::PREVIEW . $profile->id );

		return 'rules';
	}

	/**
	 * What the product rules would change on this supplier's products now; nothing is written.
	 */
	private static function save_preview( Profile $profile ): string {
		set_transient(
			self::PREVIEW . $profile->id,
			Sweep::preview( $profile->id ) + array(
				'rules' => Settings::for( $profile->id ),
				'at'    => time(),
			),
			HOUR_IN_SECONDS
		);

		return 'preview';
	}

	/**
	 * Applies the previewed rules in the background (Sweep), under the supplier's lock.
	 *
	 * @throws \InvalidArgumentException Without a current preview of the same rules.
	 */
	private static function save_apply( Profile $profile ): string {
		$preview = get_transient( self::PREVIEW . $profile->id );

		if ( ! is_array( $preview ) || ( $preview['rules'] ?? null ) !== Settings::for( $profile->id ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Pregled učinka više ne odgovara pravilima. Ponovno pregledaj učinak pa primijeni.', 'connect-by-code' ) );
		}

		delete_transient( self::PREVIEW . $profile->id );
		Sweep::start( $profile->id );

		return 'apply';
	}

	/**
	 * Confirms linking the shop's own products with the same SKU by the current rule; they are
	 * linked in the next cycle.
	 *
	 * @throws \InvalidArgumentException When the rule leaves them alone.
	 */
	private static function save_adopt( Profile $profile ): string {
		$adopt = Settings::for( $profile->id )['adopt'];

		if ( 'none' === $adopt ) {
			throw new \InvalidArgumentException( esc_html__( 'Pravilo „Ne mijenjaj” ne povezuje postojeće proizvode trgovine.', 'connect-by-code' ) );
		}

		Settings::adopt( $profile->id, $adopt );

		return 'adopt';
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
			$keys = array_flip( array( 'fields', 'msrp_vat_included', 'url_base', 'format', 'record', 'decimal' ) );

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

			try {
				$found = $draft && '' !== $sample && $token === $sample && 'done' === $draft['probe']['status'] ? Probe::scans( $draft ) : null;
			} catch ( \RuntimeException $e ) {
				throw new \InvalidArgumentException( $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
			}

			// The keys are counted in the sample the form came from; without it they are only the saved ones.
			if ( '' !== $sample && null === $found ) {
				throw new \InvalidArgumentException( esc_html__( 'Uzorak više nije dostupan. Osvježi uzorak i ponovno odaberi ključeve.', 'connect-by-code' ) );
			}

			$data['sources']       = Field_Map::apply( $data['sources'], array_map( static fn( $s ) => $s['fields'] ?? array(), (array) $found ), is_array( $posted ) ? $posted : array(), array_map( static fn( $s ) => $s['values'] ?? array(), (array) $found ) );
		}

		if ( $data === $old ) {
			return 'saved';
		}

		Profiles::save( $data );
		Cycle::refresh( $profile->id );

		if ( $data['sources'] === $old['sources'] ) {
			return 'saved';
		}

		// Only the stock's mode or rules on the same key: read again from the kept values, no fetch.
		if ( self::restock( $old['sources'], $data['sources'] ) ) {
			Restock::start( $profile->id );
			Log::info( $profile->id, 'stock_rules', __( 'Pravila zalihe su promijenjena: zaliha se ponovno izračunava iz spremljenih vrijednosti dobavljača, bez dohvata.', 'connect-by-code' ) );

			return 'saved';
		}

		if ( self::stock_of( $old['sources'] ) !== self::stock_of( $data['sources'] ) ) {
			Log::info( $profile->id, 'stock_rules', __( 'Zaliha je promijenjena zajedno s ključem ili drugim mapiranjem: primjenjuje se nakon sljedećeg ispravnog dohvata.', 'connect-by-code' ) );
		}

		self::rewrite( $profile->id );

		return 'rewrite';
	}

	/**
	 * Whether two mappings differ only in the stock's mode or rules, on the same key (Stock).
	 */
	private static function restock( array $old, array $new ): bool {
		$strip = static fn( array $sources ) => array_map( static fn( $s ) => array_merge( $s, array( 'fields' => array_diff_key( (array) $s['fields'], array( 'stock' => 1, 'in_stock' => 1 ) ) ) ), $sources );
		$was   = Stock::spec( self::stock_of( $old ) );
		$now   = Stock::spec( self::stock_of( $new ) );

		return $strip( $old ) === $strip( $new ) && null !== $was && null !== $now && $was['path'] === $now['path'];
	}

	/** @return mixed The stock spec of a mapping (one source has it), or null. */
	private static function stock_of( array $sources ) {
		foreach ( $sources as $source ) {
			if ( isset( $source['fields']['stock'] ) || isset( $source['fields']['in_stock'] ) ) {
				return isset( $source['fields']['in_stock'] ) ? array( $source['fields']['stock'] ?? null, $source['fields']['in_stock'] ) : $source['fields']['stock'];
			}
		}

		return null;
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
				throw new Invalid_Field( esc_html( sprintf( __( 'Izvor %s: dobavljač ne dopušta tako čest dohvat.', 'connect-by-code' ), $source['id'] ) ), 'sources[' . $source['id'] . '][min_interval]' );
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
		$posted = (array) ( $post['values'] ?? array() );

		// A group of sources turned on or off (the unit's dialog, Connection::switch()): its sources and variables with it.
		if ( isset( $post['groups'] ) && is_array( $post['groups'] ) ) {
			$on      = array_map( static fn( $v ) => '1' === (string) $v, array_combine( array_map( 'sanitize_key', array_keys( $post['groups'] ) ), $post['groups'] ) );
			$data    = Connection::switch( $profile->id, $data, $on );
			$profile = Profile::from_array( $data, $stored );
		}

		// A template's address an older profile builds otherwise, changed in the dialog: the source takes the template's variable.
		$moved = Connection::readdress( $profile, $data, $posted );

		if ( $moved !== $data ) {
			$data    = $moved;
			$profile = Profile::from_array( $data, $stored );
		}

		foreach ( $profile->vars as $name => $def ) {
			if ( 'certificate' === $def['type'] ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in guard(); a file's bytes, checked by Certs.
				$tmp          = array_filter( (array) ( $_FILES['cbc_cert']['tmp_name'][ $name ] ?? array() ), static fn( $t ) => '' !== $t && is_uploaded_file( $t ) );
				$raw[ $name ] = array_map( static fn( $t ) => (string) file_get_contents( $t ), $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				continue;
			}

			// Only the fields the form has: a unit's dialog sends its own access data, the others stay as they are.
			if ( ! array_key_exists( $name, $posted ) ) {
				continue;
			}

			$value   = trim( (string) $posted[ $name ] );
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
				throw new Invalid_Field( esc_html( sprintf( __( '%1$s mora počinjati s %2$s.', 'connect-by-code' ), $def['label'], implode( ' ili ', array_map( static fn( $x ) => $x . '://', $schemes ) ) ) ), 'values[' . $name . ']' );
			}
		}

		foreach ( $profile->sources as $source ) {
			$pin = trim( (string) ( $source['cert']['pin'] ?? '' ), '{}' );

			if ( '' !== $pin && isset( $values[ $pin ] ) && empty( $raw[ trim( (string) $source['cert']['file'], '{}' ) ] ) ) {
				throw new Invalid_Field( esc_html__( 'Uz novi PIN ponovno učitaj i certifikat.', 'connect-by-code' ), 'cbc_cert[' . trim( (string) $source['cert']['file'], '{}' ) . '][]' );
			}
		}

		$values = Certs::accept( $data, $values, $raw, $stored );

		// A group turned on needs its access data: refused before anything is saved, the field marked.
		foreach ( isset( $on ) ? Profile::from_array( $data, array_merge( $stored, $values ) )->missing_vars() : array() as $name ) {
			if ( ! empty( $on[ $profile->vars[ $name ]['group'] ] ) ) {
				/* translators: %s: field label */
				throw new Invalid_Field( esc_html( sprintf( __( 'Upiši: %s.', 'connect-by-code' ), $profile->vars[ $name ]['label'] ) ), 'values[' . $name . ']' );
			}
		}

		Profiles::save( $data, $values );
		Cycle::refresh( $profile->id );

		// Sources read otherwise, or come and gone with a group: the next cycle writes the products' content again.
		$changed = $read !== array_map( static fn( $s ) => array( $s['format'] ?? '', $s['record'] ?? '', $s['decimal'] ?? 'auto' ), $data['sources'] );

		if ( $changed ) {
			self::rewrite( $profile->id );
		}

		foreach ( array_intersect_key( $stored, $values ) as $name => $old ) {
			if ( Certs::is_name( $old ) && $old !== $values[ $name ] ) {
				Certs::delete( $old );
			}
		}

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
		Cycle::refresh( $profile->id );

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

			if ( ! in_array( $every, Scheduler::INTERVALS, true ) || $every < Scheduler::minimum( $profile, $kind ) ) {
				/* translators: %d: minutes */
				throw new Invalid_Field( esc_html( sprintf( __( 'Dobavljač dopušta dohvat najviše svakih %d min.', 'connect-by-code' ), ceil( Scheduler::minimum( $profile, $kind ) / 60 ) ) ), $kind );
			}

			$changes[ "{$kind}_interval" ] = $every;
		}

		Scheduler::save_settings( $profile, $changes );
	}

	/** Default margin, unmapped rule, every category row (set or cleared), unticked categories and articles. */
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

		if ( $rules->article_level ) {
			self::margins( $rules, $post );
		}

		$rules->save();
	}

	/** Margins per brand (the tab is there only when the licence includes them). */
	/**
	 * The brands' tree as sent (supplier.js): each row's margin, a brand's or a brand's in a
	 * category; an empty one clears it. Rows the tree does not have stay as they are.
	 */
	private static function save_brands( Profile $profile, array $post ): void {
		$rules = Rules::for( $profile );
		$tree  = Categories::brands( $profile->id, $rules );
		$rows  = json_decode( (string) ( $post['brands'] ?? '[]' ), true );
		$set   = array();

		// Every margin checked first, so a wrong one changes nothing.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$node   = $tree[ (string) ( $row['key'] ?? '' ) ] ?? null;
			$margin = trim( (string) ( $row['margin'] ?? '' ) );

			if ( $node ) {
				$set[] = array( $node['path'], '' === $margin ? null : Rules::share( is_numeric( $margin ) ? (float) $margin / 100 : $margin ) );
			}
		}

		foreach ( $set as [ $path, $margin ] ) {
			$rules->set_brand( $path[0], $margin, array_slice( $path, 1 ) );
		}

		$rules->save();
	}

	/** The posted table of articles in place of the saved one: a row with a sku and a margin. */
	private static function margins( Rules $rules, array $post ): void {
		if ( ! isset( $post['skus']['name'] ) ) {
			return;
		}

		$rules->data['skus'] = array();

		foreach ( (array) $post['skus']['name'] as $i => $name ) {
			$name   = sanitize_text_field( (string) $name );
			$margin = trim( (string) ( $post['skus']['margin'][ $i ] ?? '' ) );

			if ( '' !== $name && '' !== $margin ) {
				$rules->set_sku( $name, Rules::share( is_numeric( $margin ) ? (float) $margin / 100 : $margin ) );
			}
		}
	}

	/** Which offer goes on a product shared with other suppliers; priority needs the plan. Or the pricing (its own form). */
	private static function save_offer( Profile $profile, array $post ): void {
		if ( isset( $post['round_step'] ) ) {
			self::save_pricing( $profile, $post );

			return;
		}

		$rules = Rules::for( $profile );
		$rule  = sanitize_key( $post['winner_rule'] ?? 'price' );

		$open                       = in_array( $rule, array( 'dearest', 'most_stock' ), true ) || Offers::licensed( License::allows_offers() );
		$rules->data['winner_rule'] = in_array( $rule, Rules::WINNER_RULES, true ) && ( 'price' === $rule || $open ) ? $rule : 'price';
		$rules->data['priority']    = Offers::licensed( License::allows_offers() ) ? max( -100, min( 100, (int) ( $post['priority'] ?? 0 ) ) ) : $rules->data['priority'];
		$rules->save();
	}

	/**
	 * The supplier's pricing (Pricing): its currency (the profile's; '' is the shop's), the rates of
	 * its currencies and the pricing rules, all checked before anything is saved. The products get
	 * the new prices in the next offer run (Repricer: the rules' hash changed).
	 *
	 * @throws \InvalidArgumentException When a value is not valid (Invalid_Field: its field).
	 */
	private static function save_pricing( Profile $profile, array $post ): void {
		$currency = strtoupper( trim( (string) ( $post['currency'] ?? '' ) ) );

		if ( '' !== $currency && ! preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new Invalid_Field( esc_html__( 'Valuta mora biti troslovna oznaka (npr. EUR, USD).', 'connect-by-code' ), 'currency' );
		}

		$rules           = Rules::for( $profile );
		$pricing         = Pricing::clean( $post );
		$number          = static fn( $v ) => str_replace( array( ' ', ',' ), array( '', '.' ), trim( is_scalar( $v ) ? (string) $v : '' ) );
		$rules->data['pricing'] = $pricing;

		foreach ( (array) ( $post['rates'] ?? array() ) as $code => $rate ) {
			$code = strtoupper( (string) $code );
			$rate = $number( $rate );

			if ( '' !== $rate && ! is_numeric( $rate ) ) {
				throw new Invalid_Field( esc_html__( 'Tečaj mora biti broj veći od 0.', 'connect-by-code' ), 'rates[' . $code . ']' );
			}

			$rules->set_rate( $code, '' === $rate ? null : (float) $rate, 'rates[' . $code . ']' );
		}

		if ( $currency !== $profile->currency ) {
			$data             = Profiles::all()[ $profile->id ];
			$data['currency'] = $currency;
			Profiles::save( $data );
		}

		$rules->save();
	}

	private static function profile( string $id ): ?Profile {
		try {
			return '' !== $id ? Profiles::get( $id ) : null;
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}
}
