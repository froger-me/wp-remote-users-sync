<?php
/**
 * Prepare fixed settings before the plugin starts.
 *
 * @package Wprus
 */

// Load the shared test settings.
require_once dirname( __DIR__ ) . '/support/settings.php';

use AnyapeWPTestTools\HttpMock;

$GLOBALS['wprus_test_settings'] = wprus_test_settings();

// Keep MemberPress's activation redirect from ending the PHP test process.
tests_add_filter( 'mepr_activation_redirect_url', '__return_empty_string', PHP_INT_MAX );

// Keep Profile Builder's activation redirect from ending the PHP test process.
tests_add_filter(
	'activated_plugin',
	static function () {
		remove_action( 'activated_plugin', 'wppb_activate_plugin_redirect' );
	},
	0
);

// Let the toolkit activate SWPM after WordPress has loaded its page URL functions.
tests_add_filter(
	'pre_option_swpm_db_version',
	static function ( $value ) {

		if ( defined( 'SIMPLE_WP_MEMBERSHIP_DB_VER' ) && ! did_action( 'init' ) ) {
			return SIMPLE_WP_MEMBERSHIP_DB_VER;
		}

		return $value;
	}
);

/**
 * Let the test framework create its administrator before a user is logged in.
 *
 * @param array $data User fields WordPress is about to save.
 * @param bool  $update Whether the account already exists.
 * @return array Unchanged user fields.
 */
function wprus_test_allow_bootstrap_administrator( $data, $update ) {

	if ( ! $update && 'anyape-wp-test-tools-administrator' === $data['user_login'] ) {
		$token = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'bootstrap-token',
					'expiry' => time() + HOUR_IN_SECONDS,
				)
			)
		);
		$clear = HttpMock::response( '{"success":true,"data":{"username_exists":false,"email_exists":false}}' );

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', $token, $token );
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', $clear, $clear );
		remove_filter( 'wp_pre_insert_user_data', 'wprus_test_allow_bootstrap_administrator', PHP_INT_MAX - 1 );
	}

	return $data;
}

tests_add_filter( 'wp_pre_insert_user_data', 'wprus_test_allow_bootstrap_administrator', PHP_INT_MAX - 1, 2 );

tests_add_filter(
	'pre_option_wprus',
	static function () {
		return $GLOBALS['wprus_test_settings'];
	}
);

tests_add_filter(
	'wprus_ready',
	static function ( $plugin, $api, $settings, $logger ) {
		$GLOBALS['wprus_test_ready'] = array( $plugin, $api, $settings, $logger );
	},
	10,
	4
);
