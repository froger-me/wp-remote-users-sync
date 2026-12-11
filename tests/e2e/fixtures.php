<?php
/**
 * Prepare disposable WordPress data for browser tests.
 *
 * @package Wprus
 */

if ( defined( 'WPRUS_TEST_FIXTURES_LOADED' ) ) {
	return;
}

$wprus_manifest_path = getenv( 'ANYAPE_WP_TEST_TOOLS_E2E_MANIFEST' );
$wprus_manifest      = $wprus_manifest_path && is_file( $wprus_manifest_path ) ? json_decode( file_get_contents( $wprus_manifest_path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This local file is created by the test runner.
$wprus_selected      = false;

foreach ( $wprus_manifest['plugins'] ?? array() as $wprus_extension ) {

	if ( 'wp-remote-users-sync' === ( $wprus_extension['slug'] ?? '' ) && ! empty( $wprus_extension['tests_enabled'] ) ) {
		$wprus_selected = true;

		break;
	}
}

if ( ! $wprus_selected ) {
	return;
}

define( 'WPRUS_TEST_FIXTURES_LOADED', true );

// Load the shared test settings.
require_once dirname( __DIR__ ) . '/support/settings.php';
$wprus_test_settings = wprus_test_settings();
$wprus_test_settings['sites'][0]['outgoing_actions']['create'] = true;

update_option( 'wprus', $wprus_test_settings );
delete_option( 'wprus_tests_peer' );
delete_option( 'wprus_tests_peer_mode' );
update_option( 'default_role', 'subscriber' );

// Use real Profile Builder forms; the runner restores plugins, settings, tables, and pages.
add_action(
	'activated_plugin',
	static function () {
		remove_action( 'activated_plugin', 'wppb_activate_plugin_redirect' );
	},
	0
);

foreach ( array( 'profile-builder/index.php', 'profile-builder-pro/index.php' ) as $wprus_pb_plugin ) {
	$wprus_pb_activation = activate_plugin( $wprus_pb_plugin );

	if ( is_wp_error( $wprus_pb_activation ) ) {
		WP_CLI::error( 'Profile Builder is required for registration browser tests: ' . $wprus_pb_activation->get_error_message() );
	}

	remove_action( 'activated_plugin', 'wppb_activate_plugin_redirect' );
}

if ( ! function_exists( 'wppb_prepopulate_fields' ) ) {
	wppb_plugin_init();
}

wppb_generate_default_settings_defaults();
delete_option( 'wppb_manage_fields' );
wppb_prepopulate_fields();

foreach ( array(
	'registration' => '[wppb-register]',
	'profile'      => '[wppb-edit-profile]',
	'login'        => '[wppb-login]',
) as $wprus_pb_form => $wprus_pb_shortcode ) {
	$wprus_pb_page = wp_insert_post(
		array(
			'post_title'   => 'WPRUS test Profile Builder ' . $wprus_pb_form,
			'post_name'    => 'wprus-test-pb-' . $wprus_pb_form,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => $wprus_pb_shortcode,
		),
		true
	);

	if ( is_wp_error( $wprus_pb_page ) ) {
		WP_CLI::error( $wprus_pb_page->get_error_message() );
	}

	if ( 'registration' === $wprus_pb_form ) {
		$wprus_pb_settings                          = get_option( 'wppb_general_settings', array() );
		$wprus_pb_settings['activationLandingPage'] = $wprus_pb_page;
		$wprus_pb_settings['emailConfirmation']     = 'yes';
		$wprus_pb_settings['adminApproval']         = 'no';
		$wprus_pb_settings['automaticallyLogIn']    = 'No';
		$wprus_pb_settings['loginWith']             = 'username';

		update_option( 'wppb_general_settings', $wprus_pb_settings );
		wppb_signup_schema( array(), $wprus_pb_settings );
	}
}

// Set up a real WooCommerce account form inside the test runner's database snapshot.
$wprus_woocommerce_activation = activate_plugin( 'woocommerce/woocommerce.php' );

if ( is_wp_error( $wprus_woocommerce_activation ) ) {
	WP_CLI::error( 'WooCommerce is required for account browser tests: ' . $wprus_woocommerce_activation->get_error_message() );
}

$wprus_account_page = wp_insert_post(
	array(
		'post_title'   => 'WPRUS test My Account',
		'post_name'    => 'wprus-test-my-account',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '[woocommerce_my_account]',
	),
	true
);

if ( is_wp_error( $wprus_account_page ) ) {
	WP_CLI::error( 'Could not create the browser-test My Account page.' );
}

update_option( 'woocommerce_myaccount_page_id', $wprus_account_page );
update_option( 'woocommerce_myaccount_edit_account_endpoint', 'edit-account' );
update_option( 'woocommerce_coming_soon', 'no' );

// The runner restores these plugin settings, membership rows, and pages after testing.
$wprus_swpm_activation = activate_plugin( 'simple-membership/simple-wp-membership.php' );

if ( is_wp_error( $wprus_swpm_activation ) ) {
	WP_CLI::error( 'Simple WP Membership is required for registration browser tests: ' . $wprus_swpm_activation->get_error_message() );
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Create a disposable membership level in SWPM's own table.
$wprus_swpm_level_created = $wpdb->insert(
	$wpdb->prefix . 'swpm_membership_tbl',
	array(
		'alias'               => 'WPRUS browser test membership',
		'role'                => 'subscriber',
		'subscription_period' => '-1',
	)
);
$wprus_swpm_level_id      = $wpdb->insert_id;

if ( ! $wprus_swpm_level_created ) {
	WP_CLI::error( 'Could not create the browser-test membership level.' );
}

$wprus_swpm_settings = SwpmSettings::get_instance();

foreach (
	array(
		'enable-free-membership'          => '1',
		'free-membership-id'              => $wprus_swpm_level_id,
		'default-account-status'          => 'active',
		'after-rego-redirect-page-url'    => '',
		'auto-login-after-rego'           => '',
		'enable-terms-and-conditions'     => '',
		'enable-privacy-policy'           => '',
		'enable-auto-create-swpm-members' => '',
	) as $wprus_swpm_key => $wprus_swpm_value
) {
	$wprus_swpm_settings->set_value( $wprus_swpm_key, $wprus_swpm_value );
}

$wprus_swpm_settings->save();

$wprus_swpm_page = wp_insert_post(
	array(
		'post_title'   => 'WPRUS test membership registration',
		'post_name'    => 'wprus-test-swpm-registration',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '[swpm_registration_form]',
	),
	true
);

if ( is_wp_error( $wprus_swpm_page ) ) {
	WP_CLI::error( $wprus_swpm_page->get_error_message() );
}

foreach ( array(
	'profile' => '[swpm_profile_form]',
	'login'   => '[swpm_login_form]',
) as $wprus_swpm_form => $wprus_swpm_shortcode ) {
	wp_insert_post(
		array(
			'post_title'   => 'WPRUS test membership ' . $wprus_swpm_form,
			'post_name'    => 'wprus-test-swpm-' . $wprus_swpm_form,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => $wprus_swpm_shortcode,
		)
	);
}

$wprus_test_user = get_user_by( 'login', 'wprus_test_alice' );

if ( ! $wprus_test_user ) {
	$wprus_administrators = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
		)
	);

	if ( empty( $wprus_administrators ) ) {
		WP_CLI::error( 'The browser test fixture needs an administrator to create its user.' );
	}

	$wprus_previous_user_id = get_current_user_id();

	wp_set_current_user( $wprus_administrators[0]->ID );

	try {
		$wprus_test_user = wp_insert_user(
			array(
				'user_login' => 'wprus_test_alice',
				'user_email' => 'wprus-alice@example.test',
				'user_pass'  => 'wprus-test-password',
				'role'       => 'subscriber',
			)
		);
	} finally {
		wp_set_current_user( $wprus_previous_user_id );
	}

	if ( is_wp_error( $wprus_test_user ) ) {
		WP_CLI::error( $wprus_test_user->get_error_message() );
	}
}

$wprus_test_user_id = $wprus_test_user instanceof WP_User ? $wprus_test_user->ID : $wprus_test_user;

update_user_meta( $wprus_test_user_id, 'test_note', 'test fixture' );
require_once dirname( __DIR__ ) . '/support/class-wprus-test-peer.php';
$wprus_test_peer                            = new Wprus_Test_Peer();
$wprus_test_peer->users['wprus_test_alice'] = array( 'logged_in' => false );
$wprus_test_peer->users['wprus_test_dup']   = array( 'user_email' => 'existing@example.test' );
$wprus_test_peer->users['wprus_test_email@example.test'] = array( 'user_email' => 'different@example.test' );

update_option( 'wprus_tests_peer', $wprus_test_peer, false );

$wprus_test_loader = "<?php\nif ( defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) && ANYAPE_WP_TEST_TOOLS_E2E ) {\n    require WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/support/local-control.php';\n}\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The test runner restores the temporary must-use plugin.
if ( false === file_put_contents( WPMU_PLUGIN_DIR . '/zz-wprus-tests.php', $wprus_test_loader ) ) {
	WP_CLI::error( 'Could not install the temporary browser-test helper.' );
}

set_transient( 'wprus_flush', true );

// Account integrations use the installed plugins; their records are restored by the runner.
foreach ( array( 'theme-my-login/theme-my-login.php', 'ultimate-member/ultimate-member.php', 'gravityforms/gravityforms.php', 'gravityformsuserregistration/userregistration.php' ) as $wprus_account_plugin ) {
	$wprus_activation = activate_plugin( $wprus_account_plugin );

	if ( is_wp_error( $wprus_activation ) ) {
		WP_CLI::error( $wprus_activation->get_error_message() );
	}
}

delete_option( 'wprus_tests_account_forms' );

require_once __DIR__ . '/integration/buddypress/fixtures.php';

require_once __DIR__ . '/integration/wp-user-avatar/fixtures.php';
require_once __DIR__ . '/integration/wp-members/fixtures.php';

// MemberPress uses its own real forms; the runner restores all changes.
require __DIR__ . '/integration/memberpress/fixtures.php';
