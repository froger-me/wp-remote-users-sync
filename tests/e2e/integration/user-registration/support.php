<?php
/**
 * Authenticated controls for the restored User Registration browser test site.
 *
 * @package Wprus
 */

if ( ! defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) || ! ANYAPE_WP_TEST_TOOLS_E2E ) {
	return;
}

add_filter( 'user_registration_email_change_confirmation', static fn() => (bool) get_option( 'wprus_tests_ur_confirm', false ) );

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/user-registration',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );

					if ( str_starts_with( $username, 'wprus_test_ur_' ) ) {
						$user = get_user_by( 'login', $username );

						if ( ! $user ) {
							return new WP_Error( 'missing_test_user', 'Test account not found.', array( 'status' => 404 ) );
						}

						if ( $request->get_param( 'basic' ) ) {
							delete_user_meta( $user->ID, 'ur_form_id' );
						}

						if ( $request->get_param( 'conflict' ) ) {
							$peer = get_option( 'wprus_tests_peer' );

							$peer->users['wprus_test_ur_conflict'] = array( 'user_email' => get_user_meta( $user->ID, 'user_registration_pending_email', true ) );

							update_option( 'wprus_tests_peer', $peer, false );
						}

						return array(
							'user_email'    => $user->user_email,
							'first_name'    => $user->first_name,
							'confirm_url'   => add_query_arg(
								array(
									'confirm_email' => $user->ID,
									'confirm_key'   => get_user_meta( $user->ID, 'user_registration_email_confirm_key', true ),
								),
								get_option( 'wprus_tests_ur_forms' )['account']
							),
							'pending_email' => get_user_meta( $user->ID, 'user_registration_pending_email', true ),
						);
					}

					$settings = get_option( 'wprus' );

					$settings['sites'][0]['outgoing_actions']['update'] = $request->get_param( 'update' ) !== false;
					$settings['sites'][0]['outgoing_actions']['password'] = true;

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_ur_confirm', (bool) $request->get_param( 'confirmation' ) );
					update_option( 'user_registration_ajax_form_submission_on_edit_profile', $request->get_param( 'ajax' ) ? 'yes' : 'no' );
					delete_option( 'wprus_tests_peer_mode' );

					return get_option( 'wprus_tests_ur_forms' );
				},
			)
		);
	}
);
