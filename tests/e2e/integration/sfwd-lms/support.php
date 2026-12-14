<?php
/**
 * Authenticated controls for LearnDash's native account operations in browser tests.
 *
 * @package Wprus
 */

if ( ! defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) || ! ANYAPE_WP_TEST_TOOLS_E2E ) {
	return;
}

/**
 * Verify the administrator and per-run secret before changing test state.
 *
 * @return bool Whether this test request is authorized.
 */
function wprus_tests_learndash_authorized() {
	$token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WPRUS_TEST_TOKEN'] ?? '' ) );
	$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

	return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
}

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/learndash',
			array(
				'methods'             => 'POST',
				'permission_callback' => 'wprus_tests_learndash_authorized',
				'callback'            => static function ( WP_REST_Request $request ) {

					if ( $request->get_param( 'lookup' ) ) {
						return array( 'exists' => (bool) email_exists( sanitize_email( $request->get_param( 'lookup' ) ) ) );
					}

					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['update'] = $request->get_param( 'update' ) !== false;
					$settings['sites'][0]['outgoing_actions']['password'] = $request->get_param( 'password' ) !== false;

					update_option( 'wprus', $settings );
					delete_option( 'wprus_tests_peer_mode' );

					return array( 'registration' => get_option( 'wprus_tests_ld_register' ) );
				},
			)
		);
	}
);

add_action(
	'wp_ajax_wprus_tests_learndash_payment',
	static function () {

		if ( ! wprus_tests_learndash_authorized() ) {
			wp_send_json_error( 'Invalid test request.', 403 );
		}

		$gateways = array(
			'stripe'   => 'Learndash_Stripe_Gateway',
			'paypal'   => 'Learndash_Paypal_IPN_Gateway',
			'razorpay' => 'Learndash_Razorpay_Gateway',
		);
		$gateway  = filter_input( INPUT_POST, 'gateway' );
		$email    = sanitize_email( filter_input( INPUT_POST, 'email' ) ?? '' );

		if ( ! isset( $gateways[ $gateway ] ) || ! is_email( $email ) ) {
			wp_send_json_error( 'Invalid test account.', 400 );
		}

		require_once WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/support/learndash.php';

		wp_set_current_user( 0 );

		$user = wprus_test_learndash_payment_user( $gateways[ $gateway ], $email );

		wp_send_json_success( array( 'username' => $user ? $user->user_login : null ) );
	}
);

add_action(
	'wp_ajax_wprus_tests_learndash_import',
	static function () {

		if ( ! wprus_tests_learndash_authorized() ) {
			wp_send_json_error( 'Invalid test request.', 403 );
		}

		require_once WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/support/learndash.php';

		$prefix = sanitize_user( filter_input( INPUT_POST, 'prefix' ) ?? '' );

		if ( ! str_starts_with( $prefix, 'wprus_test_ld_' ) ) {
			wp_send_json_error( 'Invalid test prefix.', 400 );
		}

		$records = array();

		foreach ( array( 'first', 'second' ) as $index => $suffix ) {
			$records[] = array(
				'wp_user'      => array(
					'ID'         => 100 + $index,
					'user_login' => $prefix . $suffix,
					'user_email' => $prefix . $suffix . '@example.test',
					'user_pass'  => wp_hash_password( 'Imported password!' ),
				),
				'wp_user_meta' => array( 'first_name' => array( 'Imported ' . $suffix ) ),
			);
		}

		wprus_test_learndash_import( $records );

		$matches = array();

		foreach ( $records as $record ) {
			$user      = get_user_by( 'login', $record['wp_user']['user_login'] );
			$matches[] = $user && wp_check_password( 'Imported password!', $user->user_pass );
		}

		wp_send_json_success( array( 'passwords_match' => $matches ) );
	}
);
