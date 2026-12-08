<?php
// Layout tool: the license page for an active and an expired license, rendered from made-up data
// (the shop under test usually has no license). Writes $CBC_OUT/license-active.html and -expired.html.
foreach ( array( 'active' => false, 'expired' => true ) as $cbc_name => $cbc_exp ) {
	$cbc_license = array(
		'show_activate_form' => false,
		'is_active'          => ! $cbc_exp,
		'is_expired'         => $cbc_exp,
		'days_left'          => $cbc_exp ? 0 : 42,
		'suppliers_used'     => $cbc_exp ? 3 : 2,
		'suppliers_limit'    => 3,
		'suppliers_note'     => $cbc_exp ? 'Dosegnut je limit dobavljača.' : 'Još 1 dobavljač u paketu.',
		'suppliers_usage'    => $cbc_exp ? '3 / 3' : '2 / 3',
		'sync_30d'           => 1234,
		'sku_used'           => 5678,
		'key'                => 'CC-TEST-AAAA-BBBB',
		'key_masked'         => 'CC-••••-••••-BBBB',
		'plan'               => 'Pro',
		'expires_label'      => '1. 1. 2027.',
		'site_host'          => 'shop.example',
		'activated_label'    => '1. 1. 2026.',
		'includes'           => array( 'Do 3 dobavljača', 'Marže po kategoriji', 'Podrška e-poštom' ),
		'renew_url'          => 'https://example.invalid/renew',
		'new_key_url'        => '#',
	);
	ob_start();
	include CBC_PATH . 'templates/' . ( is_readable( CBC_PATH . 'templates/license.php' ) ? 'license.php' : 'page-license.php' );
	file_put_contents( getenv( 'CBC_OUT' ) . "/license-{$cbc_name}.html", ob_get_clean() );
}
