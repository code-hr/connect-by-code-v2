<?php
/**
 * A supplier profile: data, not code. Sources (each with a role, transport, format, record path and
 * field mapping) plus the profile's variables. Variable values are resolved here and registered
 * with Log so they never show up in messages.
 *
 * @package ConnectByCode
 */

namespace ConnectByCode\Profile;

use ConnectByCode\Import\Normalizer;
use ConnectByCode\Import\Record_Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Source\Per_Item;
use ConnectByCode\Source\Sftp;
use ConnectByCode\Support\Log;

defined( 'ABSPATH' ) || exit;

class Profile {

	public const ROLES      = array( 'catalog', 'price_stock' );
	public const TRANSPORTS = array( 'http', 'ftp', 'sftp', 'cert', 'file' );

	/** URL schemes of each transport, checked once the variables are known. */
	public const SCHEMES = array(
		'http' => array( 'http', 'https' ),
		'ftp'  => array( 'ftp', 'ftps' ),
		'sftp' => array( 'sftp' ),
		'cert' => array( 'https' ),
	);
	public const FORMATS    = array( '', 'xml', 'csv', 'json' );
	public const DECIMALS   = array( 'auto', 'comma', 'dot' );
	/** CSV separators and encodings the user may set (Csv detects them without). */
	public const DELIMITERS = array( ';', ',', '\t', '|' );
	public const ENCODINGS  = array( 'UTF-8', 'Windows-1250', 'ISO-8859-2', 'Windows-1252', 'ISO-8859-1' );

	/** Links one after another from a source to one joined by the main sku (a safety bound, not a design limit). */
	public const MAX_DEPTH = 5;

	/** The key of a tree source (tree) whose value is a record's full path of names (Tree), not a key of the feed. */
	public const PATH = '#path';

	/** At most this many keys make a composite key (link.to as a list). */
	public const MAX_PARTS = 10;

	/**
	 * Fields that never take other values in their place (prefer, fallback): the identity (sku),
	 * prices and stock (an offer is what the supplier says now), and the category's identity.
	 */
	public const FIXED = array( 'sku', 'cost', 'msrp', 'currency', 'stock', 'in_stock', 'stock_status', 'category_path', 'category_label' );

	/** A candidate of a field's chain is staged as the field, "~" and its place (description~1): Staging::fallback(). */
	public const CHAIN = '~';

	public string $id;
	public string $name;

	/** @var array<string, array{secret: bool, label: string, type: string}> type: '' or certificate (the value is a stored file's name). */
	public array $vars;

	/** @var array<int, array> Sources, catalog first (those of a group that is off are not among them: settle()). */
	public array $sources;

	/** @var array<string, array{label: string, hint: string, optional: bool, enabled: bool}> Groups of sources (settle()). */
	public array $groups;

	/** @var string[] Sources a row must have come from before step 3 may create a product. */
	public array $require_sources;

	/** Template margin as a share (0.2 = 20 %), only a fallback: Rules holds the shop's own. Null: none. */
	public ?float $default_margin;

	/** ISO code of the supplier's prices; '' means the shop's currency. Apply refuses another one. */
	public string $currency;

	/** @var array<string, string> Variable values. */
	private array $values;

	private function __construct() {}

	/**
	 * @param array $data   Profile JSON, decoded.
	 * @param array $values Variable values by name.
	 * @throws \InvalidArgumentException When the profile is not usable.
	 */
	public static function from_array( array $data, array $values = array() ): self {
		$data          = self::settle( $data );
		$profile       = new self();
		$profile->id   = sanitize_key( (string) ( $data['id'] ?? '' ) );
		$profile->name = sanitize_text_field( (string) ( $data['name'] ?? $profile->id ) );

		if ( '' === $profile->id || strlen( $profile->id ) > 64 ) {
			self::fail( __( 'Profil mora imati id (do 64 znaka: mala slova, brojke, - i _).', 'connect-by-code' ) );
		}

		$profile->vars = array();

		foreach ( (array) ( $data['vars'] ?? array() ) as $name => $var ) {
			$name = sanitize_key( (string) $name );
			$var  = is_array( $var ) ? $var : array();

			$profile->vars[ $name ] = array(
				'secret'   => ! empty( $var['secret'] ),
				'label'    => sanitize_text_field( (string) ( $var['label'] ?? $name ) ),
				// What exactly to enter (the address's file and parameters), under the field.
				'hint'     => sanitize_text_field( (string) ( $var['hint'] ?? '' ) ),
				'type'     => 'certificate' === ( $var['type'] ?? '' ) ? 'certificate' : '',
				// The same for every shop (e.g. a supplier's service address): an empty value means this.
				'default'  => sanitize_text_field( (string) ( $var['default'] ?? '' ) ),
				// May stay empty (e.g. the password of an unencrypted key).
				'optional' => ! empty( $var['optional'] ),
				// Asked for only while its group is on (settle()).
				'group'    => sanitize_key( (string) ( $var['group'] ?? '' ) ),
			);
		}

		$profile->groups = array();

		foreach ( (array) ( $data['groups'] ?? array() ) as $name => $group ) {
			$profile->groups[ sanitize_key( (string) $name ) ] = array(
				'label'    => sanitize_text_field( (string) ( $group['label'] ?? $name ) ),
				'hint'     => sanitize_text_field( (string) ( $group['hint'] ?? '' ) ),
				'optional' => ! empty( $group['optional'] ),
				'enabled'  => self::on( $group ),
			);
		}

		foreach ( $profile->vars as $name => $var ) {
			if ( '' !== $var['group'] && ! isset( $profile->groups[ $var['group'] ] ) ) {
				/* translators: 1: variable name, 2: group id */
				self::fail( sprintf( __( 'Varijabla %1$s navodi nepostojeću cjelinu "%2$s".', 'connect-by-code' ), $name, $var['group'] ) );
			}
		}

		$profile->values = array();

		foreach ( $profile->vars as $name => $var ) {
			$value = (string) ( $values[ $name ] ?? '' );
			$value = '' === $value ? $var['default'] : $value;

			$profile->values[ $name ] = $value;

			if ( $var['secret'] ) {
				Log::secret( $value );
			}
		}

		$sources = array();
		// A source of a group that is off is not read, even while the template still lists it with the others.
		$parked  = array();

		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			$built = self::source( is_array( $source ) ? $source : array(), $profile );
			$group = $built['group'];

			if ( '' !== $group && isset( $profile->groups[ $group ] ) && ! self::on( $profile->groups[ $group ] ) ) {
				$parked[] = $built;
			} else {
				$sources[] = $built;
			}
		}

		if ( ! $sources ) {
			self::fail( __( 'Profil nema nijedan izvor.', 'connect-by-code' ) );
		}

		// The sources a group that is off holds: checked as sources (a mapping waits for the group: no
		// identifier yet is no error), never read; nothing that is on may need one.
		foreach ( $data['groups'] ?? array() as $group ) {
			foreach ( (array) ( $group['sources'] ?? array() ) as $source ) {
				$source           = is_array( $source ) ? $source : array();
				$source['fields'] = (array) ( $source['fields'] ?? array() ) + array( 'sku' => '-' );
				$parked[]         = self::source( $source, $profile );
			}
		}

