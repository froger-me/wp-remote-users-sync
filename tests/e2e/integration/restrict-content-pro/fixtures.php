<?php
/**
 * Prepare real RCP forms inside the browser runner's saved site.
 *
 * @package Wprus
 */

// Prepare the shared restored test site.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';
$wprus_rcp_plugin = 'free' === get_option( 'wprus_tests_rc_edition' ) ? 'restrict-content/restrictcontent.php' : 'restrict-content-pro/restrict-content-pro.php';

require_once WP_PLUGIN_DIR . '/' . $wprus_rcp_plugin;

$wprus_rcp_table = new \RCP\Database\Tables\Membership_Levels();

if ( ! $wprus_rcp_table->exists() ) {
	$wprus_rcp_table->install();
}

$wprus_rcp_activation = activate_plugin( $wprus_rcp_plugin );

if ( is_wp_error( $wprus_rcp_activation ) ) {
	WP_CLI::error( $wprus_rcp_activation->get_error_message() );
}

$wprus_rcp_level = rcp_add_membership_level(
	array(
		'name'     => 'WPRUS free account',
		'status'   => 'active',
		'price'    => 0,
		'duration' => 0,
		'role'     => 'subscriber',
	)
);

if ( is_wp_error( $wprus_rcp_level ) || ! $wprus_rcp_level ) {
	WP_CLI::error( 'Could not create the RCP test membership level.' );
}

$wprus_rcp_forms = array();

foreach ( array(
	'register' => '[register_form id="' . $wprus_rcp_level . '"]',
	'profile'  => '[rcp_profile_editor]',
	'password' => '[password_form]',
	'success'  => 'Registration completed.',
) as $wprus_rcp_name => $wprus_rcp_content ) {
	$wprus_rcp_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS RCP ' . $wprus_rcp_name,
			'post_name'    => 'wprus-test-rcp-' . $wprus_rcp_name,
			'post_content' => $wprus_rcp_content,
		),
		true
	);

	if ( is_wp_error( $wprus_rcp_page ) ) {
		WP_CLI::error( $wprus_rcp_page->get_error_message() );
	}

	$wprus_rcp_forms[ $wprus_rcp_name ] = get_permalink( $wprus_rcp_page );

	if ( 'register' === $wprus_rcp_name ) {
		$wprus_rcp_register_page = $wprus_rcp_page;
	}

	if ( 'success' === $wprus_rcp_name ) {
		$wprus_rcp_success_page = $wprus_rcp_page;
	}
}

$wprus_rcp_options                             = get_option( 'rcp_settings', array() );
$wprus_rcp_options['registration_page']        = $wprus_rcp_register_page;
$wprus_rcp_options['redirect']                 = $wprus_rcp_success_page;
$wprus_rcp_options['email_verification']       = 'off';
$wprus_rcp_options['disable_new_user_notices'] = true;
$wprus_rcp_options['currency']                 = 'USD';

unset( $wprus_rcp_options['enable_terms'], $wprus_rcp_options['enable_privacy_policy'] );

update_option( 'rcp_settings', $wprus_rcp_options );
update_option( 'wprus_tests_rcp_forms', $wprus_rcp_forms, false );
update_site_option( 'tml_registration_type', 'default' );

deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', $wprus_rcp_plugin ) ) );

$wprus_rcp_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/restrict-content-pro/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-rcp-tests.php', $wprus_rcp_loader );
