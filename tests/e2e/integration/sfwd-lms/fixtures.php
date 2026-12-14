<?php
/**
 * Prepare native LearnDash registration and account operations in the restored site.
 *
 * @package Wprus
 */

// Load the existing simulated receiving site and its authenticated controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

$wprus_ld_activation = activate_plugin( 'sfwd-lms/sfwd_lms.php' );

if ( is_wp_error( $wprus_ld_activation ) ) {
	WP_CLI::error( $wprus_ld_activation->get_error_message() );
}

$wprus_ld_pages = array();

foreach ( array(
	'registration'         => '[ld_registration]',
	'registration_success' => 'Registration completed.',
) as $wprus_ld_key => $wprus_ld_content ) {
	$wprus_ld_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS LearnDash ' . $wprus_ld_key,
			'post_content' => $wprus_ld_content,
		)
	);

	$wprus_ld_pages[ $wprus_ld_key ] = $wprus_ld_page;
}

update_option( 'learndash_settings_registration_pages', array_merge( get_option( 'learndash_settings_registration_pages', array() ), $wprus_ld_pages ) );

$wprus_ld_fields = get_option( 'learndash_settings_registration_fields', array() );

foreach ( array( 'username', 'email', 'first_name', 'last_name', 'password' ) as $wprus_ld_field ) {
	$wprus_ld_fields[ $wprus_ld_field . '_enabled' ]  = 'yes';
	$wprus_ld_fields[ $wprus_ld_field . '_required' ] = 'yes';
}

$wprus_ld_fields['fields_order'] = array( 'username', 'email', 'first_name', 'last_name', 'password' );

update_option( 'learndash_settings_registration_fields', $wprus_ld_fields );
update_option( 'wprus_tests_ld_register', get_permalink( $wprus_ld_pages['registration'] ), false );
update_option( 'users_can_register', true );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'sfwd-lms/sfwd_lms.php' ) ) );

$wprus_ld_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/sfwd-lms/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-ld-tests.php', $wprus_ld_loader );
