<?php
/**
 * Saved suppliers on the admin screens: table rows, import progress and the AJAX that follows it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Import;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
use ConnectByCode\Migration\Sync_Hold;
use ConnectByCode\Suppliers\Schedule;
use ConnectByCode\Suppliers\Slots;
use ConnectByCode\Suppliers\Sources;
use ConnectByCode\Support\Format;

defined( 'ABSPATH' ) || exit;

class Imports {

	public const NONCE = 'cbc_import';

	/** Seconds a poll may write products itself when the queue stalls. */
	private const NUDGE_BUDGET = 8;

	public function register(): void {
		add_action( 'wp_ajax_cbc_import_status', array( $this, 'status' ) );
		add_action( 'wp_ajax_cbc_import_start', array( $this, 'start' ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function rows(): array {
		$sources = Sources::all();

		Schedule::warm( array_map( 'strval', array_keys( $sources ) ) );

		$rows = array();

		foreach ( $sources as $id => $source ) {
			$rows[] = self::row( (string) $id, $source );
		}

		return $rows;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function script_data(): array {
		return array(
			'ajax'  => admin_url( 'admin-ajax.php' ),
			'nonce' => wp_create_nonce( self::NONCE ),
			'texts' => array(
				'offline' => __( 'Stanje uvoza se trenutno ne učitava. Pokušavam ponovo.', 'connect-by-code' ),
				'running' => self::running_tip( '%s' ),
			),
		);
	}

	/**
	 * Icon, name and tooltip of the import buttons, by kind.
	 *
	 * @return array<string, array{icon: string, label: string, tip: string}>
	 */
	public static function buttons(): array {
		$buttons = array(
			Import::OFFERS => array(
				'icon'  => 'money-alt',
				'label' => __( 'Sinkroniziraj cijene i zalihe', 'connect-by-code' ),
				'tip'   => __( 'Upisuje cijenu i zalihu na proizvodima koji su već u trgovini. Novi proizvod ne dodaje i ništa ne briše.', 'connect-by-code' ),
			),
			Import::FULL   => array(
				'icon'  => 'update',
				'label' => __( 'Sinkroniziraj sve', 'connect-by-code' ),
				'tip'   => __( 'Dodaje nove artikle, ažurira izmijenjene i vadi one koji više nisu u odabiru. Artikle koji se nisu mijenjali ne dira.', 'connect-by-code' ),
			),
		);

		foreach ( $buttons as $kind => $button ) {
			$buttons[ $kind ]['tip'] = $button['label'] . "\n" . $button['tip'];
		}

		return $buttons;
	}

	/**
	 * Tooltip of the import buttons while an import runs.
	 *
	 * @param string $label The running import's label from Import::view().
	 */
	public static function running_tip( string $label ): string {
		/* translators: %s: "Uvoz u tijeku" or "Sinkronizacija u tijeku" */
		return sprintf( __( '%s. Pričekaj da završi.', 'connect-by-code' ), $label );
	}

	public function status(): void {
		$this->guard();

		$nudged = false;
		$rows   = array();

		foreach ( Sources::all() as $id => $source ) {
			if ( ! $nudged && License::is_active() ) {
				$nudged = Import::nudge( (string) $id, self::NUDGE_BUDGET );
			}

			$rows[] = self::row( (string) $id, $source );
		}

		wp_send_json_success( array( 'rows' => $rows ) );
	}

	public function start(): void {
		$this->guard();

		if ( ! License::is_active() ) {
			wp_send_json_error( array( 'message' => __( 'Licenca nije aktivna.', 'connect-by-code' ) ) );
		}

		if ( Sync_Hold::active() ) {
			wp_send_json_error( array( 'message' => __( 'Sinkronizacija je zaustavljena zbog prijelaza na V2.', 'connect-by-code' ) ) );
		}

		$id     = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$source = Sources::get( $id );

		if ( null === $source ) {
			wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač nije spremljen u trgovini.', 'connect-by-code' ) ) );
		}

		if ( \ConnectByCode\Hub\Catalog\Feed::remap( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Zalihu ovog dobavljača treba ponovno mapirati na kartici Polja. Do spremanja se njegovi proizvodi ne mijenjaju.', 'connect-by-code' ) ) );
		}

		if ( ! Slots::active( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač je pauziran. Nastavi ga u postavkama dobavljača.', 'connect-by-code' ) ) );
		}

		$current = Import::view( $id );
		$posted  = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : Import::FULL; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().

		if ( Import::OFFERS === $posted && Import::since( $id ) < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Cijene i zalihe možeš sinkronizirati nakon prve pune sinkronizacije.', 'connect-by-code' ) ) );
		}

		if ( Import::OFFERS === $posted ) {
			$kind = Import::OFFERS;
		} elseif ( Import::CHANGES === $posted && Import::since( $id ) > 0 ) {
			$kind = Import::CHANGES;
		} else {
			$kind = Import::FULL;
		}

		if ( null === $current || ! $current['busy'] ) {
			Import::start( $id, $kind );
		}

		wp_send_json_success( array( 'row' => self::row( $id, $source ) ) );
	}

	/**
	 * @param array<string, mixed> $source
	 * @return array<string, mixed>
	 */
	private static function row( string $id, array $source ): array {
		$import     = Import::view( $id );
		$story      = Import::story( $id );
		$categories = (int) ( $source['categories'] ?? 0 );
		$catalog    = (int) ( $source['catalog_categories'] ?? 0 );
		$paused     = Slots::state( $id );
		$activity   = '' === $paused ? Activity::of( $id, $import ) : array();
		$state      = self::state( $import, Alerts::of( $id ), $paused, $activity, $story, '' === $paused && Activity::working( $id ) );
		$catalog_n  = Activity::catalog( $id );

		return array(
			'id'         => $id,
			'label'      => (string) ( $source['label'] ?? $id ),
			'logo'       => (string) ( $source['logo'] ?? '' ),
			'connection' => (string) ( $source['connection'] ?? '' ),
			'products'   => Activity::linked( $id ),
			'catalog'    => $catalog_n,
			'activity'   => $activity,
			'mapping'    => array(
				'selected' => $categories,
				'pct'      => $catalog > 0 ? min( 100, (int) round( $categories * 100 / $catalog ) ) : 0,
				'label'    => $catalog > 0 ? number_format_i18n( $categories ) . ' / ' . number_format_i18n( $catalog ) : '—',
			),
			'imported_at'    => $story['imported_at'],
			'imported'       => $story['imported'],
			'updated_at'     => $story['updated_at'],
			'updated'        => $story['updated'],
			'imported_label' => self::moment( $story['imported_at'], $story['imported'], __( '%s novih', 'connect-by-code' ) ),
			'updated_label'  => self::moment( $story['updated_at'], $story['updated'], __( '%s ažuriranih', 'connect-by-code' ) ),
			'imported_lines' => self::lines( (int) $story['imported_at'], (int) $story['imported'], 'imported' ),
			'updated_lines'  => self::lines( (int) $story['updated_at'], (int) $story['updated'], 'updated' ),
			'rhythm'         => Schedule::rhythm( $id ),
			'rhythm_lines'   => Schedule::lines( $id ),
			'paused'     => $paused,
			'status'     => $state,
			'import'     => $import,
			'edit_url'   => Supplier_Page::url( $id ),
		);
	}

	/**
	 * Filter key, badge class and label for the status column.
	 *
	 * @param array<string, mixed>|null $import
	 * @param array<string, mixed>|null $problem The supplier's open problem from the log.
	 * @param string                    $paused  Slots::state().
	 * @param list<array<string, mixed>> $activity Activity::of(), most important first.
	 * @param array<string, int>        $story   Import::story().
	 * @param bool                      $working Background work of the supplier still runs (Activity::working()).
	 * @return array{key: string, class: string, label: string, title: string}
	 */
	private static function state( ?array $import, ?array $problem, string $paused, array $activity = array(), array $story = array(), bool $working = false ): array {
		if ( '' !== $paused ) {
			return array(
				'key'   => 'inactive',
				'class' => 'is-inactive',
				'label' => __( 'Pauziran', 'connect-by-code' ),
				'title' => self::paused_title( $paused ),
			);
		}

		$status = null === $import ? '' : (string) $import['status'];

		if ( Import::FAILED === $status ) {
			return array(
				'key'   => 'error',
				'class' => 'is-error',
				'label' => __( 'Greška', 'connect-by-code' ),
				'title' => (string) $import['phase'],
			);
		}

		// The import into the shop runs: its label and its own phase.
		if ( array() !== $activity ) {
			return array(
				'key'   => 'connected',
				'class' => 'is-warning',
				'label' => (string) $activity[0]['label'],
				'title' => implode( "\n", array_map( static fn( array $a ): string => $a['label'] . ( '' !== $a['detail'] ? ': ' . $a['detail'] : '' ), $activity ) ),
			);
		}

		if ( null !== $problem ) {
			return array(
				'key'   => 'error',
				'class' => 'is-error',
				'label' => __( 'Greška', 'connect-by-code' ),
				'title' => (string) $problem['title'],
			);
		}

		$done = max( (int) ( $story['imported_at'] ?? 0 ), (int) ( $story['updated_at'] ?? 0 ) );

		return array(
			'key'   => 'connected',
			'class' => 'is-active',
			'label' => __( 'Aktivan', 'connect-by-code' ),
			'title' => $done > 0 ? sprintf(
				// Background work (catalog, details, photos) still runs: the last sync is not called done.
				$working
					/* translators: %s: when the last sync finished */
					? __( 'Zadnja sinkronizacija %s.', 'connect-by-code' )
					/* translators: %s: when the last sync finished */
					: __( 'Dovršeno. Zadnja sinkronizacija %s.', 'connect-by-code' ),
				Format::when( $done )
			) : '',
		);
	}

	/**
	 * Why the supplier is paused, in a sentence.
	 */
	public static function paused_title( string $paused ): string {
		return Slots::MANUAL === $paused
			? __( 'Pauziran ručno. Nastavi ga u postavkama dobavljača.', 'connect-by-code' )
			/* translators: 1: plan name, 2: supplier slots */
			: sprintf( __( 'Plan %1$s dopušta %2$s dobavljača. Pauziran dok ne odabereš koji rade.', 'connect-by-code' ), ucfirst( License::plan() ), number_format_i18n( Slots::limit() ) );
	}

	/**
	 * Time and count, or an em dash before the shop has written anything of that kind.
	 */
	private static function moment( int $at, int $count, string $count_label ): string {
		if ( $at <= 0 ) {
			return '—';
		}

		return Format::when( $at ) . ' · ' . sprintf( $count_label, number_format_i18n( $count ) );
	}

	/**
	 * Two lines for the suppliers table: when it happened, then how many products.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function lines( int $at, int $count, string $kind ): array {
		if ( $at <= 0 ) {
			return array( '—', '' );
		}

		$when = Format::when( $at );

		return array(
			mb_strtoupper( mb_substr( $when, 0, 1 ) ) . mb_substr( $when, 1 ),
			self::products( $count, $kind ),
		);
	}

	/**
	 * Croatian count for new or updated products.
	 */
	private static function products( int $count, string $kind ): string {
		$n      = abs( $count );
		$mod10  = $n % 10;
		$mod100 = $n % 100;
		$form   = ( 1 === $mod10 && 11 !== $mod100 ) ? 'one' : ( ( $mod10 >= 2 && $mod10 <= 4 && ( $mod100 < 12 || $mod100 > 14 ) ) ? 'few' : 'many' );
		$labels = array(
			'imported' => array(
				'one'  => __( '%s novi proizvod', 'connect-by-code' ),
				'few'  => __( '%s nova proizvoda', 'connect-by-code' ),
				'many' => __( '%s novih proizvoda', 'connect-by-code' ),
			),
			'updated'  => array(
				'one'  => __( '%s ažurirani proizvod', 'connect-by-code' ),
				'few'  => __( '%s ažurirana proizvoda', 'connect-by-code' ),
				'many' => __( '%s ažuriranih proizvoda', 'connect-by-code' ),
			),
		);

		return sprintf( $labels[ $kind ][ $form ], number_format_i18n( $count ) );
	}

	private function guard(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );
	}
}
