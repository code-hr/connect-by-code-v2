<?php
/**
 * Screen Novi dobavljač: steps (steps()) that only write a profile and its rules. A template from
 * profiles/ or a custom source (Source_Edit's form); the test fetch (Probe) and the sources: more
 * can be added, changed, made the main one or removed (Source_Edit); field mapping (Field_Map),
 * filled in from the template or the suggestion; the categories (and, optionally, which keys they
 * come from) with their margins; margins per brand when the licence includes them; summary, save
 * and the first import (Cycle::run_now). Nothing of a template is fixed: every step shows what it
 * sets. Every AJAX action passes Admin::ajax_guard() and works only on the current user's draft.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Admin;

use ConnectByCode\Import\Offers;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Import\Rules;
use ConnectByCode\License\License;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Cycle;
use ConnectByCode\Schedule\Progress;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Schedule\Withdrawal;
use ConnectByCode\Source\Browse;
use ConnectByCode\Support\Crypto;
use ConnectByCode\Support\Invalid_Field;
use ConnectByCode\Support\Log;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Wizard {

	public static function register(): void {
		foreach ( array( 'start', 'poll', 'preview', 'categories', 'join', 'link', 'rules', 'value', 'chain', 'stock', 'save' ) as $action ) {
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

	/**
	 * The steps in order, name => title: the panels (templates/wizard/step-<name>.php) and wizard.js
	 * follow it. Margins per brand only when the licence includes them. connect (the probe's progress,
	 * and the sources when one needs a choice or the user opens them) is a part of Povezivanje: the
	 * stepper does not show it.
	 *
	 * @return array<string, string>
	 */
	public static function steps(): array {
		$steps = array(
			'source'     => __( 'Povezivanje', 'connect-by-code' ),
			'connect'    => __( 'Izvori podataka', 'connect-by-code' ),
			'mapping'    => __( 'Mapiranje polja', 'connect-by-code' ),
			'categories' => __( 'Kategorije i marže', 'connect-by-code' ),
			'brands'     => __( 'Marže po brendu', 'connect-by-code' ),
			'summary'    => __( 'Sažetak i uvoz', 'connect-by-code' ),
		);

		return Offers::licensed( License::allows_brand_margin() ) ? $steps : array_diff_key( $steps, array( 'brands' => 1 ) );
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

	/**
	 * Step 1 → 2: builds the draft and queues the probe. A custom supplier: its first source (one, or
	 * one per file chosen on the server), then each other source set before the test (more()).
	 */
	public static function start(): void {
		Admin::ajax_guard();

		$blocked = Profiles::can_add();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$pick   = sanitize_key( wp_unslash( $_POST['template'] ?? '' ) );
		$posted = isset( $_POST['values'] ) && is_array( $_POST['values'] ) ? array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), wp_unslash( $_POST['values'] ) ) : array();
		// Optional groups of sources the user turned on or off (Profile::settle()).
		$groups = isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? array_map( static fn( $v ) => '1' === (string) $v, wp_unslash( $_POST['groups'] ) ) : array();
		// phpcs:enable

		if ( '' !== $blocked ) {
			Admin::fail( $blocked, 403 );
		}

		$data = self::templates()[ $pick ] ?? null;
		// Only Quick Connect templates start a supplier ("quick": false, e.g. MUK, is a custom supplier).
		$data = false === ( $data['quick'] ?? true ) ? null : $data;

		if ( 'custom' === $pick ) {
			$name = sanitize_text_field( $posted['name'] ?? '' );

			if ( '' === $name ) {
				Admin::fail( __( 'Upiši naziv dobavljača.', 'connect-by-code' ), 400 );
			}

			// Files chosen on the server: the first is the main source, each other one another source with its access data.
			$paths                    = Source_Edit::paths();
			$first                    = $paths ? array( 'path' => $paths[0], 'name' => count( $paths ) > 1 ? Browse::name( $paths[0] ) : '' ) : array( 'name' => '' );
			[ $data, $values ]        = Source_Edit::build( array( 'id' => self::new_id( $name ), 'name' => $name ) + array_filter( array( 'logo' => Logo::posted( $posted['logo'] ?? '' ) ) ) + array( 'vars' => array(), 'sources' => array() ), array(), 'feed', $first + $posted );
			[ $data, $values, $more ] = Source_Edit::add_files( $data, $values, 'feed', array_slice( $paths, 1 ) );
			// The others in order, any transport; same names a source above (its key in the form), whose access data it uses, never a copy.
			$keys = array( 'feed' => 'feed' );

			foreach ( self::more() as $item ) {
				$id    = Source_Edit::new_id( array_column( $data['sources'], 'id' ) );
				$typed = $item['values'];
				$files = $item['paths'];

				if ( '' !== (string) ( $typed['same'] ?? '' ) ) {
					$typed['same'] = $keys[ $typed['same'] ] ?? '-';
				}

				if ( $files ) {
					$typed = array( 'path' => $files[0] ) + array_filter( $typed, 'strlen' ) + array( 'name' => Browse::name( $files[0] ) );
				}

				Admin::within( $item['key'] );
				[ $data, $values ]       = Source_Edit::build( $data, $values, $id, $typed );
				[ $data, $values, $ids ] = Source_Edit::add_files( $data, $values, $id, array_slice( $files, 1 ) );
				$keys[ $item['key'] ]    = $id;
				$more                    = array_merge( $more, array( $id ), $ids );
			}

			Admin::within( '' );
		} elseif ( null === $data ) {
			Admin::fail( __( 'Odaberi dobavljača ili vlastiti izvor.', 'connect-by-code' ), 400 );
		} elseif ( isset( Profiles::all()[ $pick ] ) || isset( Withdrawal::pending()[ $pick ] ) ) {
			Admin::fail( __( 'Ovaj dobavljač je već dodan ili se još uklanja.', 'connect-by-code' ), 409 );
		} else {
			$data   = Profile::settle( $data, array_combine( array_map( 'sanitize_key', array_keys( $groups ) ), $groups ) );
			$values = array_filter( array_intersect_key( $posted, (array) ( $data['vars'] ?? array() ) ), 'strlen' );
			// A variable of a group that is off is not asked for.
			$needed = array_filter( (array) ( $data['vars'] ?? array() ), static fn( $v ) => '' === (string) ( $v['default'] ?? '' ) && empty( $v['optional'] ) && ( ! isset( $data['groups'][ $v['group'] ?? '' ] ) || Profile::on( (array) $data['groups'][ $v['group'] ] ) ) );

			if ( array_diff_key( $needed, $values ) ) {
				Admin::fail( __( 'Upiši sve pristupne podatke.', 'connect-by-code' ), 400 );
			}
		}

		$values = Source_Edit::certificates( $data, $values );

		wp_send_json_success( array( 'token' => Probe::start( $data, $values, 'custom' === $pick, array( 'built' => 'custom' === $pick ? array_merge( array( 'feed' ), $more ) : array() ) ) ) );
	}

	/**
	 * The other sources of a custom supplier set in step 1, in order: { key (the form's), values
	 * (as the source form sends them), paths (files chosen on the server) }.
	 *
	 * @return array[]
	 */
	private static function more(): array {
		$items = json_decode( (string) wp_unslash( $_POST['more'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in ajax_guard(); read as data, cleaned below.
		$out   = array();

		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) && is_array( $item['values'] ?? null ) && '' !== sanitize_key( (string) ( $item['key'] ?? '' ) ) ) {
				$out[] = array(
					'key'    => sanitize_key( (string) $item['key'] ),
					'values' => array_map( static fn( $v ) => trim( wp_strip_all_tags( (string) $v ) ), array_filter( $item['values'], 'is_scalar' ) ),
					'paths'  => Source_Edit::paths( array_filter( (array) ( $item['paths'] ?? array() ), 'is_string' ) ),
				);
			}
		}

		return $out;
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

	/**
	 * Step 2: where the probe is (Probe::view()); once it is done, the mapping of every source for
	 * step 3. A draft read only in part (a probe before 8.7.7.1) is read again in full first, one
	 * without the example product reads only that.
	 */
	public static function poll(): void {
		[ $token, $draft ] = self::draft();

		// A draft read only in part, or done before the mapping's example product or the sources' links: read again for that (from its files).
		if ( 'done' === $draft['probe']['status'] && ( Probe::partial( $draft ) || ! isset( $draft['probe']['example'], $draft['probe']['linking'] ) ) ) {
			Probe::queue( $token, $draft );
			$draft = Probe::load( $token );
		}

		Probe::watch( $token, $draft );

		$done  = 'done' === $draft['probe']['status'];
		$views = $done ? self::views( $draft, self::sources( $draft ) ) : array();
		// A supplier's sample: its sources are edited on the tab Povezivanje; the wizard's in its own panel.
		$map = $done ? Field_Map::html( $views, self::example( $draft ), isset( $draft['supplier'] ) ? Supplier_Page::url( (string) $draft['supplier'], 'connection' ) : '' ) : '';
		// Per source the keys its categories may come from ("Postavke kategorija" corrects them).
		$set  = $done ? Field_Map::category_html( $views, self::sources( $draft ), (array) $draft['probe']['sources'], true ) : '';
		$cats = $done ? array_map( static fn( $s ) => array( 'id' => $s['id'], 'name' => Progress::label( $s ) ) + Field_Map::category( $s, $draft['probe']['sources'][ $s['id'] ] ?? array() ), self::sources( $draft ) ) : array();

		wp_send_json_success( array( 'custom' => $draft['custom'], 'name' => $draft['profile']['name'] ?? '', 'currency' => (string) ( $draft['profile']['currency'] ?? '' ), 'shop_currency' => Rules::shop_currency(), 'progress' => Probe::view( $token, $draft ), 'map' => $map, 'catset' => $set, 'category' => $cats, 'list' => Source_Edit::list_html( $draft ), 'skipped' => array_values( array_map( array( self::class, 'skipped' ), (array) ( $draft['probe']['skipped'] ?? array() ) ) ) ) + array_diff_key( $draft['probe'], array_flip( array( 'ask', 'joined', 'at', 'revived', 'skipped' ) ) ) );
	}

	/**
	 * Field_Map::view() of each source.
	 *
	 * @param array[] $sources The sources with the fields to show.
	 * @return array[]
	 */
	public static function views( array $draft, array $sources ): array {
		$found = 'done' === $draft['probe']['status'] ? $draft['probe']['sources'] : array();
		$main  = Profile::main( $sources );

		$bases = array_map( static fn( $s ) => (string) ( $s['url_base'] ?? '' ), array_column( $sources, null, 'id' ) );

		return array_map( static fn( $s ) => Field_Map::view( $s, $found[ $s['id'] ] ?? array(), $s['id'] === $main, $bases ), $sources );
	}

	/** The mapping's example products (Probe::examples()) once the probe is done, or none. */
	public static function example( ?array $draft ): array {
		return 'done' === ( $draft['probe']['status'] ?? '' ) ? (array) ( $draft['probe']['example']['pool'] ?? array() ) : array();
	}

	/**
	 * Mapping → categories (and a corrected category source): records, categories and brands of
	 * every source with the chosen mapping. Read with it before, they come at once; otherwise the
	 * probe reads the downloads again in the background (pending: ask again once it is done).
	 */
	public static function preview(): void {
		[ $token, $draft ] = self::draft();

		self::wait( $draft );

		$data = array_merge( $draft['profile'], array( 'sources' => self::mapped( $draft ) ) );

		try {
			$out = Probe::scanned_with( $draft, $data );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}

		if ( null === $out ) {
			Probe::queue( $token, $draft, array( 'scan' => $data['sources'] ) );
			wp_send_json_success( array( 'pending' => true ) );
		}

		wp_send_json_success( array( 'sources' => $out, 'setup' => Field_Map::category_setup( $data['sources'] ) ) );
	}

	/**
	 * "Postavke kategorija" (partials/category-settings.php): the sources with the settings posted
	 * (Field_Map::settle(), over the wizard's mapping when it sends one, else the supplier's saved
	 * sources) and the categories the sample gives then, read from its local files (pending as
	 * preview()). Nothing is saved: the wizard keeps them in its state, the tab saves them itself
	 * (Supplier_Page::categories()).
	 */
	public static function categories(): void {
		[ $token, $draft ] = self::draft();

		self::wait( $draft );

		if ( 'done' !== $draft['probe']['status'] ) {
			Admin::fail( __( 'Izvori se još analiziraju. Pričekaj da završi.', 'connect-by-code' ), 409 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in ajax_guard(); read as data, checked in Field_Map::settle().
		$posted = json_decode( (string) wp_unslash( $_POST['categories'] ?? '' ), true );
		$base   = isset( $_POST['mapping'] ) ? self::mapped( $draft ) : self::sources( $draft ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		try {
			$found = Probe::scans( $draft );
			$data  = array_merge( $draft['profile'], array( 'sources' => Field_Map::settle( $base, array_map( static fn( $s ) => $s['fields'] ?? array(), $found ), is_array( $posted ) ? $posted : array() ) ) );
			$out   = Probe::scanned_with( $draft, $data );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		} catch ( \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 410 );
		}

		if ( null === $out ) {
			Probe::queue( $token, $draft, array( 'scan' => $data['sources'] ) );
			wp_send_json_success( array( 'pending' => true ) );
		}

		$cats = array();

		foreach ( $out as $scan ) {
			$cats += (array) ( $scan['categories'] ?? array() );
		}

		ksort( $cats );

		wp_send_json_success( array( 'sources' => $out, 'categories' => $cats, 'setup' => Field_Map::category_setup( $data['sources'] ) ) );
	}

	/**
	 * Mapping: the main source's sku or a link changed, so every other source looks for its join key
	 * again and the example follows the links as chosen (pending as preview()).
	 */
	public static function join(): void {
		[ $token, $draft ] = self::draft();

		self::wait( $draft );

		$key     = (int) ( $_POST['key'] ?? -1 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$sources = self::sources( $draft );
		$main    = Profile::main( $sources );
		$path    = $draft['probe']['sources'][ $main ]['fields'][ $key ]['path'] ?? null;

		if ( 'done' !== $draft['probe']['status'] || ! is_string( $path ) ) {
			Admin::fail( __( 'Odaberi šifru u glavnom izvoru.', 'connect-by-code' ), 400 );
		}

		$links = json_decode( (string) wp_unslash( $_POST['links'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in ajax_guard(); read as data.
		$ids   = array_column( $sources, 'id' );

		foreach ( $sources as &$source ) {
			$link = is_array( $links ) ? ( $links[ $source['id'] ] ?? null ) : null;
			$keys = array_column( (array) ( $draft['probe']['sources'][ $source['id'] ]['fields'] ?? array() ), 'path' );

			if ( $source['id'] === $main ) {
				$source['fields']['sku'] = $path;
			} elseif ( is_array( $link ) ) {
				// The link as chosen in the mapping (Field_Map::apply() checks it when saved): the example follows it.
				$parents = array();

				foreach ( $sources as $other ) {
					$parents[ (string) $other['id'] ] = array_column( (array) ( $draft['probe']['sources'][ $other['id'] ]['fields'] ?? array() ), 'path' );
				}

				try {
					$chosen = Field_Map::link( $link, $keys, array_diff_key( $parents, array( $source['id'] => 1 ) ), (string) $source['id'] );
				} catch ( \InvalidArgumentException $e ) {
					$chosen = null;
				}

				unset( $source['link'], $source['tree'] );
				$source = array_merge( $source, array_filter( array( 'link' => $chosen['link'] ?? array(), 'tree' => $chosen['tree'] ?? array() ) ) );

				if ( '' !== ( $chosen['key'] ?? '' ) ) {
					$source['fields']['sku'] = $chosen['key'];
				}
			}
		}
		unset( $source );

		$checks = $draft['probe']['joined'] ?? array();

		if ( ( $checks['basis'] ?? '' ) !== md5( (string) wp_json_encode( $sources ) ) ) {
			Probe::queue( $token, $draft, array( 'join' => $sources ) );
			wp_send_json_success( array( 'pending' => true ) );
		}

		wp_send_json_success(
			array(
				'joins'   => array_map( static fn( $c ) => $c['key'], $checks['checks'] ),
				'checks'  => array_map( static fn( $c ) => array( 'status' => $c['status'], 'note' => Probe::join_text( $c ) ), $checks['checks'] ),
				'example' => self::example( $draft ),
			)
		);
	}

	/**
	 * AJAX (wizard, mapping, source list): what a link of a tree or by a composite key gives before
	 * it is confirmed (Probe::link_preview()), from the downloads of the draft; nothing is stored.
	 */
	public static function link(): void {
		$supplier = sanitize_key( wp_unslash( $_POST['supplier'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		// The supplier page's source list names its supplier (its sample), the rest the draft's token.
		if ( '' !== $supplier ) {
			Admin::ajax_guard();
			$draft = isset( Profiles::all()[ $supplier ] ) ? Supplier_Page::sample_draft( $supplier )[1] : null;

			if ( ! $draft ) {
				Admin::fail( __( 'Izvor najprije treba uspješno testirati.', 'connect-by-code' ), 400 );
			}
		} else {
			[ , $draft ] = self::draft();
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$posted = json_decode( (string) wp_unslash( $_POST['link'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, checked in Field_Map::link().
		// phpcs:enable

		$sources = array_merge( self::sources( $draft ), array_filter( (array) $draft['profile']['sources'], static fn( $s ) => in_array( $s['id'], (array) ( $draft['pending'] ?? array() ), true ) ) );
		$sources = array_values( array_column( $sources, null, 'id' ) );
		$by      = array_column( $sources, null, 'id' );

		if ( 'done' !== $draft['probe']['status'] || ! isset( $by[ $id ], $draft['probe']['sources'][ $id ] ) || ! is_array( $posted ) ) {
			Admin::fail( __( 'Izvor najprije treba uspješno testirati.', 'connect-by-code' ), 400 );
		}

		$parents = array();

		foreach ( $sources as $other ) {
			if ( $other['id'] !== $id ) {
				$parents[ (string) $other['id'] ] = array_column( (array) ( $draft['probe']['sources'][ $other['id'] ]['fields'] ?? array() ), 'path' );
			}
		}

		try {
			$link = Field_Map::link( $posted, array_column( (array) $draft['probe']['sources'][ $id ]['fields'], 'path' ), $parents, Progress::label( $by[ $id ] ) );

			if ( null === $link || ! $link['link'] || ( ! $link['tree'] && ! is_array( $link['link']['to'] ) ) ) {
				throw new \InvalidArgumentException( __( 'Pregled je za stablo ili složeni ključ: odaberi povezani izvor i njegove ključeve.', 'connect-by-code' ) );
			}

			foreach ( $sources as &$source ) {
				if ( $source['id'] === $id ) {
					$source = array_merge( $source, array( 'link' => $link['link'], 'tree' => $link['tree'] ) );
					$source['fields']['sku'] = '' !== $link['key'] ? $link['key'] : ( $link['tree']['id'] ?? ( $source['fields']['sku'] ?? '' ) );
				}
			}
			unset( $source );

			wp_send_json_success( Probe::preview_text( Probe::link_preview( $draft, $sources, $id ) ) );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * AJAX (wizard and the supplier page's mapping): what a mapping's rules give the example product
	 * (Probe::rules_preview()), from the draft's downloads; nothing is stored, staged or fetched.
	 */
	public static function rules(): void {
		[ , $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$target = sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) );
		$path   = (string) wp_unslash( $_POST['key'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the source's keys.
		$posted = json_decode( (string) wp_unslash( $_POST['rules'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, checked in Record_Rules::check().
		// phpcs:enable

		$sources = self::sources( $draft );
		$by      = array_column( $sources, null, 'id' );
		$keys    = array_values( array_filter( array_column( (array) ( $draft['probe']['sources'][ $id ]['fields'] ?? array() ), 'path' ), 'is_string' ) );
		$found   = Profile::targets( true )[ $target ] ?? null;

		if ( 'done' !== $draft['probe']['status'] || ! isset( $by[ $id ] ) || ! in_array( $path, $keys, true ) || null === $found || in_array( $target, Record_Rules::NOT, true ) ) {
			Admin::fail( __( 'Pregled pravila: odaberi polje s pravilima na ključu analiziranog izvora.', 'connect-by-code' ), 400 );
		}

		try {
			$rules = Record_Rules::check( is_array( $posted ) ? $posted : array(), $keys, Record_Rules::multi( $found ) );

			wp_send_json_success( Probe::rules_text( Probe::rules_preview( $draft, $sources, $id, $target, $path, $rules ) ) );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * AJAX (wizard and the supplier page's mapping): what a mapping's value processing makes of the
	 * example product's value in the source's download (Probe::value_preview()); nothing is stored,
	 * staged or fetched.
	 */
	public static function value(): void {
		[ , $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$choice = sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) );
		$path   = (string) wp_unslash( $_POST['key'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with the source's keys.
		$posted = json_decode( (string) wp_unslash( $_POST['value'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, checked in Field_Map::processed().
		// phpcs:enable

		$sources = self::sources( $draft );
		$keys    = array_values( array_filter( array_column( (array) ( $draft['probe']['sources'][ $id ]['fields'] ?? array() ), 'path' ), 'is_string' ) );

		if ( 'done' !== $draft['probe']['status'] || ! in_array( $id, array_column( $sources, 'id' ), true ) || ! isset( Field_Map::shapes()[ $choice ] ) || ! in_array( $path, $keys, true ) ) {
			Admin::fail( __( 'Pregled obrade: odaberi polje s obradom vrijednosti na ključu analiziranog izvora.', 'connect-by-code' ), 400 );
		}

		try {
			wp_send_json_success( Probe::value_preview( $draft, $sources, $id, (string) Field_Map::choices()[ $choice ]['field'], $path, is_array( $posted ) ? $posted : array() ) );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * AJAX (wizard and the supplier page's mapping): which value of a field's chain (its key and the
	 * values in its place, in order) the example product gets (Probe::chain_preview()): each from
	 * its source's download with its own processing and rules. Nothing is stored or fetched.
	 */
	public static function chain(): void {
		[ , $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$choice = sanitize_text_field( wp_unslash( $_POST['target'] ?? '' ) );
		$posted = json_decode( (string) wp_unslash( $_POST['chain'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, every key checked below.
		// phpcs:enable

		$sources = self::sources( $draft );
		$by      = array_column( $sources, null, 'id' );
		$field   = (string) ( Field_Map::choices()[ $choice ]['field'] ?? '' );
		$keys    = static fn( string $from ) => array_values( array_filter( array_column( (array) ( $draft['probe']['sources'][ $from ]['fields'] ?? array() ), 'path' ), 'is_string' ) );
		$fail    = static fn() => Admin::fail( __( 'Pregled zamjenskih vrijednosti: odaberi ključeve analiziranih izvora.', 'connect-by-code' ), 400 );
		$chain   = array();

		if ( 'done' !== $draft['probe']['status'] || ! isset( $by[ $id ] ) || '' === $field || in_array( $field, Profile::FIXED, true ) || ! is_array( $posted ) ) {
			$fail();
		}

		try {
			foreach ( $posted as $c ) {
				$c    = (array) $c;
				$from = empty( $c['self'] ) ? sanitize_key( (string) ( $c['source'] ?? '' ) ) : $id;
				$path = (string) ( $c['path'] ?? '' );

				if ( ! isset( $by[ $from ] ) || ! in_array( $path, $keys( $from ), true ) ) {
					$fail();
				}

				// Each key with its own processing and rules as the dialog has them (Field_Map::chain_of()).
				$chain[] = array(
					'source'  => $from,
					'path'    => $path,
					'records' => Record_Rules::check( (array) ( $c['records'] ?? array() ), $keys( $from ), Record_Rules::multi( Profile::targets( true )[ $field ] ?? array() ) ),
					'value'   => (array) ( $c['value'] ?? array() ),
				);
			}

			wp_send_json_success( Probe::chain_preview( $draft, $sources, $field, $chain ) );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		}
	}

	/**
	 * AJAX (wizard and the supplier page's mapping): what the stock key's records give by the mode
	 * and the rules on screen (Stock::outcome()), from the analysis of the draft's source; rules
	 * still without a status are left out. Nothing is read, stored or fetched.
	 */
	public static function stock(): void {
		[ , $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$id     = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
		$path   = (string) wp_unslash( $_POST['key'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a key of the analysis.
		$posted = json_decode( (string) wp_unslash( $_POST['stock'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read as data, kept to known operators and statuses.
		// phpcs:enable

		$by      = array_column( self::sources( $draft ), null, 'id' );
		$summary = $draft['probe']['sources'][ $id ]['values'][ $path ] ?? null;

		if ( 'done' !== $draft['probe']['status'] || ! isset( $by[ $id ] ) || ! is_array( $summary ) || ! is_array( $posted ) ) {
			Admin::fail( __( 'Statistika zalihe: izvor ili ključ nije analiziran.', 'connect-by-code' ), 400 );
		}

		$rules = array_values( array_filter( (array) ( $posted['rules'] ?? array() ), static fn( $r ) => is_array( $r ) && in_array( $r['op'] ?? '', Stock::OPS, true ) && isset( Stock::statuses()[ $r['status'] ?? '' ] ) ) );
		$spec  = Stock::spec( array( 'path' => $path, 'mode' => 'status' === ( $posted['mode'] ?? '' ) ? 'status' : 'quantity', 'rules' => $rules ) );

		wp_send_json_success( Stock::outcome( $spec, $summary, (string) ( $by[ $id ]['decimal'] ?? 'auto' ) ) );
	}

	/** Summary: profile, rules (margins per brand when the licence includes them), schedule on, first import; the draft goes. */
	public static function save(): void {
		[ $token, $draft ] = self::draft();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().
		$margin = sanitize_text_field( wp_unslash( $_POST['margin'] ?? '' ) );
		$cats   = json_decode( (string) wp_unslash( $_POST['categories'] ?? '[]' ), true );
		$off    = json_decode( (string) wp_unslash( $_POST['excluded'] ?? '[]' ), true );
		$run    = ! empty( $_POST['run'] );
		$mode   = sanitize_key( wp_unslash( $_POST['unmapped'] ?? 'skip' ) );
		$brands = json_decode( (string) wp_unslash( $_POST['brands'] ?? '[]' ), true );
		$rates  = json_decode( (string) wp_unslash( $_POST['rates'] ?? '{}' ), true );
		// phpcs:enable

		if ( '' !== Profiles::can_add() || isset( Profiles::all()[ $draft['profile']['id'] ] ) ) {
			Admin::fail( __( 'Dobavljač se više ne može dodati (ograničenje plana ili je već dodan).', 'connect-by-code' ), 409 );
		}

		$data            = $draft['profile'];
		$data['sources'] = self::mapped( $draft );

		// Sources added with the form: the main one decides which products there are; another one alone never creates one.
		if ( count( $data['sources'] ) > 1 && empty( $data['require_sources'] ) && ! empty( $draft['built'] ) ) {
			$data['require_sources'] = array( Profile::main( $data['sources'] ) );
		}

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

			// Margins per brand: a row of the brands' tree (a brand, or a brand in a category) and its margin.
			$by_brand = array();
			$tree     = array_merge( array(), ...array_values( array_column( $draft['probe']['sources'], 'brands' ) ) );

			foreach ( is_array( $brands ) ? $brands : array() as $row ) {
				$path = $tree[ (string) ( $row['key'] ?? '' ) ]['path'] ?? null;
				$own  = trim( (string) ( $row['margin'] ?? '' ) );

				if ( $path && '' !== $own ) {
					$by_brand[] = array( $path, $share( $own ) );
				}
			}

			// Rates of the currencies other than the shop's the prices are in (typed, never assumed), checked before anything is saved.
			$typed = array();

			foreach ( is_array( $rates ) ? $rates : array() as $code => $rate ) {
				$code = strtoupper( (string) $code );
				$rate = str_replace( ',', '.', trim( (string) $rate ) );

				if ( '' !== $rate ) {
					if ( ! preg_match( '/^[A-Z]{3}$/', $code ) || ! is_numeric( $rate ) || (float) $rate <= 0 || (float) $rate >= 100000 ) {
						throw new Invalid_Field( __( 'Tečaj mora biti broj veći od 0 (vrijednost 1 jedinice valute dobavljača u valuti trgovine).', 'connect-by-code' ), "rates[{$code}]" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
					}

					$typed[ $code ] = (float) $rate;
				}
			}

			$profile = Profiles::save( $data, array_map( array( Crypto::class, 'decrypt' ), $draft['values'] ) );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400, $e instanceof Invalid_Field ? $e->field : '' );
		}

		$rules = Rules::for( $profile );

		foreach ( $typed as $code => $rate ) {
			$rules->set_rate( $code, $rate );
		}
		$rules->set_default( $default );

		foreach ( $changes as [ $path, $change ] ) {
			$rules->set_category( $path, $change );
		}

		foreach ( $rules->brand_level ? $by_brand : array() as [ $path, $margin ] ) {
			$rules->set_brand( $path[0], $margin, array_slice( $path, 1 ) );
		}

		$rules->set_unmapped( $mode );
		$rules->set_excluded( array_values( array_filter( array_map( static fn( $key ) => $known[ (string) $key ]['path'] ?? null, is_array( $off ) ? $off : array() ) ) ) );

		// The values a new supplier starts with (Postavke); the sources' own minimum still wins.
		$start                      = Settings::all();
		$start_rule                 = (string) $start['winner_rule'];
		$rules->data['winner_rule'] = in_array( $start_rule, array( 'dearest', 'most_stock' ), true ) || Offers::licensed( License::allows_offers() )
			? ( in_array( $start_rule, Rules::WINNER_RULES, true ) ? $start_rule : 'price' )
			: 'price';
		$rules->data['pricing']     = array_intersect_key( (array) $start['pricing'], Pricing::NONE );
		$rules->save();
		Scheduler::save_settings(
			$profile,
			array(
				'enabled'          => true,
				'offer_interval'   => (int) $start['offer_interval'],
				'content_interval' => (int) $start['content_interval'],
			)
		);
		Log::info( $profile->id, 'created', __( 'Dobavljač je dodan kroz čarobnjak.', 'connect-by-code' ) );

		foreach ( (array) ( $draft['probe']['skipped'] ?? array() ) as $group => $why ) {
			Log::warning( $profile->id, 'settings', self::skipped( $why ), array( 'group' => $group ) );
		}
		Probe::forget( $token, $draft );

		if ( $run ) {
			Cycle::run_now( $profile->id, 'content', 'offer' );
		}

		wp_send_json_success( array( 'redirect' => Admin::url( Admin::PAGE, array( 'cbc_done' => 'added', 'cbc_count' => 1 ) ) ) );
	}

	/** The warning of an optional group the probe turned off (Probe::skip()): what is not connected, why, and that it can be turned on later. */
	public static function skipped( array $why ): string {
		/* translators: 1: group label, 2: source name, 3: reason */
		return sprintf( __( '%1$s nisu povezani: izvor %2$s nije dostupan (%3$s). Dobavljač se povezuje s ostalim podacima; cjelinu možeš uključiti kasnije kad izvor bude dostupan.', 'connect-by-code' ), $why['label'], $why['source'], $why['reason'] );
	}

	/** While the probe reads, a request is asked again once it is done (pending). */
	private static function wait( array $draft ): void {
		if ( 'queued' === $draft['probe']['status'] ) {
			wp_send_json_success( array( 'pending' => true ) );
		}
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
	 * @return array[] The draft's sources with the fields step 3 starts from: the template's, or for a
	 * source of the form the suggestion (Probe::handle()); a sample of the supplier page starts from
	 * the supplier's saved sources.
	 */
	private static function sources( array $draft ): array {
		if ( isset( $draft['supplier'] ) ) {
			return (array) ( Profiles::all()[ $draft['supplier'] ]['sources'] ?? $draft['profile']['sources'] );
		}

		return $draft['profile']['sources'];
	}

	/** @return array[] The draft's sources with the posted mapping (Field_Map); ends the request when it is not usable. */
	private static function mapped( array $draft ): array {
		$posted = json_decode( (string) wp_unslash( $_POST['mapping'] ?? '{}' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in ajax_guard().

		try {
			$found = Probe::scans( $draft );

			if ( 'done' !== $draft['probe']['status'] ) {
				throw new \RuntimeException( __( 'Izvori se još analiziraju. Pričekaj da završi.', 'connect-by-code' ), 409 );
			}

			return Field_Map::apply( self::sources( $draft ), array_map( static fn( $s ) => $s['fields'] ?? array(), $found ), is_array( $posted ) ? $posted : array(), array_map( static fn( $s ) => $s['values'] ?? array(), $found ) );
		} catch ( \InvalidArgumentException $e ) {
			Admin::fail( $e->getMessage(), 400 );
		} catch ( \RuntimeException $e ) {
			Admin::fail( $e->getMessage(), $e->getCode() ? $e->getCode() : 410 );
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
