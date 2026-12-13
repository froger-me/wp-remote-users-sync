<?php
/**
 * Prepare and inspect pending Profile Builder changes inside a saved browser run.
 *
 * @package Wprus
 */

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/profile-builder-pending/(?P<username>wprus_test_pb_[a-z0-9_]+)',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$user = get_user_by( 'login', $request['username'] );

					if ( ! $user ) {
						return new WP_Error( 'user_not_found', 'No test account.', array( 'status' => 404 ) );
					}

					$pending  = get_user_meta( $user->ID, '_wppb_pending_email_change_request', true );
					$approval = get_user_meta( $user->ID, '_wppb_epaa_email', true );

					if ( 'POST' === $request->get_method() ) {
						$peer = get_option( 'wprus_tests_peer' );

						unset( $peer->users['wprus_test_pb_pending_conflict'] );

						if ( $request->get_param( 'occupied' ) ) {
							$peer->users['wprus_test_pb_pending_conflict'] = array( 'user_email' => $pending['new_email'] ?? $approval );
						}

						update_option( 'wprus_tests_peer', $peer, false );
					}

					return array(
						'confirmation'    => $pending,
						'approval'        => $approval,
						'awaiting_review' => (bool) get_user_meta( $user->ID, '_wppb_user_awaiting_review', true ),
					);
				},
			)
		);
	}
);
