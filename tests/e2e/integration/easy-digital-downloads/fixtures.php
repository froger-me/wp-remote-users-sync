<?php
/**
 * Prepare native EDD registration, checkout and profile forms in the saved test site.
 *
 * @package Wprus
 */

// Load the simulated receiving site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

$wprus_edd_activation = activate_plugin( 'easy-digital-downloads/easy-digital-downloads.php' );

if ( is_wp_error( $wprus_edd_activation ) ) {
	WP_CLI::error( $wprus_edd_activation->get_error_message() );
}

$wprus_edd_forms = array();

foreach ( array(
	'register'       => '[edd_register]',
	'block_register' => '<!-- wp:edd/register /-->',
	'email_register' => '<!-- wp:edd/register {"username":false} /-->',
	'checkout'       => '[download_checkout]',
	'profile'        => '[edd_profile_editor]',
	'success'        => '[edd_receipt]',
) as $wprus_edd_key => $wprus_edd_content ) {
	$wprus_edd_page = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS EDD ' . $wprus_edd_key,
			'post_content' => $wprus_edd_content,
		)
	);

	$wprus_edd_forms[ $wprus_edd_key ] = get_permalink( $wprus_edd_page );

	if ( 'checkout' === $wprus_edd_key || 'success' === $wprus_edd_key ) {
		edd_update_option( 'checkout' === $wprus_edd_key ? 'purchase_page' : 'success_page', $wprus_edd_page );
	}
}

$wprus_edd_forms['download'] = wp_insert_post(
	array(
		'post_type'   => 'download',
		'post_status' => 'publish',
		'post_title'  => 'WPRUS Free Download',
	)
);

update_post_meta( $wprus_edd_forms['download'], 'edd_price', '0.00' );
update_option( 'wprus_tests_edd_forms', $wprus_edd_forms, false );
edd_update_option( 'gateways', array( 'manual' => 1 ) );
edd_update_option( 'default_gateway', 'manual' );
edd_update_option( 'test_mode', true );
edd_update_option( 'show_register_form', 'registration' );
edd_update_option( 'logged_in_only', '' );
edd_update_option( 'show_agree_to_terms', false );
edd_update_option( 'show_agree_to_privacy_policy', false );
deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'easy-digital-downloads/easy-digital-downloads.php' ) ) );

$wprus_edd_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/easy-digital-downloads/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-edd-tests.php', $wprus_edd_loader );
