<?php
/**
 * Configure dedicated wp-members browser cases inside the restored test site.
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
			'/wp-members',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					delete_option( 'wprus_tests_peer_mode' );

					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = $request->get_param( 'password' ) !== false;

					update_option( 'wprus', $settings );

					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );

					if ( str_starts_with( $username, 'wprus_test_wpm_' ) ) {
						$user = get_user_by( 'login', $username );

						if ( ! $user ) {
							return new WP_Error( 'missing_test_user', 'Test account not found.', array( 'status' => 404 ) );
						}

						if ( $request->get_param( 'reset' ) ) {
							$key = get_password_reset_key( $user );

							if ( is_wp_error( $key ) ) {
								return $key;
							}

							return array(
								'url' => add_query_arg(
									array(
										'a'     => 'set_password_from_key',
										'key'   => $key,
										'login' => $username,
									),
									home_url( '/wprus-test-wpm-profile/' )
								),
							);
						}

						return array(
							'first_name' => $user->first_name,
							'user_email' => $user->user_email,
						);
					}

					return true;
				},
			)
		);
	}
);
