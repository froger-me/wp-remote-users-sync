<?php
/**
 * Prepare a native User Registration form shared by PHP and browser tests.
 *
 * @package Wprus
 */

/**
 * Save a minimal form with an optional username field.
 *
 * @param bool $email_only Whether the plugin should generate the username.
 * @return int Saved form ID.
 */
function wprus_test_user_registration_form( $email_only = false ) {
	$fields = array();

	foreach ( array( 'user_login', 'user_email', 'user_pass', 'user_confirm_password', 'first_name' ) as $name ) {

		if ( $email_only && 'user_login' === $name ) {
			continue;
		}

		$fields[] = array(
			'field_key'       => $name,
			'general_setting' => array(
				'label'       => $name,
				'field_name'  => $name,
				'required'    => 'first_name' === $name ? '0' : '1',
				'hide_label'  => 'false',
				'placeholder' => '',
				'description' => '',
			),
			'advance_setting' => array(
				'custom_class'       => '',
				'username_character' => '1',
				'username_length'    => '',
			),
		);
	}

	$id = wp_insert_post(
		array(
			'post_type'    => 'user_registration',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS User Registration',
			'post_content' => wp_json_encode( array( array( $fields ) ) ),
		)
	);

	update_post_meta( $id, 'user_registration_form_setting_login_options', 'default' );
	update_post_meta( $id, 'user_registration_form_setting_default_user_role', 'subscriber' );
	update_post_meta( $id, 'user_registration_form_setting_enable_recaptcha_support', 'no' );

	return $id;
}
