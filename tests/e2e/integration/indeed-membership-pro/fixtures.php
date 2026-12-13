<?php
/**
 * Prepare native Indeed Membership Pro forms in the browser runner's saved site.
 *
 * @package Wprus
 */

// Prepare the existing simulated connected site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

$wprus_indeed_activation = activate_plugin( 'indeed-membership-pro/indeed-membership-pro.php' );

if ( is_wp_error( $wprus_indeed_activation ) ) {
	WP_CLI::error( $wprus_indeed_activation->get_error_message() );
}

$wprus_indeed_fields = array_filter( ihc_native_user_field(), static fn( $field ) => in_array( $field['name'], array( 'user_login', 'user_email', 'pass1', 'pass2', 'first_name' ), true ) );
$wprus_indeed_forms  = array();

update_option( 'ihc_user_fields', $wprus_indeed_fields );
update_option( 'ihc_register_new_user_role', 'subscriber' );
// The runner signs its ordinary test account into the standard WordPress dashboard.
update_option( 'ihc_dashboard_allowed_roles', 'editor,author,contributor,subscriber' );
update_option( 'ihc_register_auto_login', 0 );
update_option( 'ihc_register_lite_auto_login', 0 );
update_option( 'ihc_register_double_email_verification', 0 );
update_option( 'ihc_register_lite_double_email_verification', 0 );

foreach ( array(
	'register' => 'ihc-register',
	'short'    => 'ihc-register-lite',
	'profile'  => 'ihc-edit-profile-form',
	'password' => 'ihc-change-password-form',
	'success'  => 'ihc-thank-you-page',
) as $wprus_indeed_name => $wprus_indeed_shortcode ) {
	$wprus_indeed_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS Indeed ' . $wprus_indeed_name,
			'post_content' => '[' . $wprus_indeed_shortcode . ']',
		),
		true
	);

	if ( is_wp_error( $wprus_indeed_page ) ) {
		WP_CLI::error( $wprus_indeed_page->get_error_message() );
	}

	$wprus_indeed_forms[ $wprus_indeed_name ] = get_permalink( $wprus_indeed_page );

	if ( 'success' === $wprus_indeed_name ) {
		update_option( 'ihc_general_register_redirect', $wprus_indeed_page );
		update_option( 'ihc_register_lite_redirect', $wprus_indeed_page );
	}
}

update_option( 'wprus_tests_indeed_forms', $wprus_indeed_forms, false );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'indeed-membership-pro/indeed-membership-pro.php' ) ) );

$wprus_indeed_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/indeed-membership-pro/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-indeed-tests.php', $wprus_indeed_loader );
