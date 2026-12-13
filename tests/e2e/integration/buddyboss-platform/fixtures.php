<?php
/**
 * Prepare BuddyBoss's own signup, activation and account settings pages.
 *
 * @package Wprus
 */

// Prepare the existing simulated connected site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

$wprus_bb_activation = activate_plugin( 'buddyboss-platform/bp-loader.php' );

if ( is_wp_error( $wprus_bb_activation ) ) {
	WP_CLI::error( $wprus_bb_activation->get_error_message() );
}

update_option( 'users_can_register', true );
bp_update_option(
	'bp-active-components',
	array(
		'members'  => 1,
		'settings' => 1,
		'xprofile' => 1,
	)
);

require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once buddypress()->plugin_dir . 'bp-core/admin/bp-core-admin-schema.php';

bp_core_install(
	array(
		'members'  => 1,
		'settings' => 1,
		'xprofile' => 1,
	)
);

$wprus_bb_pages = bp_core_get_directory_page_ids( 'all' );

foreach ( array( 'members', 'register', 'activate' ) as $wprus_bb_component ) {
	$wprus_bb_page = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'WPRUS BuddyBoss ' . $wprus_bb_component,
			'post_name'   => 'wprus-buddyboss-' . $wprus_bb_component,
		),
		true
	);

	if ( is_wp_error( $wprus_bb_page ) ) {
		WP_CLI::error( $wprus_bb_page->get_error_message() );
	}

	$wprus_bb_pages[ $wprus_bb_component ] = $wprus_bb_page;
}

bp_core_update_directory_page_ids( $wprus_bb_pages );
bp_core_install_emails();
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'buddyboss-platform/bp-loader.php' ) ) );
flush_rewrite_rules();

$wprus_bb_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/buddyboss-platform/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-buddyboss-tests.php', $wprus_bb_loader );
