<?php
/**
 * Configure older free form cases using authenticated browser-test controls.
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
			'/restrict-content-legacy',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $token ) && '' !== $token && is_string( $hash ) && '' !== $hash && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$settings = get_option( 'wprus' );
					$forms    = get_option( 'wprus_tests_rc_legacy_forms' );

					$settings['sites'][0]['outgoing_actions']['create']   = true;
					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer_mode', 'normal', false );

					if ( $request->get_param( 'reset_for' ) ) {
						$login = sanitize_user( $request->get_param( 'reset_for' ) );
						$user  = get_user_by( 'login', $login );

						if ( ! str_starts_with( $login, 'wprus_test_' ) || ! $user ) {
							return new WP_Error( 'invalid_test_account', 'Invalid test account.', array( 'status' => 400 ) );
						}

						$forms['reset'] = add_query_arg(
							array(
								'rc_action' => 'lostpassword_reset',
								'key'       => get_password_reset_key( $user ),
								'login'     => $login,
							),
							$forms['login']
						);
					}

					return $forms;
				},
			)
		);
	}
);