		foreach ( array_merge( $sources, $parked ) as $source ) {
			if ( '' !== $source['group'] && ! isset( $profile->groups[ $source['group'] ] ) ) {
				/* translators: 1: source id, 2: group id */
				self::fail( sprintf( __( 'Izvor "%1$s" navodi nepostojeću cjelinu "%2$s".', 'connect-by-code' ), $source['id'], $source['group'] ) );
			}
		}

		$off = array_column( $parked, 'id' );

		if ( array_intersect( $off, array_column( $sources, 'id' ) ) || count( array_unique( $off ) ) !== count( $off ) ) {
			self::fail( __( 'Izvori u profilu moraju imati različite id-eve.', 'connect-by-code' ) );
		}

		foreach ( $sources as $source ) {
			if ( in_array( $source['link']['source'] ?? '', $off, true ) ) {
				/* translators: 1: source id, 2: source id */
				self::fail( sprintf( __( 'Izvor "%1$s" povezan je s izvorom "%2$s" iz isključene cjeline: uključi tu cjelinu ili ukloni vezu.', 'connect-by-code' ), $source['id'], $source['link']['source'] ) );
			}
		}

		if ( count( array_unique( array_column( $sources, 'id' ) ) ) !== count( $sources ) ) {
			self::fail( __( 'Izvori u profilu moraju imati različite id-eve.', 'connect-by-code' ) );
		}

		// One stock field for the supplier. A dedicated source (not the catalog) supplies it while
		// that source is on; the catalog mapping stays stored and returns when the source is off.
		$stocked = array_filter( $sources, static fn( $s ) => isset( $s['fields']['stock'] ) && 'catalog' !== $s['role'] );

		if ( $stocked && count( array_filter( $sources, static fn( $s ) => isset( $s['fields']['stock'] ) ) ) > 1 ) {
			foreach ( $sources as &$source ) {
				if ( 'catalog' === $source['role'] ) {
					unset( $source['fields']['stock'] );
				}
			}

			unset( $source );
		}

		// Catalog sources run first: they decide the run and create rows that price sources update.
		usort( $sources, static fn( $a, $b ) => array_search( $a['role'], self::ROLES, true ) <=> array_search( $b['role'], self::ROLES, true ) );

		$sources = self::chains( self::links( $sources ) );

		$margin = $data['default_margin'] ?? null;

		if ( null !== $margin && ( ! is_numeric( $margin ) || (float) $margin < 0 || (float) $margin >= 10 ) ) {
			self::fail( __( 'default_margin mora biti udio između 0 i 10 (npr. 0.2 za 20 %).', 'connect-by-code' ) );
		}

		$profile->default_margin = null === $margin ? null : (float) $margin;
		$profile->currency       = strtoupper( (string) ( $data['currency'] ?? '' ) );

		if ( '' !== $profile->currency && ! preg_match( '/^[A-Z]{3}$/', $profile->currency ) ) {
			self::fail( __( 'currency mora biti troslovna oznaka valute (npr. EUR).', 'connect-by-code' ) );
		}

		$profile->sources         = $sources;

		// The products come from the main source: it never belongs to a group that may be off.
		$main = (string) ( $profile->source_by_id( self::main( $sources ) )['group'] ?? '' );

		if ( '' !== $main && $profile->groups[ $main ]['optional'] ) {
			self::fail( __( 'Glavni izvor ne može biti u opcionalnoj cjelini.', 'connect-by-code' ) );
		}
		$profile->require_sources = array_values( array_map( 'sanitize_key', (array) ( $data['require_sources'] ?? array() ) ) );

		$optional = array_column( array_filter( $sources, static fn( $s ) => '' !== $s['group'] && $profile->groups[ $s['group'] ]['optional'] ), 'id' );
		$unknown  = array_diff( $profile->require_sources, array_diff( array_column( $sources, 'id' ), $optional ) );

		if ( $unknown ) {
			/* translators: %s: source ids */
			self::fail( sprintf( __( 'require_sources navodi nepostojeće izvore ili izvore opcionalne cjeline: %s.', 'connect-by-code' ), implode( ', ', $unknown ) ) );
		}

