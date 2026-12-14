<?php
/**
 * Writes a sealed V1 payload through the existing profile, rules and settings calls.
 * Nothing is fetched and no cycle is scheduled. A failure restores the options and
 * certificates this import created.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Migration;

use ConnectByCode\Import\Links;
use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Profile\Profile;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Schedule\Scheduler;
use ConnectByCode\Source\Certs;
use ConnectByCode\Support\Settings;

defined( 'ABSPATH' ) || exit;

class Apply {

	/**
	 * How many suppliers may still be added.
	 *
	 * @throws \InvalidArgumentException When the license does not allow the import.
	 */
	public static function room( int $have, int $adding, ?int $limit, bool $active ): void {
		if ( ! $active ) {
			throw new \InvalidArgumentException( __( 'Licenca nije aktivna. Uvoz konfiguracije je zaustavljen.', 'connect-by-code' ) );
		}

		if ( $adding > 0 && null !== $limit && $have + $adding > $limit ) {
			throw new \InvalidArgumentException( __( 'Datoteka ima više dobavljača nego što licenca dopušta. Ništa nije spremljeno.', 'connect-by-code' ) );
		}
	}

	/**
	 * @param array<string, mixed> $payload Opened bundle.
	 * @param array{active: bool, limit: int|null, brand: bool, article: bool} $license
	 * @param array{currency: string, taxes: string} $shop taxes: off, gross or net.
	 * @return array{created: string[], skipped: string[], links: int, held: int, warnings: string[]}
	 */
	public static function run( array $payload, array $license, array $shop ): array {
		$suppliers = is_array( $payload['suppliers'] ?? null ) ? $payload['suppliers'] : array();
		$existing  = array_keys( Profiles::all() );
		$fresh     = array();

		foreach ( $suppliers as $supplier ) {
			if ( ! is_array( $supplier ) || '' !== (string) ( $supplier['blocked'] ?? '' ) ) {
				continue;
			}

			$id = (string) ( $supplier['id'] ?? '' );

			if ( '' === $id || in_array( $id, $existing, true ) ) {
				continue;
			}

			self::check( $supplier );
			$fresh[] = $id;
		}

		self::room( count( $existing ), count( $fresh ), $license['limit'], ! empty( $license['active'] ) );

		$snapshot = array(
			'profiles' => get_option( 'cbc_profiles', array() ),
			'vars'     => get_option( 'cbc_profile_vars', array() ),
			'settings' => get_option( Settings::OPTION, array() ),
			'hold'     => get_option( Hold::OPTION, array() ),
			'gate'     => get_option( Gate::OPTION, array() ),
		);
		$vat_stop = self::vat_reason( is_array( $payload['settings'] ?? null ) ? $payload['settings'] : array(), $shop );
		$created  = array();
		$certs    = array();
		$written  = array();
		$skipped  = array();
		$warnings = array();
		$notes    = array();

		try {
			foreach ( $suppliers as $supplier ) {
				if ( ! is_array( $supplier ) ) {
					continue;
				}

				$id = (string) ( $supplier['id'] ?? '' );

				if ( '' !== (string) ( $supplier['blocked'] ?? '' ) ) {
					$warnings[] = $id . ': ' . (string) $supplier['blocked'];
					$notes[]    = array( $id, (string) $supplier['blocked'] );
					continue;
				}

				if ( in_array( $id, $existing, true ) ) {
					$skipped[] = $id;
					continue;
				}

				if ( defined( 'CBC_MIGRATION_TEST' ) && ( $GLOBALS['cbc_migration_fail'] ?? '' ) === $id ) {
					throw new \RuntimeException( 'test' );
				}

				$certs     = array_merge( $certs, self::write_supplier( $supplier, $license, (string) $shop['currency'], self::adopt( is_array( $payload['settings'] ?? null ) ? $payload['settings'] : array() ), $vat_stop ) );
				$created[] = $id;
				$warnings  = array_merge( $warnings, array_map( 'strval', (array) ( $supplier['warnings'] ?? array() ) ) );
			}

			if ( $created ) {
				$stored = is_array( $payload['settings'] ?? null ) ? $payload['settings'] : array();
				self::settings( $stored, $shop );
				$note = self::vat_note( $stored, $shop );

				if ( '' !== $note ) {
					$warnings[] = $note;
					$notes[]    = array( '', $note );
				}
			}

			// Only the suppliers created here: links of a supplier that already exists stay its own.
			$linked = self::links( is_array( $payload['links'] ?? null ) ? $payload['links'] : array(), $written, $created );

			if ( defined( 'CBC_MIGRATION_TEST' ) && ! empty( $GLOBALS['cbc_migration_fail_after_links'] ) ) {
				throw new \RuntimeException( 'test' );
			}

			Keys::drop_hub_token();
		} catch ( \Throwable $error ) {
			self::rollback( $created, $certs, $written, $snapshot );
			throw new \InvalidArgumentException( __( 'Uvoz nije dovršen i trgovina je vraćena na stanje prije uvoza.', 'connect-by-code' ), 0, $error );
		}

		// Not lost after the preview: what was not transferred stays in the log (after the import, never part of it).
		foreach ( $notes as [ $supplier_id, $text ] ) {
			\ConnectByCode\Support\Log::warning( $supplier_id, 'migration', __( 'Nije preneseno iz V1: ', 'connect-by-code' ) . $text );
		}

		return array(
			'created'  => $created,
			'skipped'  => $skipped,
			'links'     => $linked['links'],
			'held'     => $linked['held'],
			'conflicts'=> $linked['conflicts'],
			'warnings' => array_values( array_unique( $warnings ) ),
		);
	}

	/**
	 * Counts for the preview. Values and certificates are not included.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public static function summary( array $payload ): array {
		$rows = array();

		foreach ( (array) ( $payload['suppliers'] ?? array() ) as $supplier ) {
			if ( ! is_array( $supplier ) ) {
				continue;
			}

			$rows[] = array(
				'id'         => (string) ( $supplier['id'] ?? '' ),
				'name'       => (string) ( $supplier['name'] ?? '' ),
				'blocked'    => (string) ( $supplier['blocked'] ?? '' ),
				'access'     => array() !== (array) ( $supplier['values'] ?? array() ),
				'certificate'=> is_array( $supplier['certificate'] ?? null ),
				'categories' => count( (array) ( $supplier['categories'] ?? array() ) ),
				'brands'     => count( (array) ( $supplier['brands'] ?? array() ) ),
				'skus'       => count( (array) ( $supplier['skus'] ?? array() ) ),
				'warnings'   => array_map( 'strval', (array) ( $supplier['warnings'] ?? array() ) ),
			);
		}

		$links     = array( 'K2' => 0, 'K0' => 0, 'K1' => 0, 'K3a' => 0, 'K3b' => 0, 'K3c' => 0, 'locked' => 0 );
		$conflicts = array();

		foreach ( (array) ( $payload['links'] ?? array() ) as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}

			$class = Identity::classify( $link );
			$shown = ! empty( $link['locked'] ) && 'K2' === $class ? 'locked' : $class;
			$links[ $shown ] = ( $links[ $shown ] ?? 0 ) + 1;

			if ( 'K2' !== $shown && 'K0' !== $shown ) {
				$conflicts[] = array(
					'supplier'   => (string) ( $link['supplier'] ?? '' ),
					'sku'        => (string) ( $link['sku'] ?? '' ),
					'product_id' => (int) ( $link['product_id'] ?? 0 ),
					'class'      => $shown,
				);
			}
		}

		return array(
			'suppliers' => $rows,
			'links'     => $links,
			'conflicts' => $conflicts,
			'prior'     => (string) ( $payload['settings']['prior'] ?? '' ),
		);
	}

	/**
	 * @param array<string, mixed> $supplier
	 * @throws \InvalidArgumentException When the profile cannot be stored.
	 */
	private static function check( array $supplier ): void {
		$built = self::material( $supplier );
		Profile::from_array( $built['data'], $built['values'] );
	}

	/**
	 * @param array<string, mixed> $supplier
	 * @param array{brand: bool, article: bool} $license
	 * @return string[] Certificate file names stored for this supplier.
	 */
	private static function write_supplier( array $supplier, array $license, string $currency, string $adopt, string $vat_stop = '' ): array {
		$built  = self::material( $supplier );
		$certs  = array();
		$values = $built['values'];

		if ( is_array( $supplier['certificate'] ?? null ) ) {
			$name             = Certs::store( (array) $supplier['certificate']['files'], (string) ( $supplier['certificate']['pin'] ?? '' ) );
			$values['cert']   = $name;
			$values['cert_pin'] = (string) ( $values['cert_pin'] ?? $supplier['certificate']['pin'] ?? '' );
			$certs[]          = $name;
		}

		Profiles::save( $built['data'], $values );
		$profile = Profiles::get( (string) $supplier['id'] );

		if ( ! $profile ) {
			throw new \InvalidArgumentException( 'profile' );
		}

		$rules = Rules::for( $profile, (bool) $license['brand'], (bool) $license['article'] );
		$rules->set_default( isset( $supplier['margin'] ) ? (float) $supplier['margin'] : null );
		$rules->set_unmapped( 'mirror' );

		foreach ( (array) ( $supplier['categories'] ?? array() ) as $category ) {
			if ( ! is_array( $category ) || ! is_array( $category['path'] ?? null ) ) {
				continue;
			}

			$term = isset( $category['term'] ) ? (int) $category['term'] : 0;

			if ( $term > 0 && function_exists( 'term_exists' ) && ! term_exists( $term, 'product_cat' ) ) {
				$term = 0;
			}

			$rules->set_category(
				array_map( 'strval', $category['path'] ),
				array(
					'term'   => $term > 0 ? $term : null,
					'margin' => isset( $category['margin'] ) && is_numeric( $category['margin'] ) ? (float) $category['margin'] : null,
				)
			);
		}

		$rules->set_excluded( self::paths( (array) ( $supplier['excluded'] ?? array() ) ) );

		if ( ! empty( $license['brand'] ) ) {
			foreach ( (array) ( $supplier['brands'] ?? array() ) as $brand ) {
				if ( ! is_array( $brand ) ) {
					continue;
				}

				$rules->set_brand( (string) ( $brand['name'] ?? '' ), isset( $brand['margin'] ) ? (float) $brand['margin'] : null );

				foreach ( (array) ( $brand['categories'] ?? array() ) as $category ) {
					if ( is_array( $category ) && is_array( $category['path'] ?? null ) ) {
						$rules->set_brand( (string) $brand['name'], (float) $category['margin'], array_map( 'strval', $category['path'] ) );
					}
				}
			}
		}

		if ( ! empty( $license['article'] ) ) {
			foreach ( (array) ( $supplier['skus'] ?? array() ) as $sku ) {
				if ( is_array( $sku ) ) {
					$rules->set_sku( (string) $sku['sku'], (float) $sku['margin'] );
				}
			}
		}

		$code = strtoupper( (string) ( $supplier['currency'] ?? '' ) );

		$reasons = array( __( 'Dobavljač je prenesen iz V1. Pregledaj mapiranje, kategorije, marže i pravila prije prve sinkronizacije. Proizvode koje je stvorio V1 V2 vodi kao povezane: ažurira im cijenu i zalihu, a sadržaj (naziv, opis, fotografije) ostaje kakav jest.', 'connect-by-code' ) );

		// The rate is only ever entered (8.8.6): V1 took the prices as they were, V2 waits for it.
		if ( '' !== $code && $code !== strtoupper( $currency ) ) {
			/* translators: 1: supplier currency, 2: shop currency */
			$reasons[] = sprintf( __( 'Valuta dobavljača %1$s nije valuta trgovine %2$s. V1 cijene nije preračunavao; upiši tečaj na tabu Ponuda, bez njega se cijene ne računaju.', 'connect-by-code' ), $code, strtoupper( $currency ) );
		}

		if ( empty( $license['brand'] ) && ! empty( $supplier['brands'] ) ) {
			/* translators: %d: number of brands */
			$reasons[] = sprintf( __( 'Marže po brendu iz V1 (%d) nisu prenesene: licenca nema to pravo.', 'connect-by-code' ), count( (array) $supplier['brands'] ) );
		}

		if ( empty( $license['article'] ) && ! empty( $supplier['skus'] ) ) {
			/* translators: %d: number of products */
			$reasons[] = sprintf( __( 'Marže po proizvodu iz V1 (%d) nisu prenesene: licenca nema to pravo.', 'connect-by-code' ), count( (array) $supplier['skus'] ) );
		}

		$winner                          = (string) ( $supplier['winner'] ?? 'price' );
		$rules->data['winner_rule']      = in_array( $winner, Rules::WINNER_RULES, true ) ? $winner : 'price';
		$rules->data['pricing']          = self::pricing( $supplier );
		$rules->data['enabled']          = false;
		$rules->data['offer_interval']   = self::snap( (int) ( $supplier['offer'] ?? 3600 ) );
		$rules->data['content_interval'] = self::snap( (int) ( $supplier['content'] ?? 86400 ) );
		$rules->save();

		if ( 'offer' === $adopt ) {
			Settings::adopt( $profile->id, 'offer' );
		}

		// Every difference and warning of the export stays until the shop confirms it (nothing only in the preview).
		$reasons = array_merge( $reasons, array_map( 'strval', (array) ( $supplier['blocks'] ?? array() ) ), array_map( 'strval', (array) ( $supplier['warnings'] ?? array() ) ) );

		if ( '' !== $vat_stop ) {
			$reasons[] = $vat_stop;
		}

		Gate::put( $profile->id, $reasons );

		return $certs;
	}

	/**
	 * Why selling prices must not start, or ''. A matching WooCommerce rate is left to WooCommerce.
	 * A different rate is not turned into a markup and is not applied twice.
	 *
	 * @param array<string, mixed> $settings
	 * @param array{currency?: string, taxes?: string, rate?: float|null} $shop
	 */
	public static function vat_reason( array $settings, array $shop ): string {
		$taxes = (string) ( $shop['taxes'] ?? 'off' );

		if ( 'off' === $taxes ) {
			return '';
		}

		$vat  = (float) ( $settings['vat'] ?? 0 );
		$rate = array_key_exists( 'rate', $shop ) ? $shop['rate'] : ( class_exists( 'WC_Tax' ) ? Pricing::rate( '' ) : null );

		if ( null === $rate ) {
			return 'Osnovna stopa WooCommercea nije čitljiva. PDV iz V1 nije primijenjen, da se cijena ne uveća dvaput. Sinkronizacija ostaje zaustavljena.';
		}

		if ( abs( (float) $rate - $vat ) > 0.05 ) {
			return 'PDV u postavkama V1 (' . $vat . ' %) nije jednak osnovnoj stopi WooCommercea (' . $rate . ' %). Stopa nije pretvorena u uvećanje cijene. Sinkronizacija ostaje zaustavljena dok se razlika ne potvrdi.';
		}

		return '';
	}

	/**
	 * What a matching WooCommerce setup changes about the stored number. Not a reason to stop.
	 *
	 * @param array<string, mixed> $settings
	 * @param array{taxes?: string} $shop
	 */
	public static function vat_note( array $settings, array $shop ): string {
		if ( '' !== self::vat_reason( $settings, $shop ) || 'off' === (string) ( $shop['taxes'] ?? 'off' ) ) {
			return '';
		}

		if ( 'net' === (string) $shop['taxes'] ) {
			return 'Cijene u trgovini su bez poreza. V2 sprema neto, a WooCommerce dodaje osnovnu stopu jednom. Iznos u polju cijene nije isti kao u V1; kupac se ne tereiti dvaput. Porezna klasa proizvoda slijedi WooCommerce.';
		}

		return 'Cijene uključuju porez i V1 stopa odgovara osnovnoj stopi WooCommercea. Druga porezna klasa proizvoda slijedi WooCommerce.';
	}

	/**
	 * @param array<string, mixed> $supplier
	 * @return array{data: array<string, mixed>, values: array<string, string>}
	 */
	private static function material( array $supplier ): array {
		$id = (string) $supplier['id'];

		if ( '' !== (string) ( $supplier['template'] ?? '' ) ) {
			$data = self::templates()[ $id ] ?? null;

			if ( ! is_array( $data ) ) {
				throw new \InvalidArgumentException( 'template' );
			}

			$data = Profile::settle( $data, is_array( $supplier['groups'] ?? null ) ? $supplier['groups'] : array() );
		} else {
			$data = is_array( $supplier['profile'] ?? null ) ? $supplier['profile'] : array();
		}

		$data['id']   = $id;
		$data['name'] = (string) ( $supplier['name'] ?? $data['name'] ?? $id );
		$data         = self::patch( $data, (array) ( $supplier['patches'] ?? array() ) );
		$values       = array();

		foreach ( (array) ( $supplier['values'] ?? array() ) as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$values[ (string) $key ] = (string) $value;
			}
		}

		return array( 'data' => $data, 'values' => $values );
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<int, mixed> $patches
	 * @return array<string, mixed>
	 */
	private static function patch( array $data, array $patches ): array {
		$apply = static function ( array $source ) use ( $patches ): array {
			foreach ( $patches as $patch ) {
				if ( ! is_array( $patch ) || (string) ( $patch['source'] ?? '' ) !== (string) ( $source['id'] ?? '' ) ) {
					continue;
				}

				if ( isset( $patch['min_interval'] ) ) {
					$source['min_interval'] = (int) $patch['min_interval'];
				}

				if ( isset( $patch['field'], $patch['spec'] ) ) {
					$source['fields'][ (string) $patch['field'] ] = $patch['spec'];
				}

				if ( isset( $patch['field'], $patch['replace'] ) && is_array( $patch['replace'] ) ) {
					$current = $source['fields'][ (string) $patch['field'] ] ?? '';
					$spec    = is_array( $current ) ? $current : array( 'path' => (string) $current );
					$spec['replace'] = $patch['replace'];
					$source['fields'][ (string) $patch['field'] ] = $spec;
				}
			}

			return $source;
		};

		$data['sources'] = array_map( $apply, (array) ( $data['sources'] ?? array() ) );

		foreach ( (array) ( $data['groups'] ?? array() ) as $name => $group ) {
			if ( is_array( $group ) && is_array( $group['sources'] ?? null ) ) {
				$data['groups'][ $name ]['sources'] = array_map( $apply, $group['sources'] );
			}
		}

		return $data;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function templates(): array {
		$out = array();

		foreach ( (array) glob( CBC_PATH . 'profiles/*.json' ) as $file ) {
			$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin file.

			if ( is_array( $data ) && ! empty( $data['id'] ) ) {
				$out[ (string) $data['id'] ] = $data;
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $supplier
	 * @return array{min_profit: ?float, msrp: string, round: ?array}
	 */
	private static function pricing( array $supplier ): array {
		$round = (string) ( $supplier['round'] ?? 'none' );
		$post  = array(
			'min_profit' => null === ( $supplier['min_profit'] ?? null ) ? '' : (string) $supplier['min_profit'],
			'msrp'       => 'off',
			'round_step' => in_array( $round, array( '099', 'round' ), true ) ? '1' : '0',
			'round_end'  => '099' === $round ? '0.99' : '0',
			'round_dir'  => 'round' === $round ? 'nearest' : 'up',
		);

		return Pricing::clean( $post );
	}

	/**
	 * @param array<string, mixed> $settings V1 settings.
	 * @param array{currency: string, taxes: string} $shop
	 */
	private static function settings( array $settings, array $shop ): void {
		$life = static function ( string $value, bool $pause = false ): string {
			if ( 'draft' === $value || 'trash' === $value ) {
				return $value;
			}

			if ( $pause && 'outofstock' === $value ) {
				return 'unavailable';
			}

			return $pause ? 'keep' : 'unavailable';
		};

		Settings::save(
			'products',
			array(
				'create'            => empty( $settings['create_new'] ) ? '' : '1',
				'skip_out_of_stock' => empty( $settings['skip_no_stock'] ) ? '' : '1',
				'skip_no_image'     => empty( $settings['skip_no_image'] ) ? '' : '1',
				'backorder'         => empty( $settings['import_on_request'] ) ? '' : '1',
				'status'            => in_array( (string) ( $settings['product_status'] ?? '' ), Settings::STATUSES, true ) ? (string) $settings['product_status'] : 'publish',
				'adopt'             => self::adopt( $settings ),
				'out_of_stock'      => $life( (string) ( $settings['out_of_stock'] ?? 'draft' ) ),
				'gone'              => $life( (string) ( $settings['missing'] ?? 'draft' ) ),
				'excluded'          => $life( (string) ( $settings['excluded'] ?? 'delete' ) ),
				'paused'            => $life( (string) ( $settings['paused'] ?? 'draft' ), true ),
				'removed'           => 'unavailable',
			)
		);

		$prices = array(
			'margin'      => (string) ( $settings['margin'] ?? '' ),
			'winner_rule' => self::winner( (string) ( $settings['ean_rule'] ?? 'cheapest' ) ),
			'min_profit'  => (float) ( $settings['min_profit'] ?? 0 ) > 0 ? (string) $settings['min_profit'] : '',
			'msrp'        => 'off',
			'round_step'  => 'none' === (string) ( $settings['rounding'] ?? 'none' ) ? '0' : '1',
			'round_end'   => '099' === (string) ( $settings['rounding'] ?? '' ) ? '0.99' : '0',
			'round_dir'   => 'round' === (string) ( $settings['rounding'] ?? '' ) ? 'nearest' : 'up',
		);

		if ( 'off' === (string) ( $shop['taxes'] ?? '' ) && (float) ( $settings['vat'] ?? 0 ) > 0 && (float) $settings['vat'] < 100 ) {
			$prices['tax_markup']      = '1';
			$prices['tax_markup_rate'] = (string) $settings['vat'];
		}

		Settings::save( 'prices', $prices );
		Settings::save(
			'sync',
			array(
				'offer_interval'   => (string) self::snap( (int) ( $settings['offers_every'] ?? 7200 ) ),
				'content_interval' => (string) self::snap( (int) ( $settings['catalog_every'] ?? 86400 ) ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private static function winner( string $rule ): string {
		$mapped = array(
			'cheapest'   => 'price',
			'price'      => 'price',
			'dearest'    => 'dearest',
			'most_stock' => 'most_stock',
		);

		return $mapped[ $rule ] ?? 'price';
	}

	private static function adopt( array $settings ): string {
		return in_array( (string) ( $settings['prior'] ?? '' ), array( 'prices', 'adopt' ), true ) ? 'offer' : 'none';
	}

	/**
	 * @param array<int, mixed> $links
	 * @param array<int, array{0: string, 1: string}> $written
	 * @param string[]          $created Suppliers this import created.
	 * @return array{links: int, held: int, conflicts: array<int, array<string, mixed>>}
	 */
	private static function links( array $links, array &$written, array $created ): array {
		$wrote     = 0;
		$held      = array();
		$conflicts = array();

		foreach ( $links as $link ) {
			if ( ! is_array( $link ) ) {
				continue;
			}

			$id    = (string) ( $link['supplier'] ?? '' );
			$sku   = (string) ( $link['sku'] ?? '' );
			$class = Identity::classify( $link );

			if ( '' === $id || '' === $sku || ! in_array( $id, $created, true ) ) {
				continue;
			}

			if ( 'K2' !== $class || ! empty( $link['locked'] ) ) {
				if ( Identity::held( $class ) || ! empty( $link['locked'] ) ) {
					$held[ $id ][] = $sku;
					$conflicts[]   = array(
						'supplier'   => $id,
						'sku'        => $sku,
						'product_id' => (int) ( $link['product_id'] ?? 0 ),
						'class'      => ! empty( $link['locked'] ) && 'K2' === $class ? 'locked' : $class,
					);
				}
				continue;
			}

			$product = (int) ( $link['product_id'] ?? 0 );

			if ( $product < 1 ) {
				continue;
			}

			if ( function_exists( 'get_post_status' ) && ! in_array( get_post_status( $product ), array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ) {
				continue;
			}

			Links::save( $id, $sku, $product, array( 'ean' => '' ), null, false );
			$written[] = array( $id, $sku );
			++$wrote;
		}

		if ( $held ) {
			Hold::merge( $held );
		}

		$held_count = 0;

		foreach ( $held as $skus ) {
			$held_count += count( $skus );
		}

		return array(
			'links'     => $wrote,
			'held'      => $held_count,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * @param array<int, mixed> $paths
	 * @return array<int, string[]>
	 */
	private static function paths( array $paths ): array {
		$out = array();

		foreach ( $paths as $path ) {
			if ( is_array( $path ) ) {
				$out[] = array_map( 'strval', $path );
			}
		}

		return $out;
	}

	private static function snap( int $seconds ): int {
		$allowed = Scheduler::INTERVALS;

		if ( in_array( $seconds, $allowed, true ) ) {
			return $seconds;
		}

		foreach ( $allowed as $item ) {
			if ( $item >= $seconds ) {
				return $item;
			}
		}

		return (int) $allowed[ count( $allowed ) - 1 ];
	}

	/**
	 * @param string[] $created
	 * @param string[] $certs
	 * @param array<int, array{0: string, 1: string}> $links
	 * @param array<string, mixed> $snapshot
	 */
	private static function rollback( array $created, array $certs, array $links, array $snapshot ): void {
		global $wpdb;

		foreach ( $links as $link ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $wpdb->prefix . 'cbc_links WHERE supplier = %s AND sku = %s', $link[0], $link[1] ) );
		}

		foreach ( $created as $id ) {
			Profiles::delete( $id );
		}

		update_option( 'cbc_profiles', $snapshot['profiles'], false );
		update_option( 'cbc_profile_vars', $snapshot['vars'], false );
		update_option( Settings::OPTION, $snapshot['settings'], false );
		update_option( Hold::OPTION, $snapshot['hold'], false );
		update_option( Gate::OPTION, $snapshot['gate'] ?? array(), false );

		foreach ( $certs as $name ) {
			Certs::delete( $name );
		}
	}
}
