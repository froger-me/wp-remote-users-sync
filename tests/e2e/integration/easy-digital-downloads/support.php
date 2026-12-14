<?php
/**
 * Configure EDD browser cases through authenticated test controls.
 *
 * @package Wprus
 */

if ( ! defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) || ! ANYAPE_WP_TEST_TOOLS_E2E ) {
	return;
}

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/easy-digital-downloads',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['create']   = true;
					$settings['sites'][0]['outgoing_actions']['update']   = ! $request->get_param( 'disable_update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;

					update_option( 'wprus', $settings );
					edd_update_option( 'logged_in_only', 'auto' === $request->get_param( 'mode' ) ? 'auto' : '' );
					update_option( 'wprus_tests_peer_mode', 'normal', false );
					EDD\Users\RegistrationGuard::limiter()->reset( edd_get_ip() );

					if ( $request->get_param( 'create' ) ) {
						$username = sanitize_user( $request->get_param( 'create' ) );

						if ( ! str_starts_with( $username, 'wprus_test_' ) ) {
							return new WP_Error( 'invalid_test_account', 'Invalid test account.', array( 'status' => 400 ) );
						}

						wp_insert_user(
							array(
								'user_login' => $username,
								'user_email' => $username . '@example.test',
								'user_pass'  => 'Chosen-Account-Password-1843!',
								'first_name' => 'Original',
							)
						);
					}

					if ( $request->get_param( 'lookup' ) ) {
						$user = get_user_by( 'login', sanitize_user( $request->get_param( 'lookup' ) ) );

						return $user ? array(
							'user_email'       => $user->user_email,
							'first_name'       => $user->first_name,
							'password_matches' => wp_check_password( 'Accepted-Edd-Password!42', $user->user_pass ),
						) : array( 'exists' => false );
					}

					return get_option( 'wprus_tests_edd_forms' );
				},
			)
		);
	}
);
