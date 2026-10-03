<?php
/**
 * Deleting the plugin in Dodaci takes its data along only when the shop asked for it in Postavke.
 *
 * @package ConnectByCode
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/connect-by-code.php';

ConnectByCode\Uninstall::run();
