<?php
/**
 * Prepare real WP-Members forms in the browser runner's saved site.
 *
 * @package Wprus
 */

$wprus_wpm_activation = activate_plugin( 'wp-members/wp-members.php' );

if ( is_wp_error( $wprus_wpm_activation ) ) {
	WP_CLI::error( $wprus_wpm_activation->get_error_message() );
}

update_option(
	'wpmembers_fields',
	array(
		array(
			0,
			'Username',
			'username',
			'text',
			'y',
			'y',
			'y',
			'profile' => 0,
		),
		array(
			1,
			'Email',
			'user_email',
			'email',
			'y',
			'y',
			'y',
			'profile' => 1,
		),
		array(
			2,
			'First Name',
			'first_name',
			'text',
			'y',
			'n',
			'y',
			'profile' => 1,
		),
		array(
			3,
			'Password',
			'password',
			'password',
			'y',
			'y',
			'n',
			'profile' => 0,
		),
		array(
			4,
			'Confirm Password',
			'confirm_password',
			'password',
			'y',
			'y',
			'n',
			'profile' => 0,
		),
	)
);

foreach ( array(
	'register' => '[wpmem_form register]',
	'profile'  => '[wpmem_profile]',
) as $wprus_wpm_name => $wprus_wpm_shortcode ) {
	wp_insert_post(
		array(
			'ID'           => get_page_by_path( 'wprus-test-wpm-' . $wprus_wpm_name )?->ID ?? 0,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'wprus-test-wpm-' . $wprus_wpm_name,
			'post_title'   => 'WPRUS WP-Members ' . $wprus_wpm_name,
			'post_content' => $wprus_wpm_shortcode,
		)
	);
}
