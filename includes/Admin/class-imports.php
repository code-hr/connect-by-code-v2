<?php
/**
 * Saved suppliers on the admin screens: table rows, import progress and the AJAX that follows it.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Import;
use ConnectByCode\Import\Sync;
use ConnectByCode\License\License;
use ConnectByCode\Logs\Alerts;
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
		$rows = array();

		foreach ( Sources::all() as $id => $source ) {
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
			Import::CHANGES => array(
				'icon'  => 'download',
				'label' => __( 'Provjeri izmjene sada', 'connect-by-code' ),
				'tip'   => __( 'Odmah upisuje cijene, zalihe i proizvode koje je server preuzeo od zadnje provjere. Trgovina to i sama radi svakih 15 minuta.', 'connect-by-code' ),
			),
			Import::FULL    => array(
				'icon'  => 'update',
				'label' => __( 'Uskladi sve proizvode', 'connect-by-code' ),
				'tip'   => __( 'Prolazi kroz sve proizvode iz odabranih kategorija: dodaje one koji nedostaju, a postojeće osvježava, bez duplikata. Traje dulje od provjere izmjena.', 'connect-by-code' ),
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

		$id     = isset( $_POST['supplier'] ) ? sanitize_key( wp_unslash( $_POST['supplier'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
		$source = Sources::get( $id );

		if ( null === $source ) {
			wp_send_json_error( array( 'message' => __( 'Ovaj dobavljač nije spremljen u trgovini.', 'connect-by-code' ) ) );
		}

		if ( ! Slots::active( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Dobavljač je pauziran. Nastavi ga u postavkama dobavljača.', 'connect-by-code' ) ) );
		}

		$current = Import::view( $id );
		$kind    = isset( $_POST['kind'] ) && Import::CHANGES === $_POST['kind'] && Import::since( $id ) > 0 ? Import::CHANGES : Import::FULL; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().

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
		$categories = (int) ( $source['categories'] ?? 0 );
		$catalog    = (int) ( $source['catalog_categories'] ?? 0 );
		$paused     = Slots::state( $id );
		$state      = self::state( $import, Alerts::of( $id ), $paused );

		return array(
			'id'         => $id,
			'label'      => (string) ( $source['label'] ?? $id ),
			'logo'       => (string) ( $source['logo'] ?? '' ),
			'connection' => (string) ( $source['connection'] ?? '' ),
			'products'   => Sources::imported( $id ),
			'mapping'    => array(
				'selected' => $categories,
				'pct'      => $catalog > 0 ? min( 100, (int) round( $categories * 100 / $catalog ) ) : 0,
				'label'    => $catalog > 0 ? number_format_i18n( $categories ) . ' / ' . number_format_i18n( $catalog ) : '—',
			),
			'last'       => null !== $import && Import::DONE === $import['status'] ? Format::when( (int) $import['finished_at'] ) : '—',
			'next'       => License::is_active() && '' === $paused && Import::since( $id ) > 0 ? Format::when( Sync::next() ) : '—',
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
	 * @return array{key: string, class: string, label: string, title: string}
	 */
	private static function state( ?array $import, ?array $problem, string $paused ): array {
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

		if ( null !== $import && $import['busy'] ) {
			return array(
				'key'   => 'connected',
				'class' => 'is-warning',
				'label' => (string) $import['label'],
				'title' => '',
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

		return array(
			'key'   => 'connected',
			'class' => 'is-active',
			'label' => __( 'Aktivan', 'connect-by-code' ),
			'title' => '',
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

	private function guard(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Nemate ovlasti za ovu radnju.', 'connect-by-code' ) ), 403 );
		}

		check_ajax_referer( self::NONCE, 'nonce' );
	}
}
