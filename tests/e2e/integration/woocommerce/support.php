<?php
/**
 * Prepare WooCommerce checkout and inspect accounts inside the restored browser-test site.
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
			'/woocommerce',
			array(
				'methods'             => 'POST',
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$token = $request->get_header( 'X-WPRUS-Test-Token' );
					$hash  = get_option( 'anyape_wp_test_tools_e2e_auth_token_hash', '' );

					return current_user_can( 'manage_options' ) && is_string( $hash ) && '' !== $hash && is_string( $token ) && '' !== $token && hash_equals( $hash, hash( 'sha256', $token ) );
				},
				'callback'            => static function ( WP_REST_Request $request ) {

					if ( $request->get_param( 'username' ) ) {
						$username = sanitize_user( $request->get_param( 'username' ) );
						$user     = preg_match( '/^wprus_test_wc[a-z0-9_.-]*$/', $username ) ? get_user_by( 'login', $username ) : false;

						if ( ! $user ) {
							return new WP_Error( 'missing_test_customer', 'Test customer not found.', array( 'status' => 404 ) );
						}

						return array(
							'ID'         => $user->ID,
							'user_login' => $user->user_login,
							'user_email' => $user->user_email,
							'first_name' => $user->first_name,
							'last_name'  => $user->last_name,
						);
					}

					$fixture = get_option( 'wprus_tests_wc_fixture' );

					if ( ! $fixture ) {
						$product = new WC_Product_Simple();

						$product->set_name( 'WPRUS checkout test' );
						$product->set_status( 'publish' );
						$product->set_regular_price( '0' );
						$product->set_virtual( true );
						$product->save();

						$checkout = wp_insert_post(
							array(
								'post_type'    => 'page',
								'post_status'  => 'publish',
								'post_title'   => 'WPRUS checkout test',
								'post_name'    => 'wprus-test-checkout',
								'post_content' => '[woocommerce_checkout]',
							)
						);
						$fixture  = array(
							'product'       => $product->get_id(),
							'checkout_page' => $checkout,
						);

						update_option( 'wprus_tests_wc_fixture', $fixture, false );
					}

					update_option( 'woocommerce_checkout_page_id', $fixture['checkout_page'] );
					update_option( 'woocommerce_enable_myaccount_registration', 'yes' );
					update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );
					update_option( 'woocommerce_enable_guest_checkout', 'no' );
					update_option( 'woocommerce_registration_generate_username', $request->get_param( 'generated' ) ? 'yes' : 'no' );
					update_option( 'woocommerce_registration_generate_password', 'no' );
					update_option( 'woocommerce_default_country', 'US:CA' );
					update_option( 'woocommerce_allowed_countries', 'all' );
					update_option( 'woocommerce_calc_taxes', 'no' );
					update_site_option( 'tml_registration_type', 'default' );

					$settings = get_option( 'wprus' );
					$settings['sites'][0]['outgoing_actions']['create']   = true;
					$settings['sites'][0]['outgoing_actions']['update']   = (bool) $request->get_param( 'update' );
					$settings['sites'][0]['outgoing_actions']['password'] = true;
					$peer = get_option( 'wprus_tests_peer' );
					$peer->users['wprus_test_wcduplicate'] = array( 'user_email' => 'wc-existing@example.test' );
					$peer->users['wprus_test_wcduplicate.member'] = array( 'user_email' => 'wc-existing-2@example.test' );

					update_option( 'wprus', $settings );
					update_option( 'wprus_tests_peer', $peer, false );
					update_option( 'wprus_tests_peer_mode', 'normal', false );

					return array(
						'account'      => wc_get_page_permalink( 'myaccount' ),
						'account_edit' => add_query_arg( 'edit-account', '1', wc_get_page_permalink( 'myaccount' ) ),
						'checkout'     => get_permalink( $fixture['checkout_page'] ),
						'product'      => $fixture['product'],
					);
				},
			)
		);
	}
);