		return $profile;
	}

	private static function source( array $s, self $profile ): array {
		$id = sanitize_key( (string) ( $s['id'] ?? '' ) );

		/* translators: %s: source id */
		$label = sprintf( __( 'Izvor "%s"', 'connect-by-code' ), $id );

		if ( '' === $id ) {
			self::fail( __( 'Svaki izvor mora imati id.', 'connect-by-code' ) );
		}

		$source = array(
			'id'           => $id,
			// Only shown; the id stays the same when the name or the order changes.
			'name'         => sanitize_text_field( (string) ( $s['name'] ?? '' ) ),
			// The group (groups) the source belongs to; '' none.
			'group'        => sanitize_key( (string) ( $s['group'] ?? '' ) ),
			'role'         => (string) ( $s['role'] ?? 'catalog' ),
			'transport'    => (string) ( $s['transport'] ?? 'http' ),
			'url'          => (string) ( $s['url'] ?? '' ),
			'path'         => (string) ( $s['path'] ?? '' ),
			'auth'         => is_array( $s['auth'] ?? null ) ? $s['auth'] : array(),
			'cert'         => is_array( $s['cert'] ?? null ) ? $s['cert'] : array(),
			// SFTP: the server key's confirmed fingerprint (Sftp); auth may be basic (password) or key (key, pass = its passphrase).
			'host_key'     => (string) ( $s['host_key'] ?? '' ),
			// Seconds without any data before a transfer fails (Http::MAX_SECONDS caps a whole one).
			'timeout'      => max( 5, min( 600, (int) ( $s['timeout'] ?? 120 ) ) ),
			'min_interval' => max( 0, (int) ( $s['min_interval'] ?? 0 ) ),
			// A ZIP download: its file this source reads (Archive); '' while the archive has one data file.
			'entry'        => trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) ( $s['entry'] ?? '' ) ) ),
			'format'       => (string) ( $s['format'] ?? '' ),
			'record'       => (string) ( $s['record'] ?? '' ),
			'encoding'     => (string) ( $s['encoding'] ?? 'auto' ),
			'delimiter'    => (string) ( $s['delimiter'] ?? '' ),
			'decimal'      => (string) ( $s['decimal'] ?? 'auto' ),
			// No default: until the profile says whether msrp includes VAT, msrp is not stored.
			'msrp_vat'     => isset( $s['msrp_vat_included'] ) ? (bool) $s['msrp_vat_included'] : null,
			// Without one a cost or a recommended price that includes VAT is not read (never the shop's rate).
			'vat_rate'     => $s['vat_rate'] ?? null,
			// Where a relative URL of the feed starts: literal, or a path of the feed (/items/@baseURLForPictures).
			'url_base'     => (string) ( $s['url_base'] ?? '' ),
			'fields'       => is_array( $s['fields'] ?? null ) ? $s['fields'] : array(),
			// Text put in place in a key's values whatever field it is mapped to: {"DatasheetUrl": {"<SCI>": "{sci}"}}.
			'replace'      => is_array( $s['replace'] ?? null ) ? $s['replace'] : array(),
			// Another source than the main one whose identifier (sku spec) is a value of another
			// source's key, not a sku of the main one: {source, to}. Empty: joined by the main sku.
			// to: one key, or a list of keys in order whose values make a path (a composite key, only for a tree's full path).
			'link'         => is_array( $s['link'] ?? null ) && '' !== (string) ( $s['link']['source'] ?? '' ) ? array(
				'source' => sanitize_key( (string) $s['link']['source'] ),
				'to'     => is_array( $s['link']['to'] ?? null ) ? array_slice( array_values( array_filter( array_map( 'strval', $s['link']['to'] ), 'strlen' ) ), 0, self::MAX_PARTS ) : (string) ( $s['link']['to'] ?? '' ),
			) : array(),
			// A hierarchy (Tree): the keys of a record's id, its parent's id and its name; roots are the
			// records without a parent (empty) or that name themselves (self); drop: the root is not part of the path;
			// label: the path's names are the display names of the products' categories.
			'tree'         => self::tree( is_array( $s['tree'] ?? null ) ? $s['tree'] : array(), $id ),
			// Read one product at a time (Per_Item): the address with the product's sku in its query.
			'per_item'     => null,
		);

		try {
			$source['per_item'] = Per_Item::spec( $s['per_item'] ?? null );
		} catch ( \InvalidArgumentException $e ) {
			self::fail( $label . ': ' . $e->getMessage() );
		}

		// Its answers make one file read by the sku asked for (Per_Item::local()): record and identifier are that file's.
		// Without it the source is as before (its mapping's hash too, Fetcher::mapping()).
		if ( null === $source['per_item'] ) {
			unset( $source['per_item'] );
		} else {
			if ( ! in_array( $source['transport'], array( 'http', 'cert' ), true ) || ! in_array( $source['format'], array( '', 'xml', 'json' ), true ) ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: dohvat po proizvodu moguć je samo preko HTTP(S) adrese ili certifikata, za XML ili JSON.', 'connect-by-code' ), $label ) );
			}

			$source['format']        = '' === $source['format'] ? 'xml' : $source['format'];
			$source['record']        = Per_Item::RECORD[ $source['format'] ];
			$source['fields']['sku'] = Per_Item::SKU[ $source['format'] ];
		}

		foreach ( array( 'role' => self::ROLES, 'transport' => self::TRANSPORTS, 'format' => self::FORMATS, 'decimal' => self::DECIMALS ) as $key => $allowed ) {
			if ( ! in_array( $source[ $key ], $allowed, true ) ) {
				/* translators: 1: source label, 2: setting name, 3: value */
				self::fail( sprintf( __( '%1$s: nepoznata vrijednost %2$s "%3$s".', 'connect-by-code' ), $label, $key, $source[ $key ] ) );
			}
		}

		if ( 'file' !== $source['transport'] && '' === $source['url'] ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s nema URL.', 'connect-by-code' ), $label ) );
		}

		$url    = $profile->expand( $source['url'] );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );

		// A variable without a value yet (missing_vars(), a group that is off) leaves the address unchecked.
		if ( isset( self::SCHEMES[ $source['transport'] ] ) && '' !== $url && $profile->filled( $source['url'] ) && ! str_contains( $url, '{' ) && ! in_array( $scheme, self::SCHEMES[ $source['transport'] ], true ) ) {
			/* translators: 1: source label, 2: allowed schemes, e.g. ftp:// ili ftps:// */
			self::fail( sprintf( __( '%1$s: adresa mora počinjati s %2$s.', 'connect-by-code' ), $label, implode( ' ili ', array_map( static fn( $x ) => $x . '://', self::SCHEMES[ $source['transport'] ] ) ) ) );
		}

		if ( 'cert' === $source['transport'] && ( empty( $source['cert']['file'] ) || ! isset( $source['cert']['pin'] ) ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s treba certifikat (cert.file) i PIN (cert.pin).', 'connect-by-code' ), $label ) );
		}

		if ( '' !== $source['host_key'] ) {
			$source['host_key'] = Sftp::expected( $source['host_key'] );

			if ( '' === $source['host_key'] ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: otisak ključa SFTP poslužitelja nije ispravan (očekuje se SHA256:…).', 'connect-by-code' ), $label ) );
			}
		}

		if ( 'key' === ( $source['auth']['type'] ?? '' ) && empty( $source['auth']['key'] ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s treba privatni ključ (auth.key).', 'connect-by-code' ), $label ) );
		}

		if ( ! isset( $source['fields']['sku'] ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s mora mapirati šifru (sku).', 'connect-by-code' ), $label ) );
		}

		if ( self::PATH === $source['fields']['sku'] && ! $source['tree'] ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s: puna putanja može biti ključ samo izvora koji je stablo (hijerarhija).', 'connect-by-code' ), $label ) );
		}

		// A tree's records are staged by their own id: its identifier is that id or its full path.
		if ( $source['tree'] && ! in_array( $source['fields']['sku'], array( self::PATH, $source['tree']['id'] ), true ) ) {
			/* translators: %s: source label */
			self::fail( sprintf( __( '%s: ključ izvora koji je stablo je identifikator zapisa ili puna putanja.', 'connect-by-code' ), $label ) );
		}

		// A target of the shop (Targets) is known by its id alone: one the shop no longer has stays.
		$unknown = array_filter( array_diff( array_keys( $source['fields'] ), self::fields() ), static fn( $f ) => ! Targets::is( (string) $f ) );

		if ( $unknown ) {
			/* translators: 1: source label, 2: field names */
			self::fail( sprintf( __( '%1$s: nepoznata polja %2$s.', 'connect-by-code' ), $label, implode( ', ', $unknown ) ) );
		}

		// Stock rules that are incomplete or give one value two statuses are refused (Stock::check()).
		if ( is_array( $source['fields']['stock'] ?? null ) && isset( $source['fields']['stock']['mode'] ) ) {
			try {
				Stock::check( (array) ( $source['fields']['stock']['rules'] ?? array() ) );
			} catch ( \InvalidArgumentException $e ) {
				self::fail( $label . ': ' . $e->getMessage() );
			}
		}

		// Values in a field's place, in order (prefer: before its own key, fallback: after it): each a key of this or
		// another source, with its own processing and rules (records); the first valid value wins (Staging::fallback()).
		foreach ( $source['fields'] as $field => $spec ) {
			if ( ! is_array( $spec ) || array_is_list( $spec ) || ! array_intersect_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) ) {
				continue;
			}

			if ( in_array( $field, self::FIXED, true ) || ! is_string( $spec['path'] ?? null ) ) {
				/* translators: 1: source label, 2: field */
				self::fail( sprintf( __( '%1$s: polje %2$s ne može imati zamjenske vrijednosti (šifra, cijene, zaliha i kategorija ih nemaju; ostala polja samo uz jedan ključ).', 'connect-by-code' ), $label, $field ) );
			}

			foreach ( array( 'prefer', 'fallback' ) as $side ) {
				$list = $spec[ $side ] ?? array();

				if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
					$list = array( null );
				}

				foreach ( $list as $n => $candidate ) {
					if ( ! is_array( $candidate ) || array_is_list( $candidate ) || ! is_string( $candidate['path'] ?? null ) || '' === trim( $candidate['path'] ) || array_intersect_key( $candidate, array( 'prefer' => 1, 'fallback' => 1 ) ) ) {
						/* translators: 1: source label, 2: field */
						self::fail( sprintf( __( '%1$s: zamjenska vrijednost polja %2$s mora navesti ključ izvora.', 'connect-by-code' ), $label, $field ) );
					}

					$candidate['source'] = sanitize_key( (string) ( $candidate['source'] ?? $id ) );
					$list[ $n ]          = $candidate;
				}

				if ( $list ) {
					$source['fields'][ $field ][ $side ] = $list;
				} else {
					unset( $source['fields'][ $field ][ $side ] );
				}
			}
		}

		// A mapping's rules (records, Record_Rules): checked as they are kept; none left is no rules. A field of the shop is
		// checked as a list here (its type is the shop's: Field_Map::apply() checks it with the shop's targets).
		$ruled = static function ( string $field, $spec ) use ( $label ) {
			if ( ! is_array( $spec ) || ! array_key_exists( 'records', $spec ) ) {
				return $spec;
			}

			if ( in_array( $field, Record_Rules::NOT, true ) || array_is_list( $spec ) || ! is_string( $spec['path'] ?? null ) ) {
				/* translators: 1: source label, 2: field */
				self::fail( sprintf( __( '%1$s: polje %2$s ne može imati pravila obrade (pravila vrijede za polje koje se puni iz jednog ključa).', 'connect-by-code' ), $label, $field ) );
			}

			try {
				$rules = Record_Rules::check( $spec['records'], array(), Record_Rules::multi( self::targets()[ $field ] ?? array( 'gather' => true ) ) );
			} catch ( \InvalidArgumentException $e ) {
				self::fail( $label . ' (' . $field . '): ' . $e->getMessage() );
			}

			if ( $rules ) {
				$spec['records'] = $rules;
			} else {
				unset( $spec['records'] );
			}

			return $spec;
		};

		foreach ( $source['fields'] as $field => $spec ) {
			$spec = $ruled( (string) $field, $spec );

			foreach ( array( 'prefer', 'fallback' ) as $side ) {
				foreach ( (array) ( is_array( $spec ) ? ( $spec[ $side ] ?? array() ) : array() ) as $n => $candidate ) {
					$spec[ $side ][ $n ] = $ruled( (string) $field, $candidate );
				}
			}

			$source['fields'][ $field ] = $spec;
		}

		// Text of the values put in their place (replace: {"<SCI>": "{sci}"}): literal text, or the profile's variables.
		// The value's other processing (Normalizer): spaces, before and after, decimal, source_unit.
		$replace = array();
		$walk    = static function ( $spec ) use ( &$walk, &$replace, $label ): void {
			if ( ! is_array( $spec ) ) {
				return;
			}

			$units = array_merge( ...array_values( array_map( 'array_keys', Normalizer::UNITS ) ) );

			if ( ( isset( $spec['spaces'] ) && 'remove' !== $spec['spaces'] )
				|| ( isset( $spec['decimal'] ) && ! in_array( $spec['decimal'], self::DECIMALS, true ) )
				|| ( isset( $spec['source_unit'] ) && ! in_array( strtolower( (string) $spec['source_unit'] ), array_merge( array( '', 'value' ), $units ), true ) )
				|| array_filter( array_intersect_key( $spec, array( 'before' => 1, 'after' => 1 ) ), static fn( $v ) => ! is_string( $v ) )
				|| ( isset( $spec['vat_included'] ) && ! is_bool( $spec['vat_included'] ) )
				|| ( isset( $spec['vat_rate'] ) && ! ( is_numeric( $spec['vat_rate'] ) ? (float) $spec['vat_rate'] >= 0 && (float) $spec['vat_rate'] < 100 : is_string( $spec['vat_rate'] ) && '' !== $spec['vat_rate'] ) ) ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: obrada vrijednosti nije ispravna (razmaci, tekst prije i poslije, decimalni separator, mjerna jedinica ili PDV).', 'connect-by-code' ), $label ) );
			}

			if ( isset( $spec['replace'] ) ) {
				$map = $spec['replace'];

				if ( ! is_array( $map ) || ! $map || array_is_list( $map ) || array_filter( $map, static fn( $to, $from ) => ! is_string( $to ) || '' === (string) $from, ARRAY_FILTER_USE_BOTH ) ) {
					/* translators: %s: source label */
					self::fail( sprintf( __( '%s: zamjena vrijednosti (replace) mora biti popis tekst → tekst ili varijabla, npr. {"<SCI>": "{sci}"}.', 'connect-by-code' ), $label ) );
				}

				array_push( $replace, ...array_values( $map ) );
			}

			array_map( $walk, array_is_list( $spec ) ? $spec : array_filter( $spec, 'is_array' ) );
		};

		array_map( $walk, $source['fields'] );

		// The properties (attributes): where they go (to), names left out (skip) and names that go to a
		// global attribute the shop has (global: name => attr:ID, never made; not also a mapping of its own).
		$attrs = $source['fields']['attributes'] ?? array();

		foreach ( is_array( $attrs ) && array_is_list( $attrs ) ? $attrs : array( $attrs ) as $item ) {
			$skip   = is_array( $item ) ? ( $item['skip'] ?? array() ) : array();
			$global = is_array( $item ) ? ( $item['global'] ?? array() ) : array();

			if ( ! is_array( $item ) ) {
				continue;
			}

			if ( ( isset( $item['to'] ) && ! in_array( $item['to'], Normalizer::SPECS_TO, true ) )
				|| ! is_array( $skip ) || ! array_is_list( $skip ) || array_filter( $skip, static fn( $n ) => ! is_string( $n ) || '' === trim( $n ) )
				|| ! is_array( $global ) || ( $global && array_is_list( $global ) )
				|| array_filter( $global, static fn( $to, $name ) => ! is_string( $to ) || ! str_starts_with( $to, 'attr:' ) || '' === trim( (string) $name ) || isset( $source['fields'][ $to ] ), ARRAY_FILTER_USE_BOTH ) ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: postavke svojstava nisu ispravne (odredište, isključena svojstva ili globalni atributi; globalni atribut ne smije biti i zasebno mapiran).', 'connect-by-code' ), $label ) );
			}
		}

		foreach ( $source['replace'] as $key => $map ) {
			if ( '' === trim( (string) $key ) ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: zamjena vrijednosti (replace) navodi ključ feeda.', 'connect-by-code' ), $label ) );
			}

			$walk( array( 'replace' => $map ) );
		}

		preg_match_all( '/\{([a-z0-9_-]+)\}/', $source['url'] . wp_json_encode( $source['auth'] ) . wp_json_encode( $source['cert'] ) . implode( '', $replace ), $used );

		foreach ( array_unique( $used[1] ) as $name ) {
			if ( ! isset( $profile->vars[ $name ] ) ) {
				/* translators: 1: source label, 2: variable name */
				self::fail( sprintf( __( '%1$s koristi nepoznatu varijablu {%2$s}.', 'connect-by-code' ), $label, $name ) );
			}
		}

		return $source;
	}

	/**
	 * A source's hierarchy as the profile has it, checked: id, parent and name are keys of the feed
	 * (different ones), root empty or self.
	 *
	 * @return array{id: string, parent: string, name: string, root: string, drop: bool, label: bool}|array{}
	 */
	private static function tree( array $t, string $id ): array {
		if ( ! $t ) {
			return array();
		}

		$out = array(
			'id'     => trim( (string) ( $t['id'] ?? '' ) ),
			'parent' => trim( (string) ( $t['parent'] ?? '' ) ),
			'name'   => trim( (string) ( $t['name'] ?? '' ) ),
			'root'   => in_array( $t['root'] ?? '', array( 'empty', 'self' ), true ) ? (string) $t['root'] : 'empty',
			'drop'   => ! empty( $t['drop'] ),
			'label'  => ! empty( $t['label'] ),
		);

		if ( '' === $out['id'] || '' === $out['parent'] || '' === $out['name'] || count( array_unique( array( $out['id'], $out['parent'], $out['name'] ) ) ) < 3 ) {
			/* translators: %s: source id */
			self::fail( sprintf( __( 'Izvor "%s": stablo treba tri različita ključa: identifikator zapisa, identifikator roditelja i naziv.', 'connect-by-code' ), $id ) );
		}

		return $out;
	}

	/**
	 * The key a path of names is found by (a tree's full path, or the values of a composite key in
	 * order): levels as the categories take them (plain text, empty levels left out, as category_path),
	 * compared as identifiers are (case aside); '' for no level. Levels are joined by a character no
	 * name has, so two different paths never give one key.
	 *
	 * @param array $levels Names, top first.
	 */
	public static function path_key( array $levels ): string {
		$levels = array_values( array_filter( array_map( static fn( $v ) => is_scalar( $v ) ? \ConnectByCode\Import\Normalizer::plain( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $v ) ) : '', $levels ), 'strlen' ) );

		return $levels ? 'p:' . md5( mb_strtolower( implode( "\x1F", $levels ) ) ) : '';
	}

	/**
	 * Checks the sources' links and orders them: a link names another source of the profile and one
	 * of its keys, never the main source's own sku (that is the plain join: the link is left out),
	 * never the main source itself as the linked one, and the chain of links of every source ends at
	 * the main source or one joined by the main sku within MAX_DEPTH, so there is no cycle. Each
	 * source learns the keys its linked sources need of it (capture: source id => key, or path => keys
	 * for a tree's full path), read with its records; a parent comes before the sources linked to it.
	 * A source whose identifier is a tree's full path (PATH) is found by a path of the parent's values:
	 * a composite key (link.to a list of keys in order) or one key whose values are the levels.
	 *
	 * @param array[] $sources Checked sources, main first.
	 * @return array[]
	 */
	private static function links( array $sources ): array {
		$main = self::main( $sources );
		$by   = array_column( $sources, null, 'id' );

		foreach ( $sources as &$source ) {
			$link  = $source['link'];
			/* translators: %s: source id */
			$label = sprintf( __( 'Izvor "%s"', 'connect-by-code' ), $source['id'] );

			// A tree is reference data: found through a link, never joined to the products by sku.
			if ( ! $link && $source['tree'] ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s je stablo (hijerarhija): poveži ga s izvorom čiji ključ navodi njegove zapise.', 'connect-by-code' ), $label ) );
			}

			if ( ! $link ) {
				continue;
			}

			if ( $source['id'] === $main ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s je glavni izvor: on određuje proizvode i ne povezuje se s drugim izvorom.', 'connect-by-code' ), $label ) );
			}

			if ( ! isset( $by[ $link['source'] ] ) || $link['source'] === $source['id'] || array() === $link['to'] || '' === ( is_array( $link['to'] ) ? 'x' : trim( $link['to'] ) ) ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: povezani izvor ili njegov ključ nije ispravan.', 'connect-by-code' ), $label ) );
			}

			// A composite key (several keys in order) is a path: it finds a tree's records by their full path only.
			if ( is_array( $link['to'] ) && self::PATH !== $source['fields']['sku'] ) {
				/* translators: %s: source label */
				self::fail( sprintf( __( '%s: složeni ključ povezuje se samo s punom putanjom stabla.', 'connect-by-code' ), $label ) );
			}

			if ( $link['source'] === $main && $link['to'] === ( $by[ $main ]['fields']['sku'] ?? null ) ) {
				$source['link'] = array();
			}
		}
		unset( $source );

		$by = array_column( $sources, null, 'id' );

		foreach ( $sources as $source ) {
			$seen = array( $source['id'] => true );
			$at   = $source;

			while ( $at['link'] ) {
				$at = $by[ $at['link']['source'] ];

				if ( isset( $seen[ $at['id'] ] ) || count( $seen ) > self::MAX_DEPTH ) {
					/* translators: 1: source id, 2: most links in a row */
					self::fail( sprintf( __( 'Izvor "%1$s": veze izvora čine krug ili su duže od %2$d razina. Poveži izvor s glavnim izvorom ili izvorom koji je s njim povezan.', 'connect-by-code' ), $source['id'], self::MAX_DEPTH ) );
				}

				$seen[ $at['id'] ] = true;
			}
		}

		foreach ( $sources as &$source ) {
			$source['capture'] = array();

			foreach ( $sources as $other ) {
				// A tree's full path is found by a path of the parent's values (Profile::path_key()), another key by the value itself.
				if ( $other['link'] && $other['link']['source'] === $source['id'] ) {
					$source['capture'][ $other['id'] ] = self::PATH === $other['fields']['sku'] ? array( 'path' => (array) $other['link']['to'] ) : $other['link']['to'];
				}
			}
		}
		unset( $source );

		// Parents first, otherwise as they were (catalog first).
		$out  = array();
		$left = $sources;

		while ( $left ) {
			foreach ( $left as $i => $source ) {
				if ( ! $source['link'] || isset( $out[ $source['link']['source'] ] ) ) {
					$out[ $source['id'] ] = $source;
					unset( $left[ $i ] );
				}
			}
		}

		return array_values( $out );
	}

	/**
	 * Each field's chain of values (prefer, its own key, fallback) as the engine reads it: a source's
	 * own fields (own()) with the field's candidates in the sources they come from, as field~place
	 * (Staging::fallback() takes the first valid one). A candidate of a source the profile does not
	 * read (a group that is off, a source removed) is left out and the chain goes on without it; a
	 * chain of one value is the plain mapping. A source without a chain has no own, so its mapping
	 * (and its hash) stays what it was.
	 */
	private static function chains( array $sources ): array {
		$ids  = array_column( $sources, 'id' );
		$own  = array_combine( $ids, array_column( $sources, 'fields' ) );
		$seen = array();

		foreach ( $sources as $source ) {
			foreach ( $source['fields'] as $field => $spec ) {
				if ( ! is_array( $spec ) || ! array_intersect_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) ) ) {
					continue;
				}

				$plain = array_diff_key( $spec, array( 'prefer' => 1, 'fallback' => 1 ) );
				$chain = array_merge( (array) ( $spec['prefer'] ?? array() ), array( array( 'source' => $source['id'] ) + $plain ), (array) ( $spec['fallback'] ?? array() ) );

				foreach ( $chain as $candidate ) {
					$from = $candidate['source'];

					if ( $from !== $source['id'] && isset( $own[ $from ][ $field ] ) ) {
						/* translators: 1: field, 2: source id */
						self::fail( sprintf( __( 'Polje %1$s izvor "%2$s" mapira i sam: jedno polje ima jedan lanac vrijednosti.', 'connect-by-code' ), $field, $from ) );
					}
				}

				if ( isset( $seen[ $field ] ) ) {
					/* translators: %s: field */
					self::fail( sprintf( __( 'Polje %s ima zamjenske vrijednosti u dva izvora: jedno polje ima jedan lanac vrijednosti.', 'connect-by-code' ), $field ) );
				}

				$seen[ $field ] = true;
				$chain          = array_values( array_filter( $chain, static fn( $c ) => in_array( $c['source'], $ids, true ) ) );

				unset( $own[ $source['id'] ][ $field ] );

				foreach ( $chain as $place => $candidate ) {
					$name                                   = 1 === count( $chain ) ? $field : $field . self::CHAIN . $place;
					$own[ $candidate['source'] ][ $name ] = array_diff_key( $candidate, array( 'source' => 1 ) );
				}
			}
		}

		foreach ( $sources as &$source ) {
			if ( $own[ $source['id'] ] !== $source['fields'] ) {
				$source['own'] = $own[ $source['id'] ];
			}
		}
		unset( $source );

		return $sources;
	}

	/** What a source's records give as the engine reads them: its fields, with the chains' candidates (chains()). */
	public static function own( array $source ): array {
		return (array) ( $source['own'] ?? $source['fields'] );
	}

	/** A field without its place in a chain (description~1 → description). */
	public static function base( string $field ): string {
		return (string) preg_replace( '/' . self::CHAIN . '\d+$/', '', $field );
	}

	/**
	 * The sources linked to $id, directly or through others (what depends on it).
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 * @return string[]
	 */
	public static function dependents( array $sources, string $id ): array {
		$out  = array();
		$more = array( $id );

		while ( $more ) {
			$parent = array_shift( $more );

			foreach ( $sources as $source ) {
				if ( ( $source['link']['source'] ?? '' ) === $parent && ! in_array( $source['id'], $out, true ) && $source['id'] !== $id ) {
					$out[]  = (string) $source['id'];
					$more[] = (string) $source['id'];
				}
			}
		}

		return $out;
	}

	/**
	 * Replaces {var} with the variable's value; URL-encodes values when the template is a URL with
	 * the variable in its query string. A variable that holds a whole URL is inserted as is; one the
	 * template follows with "/" loses its own trailing "/" (a base address typed with or without it).
	 */
	public function expand( string $template, bool $url = false ): string {
		return (string) preg_replace_callback(
			'/\{([a-z0-9_-]+)\}(?=(\/)?)/',
			function ( array $m ) use ( $template, $url ): string {
				$value = $this->values[ $m[1] ] ?? $m[0];
				$value = '/' === ( $m[2] ?? '' ) ? rtrim( $value, '/' ) : $value;

				if ( ! $url || 0 === strpos( $template, $m[0] ) ) {
					return $value;
				}

				return rawurlencode( $value );
			},
			$template
		);
	}

	/** Whether every variable of a template has a value (an optional one left empty has none). */
	public function filled( string $template ): bool {
		preg_match_all( '/\{([a-z0-9_-]+)\}/', $template, $used );

		return ! array_filter( $used[1], fn( $name ) => '' === ( $this->values[ $name ] ?? '' ) );
	}

	/**
	 * Whether step 3 may create a product from a staged row: it has a sku and a name, and came from
	 * every source in require_sources (a price list alone never creates products).
	 */
	public function creatable( array $data ): bool {
		if ( '' === (string) ( $data['sku'] ?? '' ) || '' === (string) ( $data['name'] ?? '' ) ) {
			return false;
		}

		return ! array_diff( $this->require_sources, (array) ( $data['_sources'] ?? array() ) );
	}

	/**
	 * The normalized fields a source may map, by stable id (the keys of a source's "fields"), in the
	 * order the suggestion ranks them. One place for what the mapping, the normalizer, staging and
	 * the writers share; each keeps its own rules for what a field means.
	 *
	 *   label     the field's name (a kept rule shows it)
	 *   group     menu group of its choices
	 *   type      how a value is read (Normalizer): id, gtin, text, html, price, quantity,
	 *             availability, levels, tags, shipping, weight, dimension, url, urls, pairs, number,
	 *             email, choice, bool
	 *   part      offer (the bulk price and stock path, its own hash) or content (WC_Product::save)
	 *   gather    values from repeated rows of one sku are collected, not replaced (Staging)
	 *   choices   "Uvozi kao": choice id => [label, more than one key may take it]; none: the field
	 *             is filled with another one (in_stock with stock)
	 *   required  what the mapping misses when no source fills it ('' when not required)
	 *   names     feed names the suggestion matches, best first (Detector)
	 *   kinds     kinds of detected values the suggestion accepts (Detector)
	 *   license   licence capability a target needs: '' every plan, acf, taxonomies (Targets::allowed())
	 *   note      a field no longer offered: a mapping that has it shows it as a rule to correct (Field_Map)
	 *   values, write   the shop's own targets only (Targets::found())
	 *
	 * With $shop also the targets the shop defines (attributes, taxonomies, ACF, meta: Targets),
	 * found once per request and only by those who need them, never on the price and stock path.
	 *
	 * @return array<string, array{label: string, group: string, type: string, part: string, gather: bool, choices: array, required: string, names: string[], kinds: string[], license: string, note: string, values: array, write: array}>
	 */
	public static function targets( bool $shop = false ): array {
		static $cache = array();

		$locale            = determine_locale();
		$cache[ $locale ] ??= self::registry();

		return $shop ? $cache[ $locale ] + Targets::found( array( self::class, 'target' ) ) : $cache[ $locale ];
	}

	/**
	 * One target of the registry with its defaults (see targets()).
	 *
	 * @param array $extra Any other key.
	 */
	public static function target( string $label, string $group, string $type, array $choices, array $names = array(), array $kinds = array(), array $extra = array() ): array {
		return array_merge(
			array(
				'label'    => $label,
				'group'    => $group,
				'type'     => $type,
				'part'     => 'content',
				'gather'   => false,
				'choices'  => $choices,
				'required' => '',
				'names'    => $names,
				'kinds'    => $kinds,
				'license'  => '',
				'note'     => '',
				'values'   => array(),
				'write'    => array(),
			),
			$extra
		);
	}

	/**
	 * The fields the plugin knows itself (targets()). A WooCommerce field is named as the product
	 * screen names it, in WooCommerce's text domain (there is no public API for these labels); a
	 * taxonomy by its registered labels. The cost and the recommended price are the plugin's own
	 * (the supplier's offer, not a WooCommerce price). The category is not a choice of the mapping:
	 * its keys are set with the categories (Field_Map keeps them).
	 */
	private static function registry(): array {
		$tax     = static fn( string $taxonomy, string $label, string $fallback ) => taxonomy_exists( $taxonomy ) ? (string) get_taxonomy( $taxonomy )->labels->{$label} : $fallback;
		$product = __( 'Product', 'woocommerce' );
		$stock   = __( 'Inventory', 'woocommerce' );
		$offer   = __( 'Podaci ponude (Connect by CODE.)', 'connect-by-code' );
		$size    = __( 'Shipping', 'woocommerce' );
		$more    = __( 'Attributes', 'woocommerce' );
		/* translators: %s: WooCommerce's "Images" */
		$photo   = sprintf( __( '%s (uvoz u pripremi)', 'connect-by-code' ), __( 'Images', 'woocommerce' ) );
		$number  = array( 'int', 'decimal' );
		$field   = array( self::class, 'target' );
		$brand   = $tax( 'product_brand', 'singular_name', __( 'Brand', 'woocommerce' ) );
		$tags    = $tax( 'product_tag', 'name', __( 'Tags', 'woocommerce' ) );
		$label   = array(
			'sku'               => __( 'SKU', 'woocommerce' ),
			'ean'               => __( 'GTIN, UPC, EAN, or ISBN', 'woocommerce' ),
			'name'              => __( 'Product name', 'woocommerce' ),
			'description'       => __( 'Product description', 'woocommerce' ),
			'short_description' => __( 'Product short description', 'woocommerce' ),
			'stock'             => __( 'Quantity', 'woocommerce' ),
			'weight'            => __( 'Weight', 'woocommerce' ),
			'length'            => __( 'Length', 'woocommerce' ),
			'width'             => __( 'Width', 'woocommerce' ),
			'height'            => __( 'Height', 'woocommerce' ),
			'shipping_class'    => __( 'Shipping class', 'woocommerce' ),
			'image'             => __( 'Product image', 'woocommerce' ),
			'gallery'           => __( 'Product gallery', 'woocommerce' ),
		);

		return array(
			'sku'           => $field( $label['sku'], $stock, 'id', array( 'sku' => array( $label['sku'], false ) ), array( 'sku', 'izdelekid', 'productcode', 'wic', 'key', 'sifra', 'itemcode', 'productid', 'articleid', 'artikl', 'partno', 'code', 'id' ), array( 'text', 'int', 'ean' ) ),
			'ean'           => $field( $label['ean'], $stock, 'gtin', array( 'ean' => array( $label['ean'], false ) ), array( 'ean', 'bar', 'barcode', 'gtin', 'ean13', 'upc', 'eancode', 'crtnikod' ), array( 'ean' ) ),
			'name'          => $field( $label['name'], $product, 'text', array( 'name' => array( $label['name'], false ) ), array( 'name', 'naziv', 'izdelekime', 'ime', 'title', 'productname', 'nazivproizvoda', 'productdescription', 'description' ), array( 'text' ), array( 'required' => __( 'naziv proizvoda', 'connect-by-code' ) ) ),
			'description'   => $field( $label['description'], $product, 'html', array( 'description' => array( $label['description'], false ) ), array( 'longdescription', 'opis', 'description', 'marketinginfo', 'dugiopis', 'fulldescription', 'body', 'details' ), array( 'text', 'html' ) ),
			'short_description' => $field( $label['short_description'], $product, 'html', array( 'short_description' => array( $label['short_description'], false ) ), array( 'shortdescription', 'kratkiopis', 'shortdesc', 'excerpt', 'summary', 'sazetak', 'intro' ), array( 'text', 'html' ) ),
			'brand'         => $field( $brand, $product, 'text', array( 'brand' => array( $brand, false ) ), array( 'brand', 'brend', 'blagovnaznamka', 'znamka', 'vendor', 'vendorname', 'trademark', 'manufacturer', 'manufacturername', 'proizvodjac', 'proizvodac', 'marka' ), array( 'text' ) ),
			'category_path' => $field(
				$tax( 'product_cat', 'name', __( 'Categories', 'woocommerce' ) ),
				$product,
				'levels',
				array(),
				array( 'kategorija', 'category', 'categoryname', 'productcategory', 'producttype', 'maincategory', 'group', 'groupname', 'grupa', 'skupina', 'vrsta', 'type' ),
				array( 'text' )
			),
			// Display names of the category's levels from a tree source (tree.label): the path stays the category's identity.
			'category_label' => $field( __( 'Prikazni nazivi kategorija', 'connect-by-code' ), $product, 'levels', array(), array(), array(), array( 'note' => __( 'nazivi razina iz stabla kategorija; identitet kategorije ostaje putanja', 'connect-by-code' ) ) ),
			'tags'          => $field( $tags, $product, 'tags', array( 'tag' => array( $tags, true ) ), array( 'tags', 'tag', 'oznake', 'oznaka', 'keywords', 'kljucnerijeci' ), array( 'text' ), array( 'gather' => true ) ),
			'cost'          => $field( __( 'Nabavna cijena', 'connect-by-code' ), $offer, 'price', array( 'cost' => array( __( 'Nabavna cijena', 'connect-by-code' ), false ) ), array( 'nabavnacena', 'nabavnacijena', 'cost', 'myprice', 'dc', 'nabavna', 'purchaseprice', 'netprice', 'dealerprice', 'vpc', 'sp', 'price', 'cijena', 'cena', 'unitprice', 'baseprice' ), $number, array( 'part' => 'offer', 'required' => __( 'nabavnu cijenu', 'connect-by-code' ) ) ),
			// Stored without VAT once the mapping says whether it includes VAT; what it does is the supplier's pricing (Pricing).
			'msrp'          => $field( __( 'Preporučena prodajna cijena', 'connect-by-code' ), $offer, 'price', array( 'msrp' => array( __( 'Preporučena prodajna cijena', 'connect-by-code' ), false ) ), array( 'msrp', 'rrp', 'retailprice', 'recommendedretailprice', 'preporucenacijena', 'mpc', 'ppc' ), $number, array( 'part' => 'offer', 'note' => __( 'koristi se prema pravilima cijene na kartici Ponuda', 'connect-by-code' ) ) ),
			// The currency of the record's prices (ISO code): checked against the shop's, converted only by a typed rate.
			'currency'      => $field( __( 'Valuta cijena', 'connect-by-code' ), $offer, 'currency', array( 'currency' => array( __( 'Valuta cijena', 'connect-by-code' ), false ) ), array( 'currency', 'currencycode', 'valuta', 'curr' ), array( 'text' ), array( 'part' => 'offer', 'note' => __( 'troslovna oznaka (EUR, USD); druga valuta od valute trgovine traži tečaj', 'connect-by-code' ) ) ),
			'stock'         => $field( $label['stock'], $stock, 'quantity', array( 'stock' => array( $label['stock'], false ) ), array( 'zaloga', 'zaliha', 'stock', 'kolicina', 'quantity', 'qty', 'avail', 'quantityavailable', 'stanje', 'onhand' ), array( 'int' ), array( 'part' => 'offer', 'required' => __( 'količinu', 'connect-by-code' ) ) ),
			'in_stock'      => $field( __( 'Stock status', 'woocommerce' ), $stock, 'availability', array(), array( 'availability', 'availabilitystatus', 'dostupnost', 'raspolozivost', 'instock', 'available' ), array( 'text', 'bool' ), array( 'part' => 'offer' ) ),
			'weight'        => $field( $label['weight'], $size, 'weight', array( 'weight' => array( $label['weight'], false ) ) ),
			'length'        => $field( $label['length'], $size, 'dimension', array( 'length' => array( $label['length'], false ) ) ),
			'width'         => $field( $label['width'], $size, 'dimension', array( 'width' => array( $label['width'], false ) ) ),
			'height'        => $field( $label['height'], $size, 'dimension', array( 'height' => array( $label['height'], false ) ) ),
			'shipping_class' => $field( $label['shipping_class'], $size, 'shipping', array( 'shipping_class' => array( $label['shipping_class'], false ) ), array( 'shippingclass', 'klasadostave', 'deliveryclass', 'shippinggroup' ), array( 'text' ) ),
			// Photos come in step 9: until then they are read and staged, not written to the shop.
			'image'         => $field( $label['image'], $photo, 'url', array( 'image' => array( $label['image'], false ) ), array( 'image', 'mainimage', 'featuredimage', 'slika', 'slikavelika', 'glavnaslika', 'picture', 'pictureurl', 'pictureurlhighresolution', 'imageurl', 'photo', 'foto', 'img' ), array( 'image', 'url' ) ),
			'gallery'       => $field( $label['gallery'], $photo, 'urls', array( 'gallery' => array( $label['gallery'], true ) ), array( 'gallery', 'galerija', 'images', 'slike', 'dodatneslike', 'dodatnaslika', 'additionalimages', 'moreimages', 'pictures', 'photos' ), array( 'image', 'url' ), array( 'gather' => true ) ),
			// The first mapping of photos (one list): kept where a mapping has it, no longer offered.
			'images'        => $field( __( 'Images', 'woocommerce' ), $photo, 'urls', array(), array(), array(), array( 'gather' => true, 'note' => __( 'prvi oblik: prva je slika proizvoda, ostale galerija', 'connect-by-code' ) ) ),
			'attributes'    => $field( __( 'Lokalna svojstva', 'connect-by-code' ), $more, 'pairs', array( 'attribute' => array( __( 'Svojstva proizvoda', 'connect-by-code' ), true ) ), array( 'lastnost', 'dodatnelastnosti', 'attributes', 'attribute', 'attrlist', 'property', 'properties', 'specs', 'specifications', 'parametri', 'svojstva' ), array( 'pairs' ), array( 'gather' => true ) ),
		);
	}

	/**
	 * Ids of the fields whose $key is $value, or of every field.
	 *
	 * @param mixed $value Compared strictly.
	 * @return string[]
	 */
	public static function fields( string $key = '', $value = true ): array {
		$targets = self::targets();

		return '' === $key ? array_keys( $targets ) : array_keys( array_filter( $targets, static fn( $t ) => $t[ $key ] === $value ) );
	}

	/**
	 * Id of the main source: the first catalog, or the first source. It gives the sku; every other
	 * source is joined to it by its own identifier (sku spec), or, with a link, to a key of another
	 * source (links()).
	 *
	 * @param array[] $sources Sources as in the profile JSON.
	 */
	public static function main( array $sources ): string {
		foreach ( $sources as $source ) {
			if ( 'price_stock' !== ( $source['role'] ?? 'catalog' ) ) {
				return (string) $source['id'];
			}
		}

		return (string) ( $sources[0]['id'] ?? '' );
	}

	/**
	 * @return string[] Ids of catalog sources: a row they no longer list has left the feed.
	 */
	public function catalog_sources(): array {
		return array_column( array_filter( $this->sources, static fn( $s ) => 'catalog' === $s['role'] && ! $s['link'] ), 'id' );
	}

	public function source_by_id( string $id ): ?array {
		foreach ( $this->sources as $source ) {
			if ( $source['id'] === $id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * @return string[] Names of variables that have no value yet (those of a group that is off are not asked for).
	 */
	public function missing_vars(): array {
		return array_keys( array_filter( $this->values, fn( $v, $name ) => '' === $v && ! $this->vars[ $name ]['optional'] && ( '' === $this->vars[ $name ]['group'] || ! empty( $this->groups[ $this->vars[ $name ]['group'] ]['enabled'] ) ), ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * Groups of sources (groups: id => {label, hint, optional, enabled}), the same for a template and a
	 * supplier's own profile: a source or a variable names its group (group). A group that is not
	 * optional is always on; an optional one is on while enabled (a template says how it starts). The
	 * sources of a group that is off wait in it (groups.id.sources), out of the profile: nothing reads,
	 * maps, joins or fetches them, and turned on again they come back as they were.
	 *
	 * @param array                $data A profile.
	 * @param array<string, mixed> $on   Optional groups turned on or off (truthy or not); others stay as they are.
	 */
	public static function settle( array $data, array $on = array() ): array {
		if ( empty( $data['groups'] ) || ! is_array( $data['groups'] ) ) {
			return $data;
		}

		$sources = array_values( (array) ( $data['sources'] ?? array() ) );

		foreach ( $data['groups'] as $name => &$group ) {
			$group = (array) $group;

			if ( ! empty( $group['optional'] ) && array_key_exists( $name, $on ) ) {
				$group['enabled'] = (bool) $on[ $name ];
			}

			array_push( $sources, ...array_values( (array) ( $group['sources'] ?? array() ) ) );
			unset( $group['sources'] );
		}
		unset( $group );

		$data['sources'] = array();

		foreach ( $sources as $source ) {
			$name = (string) ( $source['group'] ?? '' );

			if ( isset( $data['groups'][ $name ] ) && ! self::on( $data['groups'][ $name ] ) ) {
				$data['groups'][ $name ]['sources'][] = $source;
			} else {
				$data['sources'][] = $source;
			}
		}

		return $data;
	}

	/** Whether a group is on: one that is not optional always is. */
	public static function on( array $group ): bool {
		return empty( $group['optional'] ) || ! array_key_exists( 'enabled', $group ) || ! empty( $group['enabled'] );
	}

	/**
	 * @throws \InvalidArgumentException Always.
	 */
	private static function fail( string $message ): void {
		throw new \InvalidArgumentException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where shown.
	}
}
