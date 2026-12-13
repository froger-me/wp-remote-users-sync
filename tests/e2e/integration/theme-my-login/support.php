<?php
/**
 * Prepare password-reset links for accounts created by the Theme My Login browser tests.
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
			'/theme-my-login',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );
					$user     = str_starts_with( $username, 'wprus_test_tml_' ) ? get_user_by( 'login', $username ) : false;

					if ( ! $user ) {
						return new WP_Error( 'missing_test_user', 'Test account not found.', array( 'status' => 404 ) );
					}

					$key = get_password_reset_key( $user );

					if ( is_wp_error( $key ) ) {
						return $key;
					}

					return array(
						'reset' => add_query_arg(
							array(
								'key'   => $key,
								'login' => $user->user_login,
							),
							tml_get_action_url( 'resetpass' )
						),
					);
				},
			)
		);
	}
);
