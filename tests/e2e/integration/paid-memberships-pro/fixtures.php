<?php
/**
 * Prepare native Paid Memberships Pro forms in the browser runner's saved site.
 *
 * @package Wprus
 */

// Prepare the existing simulated connected site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

$wprus_pmpro_activation = activate_plugin( 'paid-memberships-pro/paid-memberships-pro.php' );

if ( is_wp_error( $wprus_pmpro_activation ) ) {
	WP_CLI::error( $wprus_pmpro_activation->get_error_message() );
}

pmpro_checkForUpgrades();

$wprus_pmpro_level                = new PMPro_Membership_Level();
$wprus_pmpro_level->name          = 'WPRUS Test Membership';
$wprus_pmpro_level->allow_signups = 1;

$wprus_pmpro_level->save();

$wprus_pmpro_forms = array();

foreach ( array( 'checkout', 'confirmation', 'account', 'member_profile_edit' ) as $wprus_pmpro_name ) {
	$wprus_pmpro_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS PMPro ' . $wprus_pmpro_name,
			'post_content' => '[pmpro_' . $wprus_pmpro_name . ']',
		),
		true
	);

	if ( is_wp_error( $wprus_pmpro_page ) ) {
		WP_CLI::error( $wprus_pmpro_page->get_error_message() );
	}

	update_option( 'pmpro_' . $wprus_pmpro_name . '_page_id', $wprus_pmpro_page );

	$wprus_pmpro_forms[ $wprus_pmpro_name ] = get_permalink( $wprus_pmpro_page );
}

$wprus_pmpro_forms['checkout'] = add_query_arg( 'pmpro_level', $wprus_pmpro_level->id, $wprus_pmpro_forms['checkout'] );

update_option( 'wprus_tests_pmpro_forms', $wprus_pmpro_forms, false );
update_option( 'pmpro_gateway', '' );
update_option( 'pmpro_currency', 'USD' );
update_option( 'pmpro_tospageid', 0 );
update_option( 'users_can_register', true );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'paid-memberships-pro/paid-memberships-pro.php' ) ) );

$wprus_pmpro_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/paid-memberships-pro/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-pmpro-tests.php', $wprus_pmpro_loader );
