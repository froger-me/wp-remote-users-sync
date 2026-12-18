<?php
/**
 * Prepare the older free registration and password forms in the saved test site.
 *
 * @package Wprus
 */

// Prepare the simulated receiving site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

update_option( 'restrict_content_chosen_version', 'legacy' );
deactivate_plugins( 'restrict-content-pro/restrict-content-pro.php' );

$wprus_rc_activation = activate_plugin( 'restrict-content/restrictcontent.php' );

if ( is_wp_error( $wprus_rc_activation ) ) {
	WP_CLI::error( $wprus_rc_activation->get_error_message() );
}

$wprus_rc_success = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'WPRUS legacy account completed',
		'post_content' => 'Registration completed.',
	)
);
$wprus_rc_forms   = array( 'success' => get_permalink( $wprus_rc_success ) );

foreach ( array(
	'register' => '[register_form redirect="' . $wprus_rc_forms['success'] . '"]',
	'login'    => '[login_form]',
) as $wprus_rc_name => $wprus_rc_content ) {
	$wprus_rc_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS legacy ' . $wprus_rc_name,
			'post_content' => $wprus_rc_content,
		)
	);

	$wprus_rc_forms[ $wprus_rc_name ] = get_permalink( $wprus_rc_page );
}

update_option( 'wprus_tests_rc_legacy_forms', $wprus_rc_forms, false );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'restrict-content/restrictcontent.php' ) ) );

$wprus_rc_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/restrict-content/legacy-support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-rc-legacy-tests.php', $wprus_rc_loader );
