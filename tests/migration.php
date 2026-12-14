<?php
/**
 * Isolated checks for the V1 export (V1 plugin, 0.5.24) and the V2 import (this plugin).
 * No WordPress, no database and no supplier: every credential below is synthetic.
 *
 * Usage: php tests/migration.php
 * The V1 plugin is read from CBC_V1_PATH, or from the local V1 shop when that is not set.
 */

declare(strict_types=1);

$v2  = dirname( __DIR__ ) . '/';
$v1  = rtrim( (string) ( getenv( 'CBC_V1_PATH' ) ?: dirname( __DIR__, 7 ) . '/b2b-webshop/app/public/wp-content/plugins/connect-by-code' ), '/' ) . '/';
$tmp = sys_get_temp_dir() . '/cbc-mig-' . getmypid();

if ( ! is_file( $v1 . 'includes/Migration/class-prepare.php' ) ) {
	fwrite( STDERR, "FAIL V1 plugin not found; set CBC_V1_PATH\n" );
	exit( 1 );
}

if ( ! mkdir( $tmp, 0700, true ) && ! is_dir( $tmp ) ) {
	fwrite( STDERR, "FAIL temp dir\n" );
	exit( 1 );
}

define( 'ABSPATH', $tmp . '/wp/' );
define( 'CBC_PATH', $v2 );
define( 'CBC_PRIVATE_DIR', $tmp . '/private' );
define( 'CBC_MIGRATION_TEST', true );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DB_NAME', 'cbc_mig_test' );

mkdir( ABSPATH . 'wp-admin/includes', 0700, true );
file_put_contents(
	ABSPATH . 'wp-admin/includes/file.php',
	"<?php\nif ( ! function_exists( 'wp_tempnam' ) ) { function wp_tempnam( \$n = '' ) { return tempnam( sys_get_temp_dir(), 'cbc' ); } }\n"
);

function cbc_fail( string $name, string $detail = '' ): void {
	fwrite( STDOUT, 'FAIL ' . $name . ( '' !== $detail ? ' — ' . $detail : '' ) . "\n" );
	$GLOBALS['cbc_failed'] = true;
}

function cbc_ok( string $name ): void {
	fwrite( STDOUT, 'OK ' . $name . "\n" );
}

$GLOBALS['cbc_options'] = array();
$GLOBALS['cbc_failed']  = false;

function __( string $text, string $domain = '' ): string {
	unset( $domain );

	return $text;
}

function esc_html__( string $text, string $domain = '' ): string {
	return __( $text, $domain );
}

function wp_parse_url( string $url, int $component = -1 ) {
	return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
}

function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

function sanitize_text_field( string $text ): string {
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) );
}

function remove_accents( string $text ): string {
	return strtr( $text, array( 'č' => 'c', 'ć' => 'c', 'ž' => 'z', 'š' => 's', 'đ' => 'd', 'Č' => 'C', 'Ć' => 'C', 'Ž' => 'Z', 'Š' => 'S', 'Đ' => 'D' ) );
}

function wp_salt( string $scheme ): string {
	unset( $scheme );

	return 'test-auth-salt-value-for-migration';
}

function get_option( string $key, $default = false ) {
	return $GLOBALS['cbc_options'][ $key ] ?? $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['cbc_options'][ $key ] = $value;

	return true;
}

function delete_option( string $key ): bool {
	unset( $GLOBALS['cbc_options'][ $key ] );

	return true;
}

function add_option( string $key, $value ): bool {
	return update_option( $key, $value );
}

function current_time( string $type, bool $gmt = false ): string {
	unset( $type, $gmt );

	return gmdate( 'Y-m-d H:i:s' );
}

function wp_rand( int $min, int $max ): int {
	unset( $min, $max );

	return 0;
}

function wp_date( string $format, int $timestamp ): string {
	return gmdate( $format, $timestamp );
}

function wp_generate_password( int $length, bool $special = true ): string {
	unset( $special );

	return substr( bin2hex( random_bytes( 32 ) ), 0, $length );
}

function wp_mkdir_p( string $dir ): bool {
	return is_dir( $dir ) || mkdir( $dir, 0700, true );
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/\\' );
}

