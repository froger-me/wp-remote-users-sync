<?php
/**
 * Configure native Paid Memberships Pro browser cases using the test site's secret.
 *
 * @package Wprus
 */

if ( ! defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) || ! ANYAPE_WP_TEST_TOOLS_E2E ) {
	return;
}

add_action(
	'init',
	static function () {

		if ( class_exists( 'PMPro_Field_Group' ) ) {
			$group = PMPro_Field_Group::add( 'wprus_test', 'Test fields' );

			$group->add_field(
				new PMPro_Field(
					'test_note',
					'text',
					array(
						'profile' => true,
						'label'   => 'Test note',
					)
				)
			);
		}
	}
);

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/paid-memberships-pro',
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
					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;
					$settings['sites'][0]['outgoing_actions']['meta']     = true;
					$settings['sites'][0]['outgoing_meta']                = array( 'test_note' );

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer_mode', 'normal', false );

					return get_option( 'wprus_tests_pmpro_forms' );
				},
			)
		);
	}
);
