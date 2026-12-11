<?php
/**
 * Prepare only the active plugins needed for focused MemberPress browser checks.
 *
 * Select this as the toolkit's e2e_bootstrap for MemberPress-only browser runs.
 *
 * @package Wprus
 */

// Shared preparation can already have run through the plugin's fixture entry point.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

// Keep unrelated account plugins out of MemberPress browser requests.
// The runner restores the original active-plugin list after the tests.
$wprus_mp_other_plugins = array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'memberpress/memberpress.php', 'woocommerce/woocommerce.php' ) );

deactivate_plugins( $wprus_mp_other_plugins );
