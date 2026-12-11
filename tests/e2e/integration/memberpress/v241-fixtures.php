<?php
/**
 * Run MemberPress browser checks against an extracted WPRUS 2.4.1 copy.
 *
 * Select this file as the toolkit's e2e_bootstrap only for compatibility checks.
 * The test runner saves and restores the working database and active plugins.
 *
 * @package Wprus
 */

// The project preparation file may be the only fixture path visible inside DDEV.
require_once __DIR__ . '/isolated-fixtures.php';

$wprus_mp_legacy_plugin = 'wprus-memberpress-v241-tests/wprus.php';

if ( ! is_file( WP_PLUGIN_DIR . '/' . $wprus_mp_legacy_plugin ) ) {
	WP_CLI::error( 'Extract WPRUS 2.4.1 into wp-content/plugins/wprus-memberpress-v241-tests before this compatibility run.' );
}

// Change only the next web request's active plugins. Loading both WPRUS versions
// in this preparation process would redeclare their shared class names.
update_option( 'active_plugins', array( 'memberpress/memberpress.php', 'woocommerce/woocommerce.php', $wprus_mp_legacy_plugin ) );
update_option( 'wprus_tests_mp_v241', true );
update_option( 'wprus_tests_mp_temporary', true );
