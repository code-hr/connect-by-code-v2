<?php
/**
 * Loads the sandbox WordPress the way WP-Cron does (wp-cron.php: DOING_CRON, wp-load.php, nothing of
 * wp-admin), then runs a mode of cron.php. Usage, from $SBX: php cron-run.php WP_ROOT MODE
 *
 * @package ConnectByCode
 */

define( 'DOING_CRON', true );
$_SERVER['HTTP_HOST']   = 'cbc-sandbox.invalid';
$_SERVER['REQUEST_URI'] = '/wp-cron.php';
$GLOBALS['r10_cron_mode'] = (string) ( $argv[2] ?? '' );

require rtrim( (string) $argv[1], '/' ) . '/wp-load.php';
require __DIR__ . '/cron.php';
