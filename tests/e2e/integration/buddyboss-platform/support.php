<?php
/**
 * Configure and inspect BuddyBoss accounts using the browser run's secret.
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
			'/buddyboss',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );

					if ( '' !== $username ) {

						if ( ! preg_match( '/^wprustestbb[a-z0-9]+$/', $username ) ) {
							return new WP_Error( 'invalid_test_account', 'Unexpected test account.', array( 'status' => 400 ) );
						}

						$user    = get_user_by( 'login', $username );
						$signups = BP_Signup::get( array( 'user_login' => $username ) );
						$signup  = $signups['signups'][0] ?? null;
						$pending = $user ? bp_get_user_meta( $user->ID, 'pending_email_change', true ) : array();
						$base    = $user ? bp_core_get_user_domain( $user->ID ) : '';

						return array(
							'ID'           => $user ? $user->ID : 0,
							'email'        => $user ? $user->user_email : '',
							'activation'   => $signup ? add_query_arg( 'key', $signup->activation_key, bp_get_activation_page() ) : '',
							'settings'     => $base . bp_get_settings_slug() . '/general/',
							'verification' => ! empty( $pending['hash'] ) ? add_query_arg( 'verify_email_change', $pending['hash'], $base . bp_get_settings_slug() . '/' ) : '',
						);
					}

					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['create']   = true;
					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer_mode', 'normal', false );

					return array(
						'registration' => bp_get_signup_page(),
						'first'        => bp_xprofile_firstname_field_id(),
						'last'         => bp_xprofile_lastname_field_id(),
						'nickname'     => bp_xprofile_nickname_field_id(),
					);
				},
			)
		);
	}
);
