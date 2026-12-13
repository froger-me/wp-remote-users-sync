<?php
/**
 * Prepare fixed settings before the plugin starts.
 *
 * @package Wprus
 */

// Load the shared test settings.
require_once dirname( __DIR__ ) . '/support/settings.php';

use AnyapeWPTestTools\HttpMock;

$GLOBALS['wprus_test_settings'] = wprus_test_settings();

// These plugins load translations during startup; their notices break isolated PHP test responses.
tests_add_filter(
	'doing_it_wrong_trigger_error',
	static function ( $trigger, $function_name, $message ) {

		if ( '_load_textdomain_just_in_time' === $function_name && ! did_action( 'init' ) ) {

			foreach ( array( 'ultimate-member', 'woocommerce', 'gravityforms', 'ninja-forms', 'buddyboss' ) as $domain ) {

				if ( str_contains( $message, '<code>' . $domain . '</code>' ) ) {
					return false;
				}
			}
		}

		return $trigger;
	},
	10,
	3
);

// Load BuddyPress account components in the disposable test site when BuddyPress is selected.
tests_add_filter(
	'pre_option_bp-active-components',
	static function () {
		return array(
			'members'  => 1,
			'settings' => 1,
			'xprofile' => 1,
		);
	}
);

// Install BuddyPress's baseline fields before the toolkit creates its administrator.
tests_add_filter(
	'wp_loaded',
	static function () {

		if ( function_exists( 'buddypress' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			require_once buddypress()->plugin_dir . 'bp-core/admin/bp-core-admin-schema.php';

			bp_update_option( 'bp-xprofile-fullname-field-name', bp_xprofile_fullname_field_name() );
			bp_update_option( 'bp-db-version', bp_get_db_version() );
			bp_core_install(
				array(
					'members'  => 1,
					'settings' => 1,
					'xprofile' => 1,
				)
			);

			// Align the installed baseline field with BuddyPress's configured name.
			$field       = new BP_XProfile_Field( 1 );
			$field->name = bp_xprofile_fullname_field_name();

			$field->save();
			wp_cache_delete( 'fullname_field_id', 'bp_xprofile' );
		}
	},
	PHP_INT_MAX
);

// Keep MemberPress's activation redirect from ending the PHP test process.
tests_add_filter( 'mepr_activation_redirect_url', '__return_empty_string', PHP_INT_MAX );

// Keep Profile Builder's activation redirect from ending the PHP test process.
tests_add_filter(
	'activated_plugin',
	static function () {
		remove_action( 'activated_plugin', 'wppb_activate_plugin_redirect' );
	},
	0
);

// Let the toolkit activate SWPM after WordPress has loaded its page URL functions.
tests_add_filter(
	'pre_option_swpm_db_version',
	static function ( $value ) {

		if ( defined( 'SIMPLE_WP_MEMBERSHIP_DB_VER' ) && ! did_action( 'init' ) ) {
			return SIMPLE_WP_MEMBERSHIP_DB_VER;
		}

		return $value;
	}
);

/**
 * Let the test framework create its administrator before a user is logged in.
 *
 * @param array $data User fields WordPress is about to save.
 * @param bool  $update Whether the account already exists.
 * @return array Unchanged user fields.
 */
function wprus_test_allow_bootstrap_administrator( $data, $update ) {

	if ( ! $update && 'anyape-wp-test-tools-administrator' === $data['user_login'] ) {
		$token = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'bootstrap-token',
					'expiry' => time() + HOUR_IN_SECONDS,
				)
			)
		);
		$clear = HttpMock::response( '{"success":true,"data":{"username_exists":false,"email_exists":false}}' );

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', $token, $token );
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', $clear, $clear );
		remove_filter( 'wp_pre_insert_user_data', 'wprus_test_allow_bootstrap_administrator', PHP_INT_MAX - 1 );
	}

	return $data;
}

tests_add_filter( 'wp_pre_insert_user_data', 'wprus_test_allow_bootstrap_administrator', PHP_INT_MAX - 1, 2 );

tests_add_filter(
	'pre_option_wprus',
	static function () {
		return $GLOBALS['wprus_test_settings'];
	}
);

tests_add_filter(
	'wprus_ready',
	static function ( $plugin, $api, $settings, $logger ) {
		$GLOBALS['wprus_test_ready'] = array( $plugin, $api, $settings, $logger );
	},
	10,
	4
);

// Prepare the optional ProfilePress dependency before plugin activation.
require_once __DIR__ . '/integration/wp-user-avatar/bootstrap.php';

// Other plugin forms do not submit WP-Members's optional custom fields.
require_once __DIR__ . '/integration/wp-members/bootstrap.php';

// Prepare the optional Indeed Membership Pro dependency before its update checks.
require_once __DIR__ . '/integration/indeed-membership-pro/bootstrap.php';
