<?php
/**
 * Screen Dobavljač: tabs for one supplier. Overview (numbers, cycles, warnings, recent log, run
 * now), connection (variables; secrets are never printed), schedule, categories and margins
 * (brands and articles when the plan allows them), offer rule, and pause or delete. Every form
 * posts to cbc_supplier_save, which passes Admin::guard() and changes only what its section owns.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Categories;
use ConnectByCode\Import\Rules;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Supplier_Page {

	public const TABS = array( 'overview', 'connection', 'schedule', 'categories', 'offer', 'settings' );

	/** Intervals offered for a schedule, in seconds; those below a source's min_interval are refused. */
	public const INTERVALS = array( 600, 900, 1800, 3600, 7200, 21600, 43200, 86400, 604800 );

	/** Error shown once after a refused save, per user. */
	private const ERROR = 'cbc_supplier_error_';

	public static function register(): void {
		add_action( 'admin_post_cbc_supplier_save', array( self::class, 'save' ) );
	}

	public static function url( string $id, string $tab = 'overview', array $args = array() ): string {
		return Admin::url( Admin::SUPPLIER_PAGE, array( 'supplier' => $id, 'tab' => $tab ) + $args );
	}

	/** @return array<string, array{0: string, 1: string}> Tab => dashicon, label. */
	public static function tabs(): array {
		return array_combine(
			self::TABS,
			array(
				array( 'dashicons-dashboard', __( 'Pregled', 'connect-by-code' ) ),
				array( 'dashicons-admin-links', __( 'Povezivanje', 'connect-by-code' ) ),
				array( 'dashicons-clock', __( 'Raspored', 'connect-by-code' ) ),
				array( 'dashicons-category', __( 'Kategorije i marže', 'connect-by-code' ) ),
				array( 'dashicons-randomize', __( 'Ponuda', 'connect-by-code' ) ),
				array( 'dashicons-admin-generic', __( 'Postavke', 'connect-by-code' ) ),
			)
		);
	}

	public static function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Nemaš ovlasti za ovu stranicu.', 'connect-by-code' ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$cbc_supplier_id  = sanitize_key( wp_unslash( $_GET['supplier'] ?? '' ) );
		$cbc_supplier_tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'overview' ) );
		$cbc_saved        = isset( $_GET['cbc_saved'] );
		// phpcs:enable

		$cbc_supplier_tab = in_array( $cbc_supplier_tab, self::TABS, true ) ? $cbc_supplier_tab : 'overview';
		$cbc_rows         = array_values( array_filter( Supplier_List::rows(), static fn( $r ) => $r['id'] === $cbc_supplier_id ) );

		if ( ! $cbc_rows ) {
			wp_die( esc_html__( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), '', array( 'back_link' => true ) );
		}

		$cbc_profile = self::profile( $cbc_supplier_id );
		$cbc_rules   = $cbc_profile ? Rules::for( $cbc_profile ) : null;
		$cbc_error   = (string) get_transient( self::ERROR . get_current_user_id() );

		delete_transient( self::ERROR . get_current_user_id() );

		include CBC_PATH . 'templates/page-supplier.php';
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
				'name'   => (string) $name,
				'label'  => (string) ( $def['label'] ?? $name ),
				'secret' => ! empty( $def['secret'] ),
				'value'  => empty( $def['secret'] ) ? $value : '',
				'set'    => '' !== $value,
			);
		}

		return $out;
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

		if ( ! $profile || ! in_array( $section, array( 'connection', 'schedule', 'categories', 'offer' ), true ) ) {
			wp_die( esc_html__( 'Dobavljač ne postoji ili je obrisan.', 'connect-by-code' ), '', array( 'response' => 400 ) );
		}

		try {
			( array( self::class, $section ) )( $profile, $post );
			Log::info( $id, 'settings', __( 'Postavke dobavljača su promijenjene u sučelju.', 'connect-by-code' ), array( 'section' => $section ) );
		} catch ( \InvalidArgumentException $e ) {
			set_transient( self::ERROR . get_current_user_id(), $e->getMessage(), MINUTE_IN_SECONDS );
			self::back( $id, $section, false );
		}

		self::back( $id, $section, true );
	}

	/** Variables: an empty field keeps the stored value, so a secret never has to be shown. */
	private static function connection( Profile $profile, array $post ): void {
		$values = array();

		foreach ( array_keys( $profile->vars ) as $name ) {
			$value = trim( (string) ( $post['values'][ $name ] ?? '' ) );

			if ( '' !== $value ) {
				$values[ $name ] = 'url' === $name ? esc_url_raw( $value, array( 'http', 'https' ) ) : sanitize_text_field( $value );
			}
		}

		if ( isset( $values['url'] ) && '' === $values['url'] ) {
			throw new \InvalidArgumentException( esc_html__( 'Adresa feeda mora počinjati s http:// ili https://.', 'connect-by-code' ) );
		}

		Profiles::save( Profiles::all()[ $profile->id ], $values );
	}

	private static function schedule( Profile $profile, array $post ): void {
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

	/** Default margin, unmapped rule, every category row (set or cleared), brands and articles. */
	private static function categories( Profile $profile, array $post ): void {
		$rules = Rules::for( $profile );
		$share = static fn( $v ) => '' === trim( (string) $v ) ? null : Rules::share( is_numeric( $v ) ? (float) $v / 100 : $v );
		$tree  = Categories::tree( $profile->id ) + $rules->data['categories'];
		$cats  = json_decode( (string) ( $post['categories'] ?? '[]' ), true );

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
	private static function offer( Profile $profile, array $post ): void {
		$rules = Rules::for( $profile );
		$rule  = sanitize_key( $post['winner_rule'] ?? 'price' );

		$rules->data['winner_rule'] = in_array( $rule, Rules::WINNER_RULES, true ) && ( 'price' === $rule || License::allows_offers() ) ? $rule : 'price';
		$rules->data['priority']    = License::allows_offers() ? max( -100, min( 100, (int) ( $post['priority'] ?? 0 ) ) ) : $rules->data['priority'];
		$rules->save();
	}

	private static function profile( string $id ): ?Profile {
		try {
			return '' !== $id ? Profiles::get( $id ) : null;
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	private static function back( string $id, string $tab, bool $saved ): void {
		wp_safe_redirect( self::url( $id, $tab, $saved ? array( 'cbc_saved' => 1 ) : array() ) );
		exit;
	}
}
