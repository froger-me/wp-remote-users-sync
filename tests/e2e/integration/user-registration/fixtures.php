<?php
/**
 * Prepare native User Registration forms inside the browser runner's saved site.
 *
 * @package Wprus
 */

// Load the shared simulated site and native form definition.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';
require_once WPRUS_PLUGIN_PATH . 'tests/support/user-registration-form.php';

$wprus_ur_activation = activate_plugin( 'user-registration/user-registration.php' );

if ( is_wp_error( $wprus_ur_activation ) ) {
	WP_CLI::error( $wprus_ur_activation->get_error_message() );
}

$wprus_ur_forms = array();

foreach ( array(
	'register'   => false,
	'email-only' => true,
) as $wprus_ur_name => $wprus_ur_email_only ) {
	$wprus_ur_id   = wprus_test_user_registration_form( $wprus_ur_email_only );
	$wprus_ur_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS UR ' . $wprus_ur_name,
			'post_content' => '[user_registration_form id="' . $wprus_ur_id . '"]',
		)
	);

	$wprus_ur_forms[ $wprus_ur_name ] = get_permalink( $wprus_ur_page );
}

$wprus_ur_account = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'WPRUS UR Account',
		'post_content' => '[user_registration_my_account]',
	)
);

update_option( 'user_registration_myaccount_page_id', $wprus_ur_account );
update_option( 'users_can_register', true );
update_option( 'user_registration_enable_successfully_registered_email', 'no' );
update_option( 'user_registration_enable_admin_email', 'no' );
update_option( 'user_registration_enable_profile_details_changed_email', 'no' );
update_option( 'user_registration_enable_profile_details_updated_email', 'no' );

$wprus_ur_forms['account'] = get_permalink( $wprus_ur_account );

update_option( 'wprus_tests_ur_forms', $wprus_ur_forms, false );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'user-registration/user-registration.php' ) ) );

$wprus_ur_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/user-registration/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-ur-tests.php', $wprus_ur_loader );
