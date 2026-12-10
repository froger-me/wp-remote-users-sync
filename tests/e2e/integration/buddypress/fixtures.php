<?php
/**
 * Prepare BuddyPress pages and profile fields for browser tests.
 *
 * @package Wprus
 */

$wprus_bp_activation = activate_plugin( 'buddypress/bp-loader.php' );

if ( is_wp_error( $wprus_bp_activation ) ) {
	WP_CLI::error( $wprus_bp_activation->get_error_message() );
}

update_option(
	'bp-active-components',
	array(
		'members'  => 1,
		'settings' => 1,
		'xprofile' => 1,
	)
);

delete_option( 'wprus_tests_bp_ready' );
