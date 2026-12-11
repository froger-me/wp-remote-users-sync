<?php
/**
 * Configure dedicated profilepress browser cases inside the restored test site.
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
			'/profilepress',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {

					if ( ! $request->get_param( 'username' ) ) {
						update_option( 'wprus_tests_pp_address', sprintf( '2001:db8::%x:%x', wp_rand( 0, 65535 ), wp_rand( 0, 65535 ) ), false );
					}

					delete_option( 'wprus_tests_peer_mode' );

					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = $request->get_param( 'password' ) !== false;

					update_option( 'wprus', $settings );

					if ( $request->get_param( 'emailOnly' ) !== null ) {
						\ProfilePress\Core\Classes\FormRepository::update_form_meta( get_option( 'wprus_tests_pp_registration' ), 'registration', 'disable_username_requirement', $request->get_param( 'emailOnly' ) ? 'true' : 'false' );
					}

					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );

					if ( str_starts_with( $username, 'wprus_test_pp_' ) ) {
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
										'key'   => $key,
										'login' => $username,
									),
									home_url( '/wprus-test-pp-password-reset/' )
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

// Keep registration on the real form after successful creation.
add_filter( 'ppress_activate_auto_login_after_signup', '__return_false' );

// Independent cases represent different visitors while keeping ProfilePress's limiter active.
add_filter(
	'ppress_rate_limiter_ip',
	static function ( $address ) {
		return get_option( 'wprus_tests_pp_address', $address );
	}
);
