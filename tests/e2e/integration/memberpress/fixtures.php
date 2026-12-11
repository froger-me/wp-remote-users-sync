<?php
/**
 * Prepare real MemberPress registration and account forms for browser tests.
 *
 * @package Wprus
 */

$wprus_mp_activation = activate_plugin( 'memberpress/memberpress.php' );

if ( is_wp_error( $wprus_mp_activation ) ) {
	WP_CLI::error( $wprus_mp_activation->get_error_message() );
}

$wprus_mp_options                                   = MeprOptions::fetch();
$wprus_mp_options->username_is_email                = true;
$wprus_mp_options->require_fname_lname              = false;
$wprus_mp_options->show_address_fields              = false;
$wprus_mp_options->require_address_fields           = false;
$wprus_mp_options->disable_checkout_password_fields = false;
$wprus_mp_options->enable_math_captcha              = false;
$wprus_mp_options->enforce_strong_password          = false;
$wprus_mp_options->require_tos                      = false;
$wprus_mp_options->require_privacy_policy           = false;
$wprus_mp_options->design_enable_account_template   = false;
$wprus_mp_options->design_enable_checkout_template  = false;
$wprus_mp_options->pro_templates                    = array();

foreach ( array(
	'account'  => '[mepr-account-form]',
	'login'    => '[mepr-login-form]',
	'thankyou' => 'Membership registration complete.',
) as $wprus_mp_kind => $wprus_mp_content ) {
	$wprus_mp_page = wp_insert_post(
		array(
			'post_title'   => 'WPRUS MemberPress ' . $wprus_mp_kind,
			'post_name'    => 'wprus-test-mp-' . $wprus_mp_kind,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_content' => $wprus_mp_content,
		),
		true
	);

	if ( is_wp_error( $wprus_mp_page ) ) {
		WP_CLI::error( $wprus_mp_page->get_error_message() );
	}

	$wprus_mp_key                    = $wprus_mp_kind . '_page_id';
	$wprus_mp_options->$wprus_mp_key = $wprus_mp_page;
}

$wprus_mp_options->store( false );

$wprus_mp_product              = new MeprProduct();
$wprus_mp_product->post_title  = 'WPRUS free MemberPress membership';
$wprus_mp_product->post_name   = 'wprus-test-mp-membership';
$wprus_mp_product->post_status = 'publish';
$wprus_mp_product->price       = 0;
$wprus_mp_product->period      = 1;
$wprus_mp_product->period_type = 'lifetime';

$wprus_mp_product_id = $wprus_mp_product->store();

update_option( 'wprus_tests_mp_product', $wprus_mp_product_id );

wp_insert_post(
	array(
		'post_title'   => 'WPRUS MemberPress registration',
		'post_name'    => 'wprus-test-mp-registration',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '[mepr-membership-registration-form id="' . $wprus_mp_product_id . '"]',
	)
);

$wprus_mp_ajax_page = wp_insert_post(
	array(
		'post_title'   => 'WPRUS MemberPress background account form',
		'post_name'    => 'wprus-test-mp-account-ajax',
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_content' => '',
	)
);

update_option( 'wprus_tests_mp_ajax_account_page', $wprus_mp_ajax_page );

$wprus_mp_settings = get_option( 'wprus' );
$wprus_mp_settings['sites'][0]['outgoing_actions']['update'] = true;

update_option( 'wprus', $wprus_mp_settings );
delete_option( 'wprus_tests_mp_temporary' );

delete_option( 'wprus_tests_mp_v241' );