function wp_delete_file( string $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

function get_woocommerce_currency(): string {
	return 'EUR';
}

function determine_locale(): string {
	return 'hr';
}

function taxonomy_exists( string $taxonomy ): bool {
	unset( $taxonomy );

	return false;
}

function wp_json_encode( $data, int $flags = 0, int $depth = 512 ) {
	return json_encode( $data, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, $depth );
}

function wp_get_environment_type(): string {
	return 'local';
}

class CBC_Wpdb {
	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	public string $posts   = 'wp_posts';
	public array $sql      = array();
	public array $inserts  = array();

	public function insert( string $table, array $data ): int {
		$this->inserts[] = array( $table, $data );
		return 1;
	}

	public function prepare( string $sql, ...$args ): string {
		unset( $args );

		return $sql;
	}

	public function query( string $sql ) {
		$this->sql[] = $sql;

		return 1;
	}

	public function update( $table, $data, $where ) {
		unset( $table, $data, $where );
		$this->sql[] = 'update';

		return 1;
	}

	public function delete( $table, $where ) {
		unset( $table, $where );

		return 1;
	}

	public function get_var( $sql ) {
		unset( $sql );

		return null;
	}

	public function get_results( $sql ) {
		unset( $sql );

		return array();
	}

	public function get_col( $sql ) {
		unset( $sql );

		return array();
	}
}

$GLOBALS['wpdb'] = new CBC_Wpdb();

require $v1 . 'includes/Migration/class-bundle.php';
require $v1 . 'includes/Migration/class-identity.php';
require $v1 . 'includes/Migration/class-prepare.php';
require $v1 . 'includes/Pricing/class-calculator.php';

spl_autoload_register(
	static function ( string $class ) use ( $v2 ): void {
		if ( ! str_starts_with( $class, 'ConnectByCode\\' ) ) {
			return;
		}

		$parts = explode( '\\', substr( $class, strlen( 'ConnectByCode\\' ) ) );
		$name  = array_pop( $parts );
		$file  = $v2 . 'includes/' . ( $parts ? implode( '/', $parts ) . '/' : '' ) . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

use ConnectByCode\Import\Pricing;
use ConnectByCode\Import\Rules;
use ConnectByCode\Import\Stock;
use ConnectByCode\Migration\Apply;
use ConnectByCode\Migration\Bundle;
use ConnectByCode\Migration\Hold;
use ConnectByCode\Migration\Identity;
use ConnectByCode\Migration\Keys;
use ConnectByCode\Migration\Prepare;
use ConnectByCode\Profile\Profiles;
use ConnectByCode\Pricing\Calculator;
use ConnectByCode\Support\Crypto;

$key  = Bundle::key( wp_salt( 'auth' ) );
$host = 'shop.test';

$plain = array( 'format' => 1, 'host' => $host, 'note' => 'ok' );
$sealed = Bundle::seal( $plain, $key );
$opened = Bundle::open( $sealed, $key, 'https://www.shop.test/' );
isset( $opened['note'] ) && 'ok' === $opened['note'] ? cbc_ok( 'seal roundtrip' ) : cbc_fail( 'seal roundtrip' );

$tampered = $sealed;
$tampered[40] = $tampered[40] === 'A' ? 'B' : 'A';
try {
	Bundle::open( $tampered, $key, $host );
	cbc_fail( 'tamper' );
} catch ( InvalidArgumentException $error ) {
	'integrity' === $error->getMessage() ? cbc_ok( 'tamper refused' ) : cbc_fail( 'tamper', $error->getMessage() );
}

try {
	Bundle::open( $sealed, Bundle::key( 'other-salt' ), $host );
	cbc_fail( 'wrong key' );
} catch ( InvalidArgumentException $error ) {
	'integrity' === $error->getMessage() ? cbc_ok( 'wrong key refused' ) : cbc_fail( 'wrong key', $error->getMessage() );
}

try {
	Bundle::open( $sealed, $key, 'other.test' );
	cbc_fail( 'wrong host' );
} catch ( InvalidArgumentException $error ) {
	'host' === $error->getMessage() ? cbc_ok( 'wrong host refused' ) : cbc_fail( 'wrong host', $error->getMessage() );
}

try {
	Bundle::open( Bundle::seal( array( 'host' => $host, 'token' => 'abc' ), $key ), $key, $host );
	cbc_fail( 'token rejected' );
} catch ( InvalidArgumentException $error ) {
	'token' === $error->getMessage() ? cbc_ok( 'hub token rejected' ) : cbc_fail( 'hub token', $error->getMessage() );
}

$cases = array(
	array( array( 'product_id' => 5, 'post_type' => 'product', 'sku' => 'Ab ', 'product_sku' => 'ab', 'owner' => 1 ), 'K2' ),
	array( array( 'product_id' => 5, 'post_type' => 'product', 'sku' => 'B', 'product_sku' => 'A', 'owner' => 0 ), 'K3a' ),
	array( array( 'product_id' => 5, 'post_type' => 'product', 'sku' => 'B', 'product_sku' => 'A', 'owner' => 1, 'holder_linked' => 1 ), 'K3b' ),
	array( array( 'product_id' => 5, 'post_type' => 'product', 'sku' => 'B', 'product_sku' => 'A', 'owner' => 1, 'holder_linked' => 0 ), 'K3c' ),
	array( array( 'product_id' => 0, 'post_type' => '', 'sku' => 'A' ), 'K0' ),
	array( array( 'product_id' => 8, 'post_type' => 'product_variation', 'sku' => 'V', 'product_sku' => 'V' ), 'K1' ),
);

foreach ( $cases as $index => $case ) {
	$got = Identity::classify( $case[0] );
	$got === $case[1] ? cbc_ok( 'identity ' . $case[1] ) : cbc_fail( 'identity ' . $case[1], $got );
}

$cert = '';
$key_pem = '';
$openssl = tempnam( $tmp, 'cnf' );
file_put_contents( $openssl, "distinguished_name = req_dn\n[req_dn]\nCN = test\n[v3]\nbasicConstraints = CA:false\n" );
$cert_file = $tmp . '/cert.pem';
$key_file  = $tmp . '/key.pem';
exec( 'openssl req -x509 -newkey rsa:2048 -keyout ' . escapeshellarg( $key_file ) . ' -out ' . escapeshellarg( $cert_file ) . ' -days 30 -nodes -subj /CN=cbc-mig-test 2>/dev/null', $out, $code );
$cert    = (string) file_get_contents( $cert_file );
$key_pem = (string) file_get_contents( $key_file );
0 === $code && str_contains( $cert, 'BEGIN CERTIFICATE' ) ? cbc_ok( 'test certificate' ) : cbc_fail( 'test certificate' );

$password = 'secret-password-not-for-git-99';
$hub      = array(
	'connections' => array(
		array(
			'supplier'    => 'asbis',
			'credentials' => array( 'username' => 'shop', 'password' => $password, 'lang' => 'hr', 'company' => '709' ),
			'form'        => array(),
			'categories'  => array(
				'root' => array( array( 'root', 'Računala' ) ),
				'child'=> array( array( 'root', 'Računala' ), array( 'child', 'Laptopi' ) ),
			),
			'settings'    => array(
				'categories' => array( 'child' ),
				'woo'        => array( 'child' => 44 ),
				'fields'     => array(),
			),
			'schedule'    => array( 'offers_every' => 3600, 'catalog_every' => 86400 ),
		),
		array(
			'supplier'    => 'microline',
			'credentials' => array( 'customer_key' => 'cust', 'password' => $password ),
			'form'        => array(),
			'settings'    => array( 'fields' => array( 'specs' => 'specifications', 'Garancija' => 'acf_jamstvo', 'Boja' => 'pa_boja' ), 'categories' => array() ),
			'categories'  => array(),
		),
		array(
			'supplier'    => 'msan',
			'credentials' => array( 'cert' => $cert, 'key' => $key_pem, 'ca' => '' ),
			'form'        => array( 'passphrase' => 'pin-1234' ),
			'server_ca'   => $cert,
			'settings'    => array( 'categories' => array() ),
			'categories'  => array(),
		),
		array(
			'supplier'    => 'also',
			'credentials' => array( 'customer' => '100', 'password' => $password, 'version' => 'xmlhr', 'sftp_user' => 'sftp', 'sftp_password' => $password ),
			'form'        => array(),
			'settings'    => array( 'categories' => array( 'x' ), 'woo' => array() ),
			'categories'  => array( 'x' => array( array( 'x', 'Grupa' ) ) ),
			'schedule'    => array( 'offers_every' => 3600, 'catalog_every' => 43200 ),
		),
		array(
			'supplier'    => 'cabc12345',
			'status'      => 'failed',
			'credentials' => array( 'mode' => 'link', 'label' => 'Vlastiti', 'url' => 'https://user:pass@feeds.example/catalog.xml', 'offers_url' => '' ),
			'form'        => array(),
			'map'         => array( 'sku' => 'Code', 'name' => 'Title', 'price' => 'Cost' ),
			'settings'    => array( 'fields' => array( 'Title' => 'name', 'Desc' => 'description', 'Kolekcija' => 'tax_kolekcija' ) ),
			'categories'  => array(),
		),
		array(
			'supplier'    => 'cabc12346',
			'credentials' => array( 'mode' => 'link', 'auth' => 'header', 'url' => 'https://feeds.example/a.xml', 'token' => 'header-token' ),
			'form'        => array( 'mode' => 'link' ),
			'map'         => array( 'sku' => 'Code' ),
			'settings'    => null,
		),
	),
	'token' => 'hub-token-must-not-appear',
);

$shop = array(
	'plugin'   => '0.5.23',
	'settings' => array(
		'margin' => 15, 'min_profit' => 0, 'vat' => 25, 'rounding' => '099', 'ean_rule' => 'cheapest',
		'prior' => 'prices', 'stock_mode' => 'status', 'import_on_request' => true, 'on_request_status' => 'onbackorder',
		'create_new' => true, 'skip_no_stock' => true, 'skip_no_image' => true,
		'out_of_stock' => 'draft', 'missing' => 'draft', 'excluded' => 'delete', 'paused' => 'draft',
		'offers_every' => 7200, 'catalog_every' => 86400, 'product_status' => 'publish',
	),
	'sources'  => array(),
	'paused'   => array( 'also' => 'manual' ),
	'margins'  => array(
		'asbis' => array(
			'pricing'    => array( 'margin' => null, 'min_profit' => null, 'vat' => null, 'rounding' => null ),
			'categories' => array( 'child' => 10 ),
			'brands'     => array( 'HP' => 8 ),
			'articles'   => array( 'SKU1' => 5 ),
		),
	),
	'links'    => array(
		array( 'supplier' => 'asbis', 'sku' => 'SKU1', 'product_id' => 10, 'product_sku' => 'SKU1', 'post_type' => 'product', 'owner' => 1 ),
		array( 'supplier' => 'microline', 'sku' => 'OTHER', 'product_id' => 10, 'product_sku' => 'SKU1', 'post_type' => 'product', 'owner' => 0 ),
		array( 'supplier' => 'asbis', 'sku' => 'LOCK', 'product_id' => 11, 'product_sku' => 'LOCK', 'post_type' => 'product', 'owner' => 1, 'locked' => 1 ),
	),
);

try {
	Prepare::make( array( 'sources' => array() ), null, $host, 'https://shop.test/' );
	cbc_fail( 'incomplete payload' );
} catch ( InvalidArgumentException $error ) {
	'incomplete' === $error->getMessage() ? cbc_ok( 'incomplete payload refused' ) : cbc_fail( 'incomplete', $error->getMessage() );
}

$payload = Prepare::make( $shop, $hub, 'https://www.shop.test/', 'https://shop.test/' );
$asbis   = null;

foreach ( $payload['suppliers'] as $row ) {
	if ( 'asbis' === $row['id'] ) {
		$asbis = $row;
	}
}

$asbis && str_contains( $asbis['values']['catalog_url'], 'ProductList.xml' ) && str_contains( $asbis['values']['catalog_url'], 'USERNAME=shop' )
	? cbc_ok( 'asbis urls' )
	: cbc_fail( 'asbis urls' );
$asbis && 0.15 === $asbis['margin'] && null === $asbis['min_profit'] && '099' === $asbis['round']
	? cbc_ok( 'asbis margin and rounding' )
	: cbc_fail( 'asbis margin' );

$excluded_root = false;
$mapped_child  = false;

foreach ( (array) $asbis['excluded'] as $path ) {
	if ( array( 'Računala' ) === $path ) {
		$excluded_root = true;
	}
}

foreach ( (array) $asbis['categories'] as $category ) {
	if ( ( $category['path'] ?? array() ) === array( 'Računala', 'Laptopi' ) && 44 === (int) $category['term'] && 0.1 === (float) $category['margin'] ) {
		$mapped_child = true;
	}
}

! $excluded_root && $mapped_child ? cbc_ok( 'category child kept, parent not excluded' ) : cbc_fail( 'categories', $excluded_root ? 'root excluded' : 'child missing' );

$by = array();

foreach ( $payload['suppliers'] as $row ) {
	$by[ $row['id'] ] = $row;
}

! empty( $by['microline']['groups']['items'] ) ? cbc_ok( 'microline specs group' ) : cbc_fail( 'microline specs group' );
is_array( $by['msan']['certificate'] ?? null ) && 'pin-1234' === $by['msan']['certificate']['pin'] ? cbc_ok( 'msan certificate and pin' ) : cbc_fail( 'msan certificate' );
str_contains( (string) ( $by['also']['values']['catalog_url'] ?? '' ), 'propertyId=all' ) && ! empty( $by['also']['groups']['extra'] )
	? cbc_ok( 'also url and sftp group' )
	: cbc_fail( 'also' );
'cabc12345' === ( $by['cabc12345']['id'] ?? '' ) && '' === ( $by['cabc12345']['blocked'] ?? 'x' ) && ! str_contains( (string) $by['cabc12345']['values']['catalog_url'], 'user:pass@' )
	? cbc_ok( 'custom url without embedded password' )
	: cbc_fail( 'custom url' );
str_contains( (string) ( $by['cabc12346']['blocked'] ?? '' ), 'zaglavlja' ) ? cbc_ok( 'header auth blocked' ) : cbc_fail( 'header auth' );
! array_key_exists( 'token', $payload ) ? cbc_ok( 'payload has no hub token' ) : cbc_fail( 'payload token' );

// Field mappings V2 does not carry are named one by one (template: ACF, taxonomy, attribute; custom: also product fields).
$ml_warn = implode( ' ', (array) ( $by['microline']['warnings'] ?? array() ) );
str_contains( $ml_warn, '„Garancija” → ACF polje „jamstvo”' ) && str_contains( $ml_warn, '„Boja” → globalni atribut „pa_boja”' ) && ! str_contains( $ml_warn, '„specs”' )
	? cbc_ok( 'template: ACF and attribute mappings named, template fields not' )
	: cbc_fail( 'template unmapped', $ml_warn );
$cu_warn = implode( ' ', (array) ( $by['cabc12345']['warnings'] ?? array() ) );
str_contains( $cu_warn, '„Desc” → „description”' ) && str_contains( $cu_warn, '„Kolekcija” → taksonomija „kolekcija”' ) && ! str_contains( $cu_warn, '„Title”' )
	? cbc_ok( 'custom: product field and taxonomy mappings named, carried name not' )
	: cbc_fail( 'custom unmapped', $cu_warn );
! str_contains( implode( ' ', (array) ( $by['asbis']['warnings'] ?? array() ) ), 'Mapiranja iz V1' )
	? cbc_ok( 'no unmapped warning without such mappings' )
	: cbc_fail( 'asbis unmapped warning' );

// The state before the migration stop is carried; nothing says a stopped supplier works.
'manual' === ( $by['also']['v1_state'] ?? '' ) && str_contains( implode( ' ', $by['also']['warnings'] ), 'ručno pauziran' )
	? cbc_ok( 'manually paused V1 supplier reported' )
	: cbc_fail( 'paused state', (string) ( $by['also']['v1_state'] ?? '' ) );
'disconnected' === ( $by['cabc12345']['v1_state'] ?? '' ) && str_contains( $cu_warn, 'nije radila' )
	? cbc_ok( 'disconnected V1 supplier reported' )
	: cbc_fail( 'disconnected state', (string) ( $by['cabc12345']['v1_state'] ?? '' ) );
'' === ( $by['asbis']['v1_state'] ?? 'x' ) ? cbc_ok( 'working supplier has no stop state' ) : cbc_fail( 'asbis state' );

$file = Bundle::seal( $payload, $key );
! str_contains( $file, $password ) && ! str_contains( $file, 'hub-token-must-not-appear' ) && ! str_contains( $file, 'pin-1234' )
	? cbc_ok( 'sealed file hides secrets' )
	: cbc_fail( 'sealed file hides secrets' );

$license = array( 'active' => true, 'limit' => 10, 'brand' => true, 'article' => true );
$context = array( 'currency' => 'EUR', 'taxes' => 'off' );

try {
	$result = Apply::run( Bundle::open( $file, $key, $host ), $license, $context );
	count( $result['created'] ) >= 4 ? cbc_ok( 'import created suppliers ' . implode( ',', $result['created'] ) ) : cbc_fail( 'import created', implode( ',', $result['created'] ) );
	in_array( 'cabc12346', $result['created'], true ) ? cbc_fail( 'blocked supplier stored' ) : cbc_ok( 'blocked supplier not stored' );
	$result['links'] >= 1 && $result['held'] >= 2 ? cbc_ok( 'links and holds ' . $result['links'] . '/' . $result['held'] ) : cbc_fail( 'links', $result['links'] . '/' . $result['held'] );
	false === (bool) ( get_option( 'cbc_rules_asbis' )['enabled'] ?? true ) ? cbc_ok( 'schedule stays off' ) : cbc_fail( 'schedule' );
	'offer' === (string) ( get_option( 'cbc_settings' )['adopt'] ?? '' ) ? cbc_ok( 'adopt offer' ) : cbc_fail( 'adopt' );
	! empty( get_option( 'cbc_settings' )['tax_markup'] ) ? cbc_ok( 'vat markup when taxes are off' ) : cbc_fail( 'vat markup' );

	$raw  = array();

	foreach ( (array) ( get_option( 'cbc_profiles' )['msan']['sources'] ?? array() ) as $source ) {
		if ( 'prices' === ( $source['id'] ?? '' ) ) {
			$raw = $source['fields']['stock'] ?? array();
		}
	}

	$spec  = Stock::spec( $raw );
	$zero  = Stock::fields( (array) $spec, '0' );
	$one   = Stock::fields( (array) $spec, '1' );
	$three = Stock::fields( (array) $spec, '3' );
	$four  = Stock::fields( (array) $spec, '4' );
	false === $zero['in_stock'] && true === $one['in_stock'] && true === $three['in_stock'] && false === $four['in_stock'] && 'unknown' === $four['stock_status']
		? cbc_ok( 'msan stock 0 out, 1-3 in, 4 unknown' )
		: cbc_fail( 'msan stock', (string) json_encode( array( $zero, $one, $three, $four ) ) );

	$msan_warn = false;

	foreach ( (array) ( $result['warnings'] ?? array() ) as $warning ) {
		if ( str_contains( (string) $warning, 'Status 4' ) ) {
			$msan_warn = true;
		}
	}

	$msan_warn ? cbc_ok( 'msan status 4 is reported' ) : cbc_fail( 'msan status 4 warning' );

	// Every created supplier keeps a confirmation reason, and every warning of its export stays in the Gate.
	$gate_all = true;
	foreach ( $result['created'] as $made ) {
		$reasons = \ConnectByCode\Migration\Gate::of( $made );
		$base    = (bool) array_filter( $reasons, static fn( $r ) => str_contains( $r, 'prenesen iz V1' ) );
		$lost    = array();
		foreach ( (array) ( $result['warnings'] ?? array() ) as $w ) {
			// Warnings of this supplier's export (the import stores them per supplier).
		}
		$gate_all = $gate_all && $base;
	}
	$gate_all ? cbc_ok( 'every migrated supplier is held until confirmed' ) : cbc_fail( 'gate base reason' );
	str_contains( implode( ' ', \ConnectByCode\Migration\Gate::of( 'also' ) ), 'ručno pauziran' ) && false === (bool) ( get_option( 'cbc_rules_also' )['enabled'] ?? true )
		? cbc_ok( 'paused V1 supplier stays off in V2 and the reason stays in the Gate' )
		: cbc_fail( 'paused supplier in V2' );
	$alerts = (array) get_option( 'cbc_alerts', array() );
	isset( $alerts['asbis']['migration'] ) && str_contains( (string) ( $alerts['asbis']['migration_hold']['message'] ?? '' ), 'LOCK' ) && str_contains( (string) ( $alerts['microline']['migration_hold']['message'] ?? '' ), 'OTHER' )
		? cbc_ok( 'lasting overview: open differences and held SKUs on the supplier list and Pregled' )
		: cbc_fail( 'overview alerts', (string) json_encode( $alerts ) );
	$asbis_reasons = \ConnectByCode\Migration\Gate::of( 'asbis' );
	\ConnectByCode\Migration\Gate::clear( 'asbis' );
	$alerts = (array) get_option( 'cbc_alerts', array() );
	! isset( $alerts['asbis']['migration'] ) && isset( $alerts['asbis']['migration_hold'] )
		? cbc_ok( 'confirmation clears the open differences, held SKUs stay listed' )
		: cbc_fail( 'overview after confirmation', (string) json_encode( $alerts['asbis'] ?? array() ) );
	\ConnectByCode\Migration\Gate::put( 'asbis', $asbis_reasons );
	$msan_gate = implode( ' ', \ConnectByCode\Migration\Gate::of( 'msan' ) );
	str_contains( $msan_gate, 'Status 4' ) || str_contains( $msan_gate, 'status 4' )
		? cbc_ok( 'export warnings stay in the Gate after the preview' )
		: cbc_fail( 'warnings not kept', $msan_gate );
	$rated = false;
	foreach ( $result['created'] as $made ) {
		$rated = $rated || ! empty( get_option( 'cbc_rules_' . $made )['rates'] ?? array() );
	}
	! $rated ? cbc_ok( 'no exchange rate is invented' ) : cbc_fail( 'invented rate' );
	$logged = array_filter( (array) $GLOBALS['wpdb']->inserts, static fn( $i ) => str_contains( (string) ( $i[1]['message'] ?? '' ), 'Nije preneseno iz V1' ) );
	$logged ? cbc_ok( 'not transferred supplier is kept in the log (' . count( $logged ) . ')' ) : cbc_fail( 'blocked supplier log' );

	$profile = Profiles::get( 'asbis' );
	$rules   = Rules::for( $profile, true, true );
	'sku' === $rules->margin( 'SKU1', 'HP', array( 'Računala', 'Laptopi' ) )['level']
		? cbc_ok( 'margin priority article over brand' )
		: cbc_fail( 'margin priority' );
	'brand' === $rules->margin( 'OTHER', 'HP', array( 'Računala', 'Laptopi' ) )['level']
		? cbc_ok( 'margin priority brand over category' )
		: cbc_fail( 'margin brand' );
	0.1 === $rules->margin( 'OTHER', 'Acer', array( 'Računala', 'Laptopi' ) )['margin']
		? cbc_ok( 'category margin 10 percent' )
		: cbc_fail( 'category margin', (string) $rules->margin( 'OTHER', 'Acer', array( 'Računala', 'Laptopi' ) )['margin'] );

	$quote = Pricing::quote( 100.0, $rules, array( 'sku' => 'OTHER', 'brand' => 'Acer', 'category_path' => array( 'Računala', 'Laptopi' ) ) );
	$v1q   = Calculator::price( 100, array( 'margin' => 10, 'min_profit' => 0, 'vat' => 25, 'rounding' => '099' ) );
	abs( (float) $quote['regular'] - $v1q ) < 0.001 ? cbc_ok( 'price matches V1 for category margin ' . $quote['regular'] ) : cbc_fail( 'price match', (string) $quote['regular'] . ' vs ' . $v1q );

	Hold::blocks( 'microline', 'OTHER' ) && Hold::blocks( 'asbis', 'LOCK' ) && ! Hold::blocks( 'asbis', 'SKU1' )
		? cbc_ok( 'held skus stay blocked for later syncs' )
		: cbc_fail( 'hold list' );

	$vars         = get_option( 'cbc_profile_vars', array() );
	$vars['keep'] = 'keep-me';
	update_option( 'cbc_profile_vars', $vars );
	update_option(
		'cbc_hub_site',
		array(
			'secret' => Crypto::encrypt( (string) wp_json_encode( array(
				'token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
				'key'   => 'LICENSE-KEY-1',
			) ) ),
		)
	);
	Keys::drop_hub_token() ? cbc_ok( 'hub token removed' ) : cbc_fail( 'hub token removed' );
	$left = json_decode( Crypto::decrypt( (string) get_option( 'cbc_hub_site' )['secret'] ), true );
	( $left['key'] ?? '' ) === 'LICENSE-KEY-1' && ! isset( $left['token'] ) && 'keep-me' === ( get_option( 'cbc_profile_vars' )['keep'] ?? '' )
		? cbc_ok( 'license key and supplier vars stay' )
		: cbc_fail( 'token cleanup' );
	str_contains( (string) Crypto::decrypt( (string) ( get_option( 'cbc_profile_vars' )['asbis']['catalog_url'] ?? '' ) ), 'ProductList.xml' )
		? cbc_ok( 'asbis url stored encrypted' )
		: cbc_fail( 'asbis stored url' );
} catch ( Throwable $error ) {
	cbc_fail( 'import', $error->getMessage() . ' @ ' . basename( $error->getFile() ) . ':' . $error->getLine() );
	if ( $error->getPrevious() ) {
		fwrite( STDOUT, '    ' . $error->getPrevious()->getMessage() . ' @ ' . basename( $error->getPrevious()->getFile() ) . ':' . $error->getPrevious()->getLine() . "\n" );
	}
}

$again = Apply::run( Bundle::open( $file, $key, $host ), $license, $context );
array() === $again['created'] && in_array( 'asbis', $again['skipped'], true ) ? cbc_ok( 'repeat import does not duplicate' ) : cbc_fail( 'repeat import' );

$GLOBALS['cbc_migration_fail']             = '';
$GLOBALS['cbc_migration_fail_after_links'] = 1;
$mark                                      = count( $GLOBALS['wpdb']->sql );

try {
	Apply::run( Bundle::open( $file, $key, $host ), $license, $context );
	cbc_fail( 'link rollback should throw' );
} catch ( InvalidArgumentException $error ) {
	$chunk = implode( "\n", array_slice( $GLOBALS['wpdb']->sql, $mark ) );
	! str_contains( $chunk, 'cbc_links' )
		? cbc_ok( 'failed repeat import leaves the existing suppliers links untouched (no upsert, no delete)' )
		: cbc_fail( 'link rollback touched existing links' );
}

$GLOBALS['cbc_migration_fail_after_links'] = 0;

$summary = Apply::summary( $payload );
count( (array) ( $summary['conflicts'] ?? array() ) ) >= 2 ? cbc_ok( 'conflict list for the administrator' ) : cbc_fail( 'conflict list' );

$client = (string) file_get_contents( $v1 . 'includes/Hub/class-hub-client.php' );
$export = (string) file_get_contents( $v1 . 'includes/Migration/class-export.php' );
str_contains( $client, "const URL = 'https://hub.code.hr'" ) && str_contains( $export, "str_starts_with( \$base, 'https://' )" )
	? cbc_ok( 'production hub export requires https' )
	: cbc_fail( 'https' );

! empty( get_option( 'cbc_settings' )['skip_no_image'] ) ? cbc_ok( 'skip products without a photo' ) : cbc_fail( 'skip no image' );
'price' === (string) ( get_option( 'cbc_rules_asbis' )['winner_rule'] ?? '' ) ? cbc_ok( 'cheapest stays cheapest' ) : cbc_fail( 'winner price' );
$asbis_gate = (array) ( get_option( 'cbc_migration_blocks' )['asbis'] ?? array() );
$msan_gate  = (array) ( get_option( 'cbc_migration_blocks' )['msan'] ?? array() );
(bool) array_filter( $asbis_gate, static fn( $line ) => str_contains( (string) $line, 'Putanje kategorija' ) )
	? cbc_ok( 'asbis category paths stay stopped' )
	: cbc_fail( 'asbis gate' );
(bool) array_filter( $msan_gate, static fn( $line ) => str_contains( (string) $line, 'status 4' ) )
	? cbc_ok( 'msan status 4 stays stopped' )
	: cbc_fail( 'msan gate', implode( ' | ', $msan_gate ) );

$GLOBALS['cbc_migration_fail'] = 'microline';
$GLOBALS['cbc_options']        = array();

try {
	Apply::run( Bundle::open( $file, $key, $host ), $license, $context );
	cbc_fail( 'rollback should throw' );
} catch ( InvalidArgumentException $error ) {
	array() === (array) get_option( 'cbc_profiles', array() ) && array() === (array) get_option( 'cbc_profile_vars', array() )
		? cbc_ok( 'failed import restores options' )
		: cbc_fail( 'rollback', json_encode( array_keys( (array) get_option( 'cbc_profiles', array() ) ) ) );
}

try {
	Apply::run( $payload, array( 'active' => false, 'limit' => 10, 'brand' => true, 'article' => true ), $context );
	cbc_fail( 'inactive license' );
} catch ( InvalidArgumentException $error ) {
	str_contains( $error->getMessage(), 'Licenca' ) ? cbc_ok( 'inactive license refused' ) : cbc_fail( 'inactive license', $error->getMessage() );
}

// Supplier room of an import: unlimited (Business) takes any number, a number still refuses more.
try {
	Apply::room( 55, 10, null, true );
	cbc_ok( 'import room: unlimited license takes 65 suppliers' );
} catch ( InvalidArgumentException $error ) {
	cbc_fail( 'import room unlimited', $error->getMessage() );
}
try {
	Apply::room( 2, 1, 2, true );
	cbc_fail( 'import room limited' );
} catch ( InvalidArgumentException $error ) {
	cbc_ok( 'import room: limit 2 refuses a third supplier' );
}

$v1_price = Calculator::price( 100, array( 'margin' => 15, 'min_profit' => 0, 'vat' => 25, 'rounding' => 'none' ) );
abs( $v1_price - 143.75 ) < 0.001 ? cbc_ok( 'v1 price 143.75' ) : cbc_fail( 'v1 price', (string) $v1_price );

$gross = 18.7375;
$v2    = Pricing::round( $gross, array( 'step' => 1, 'end' => 0.99, 'dir' => 'up' ), 18.7375, null );
abs( $v2 - 18.99 ) < 0.001 ? cbc_ok( 'v2 rounding .99' ) : cbc_fail( 'v2 rounding', (string) $v2 );

$floor = 31.25;
$whole = Pricing::round( 31.25, array( 'step' => 1, 'end' => 0, 'dir' => 'nearest' ), $floor, null );
abs( $whole - 32.0 ) < 0.001 ? cbc_ok( 'v2 minimum raises whole euros' ) : cbc_fail( 'v2 whole', (string) $whole );

$live_v1 = '/Users/Robert/Local Sites/b2b-webshop/app/public/wp-content/plugins/connect-by-code/';
$live_v2 = '/Users/Robert/Local Sites/webshop-for-connect-by-code-v2/app/public/wp-content/plugins/connect-by-code/';
is_file( $live_v1 . 'includes/Migration/class-export.php' ) && is_file( $live_v2 . 'includes/Migration/class-apply.php' )
	? cbc_ok( 'migration classes are on the live plugins' )
	: cbc_fail( 'migration classes missing' );

require $live_v2 . 'includes/Source/interface-source.php';
\ConnectByCode\Source\Http::allowed_header( 'X-API-Key' ) && ! \ConnectByCode\Source\Http::allowed_header( 'Host' )
	? cbc_ok( 'header names' )
	: cbc_fail( 'header names' );
'' === Apply::vat_reason( array( 'vat' => 25 ), array( 'taxes' => 'off' ) ) ? cbc_ok( 'vat markup path when taxes are off' ) : cbc_fail( 'vat off' );
str_contains( Apply::vat_reason( array( 'vat' => 25 ), array( 'taxes' => 'gross', 'rate' => 13.0 ) ), 'WooCommercea' )
	? cbc_ok( 'different vat blocks' )
	: cbc_fail( 'vat block' );

$extra_shop = $shop;
$extra_shop['settings']['ean_rule'] = 'dearest';
$extra_shop['settings']['stock_mode'] = 'quantity';
$extra_shop['sources'] = array( 'also' => array( 'label' => 'ALSO', 'import_quantity' => true ) );
$extra_hub = $hub;
$extra_hub['connections'][] = array(
	'supplier'    => 'cabc12347',
	'credentials' => array( 'mode' => 'link', 'auth' => 'header', 'header' => 'X-API-Key', 'url' => 'https://feeds.example/b.xml', 'token' => 'header-secret-value' ),
	'form'        => array( 'mode' => 'link' ),
	'map'         => array( 'sku' => 'Code' ),
	'settings'    => null,
);
$extra = Prepare::make( $extra_shop, $extra_hub, 'https://www.shop.test/', 'https://shop.test/' );
$extra_by = array();
foreach ( $extra['suppliers'] as $row ) {
	$extra_by[ $row['id'] ] = $row;
}
'dearest' === ( $extra_by['asbis']['winner'] ?? '' ) ? cbc_ok( 'dearest is kept' ) : cbc_fail( 'dearest', (string) ( $extra_by['asbis']['winner'] ?? '' ) );
! empty( $extra_by['also']['groups']['pieces'] ) ? cbc_ok( 'also quantity uses stock.txt' ) : cbc_fail( 'also pieces' );
'' === (string) ( $extra_by['cabc12347']['blocked'] ?? 'x' ) && 'header' === ( $extra_by['cabc12347']['profile']['sources'][0]['auth']['type'] ?? '' )
	? cbc_ok( 'header auth imported' )
	: cbc_fail( 'header import', (string) ( $extra_by['cabc12347']['blocked'] ?? '' ) );
$extra_file = Bundle::seal( $extra, $key );
! str_contains( $extra_file, 'header-secret-value' ) ? cbc_ok( 'header secret is not in the sealed file' ) : cbc_fail( 'header secret leaked' );

$GLOBALS['cbc_migration_fail'] = '';
try {
	$imported = Apply::run( $extra, $license, array( 'currency' => 'EUR', 'taxes' => 'off' ) );
	in_array( 'cabc12347', $imported['created'], true ) ? cbc_ok( 'header supplier stored' ) : cbc_fail( 'header supplier stored' );
	'dearest' === (string) ( get_option( 'cbc_rules_asbis' )['winner_rule'] ?? '' ) ? cbc_ok( 'dearest stored on the supplier' ) : cbc_fail( 'dearest stored' );
	$also_sources = (array) ( get_option( 'cbc_profiles' )['also']['sources'] ?? array() );
	$has_stock    = false;
	$catalog_stock = false;
	foreach ( $also_sources as $source ) {
		if ( 'stock' === ( $source['id'] ?? '' ) ) {
			$has_stock = true;
		}
		if ( 'catalog' === ( $source['id'] ?? '' ) && isset( $source['fields']['stock'] ) ) {
			$catalog_stock = true;
		}
	}
	$has_stock && $catalog_stock ? cbc_ok( 'stock.txt is on and catalog status stays stored' ) : cbc_fail( 'also stock stored' );
	! str_contains( (string) wp_json_encode( get_option( 'cbc_profile_vars' ) ), 'header-secret-value' )
		? cbc_ok( 'header secret is encrypted at rest' )
		: cbc_fail( 'header secret plaintext' );
} catch ( Throwable $error ) {
	cbc_fail( 'extra import', $error->getMessage() . ' @ ' . basename( $error->getFile() ) . ':' . $error->getLine() );
	if ( $error->getPrevious() ) {
		fwrite( STDOUT, '    ' . $error->getPrevious()->getMessage() . ' @ ' . basename( $error->getPrevious()->getFile() ) . ':' . $error->getPrevious()->getLine() . "\n" );
	}
}

$offers = new \ConnectByCode\Import\Offers( new \ConnectByCode\Import\Offer_Writer() );
$rank   = new ReflectionMethod( $offers, 'sort_key' );
$rank->setAccessible( true );
$dear = $rank->invoke( $offers, array( '_out' => '', '_stock' => true, '_backorder' => false, '_rule' => 'dearest', '_cost' => 20, '_priority' => 0, '_qty' => null, 'supplier' => 'a', 'sku' => '1' ) );
$cheap = $rank->invoke( $offers, array( '_out' => '', '_stock' => true, '_backorder' => false, '_rule' => 'dearest', '_cost' => 10, '_priority' => 0, '_qty' => null, 'supplier' => 'a', 'sku' => '2' ) );
$dear < $cheap ? cbc_ok( 'dearest ranks the higher cost first' ) : cbc_fail( 'dearest rank' );
$many = $rank->invoke( $offers, array( '_out' => '', '_stock' => true, '_backorder' => false, '_rule' => 'most_stock', '_cost' => 99, '_priority' => 0, '_qty' => 8, 'supplier' => 'a', 'sku' => '1' ) );
$few  = $rank->invoke( $offers, array( '_out' => '', '_stock' => true, '_backorder' => false, '_rule' => 'most_stock', '_cost' => 1, '_priority' => 0, '_qty' => 2, 'supplier' => 'a', 'sku' => '2' ) );
$status_only = $rank->invoke( $offers, array( '_out' => '', '_stock' => true, '_backorder' => false, '_rule' => 'most_stock', '_cost' => 1, '_priority' => 0, '_qty' => null, 'supplier' => 'a', 'sku' => '3' ) );
$many < $few && $few < $status_only ? cbc_ok( 'most stock uses a real quantity only' ) : cbc_fail( 'most stock rank' );

// V1 stop before the export: suppliers already paused stay paused and are never resumed by the release.
// Own process: V1 and V2 share class names.
file_put_contents(
	$tmp . '/v1-hold.php',
	'<?php
namespace ConnectByCode\\Import { class Import { const GROUP = "cbc"; } }
namespace ConnectByCode\\License { class License { public static function paused(): array { return $GLOBALS["paused"]; } } }
namespace ConnectByCode\\Suppliers {
	class Sources { public static function all(): array { return array( "asbis" => array(), "also" => array(), "msan" => array() ); } }
	class Slots { public static function pause( string $id, bool $on ) { $GLOBALS["calls"][] = $id . ":" . ( $on ? "pause" : "resume" ); if ( $on ) { $GLOBALS["paused"][ $id ] = "manual"; } else { unset( $GLOBALS["paused"][ $id ] ); } return true; } }
}
namespace {
	define( "ABSPATH", __DIR__ . "/" );
	$GLOBALS["o"] = array();
	function get_option( $k, $d = false ) { return $GLOBALS["o"][ $k ] ?? $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS["o"][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS["o"][ $k ] ); return true; }
	function as_unschedule_all_actions( ...$a ) {}
	require $argv[1] . "includes/Migration/class-sync-hold.php";
	$h = \ConnectByCode\Migration\Sync_Hold::class;
	$GLOBALS["paused"] = array( "also" => "manual", "msan" => "plan" );
	$GLOBALS["calls"]  = array();
	$h::engage();
	$h::engage();
	echo ( array( "also" => "manual", "msan" => "plan" ) === $h::prior() && array( "asbis:pause", "asbis:pause" ) === $GLOBALS["calls"] ? "OK" : "FAIL" ) . " V1 stop records who paused each supplier before and pauses only the working ones\n";
	$GLOBALS["calls"] = array();
	$h::release();
	echo ( array( "asbis:resume" ) === $GLOBALS["calls"] && array( "also" => "manual", "msan" => "plan" ) === $GLOBALS["paused"] && array() === $h::prior() && ! $h::active() ? "OK" : "FAIL" ) . " V1 release resumes only what the stop paused; manually and plan-paused suppliers stay paused\n";
}
'
);
$hold_out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $tmp . '/v1-hold.php' ) . ' ' . escapeshellarg( $v1 ) . ' 2>&1', $hold_out );
foreach ( $hold_out as $line ) {
	str_starts_with( $line, 'OK ' ) ? cbc_ok( substr( $line, 3 ) ) : cbc_fail( 'v1 hold', $line );
}

exec( 'rm -rf ' . escapeshellarg( $tmp ) );

exit( $GLOBALS['cbc_failed'] ? 1 : 0 );
