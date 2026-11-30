<?php
/**
 * Connected-site settings and action selection.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__ ) . '/support/class-wprus-test-create.php';

/**
 * Check settings used for synchronization.
 *
 * @group wprus
 */
class SettingsTest extends Wprus_Feature_Test_Case {
	/**
	 * Submitted settings are cleaned before storage without changing secret strings.
	 *
	 * @return void
	 */
	public function test_submitted_settings_are_cleaned_before_storage() {
		$input                               = wprus_test_settings();
		$input['encryption']['aes_key']      = "  key<&>\\'  ";
		$input['encryption']['hmac_key']     = '0';
		$input['encryption']['token_expiry'] = '2400';
		$input['sites'][0]['url']            = 'https://wprus-peer.test/subdir/?a=1&b=2';

		foreach ( array( 'incoming_roles', 'outgoing_roles', 'incoming_meta', 'outgoing_meta' ) as $field ) {
			$input['sites'][0][ $field ] = array( 'Editor', 'custom key!', 'editor', '', array( 'nested' ), 17 );
		}

		$input['sites'][0]['incoming_actions']     = array(
			'login'   => '1',
			'logout'  => '0',
			'unknown' => '1',
		);
		$input['sites'][0]['outgoing_actions']     = 'invalid';
		$input['sites'][0]['incoming_roles_merge'] = '1';
		$input['sites'][0]['extension_note']       = 'keep me';
		$input['sites']['bad_scheme']              = array( 'url' => 'javascript:alert(1)' );
		$input['sites']['bad_type']                = array( 'url' => array( 'https://wprus-peer.test' ) );
		$input['ip_whitelist']                     = "<b>192.0.2.0/24</b>\r\n198.51.100.2";
		$input['logs']                             = array(
			'enable'  => '1',
			'min_num' => '250',
		);
		$input['browser_support']['force_login_logout_strict'] = '1';
		$input['extension_note']                               = 'keep me too';

		$previous_registration = $GLOBALS['wp_registered_settings']['wprus'] ?? null;
		$read_saved_option     = static function () {
			return false;
		};

		$this->settings->plugin_options_menu_main();
		add_filter( 'pre_option_wprus', $read_saved_option, PHP_INT_MAX );

		try {
			update_option( 'wprus', $input );

			$saved = get_option( 'wprus' );

			$this->assertSame( $input['encryption']['aes_key'], $saved['encryption']['aes_key'] );
			$this->assertSame( '0', $saved['encryption']['hmac_key'] );
			$this->assertSame( 2400, $saved['encryption']['token_expiry'] );
			$this->assertSame( array( 0 ), array_keys( $saved['sites'] ) );
			$this->assertSame( $input['sites'][0]['url'], $saved['sites'][0]['url'] );

			foreach ( array( 'incoming_roles', 'outgoing_roles', 'incoming_meta', 'outgoing_meta' ) as $field ) {
				$this->assertSame( array( 'editor', 'customkey' ), $saved['sites'][0][ $field ] );
			}

			$disabled_actions          = array_fill_keys( array( 'login', 'logout', 'create', 'update', 'delete', 'password', 'role', 'meta' ), false );
			$incoming_actions          = $disabled_actions;
			$incoming_actions['login'] = true;

			$this->assertSame( $incoming_actions, $saved['sites'][0]['incoming_actions'] );
			$this->assertSame( $disabled_actions, $saved['sites'][0]['outgoing_actions'] );
			$this->assertTrue( $saved['sites'][0]['incoming_roles_merge'] );
			$this->assertSame( "192.0.2.0/24\r\n198.51.100.2", $saved['ip_whitelist'] );
			$this->assertTrue( $saved['logs']['enable'] );
			$this->assertSame( 250, $saved['logs']['min_num'] );
			$this->assertTrue( $saved['browser_support']['force_login_logout_strict'] );
			$this->assertSame( 'keep me', $saved['sites'][0]['extension_note'] );
			$this->assertSame( 'keep me too', $saved['extension_note'] );
			$this->assertSame( $saved, $this->settings->sanitize_settings( $saved ) );
		} finally {
			remove_filter( 'pre_option_wprus', $read_saved_option, PHP_INT_MAX );
			remove_filter( 'sanitize_option_wprus', array( $this->settings, 'sanitize_settings' ) );

			if ( null === $previous_registration ) {
				unset( $GLOBALS['wp_registered_settings']['wprus'] );
			} else {
				$GLOBALS['wp_registered_settings']['wprus'] = $previous_registration;
			}
		}
	}

	/**
	 * Malformed sections and missing settings produce safe default values.
	 *
	 * @return void
	 */
	public function test_malformed_setting_sections_use_safe_defaults() {
		$input = array(
			'encryption'      => 'invalid',
			'sites'           => 'invalid',
			'logs'            => 'invalid',
			'browser_support' => 'invalid',
			'ip_whitelist'    => array( 'invalid' ),
		);

		foreach ( array( $input, false ) as $submitted ) {
			$result = $this->settings->sanitize_settings( $submitted );

			$this->assertSame( array(), $result['sites'] );
			$this->assertSame( '', $result['ip_whitelist'] );
			$this->assertSame( '', $result['encryption']['aes_key'] );
			$this->assertSame( '', $result['encryption']['hmac_key'] );
			$this->assertSame( Wprus_Settings::DEFAULT_TOKEN_EXPIRY_LENGTH, $result['encryption']['token_expiry'] );
			$this->assertSame( Wprus_Settings::DEFAULT_MIN_LOG, $result['logs']['min_num'] );
			$this->assertFalse( $result['logs']['enable'] );

			foreach ( array( 'force_login_logout_strict', 'force_disable_login_logout_strict', 'silent_login_logout_strict' ) as $field ) {
				$this->assertFalse( $result['browser_support'][ $field ] );
			}
		}
	}

	/** Incoming and outgoing settings are selected independently. */
	public function test_actions_are_selected_by_direction() {
		$this->assertCount( 1, $this->settings->get_sites( 'create', 'incoming' ) );
		$this->assertSame( array(), $this->settings->get_sites( 'create', 'outgoing' ) );
		$this->assertSame( array(), $this->settings->get_sites( 'create', 'invalid' ) );
	}

	/** A different host is not treated as the configured peer. */
	public function test_peer_lookup_requires_the_configured_host() {
		$this->assertIsArray( $this->settings->get_site( 'https://wprus-peer.test', 'update', 'incoming' ) );
		$this->assertFalse( $this->settings->get_site( 'https://unrelated.test', 'update', 'incoming' ) );
	}

	/** Default exclusion rules include ordinary private WordPress fields. */
	public function test_settings_exclude_wordpress_fields_from_metadata() {
		$rules = $this->settings->get_excluded_meta_request_rules();

		$this->assertContains( 'session_tokens', $rules['keys'] );
		$this->assertContains( '_application_passwords', $rules['keys'] );
		$this->assertContains( 'first_name', $rules['keys'] );
		$this->assertNotEmpty( $rules['regex'] );
	}
}
