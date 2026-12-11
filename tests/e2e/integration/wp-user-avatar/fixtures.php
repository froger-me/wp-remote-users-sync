<?php
/**
 * Prepare real ProfilePress forms in the browser runner's saved site.
 *
 * @package Wprus
 */

$wprus_pp_activation = activate_plugin( 'wp-user-avatar/wp-user-avatar.php' );

if ( is_wp_error( $wprus_pp_activation ) ) {
	WP_CLI::error( $wprus_pp_activation->get_error_message() );
}

$wprus_pp_previous_user = get_current_user_id();
$wprus_pp_admin         = get_user_by( 'login', 'anyape_wp_test_tools_e2e_admin' );

if ( ! $wprus_pp_admin ) {
	WP_CLI::error( 'The browser runner administrator is missing.' );
}

// ProfilePress requires activate_plugins even when its installer is called by WP-CLI.
wp_set_current_user( $wprus_pp_admin->ID );
\ProfilePress\Core\RegisterActivation\Base::pp_install();

foreach ( array( 'registration', 'edit-profile', 'password-reset' ) as $wprus_pp_type ) {
	$wprus_pp_id = \ProfilePress\Core\Classes\FormRepository::add_form( 'WPRUS ' . $wprus_pp_type, $wprus_pp_type, '' );

	if ( 'registration' === $wprus_pp_type ) {
		\ProfilePress\Core\Classes\FormRepository::update_form_meta( $wprus_pp_id, $wprus_pp_type, 'form_structure', '[reg-username][reg-email][reg-first-name][reg-password][reg-submit value="Register"]' );
	} elseif ( 'edit-profile' === $wprus_pp_type ) {
		\ProfilePress\Core\Classes\FormRepository::update_form_meta( $wprus_pp_id, $wprus_pp_type, 'form_structure', '[edit-profile-email][edit-profile-first-name][edit-profile-password][edit-profile-confirm-password required="false"][edit-profile-submit value="Save"]' );
	}

	if ( 'registration' === $wprus_pp_type || 'edit-profile' === $wprus_pp_type ) {
		$wprus_pp_message = 'registration' === $wprus_pp_type
			? '<div class="profilepress-reg-status success">Registration successful.</div>'
			: '<div class="profilepress-edit-profile-status success">Account updated successfully.</div>';

		\ProfilePress\Core\Classes\FormRepository::update_form_meta( $wprus_pp_id, $wprus_pp_type, 'success_message', $wprus_pp_message );
	}

	update_option( 'wprus_tests_pp_' . $wprus_pp_type, $wprus_pp_id );

	$wprus_pp_page = wp_insert_post(
		array(
			'ID'           => get_page_by_path( 'wprus-test-pp-' . $wprus_pp_type )?->ID ?? 0,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => 'wprus-test-pp-' . $wprus_pp_type,
			'post_title'   => 'WPRUS ProfilePress ' . $wprus_pp_type,
			'post_content' => '[profilepress-' . $wprus_pp_type . ' id="' . $wprus_pp_id . '"]',
		)
	);
}

update_option( 'users_can_register', true );

wp_insert_post(
	array(
		'ID'           => get_page_by_path( 'wprus-test-pp-account' )?->ID ?? 0,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'wprus-test-pp-account',
		'post_title'   => 'WPRUS ProfilePress account',
		'post_content' => '[profilepress-my-account]',
	)
);

wp_set_current_user( $wprus_pp_previous_user );
