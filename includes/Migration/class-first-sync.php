<?php
/**
 * The first syncs of suppliers moved from the old hub: the local catalog is new, so a product it would
 * take out of the shop (gone from the catalog, outside the choice, an offer that would go) only waits, with
 * its reason and whether the shop's rule would delete it for good. When the first finished run of the
 * supplier held none, the check ends; a few that no rule deletes for good go on by themselves; any
 * permanent delete, or more, need the administrator's word ("Potvrdi uklanjanje"). The word holds for the
 * rules it was given under: a changed rule asks again. Each SKU is then asked again as the catalog stands
 * and goes only for the same reason and outcome; anything new meanwhile waits for the next word.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Hub\Db;
use ConnectByCode\Import\Config_Changed;
use ConnectByCode\Import\Import;
use ConnectByCode\Import\Schema;
use ConnectByCode\Logs\Log;
use ConnectByCode\Settings\Settings;

defined( 'ABSPATH' ) || exit;

class First_Sync {

	public const OPTION = 'cbc_first_sync';

	public const HOOK = 'cbc_first_sync_apply';

	/** SKUs asked again per step. */
	private const BATCH = 50;

	/** Removals the first run may hold and still go on by itself: at most this share of the links (and 3). */
	private const SHARE = 0.01;

	/** Suffix of a held removal the shop's rule would carry out as a permanent delete. */
	private const PERMANENT = ':delete';

	public static function boot(): void {
		add_action( self::HOOK, array( self::class, 'apply' ) );
	}

	/**
	 * Suppliers whose first syncs are checked.
	 *
	 * @param list<string> $suppliers
	 */
	public static function start( array $suppliers ): void {
		$all = self::all();

		foreach ( $suppliers as $supplier ) {
			$all[ (string) $supplier ] = $all[ (string) $supplier ] ?? array(
				'held' => array(),
				'at'   => time(),
			);
		}

		self::save( $all );
	}

	/** The supplier whose confirmed removals apply() carries out in this process. */
	private static string $applying = '';

	/**
	 * Whether a removal of the first syncs waits; a waiting one is noted. Only apply() lets a confirmed one
	 * go, for the same reason and outcome it was confirmed with.
	 *
	 * @param string $reason    Product_Writer::MISSING or EXCLUDED, or 'offer' (an offer leaves a shared product).
	 * @param bool   $permanent The shop's rule would delete the product for good.
	 */
	public static function keeps( string $supplier, string $sku, string $reason, bool $permanent ): bool {
		$all   = self::all();
		$entry = $all[ $supplier ] ?? null;

		if ( ! is_array( $entry ) ) {
			return false;
		}

		$mark = $reason . ( $permanent ? self::PERMANENT : '' );

		if ( self::$applying === $supplier && ! empty( $entry['accepted'] ) && $mark === ( $entry['held'][ $sku ] ?? null ) ) {
			return false;
		}

		$list = empty( $entry['accepted'] ) ? 'held' : 'later';

		if ( $mark !== ( $entry[ $list ][ $sku ] ?? null ) ) {
			$all[ $supplier ][ $list ][ $sku ] = $mark;
			self::save( $all );
		}

		return true;
	}

	/**
	 * @return array{held: int, permanent: int, links: int, accepted: bool, skus: list<string>}|null
	 */
	public static function of( string $supplier ): ?array {
		$entry = self::all()[ $supplier ] ?? null;

		if ( ! is_array( $entry ) ) {
			return null;
		}

		$held = array_map( 'strval', array_keys( (array) ( $entry['held'] ?? array() ) ) );

		return array(
			'held'      => count( $held ),
			'permanent' => self::permanent( $entry ),
			'links'    => self::links( $supplier ),
			'accepted' => ! empty( $entry['accepted'] ),
			'skus'     => array_slice( $held, 0, 20 ),
		);
	}

	/**
	 * A run of the supplier finished: nothing held ends the check, a few go on, more wait for the owner.
	 * Only a run that read a whole local catalog refreshed after the move counts.
	 *
	 * @param int $started When the run started.
	 */
	public static function ended( string $supplier, int $started ): void {
		$entry = self::all()[ $supplier ] ?? null;

		if ( ! is_array( $entry ) || ! empty( $entry['accepted'] ) ) {
			return;
		}

		$refreshed = (string) Db::value( 'SELECT c.refreshed_at FROM {catalogs} c JOIN {connections} n ON n.id = c.connection_id WHERE n.supplier = ?', array( $supplier ) );
		$refreshed = '' === $refreshed ? 0 : (int) strtotime( $refreshed . ' UTC' );

		if ( $refreshed < (int) ( $entry['at'] ?? 0 ) || $started < $refreshed ) {
			return;
		}

		$held = count( (array) ( $entry['held'] ?? array() ) );

		if ( 0 === $held ) {
			self::drop( $supplier );
			return;
		}

		if ( 0 === self::permanent( $entry ) && $held <= max( 3, (int) floor( self::links( $supplier ) * self::SHARE ) ) ) {
			self::accept( $supplier );
			return;
		}

		if ( empty( $entry['told'] ) ) {
			$all                       = self::all();
			$all[ $supplier ]['told'] = 1;
			self::save( $all );

			Log::add(
				'migration.error',
				$supplier,
				sprintf(
					/* translators: %s: number of products */
					__( 'Prva sinkronizacija nakon prijenosa uklonila bi %s proizvoda (nema ih u katalogu ili odabiru). Uklanjanje čeka potvrdu administratora na stranici dobavljača.', 'connect-by-code' ),
					number_format_i18n( $held )
				)
			);
		}
	}

	/**
	 * The removals go on: each held SKU is asked again in the background.
	 */
	public static function accept( string $supplier ): void {
		$all = self::all();

		if ( ! isset( $all[ $supplier ] ) ) {
			return;
		}

		$all[ $supplier ]['accepted'] = 1;
		$all[ $supplier ]['rules']    = self::rules();
		self::save( $all );

		if ( ! empty( $all[ $supplier ]['told'] ) ) {
			Log::add( 'migration.ok', $supplier, __( 'Uklanjanje proizvoda nakon prijenosa je potvrđeno.', 'connect-by-code' ) );
		}

		self::schedule( $supplier, 0 );
	}

	/**
	 * One step of the accepted removals. Action Scheduler passes the supplier.
	 *
	 * @param mixed $supplier
	 */
	public static function apply( $supplier ): void {
		$supplier = sanitize_key( (string) $supplier );
		$entry    = self::all()[ $supplier ] ?? null;

		if ( ! is_array( $entry ) || empty( $entry['accepted'] ) ) {
			return;
		}

		if ( Sync_Hold::active() || ! Import::lock( $supplier ) ) {
			self::schedule( $supplier, 60 );
			return;
		}

		// The rules changed since the word was given (e.g. to a permanent delete): the removals wait again.
		if ( self::rules() !== ( $entry['rules'] ?? null ) ) {
			Import::unlock( $supplier );
			$all = self::all();
			unset( $all[ $supplier ]['accepted'], $all[ $supplier ]['rules'], $all[ $supplier ]['told'] );
			$all[ $supplier ]['held'] = array_merge( (array) ( $all[ $supplier ]['held'] ?? array() ), (array) ( $all[ $supplier ]['later'] ?? array() ) );
			unset( $all[ $supplier ]['later'] );
			self::save( $all );
			Log::add( 'migration.error', $supplier, __( 'Pravila uklanjanja promijenjena su nakon potvrde. Uklanjanje proizvoda nakon prijenosa ponovno čeka potvrdu administratora.', 'connect-by-code' ) );

			return;
		}

		$skus = array_slice( array_map( 'strval', array_keys( (array) ( $entry['held'] ?? array() ) ) ), 0, self::BATCH );

		try {
			self::$applying = $supplier;
			Import::recheck( $supplier, $skus );
		} catch ( Config_Changed ) {
			self::schedule( $supplier, 5 );
			return;
		} catch ( \Throwable $e ) {
			unset( $e );
			self::schedule( $supplier, 300 );
			return;
		} finally {
			self::$applying = '';
			Import::unlock( $supplier );
		}

		$all = self::all();

		// A SKU this step decided is done: a run that met it meanwhile (later) does not ask about it again.
		foreach ( $skus as $sku ) {
			unset( $all[ $supplier ]['held'][ $sku ], $all[ $supplier ]['later'][ $sku ] );
		}

		if ( array() === (array) ( $all[ $supplier ]['held'] ?? array() ) ) {
			$later = (array) ( $all[ $supplier ]['later'] ?? array() );

			// Removals found while the confirmed ones went wait for their own word (the next finished run).
			if ( array() === $later ) {
				unset( $all[ $supplier ] );
			} else {
				$all[ $supplier ] = array(
					'held' => $later,
					'at'   => (int) ( $all[ $supplier ]['at'] ?? time() ),
				);
			}
		} else {
			self::schedule( $supplier, 0 );
		}

		self::save( $all );
	}

	/** A supplier that leaves takes its check along. */
	public static function drop( string $supplier ): void {
		$all = self::all();

		if ( isset( $all[ $supplier ] ) ) {
			unset( $all[ $supplier ] );
			self::save( $all );
		}
	}

	/** @param array<string, mixed> $entry */
	private static function permanent( array $entry ): int {
		return count( array_filter( (array) ( $entry['held'] ?? array() ), static fn ( $mark ): bool => str_ends_with( (string) $mark, self::PERMANENT ) ) );
	}

	/** @return array{missing: string, excluded: string} The shop's removal rules a confirmation was given under. */
	private static function rules(): array {
		$settings = Settings::get();

		return array(
			'missing'  => (string) $settings['missing'],
			'excluded' => (string) $settings['excluded'],
		);
	}

	private static function schedule( string $supplier, int $delay ): void {
		if ( function_exists( 'as_schedule_single_action' ) && false === as_has_scheduled_action( self::HOOK, array( $supplier ), Import::GROUP ) ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( $supplier ), Import::GROUP, false, 10 );
		}
	}

	private static function links( string $supplier ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::products() . ' WHERE supplier = %s AND product_id > 0', $supplier ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from Schema.
	}

	/**
	 * From the table, not this process's cache: the admin accepts in another process while a run holds.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function all(): array {
		global $wpdb;

		$value = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ) );

		return is_array( $value ) ? $value : array();
	}

	/** @param array<string, array<string, mixed>> $all */
	private static function save( array $all ): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		if ( array() === $all ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $all, false );
		}
	}
}
