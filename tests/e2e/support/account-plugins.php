<?php
/**
 * Prepare and inspect account plugin forms inside the browser runner's saved site.
 *
 * @package Wprus
 */

if ( ! defined( 'ANYAPE_WP_TEST_TOOLS_E2E' ) || ! ANYAPE_WP_TEST_TOOLS_E2E ) {
	return;
}

require_once dirname( __DIR__ ) . '/integration/theme-my-login/support.php';
require_once dirname( __DIR__ ) . '/integration/woocommerce/support.php';

add_action(
	'rest_api_init',
	static function () {
		register_rest_route(
			'wprus-tests/v1',
			'/account-plugins',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {
					$forms = get_option( 'wprus_tests_account_forms' );

					if ( $request->get_param( 'signup' ) ) {
						global $wpdb;

						$username = sanitize_user( $request->get_param( 'signup' ) );

						if ( ! str_starts_with( $username, 'wprus_test_gf_' ) ) {
							return new WP_Error( 'invalid_test_signup', 'Unexpected test signup.', array( 'status' => 400 ) );
						}

						require_once WP_PLUGIN_DIR . '/gravityformsuserregistration/includes/signups.php';
						GFUserSignups::prep_signups_functionality();

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspect only a signup created inside the restored browser-test database.
						$key = $wpdb->get_var( $wpdb->prepare( "SELECT activation_key FROM {$wpdb->signups} WHERE user_login = %s AND active = 0", $username ) );

						return $key ? array( 'activation' => gf_user_registration()->get_activation_url( $key ) ) : new WP_Error( 'missing_test_signup', 'Test signup not found.', array( 'status' => 404 ) );
					}

					if ( ! $forms ) {
						delete_option( 'gravityformsaddon_feed-base_version' );
						gf_user_registration()->setup();

						$forms = array();
						$um_id = wp_insert_post(
							array(
								'post_type'   => 'um_form',
								'post_status' => 'publish',
								'post_title'  => 'WPRUS registration',
							)
						);

						foreach ( UM()->config()->core_form_meta['register'] as $key => $value ) {
							update_post_meta( $um_id, $key, $value );
						}

						$um_fields = get_post_meta( $um_id, '_um_custom_fields', true );
						$um_fields['user_login']['max_chars'] = 60;

						update_post_meta( $um_id, '_um_custom_fields', $um_fields );
						update_post_meta( $um_id, '_um_register_role', 'subscriber' );

						foreach ( array(
							'um-register'  => '[ultimatemember form_id="' . $um_id . '"]',
							'um-account'   => '[ultimatemember_account]',
							'tml-register' => '[theme-my-login action="register"]',
						) as $name => $shortcode ) {
							$id = wp_insert_post(
								array(
									'post_type'    => 'page',
									'post_status'  => 'publish',
									'post_title'   => 'WPRUS ' . $name,
									'post_name'    => 'wprus-test-' . $name,
									'post_content' => $shortcode,
								)
							);
							$forms[ $name ] = get_permalink( $id );

							if ( 'um-account' === $name ) {
								UM()->options()->update( UM()->options()->get_predefined_page_option_key( 'account' ), $id );
								update_post_meta( $id, '_um_core', 'account' );
							}
						}

						foreach ( array( 'create', 'update' ) as $type ) {
							$form_id = GFAPI::add_form(
								array(
									'title'         => 'WPRUS ' . $type,
									'button'        => array(
										'type' => 'text',
										'text' => 'Save account',
									),
									'fields'        => array(
										array(
											'id'         => 1,
											'type'       => 'text',
											'label'      => 'Username',
											'isRequired' => 'create' === $type,
										),
										array(
											'id'         => 2,
											'type'       => 'email',
											'label'      => 'Email',
											'isRequired' => true,
										),
										array(
											'id'    => 3,
											'type'  => 'text',
											'label' => 'First name',
										),
										array(
											'id'    => 4,
											'type'  => 'password',
											'label' => 'Password',
											'enablePasswordInput' => true,
										),
									),
									'confirmations' => array(
										array(
											'id'        => 'wprus-confirmation',
											'isDefault' => true,
											'type'      => 'message',
											'message'   => 'Account form saved.',
										),
									),
								)
							);
							$meta = array(
								'feedName'    => 'WPRUS ' . $type,
								'feedType'    => $type,
								'username'    => '1',
								'email'       => '2',
								'first_name'  => '3',
								'password'    => '4',
								'role'        => 'subscriber',
								'displayname' => 'username',
								'userMeta'    => array(),
								'sendEmail'   => false,
							);
							$forms[ 'gf-' . $type . '-feed' ] = GFAPI::add_feed( $form_id, $meta, 'gravityformsuserregistration' );
							$id = wp_insert_post(
								array(
									'post_type'    => 'page',
									'post_status'  => 'publish',
									'post_title'   => 'WPRUS GF ' . $type,
									'post_name'    => 'wprus-test-gf-' . $type,
									'post_content' => '[gravityform id="' . $form_id . '" title="false" ajax="false"]',
								)
							);
							$forms[ 'gf-' . $type ] = get_permalink( $id );
						}

						$profile_id = wp_insert_post(
							array(
								'post_type'   => 'um_form',
								'post_status' => 'publish',
								'post_title'  => 'WPRUS profile',
							)
						);

						foreach ( UM()->config()->core_form_meta['profile'] as $key => $value ) {
							update_post_meta( $profile_id, $key, $value );
						}

						unset( $um_fields['user_login'], $um_fields['user_password'], $um_fields['confirm_user_password'] );

						update_post_meta( $profile_id, '_um_custom_fields', $um_fields );

						$id = wp_insert_post(
							array(
								'post_type'    => 'page',
								'post_status'  => 'publish',
								'post_title'   => 'WPRUS UM profile',
								'post_name'    => 'wprus-test-um-profile',
								'post_content' => '[ultimatemember form_id="' . $profile_id . '"]',
							)
						);
						$forms['um-profile'] = get_permalink( $id );

						update_post_meta( $id, '_um_core', 'user' );
						UM()->options()->update( UM()->options()->get_predefined_page_option_key( 'user' ), $id );

						update_option( 'wprus_tests_account_forms', $forms, false );
					}

					$feed = gf_user_registration()->get_feed( $forms['gf-create-feed'] );
					$feed['meta']['userActivationEnable'] = (bool) $request->get_param( 'activation' );
					$feed['meta']['userActivationValue'] = 'manual';
					$settings = get_option( 'wprus' );
					$settings['sites'][0]['outgoing_actions']['create'] = true;
					$settings['sites'][0]['outgoing_actions']['update'] = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;

					gf_user_registration()->update_feed_meta( $feed['id'], $feed['meta'] );
					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer_mode', 'normal', false );
					update_option( 'users_can_register', true );
					update_site_option( 'tml_user_passwords', true );
					update_site_option( 'tml_auto_login', false );
					update_site_option( 'tml_registration_type', $request->get_param( 'emailRegistration' ) ? 'email' : 'default' );
					UM()->options()->update( 'account_general_password', false );
					UM()->options()->update( 'account_name_require', false );

					if ( class_exists( 'MeprOptions' ) ) {
						$options = MeprOptions::fetch();
						$options->disable_wp_registration_form = false;

						// This authenticated test endpoint supplies settings directly, without a settings form.
						$options->store( false );
					}

					return $forms;
				},
			)
		);
	}
);

// The runner saves an editor session through wp-admin before testing member forms.
add_action(
	'init',
	static function () {

		if ( 'anyape_wp_test_tools_e2e_editor' === wp_get_current_user()->user_login ) {
			remove_action( 'init', 'um_block_wpadmin_by_user_role', 99 );
		}
	},
	98
);

// Exercise UM's documented option for editing email on a profile form.
add_filter(
	'um_user_profile_restricted_edit_fields',
	static function ( $fields, $user_id ) {
		$user = get_userdata( $user_id ? $user_id : get_current_user_id() );

		if ( $user && str_starts_with( $user->user_login, 'wprus_test_um_' ) ) {
			return array_values( array_diff( $fields, array( 'user_email' ) ) );
		}

		return $fields;
	},
	10,
	2
);
