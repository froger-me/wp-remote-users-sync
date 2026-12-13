<?php
/**
 * Prepare and inspect BuddyPress data inside the restored browser-test site.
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
			'/buddypress',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$username = sanitize_user( $request->get_param( 'username' ) ?? '' );

					if ( '' !== $username && ! preg_match( '/^wprustestbp[a-z0-9]+$/', $username ) ) {
						return new WP_Error( 'invalid_test_account', 'Unexpected test account.', array( 'status' => 400 ) );
					}

					if ( $request->get_param( 'signup' ) || $request->get_param( 'approve' ) ) {
						$signups = BP_Signup::get( array( 'user_login' => $username ) );
						$signup  = $signups['signups'][0] ?? null;

						if ( $signup && $request->get_param( 'approve' ) ) {
							return BP_Signup::activate( array( $signup->signup_id ) );
						}

						return $signup ? array( 'activation' => add_query_arg( 'key', $signup->activation_key, bp_get_activation_page() ) ) : new WP_Error( 'missing_test_signup', 'Test signup not found.', array( 'status' => 404 ) );
					}

					if ( $request->get_param( 'lookup' ) ) {
						$user = get_user_by( 'login', $username );

						if ( ! $user ) {
							return new WP_Error( 'missing_test_account', 'Test account not found.', array( 'status' => 404 ) );
						}

						$pending = bp_get_user_meta( $user->ID, 'pending_email_change', true );
						$url     = bp_members_get_user_url( $user->ID, bp_members_get_path_chunks( array( bp_get_settings_slug(), 'general' ) ) );

						return array(
							'ID'           => $user->ID,
							'user_email'   => $user->user_email,
							'display_name' => $user->display_name,
							'first_name'   => $user->first_name,
							'settings'     => $url,
							'profile'      => bp_members_get_user_url( $user->ID, bp_members_get_path_chunks( array( bp_get_profile_slug(), 'edit', array( 'group', 1 ) ) ) ),
							'verification' => ! empty( $pending['hash'] ) ? add_query_arg( 'verify_email_change', $pending['hash'], bp_members_get_user_url( $user->ID, bp_members_get_path_chunks( array( bp_get_settings_slug() ) ) ) ) : false,
						);
					}

					update_option( 'users_can_register', true );

					if ( ! get_option( 'wprus_tests_bp_ready' ) ) {
						require_once ABSPATH . 'wp-admin/includes/upgrade.php';
						require_once buddypress()->plugin_dir . 'bp-core/admin/bp-core-admin-schema.php';

						bp_core_install(
							array(
								'members'  => 1,
								'settings' => 1,
								'xprofile' => 1,
							)
						);

						$field       = new BP_XProfile_Field( 1 );
						$field->name = bp_xprofile_fullname_field_name();

						$field->save();
						wp_cache_delete( 'fullname_field_id', 'bp_xprofile' );
						bp_core_install_emails();
						bp_core_add_page_mappings(
							array(
								'members'  => array(
									'name'  => 'wprus-test-bp-members',
									'title' => 'WPRUS BuddyPress members',
								),
								'register' => array(
									'name'  => 'wprus-test-bp-register',
									'title' => 'WPRUS BuddyPress registration',
								),
								'activate' => array(
									'name'  => 'wprus-test-bp-activate',
									'title' => 'WPRUS BuddyPress activation',
								),
							),
							'keep',
							true
						);

						foreach ( bp_core_get_directory_page_ids( 'all' ) as $component => $page_id ) {

							if ( in_array( $component, array( 'members', 'register', 'activate' ), true ) ) {
								wp_update_post(
									array(
										'ID'        => $page_id,
										'post_name' => 'wprus-test-bp-' . $component,
									)
								);
							}
						}

						bp_delete_rewrite_rules();
						update_option( 'wprus_tests_bp_ready', true, false );
					}

					$settings = get_option( 'wprus' );
					$settings['sites'][0]['outgoing_actions']['create'] = true;
					$settings['sites'][0]['outgoing_actions']['update'] = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;
					$peer = get_option( 'wprus_tests_peer' );
					$peer->users['wprustestbpduplicate'] = array( 'user_email' => 'bpexisting@example.test' );

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer', $peer, false );
					update_option( 'wprus_tests_peer_mode', 'normal', false );

					return array(
						'registration' => home_url( '/wprus-test-bp-register/' ),
						'activation'   => home_url( '/wprus-test-bp-activate/' ),
					);
				},
			)
		);
	}
);
