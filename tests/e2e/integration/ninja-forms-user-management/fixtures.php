<?php
/**
 * Prepare native Ninja Forms account forms in the browser runner's saved site.
 *
 * @package Wprus
 */

// Prepare the existing simulated connected site and authenticated test controls.
require_once dirname( __DIR__, 2 ) . '/fixtures.php';

foreach ( array( 'ninja-forms/ninja-forms.php', 'ninja-forms-user-management/ninja-forms-user-management.php' ) as $wprus_ninja_plugin ) {
	$wprus_ninja_activation = activate_plugin( $wprus_ninja_plugin );

	if ( is_wp_error( $wprus_ninja_activation ) ) {
		WP_CLI::error( $wprus_ninja_activation->get_error_message() );
	}
}

$wprus_ninja_forms = array();

foreach ( array(
	'register'       => 'register-user',
	'email-register' => 'register-user',
	'profile'        => 'update-profile',
) as $wprus_ninja_name => $wprus_ninja_template ) {
	$wprus_ninja_import                      = json_decode( NF_UserManagement::form_templates( $wprus_ninja_template . '.nff' ), true );
	$wprus_ninja_import['settings']['title'] = 'WPRUS Ninja ' . $wprus_ninja_name;
	$wprus_ninja_actions                     = array();
	$wprus_ninja_email_key                   = '';

	foreach ( $wprus_ninja_import['fields'] as $wprus_ninja_field ) {

		if ( 'Email' === $wprus_ninja_field['label'] ) {
			$wprus_ninja_email_key = $wprus_ninja_field['key'];
		}
	}

	if ( 'email-register' === $wprus_ninja_name ) {
		$wprus_ninja_import['fields']                      = array_values( array_filter( $wprus_ninja_import['fields'], static fn( $field ) => 'Username' !== $field['label'] ) );
		$wprus_ninja_import['settings']['formContentData'] = array_column( $wprus_ninja_import['fields'], 'key' );
	}

	foreach ( $wprus_ninja_import['actions'] as $wprus_ninja_action ) {

		if ( ! in_array( $wprus_ninja_action['type'], array( 'register-user', 'update-profile', 'successmessage', 'save' ), true ) ) {
			continue;
		}

		if ( 'register-user' === $wprus_ninja_action['type'] ) {
			$wprus_ninja_action['login_user_upon_registration'] = 0;
			$wprus_ninja_action['register_user_email']          = 0;
			$wprus_ninja_action['refresh_upon_registration']    = 0;

			if ( 'email-register' === $wprus_ninja_name ) {
				$wprus_ninja_action['username'] = '{field:' . $wprus_ninja_email_key . '}';
			}
		}

		if ( 'update-profile' === $wprus_ninja_action['type'] ) {

			foreach ( $wprus_ninja_import['fields'] as $wprus_ninja_field ) {

				if ( 'Password' === $wprus_ninja_field['label'] ) {
					$wprus_ninja_action['password'] = '{field:' . $wprus_ninja_field['key'] . '}';
				}
			}
		}

		$wprus_ninja_actions[] = $wprus_ninja_action;
	}

	$wprus_ninja_import['actions'] = $wprus_ninja_actions;
	$wprus_ninja_id                = Ninja_Forms()->form()->import_form( $wprus_ninja_import );
	$wprus_ninja_page              = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'WPRUS Ninja ' . $wprus_ninja_name,
			'post_content' => '[ninja_form id="' . $wprus_ninja_id . '"]',
		),
		true
	);

	if ( ! $wprus_ninja_id || is_wp_error( $wprus_ninja_page ) ) {
		WP_CLI::error( 'Could not create the Ninja Forms account form.' );
	}

	$wprus_ninja_field_ids = array();

	foreach ( Ninja_Forms()->form( $wprus_ninja_id )->get_fields() as $wprus_ninja_field ) {
		$wprus_ninja_field_ids[ $wprus_ninja_field->get_setting( 'label' ) ] = $wprus_ninja_field->get_id();
	}

	$wprus_ninja_forms[ $wprus_ninja_name ] = array(
		'url'    => get_permalink( $wprus_ninja_page ),
		'fields' => $wprus_ninja_field_ids,
	);
}

update_option( 'wprus_tests_ninja_forms', $wprus_ninja_forms, false );
update_option( 'users_can_register', true );

deactivate_plugins( array_diff( get_option( 'active_plugins', array() ), array( 'wp-remote-users-sync/wprus.php', 'ninja-forms/ninja-forms.php', 'ninja-forms-user-management/ninja-forms-user-management.php' ) ) );

$wprus_ninja_loader = "<?php\nrequire WP_PLUGIN_DIR . '/wp-remote-users-sync/tests/e2e/integration/ninja-forms-user-management/support.php';\n";

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The browser runner restores this temporary must-use plugin.
file_put_contents( WPMU_PLUGIN_DIR . '/zzz-wprus-ninja-tests.php', $wprus_ninja_loader );
