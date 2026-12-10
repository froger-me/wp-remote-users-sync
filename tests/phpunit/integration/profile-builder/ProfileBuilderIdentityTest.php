<?php
/**
 * Profile Builder checks registrations before saving pending signups or accounts.
 *
 * @package Wprus
 */

// Load the shared test helpers and registration integration.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/profile-builder/class-wprus-integration-profile-builder.php';

use AnyapeWPTestTools\HttpMock;

/** Exercise Profile Builder's registration and email confirmation forms. */
class ProfileBuilderIdentityTest extends Wprus_Feature_Test_Case {
	/**
	 * Startup integration callbacks restored after each test.
	 *
	 * @var array
	 */
	private $startup_callbacks = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Registration settings and remote account conflicts.
	 *
	 * @return array Registration cases.
	 */
	public static function registration_cases() {
		return array(
			'ordinary available'       => array( 'no', false, false ),
			'confirmation available'   => array( 'yes', false, false ),
			'ordinary username taken'  => array( 'no', true, false ),
			'confirmation name taken'  => array( 'yes', true, false ),
			'ordinary email taken'     => array( 'no', false, true ),
			'confirmation email taken' => array( 'yes', false, true ),
		);
	}

	/**
	 * Both activation entry points restore the saved password.
	 *
	 * @return array Activation cases.
	 */
	public static function activation_cases() {
		return array(
			'email link with username'            => array( false, 'username' ),
			'email link with email login'         => array( false, 'email' ),
			'admin confirmation with username'    => array( true, 'username' ),
			'admin confirmation with email login' => array( true, 'email' ),
			'password without account updates'    => array( false, 'username', false ),
		);
	}

	/**
	 * Conflicts appear in the form before an account or pending signup is saved.
	 *
	 * @dataProvider registration_cases
	 * @param string $confirmation Whether Email Confirmation is enabled.
	 * @param bool   $username_exists Whether the remote username exists.
	 * @param bool   $email_exists Whether the remote email exists.
	 * @return void
	 */
	public function test_registration_form_checks_connected_sites( $confirmation, $username_exists, $email_exists ) {

		if ( ! defined( 'WPPB_PLUGIN_DIR' ) ) {
			$this->markTestSkipped( 'Profile Builder must be loaded for its form tests.' );
		}

		require_once WPPB_PLUGIN_DIR . '/front-end/class-formbuilder.php';

		wp_set_current_user( 0 );
		update_option(
			'wppb_general_settings',
			array(
				'emailConfirmation' => $confirmation,
				'loginWith'         => 'username',
			)
		);

		$fields            = array(
			array(
				'id'          => 1,
				'field'       => 'Default - Username',
				'field-title' => 'Username',
				'required'    => 'Yes',
			),
			array(
				'id'          => 2,
				'field'       => 'Default - E-mail',
				'field-title' => 'Email',
				'required'    => 'Yes',
			),
		);
		$form              = new Profile_Builder_Form_Creator(
			array(
				'form_type'   => 'register',
				'form_fields' => $fields,
			)
		);
		$integration       = new Wprus_Integration_Profile_Builder( false );
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => new Wprus_Api_Identity( 'identity', $this->settings ) );
		$context->settings = $this->settings;

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'profile-builder-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue(
			'https://wprus-peer.test/wprus/identity/',
			HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => $username_exists,
							'email_exists'    => $email_exists,
						),
					)
				)
			)
		);
		$integration->wprus_integration_run( $context );

		try {
			$errors = $form->wppb_test_required_form_values(
				array(
					'username' => 'pb_candidate',
					'email'    => 'pb-candidate@example.test',
				)
			);

			$this->assertSame( $username_exists || $email_exists, ! empty( $errors ) );
			$this->assertFalse( username_exists( 'pb_candidate' ) );

			if ( $username_exists || $email_exists ) {
				$this->assertArrayHasKey( 2, $errors );
			}
		} finally {
			$this->remove_integration( $integration );
		}
	}

	/**
	 * Activation sends the final stored password with the completed profile.
	 *
	 * @return void
	 */
	public function test_activation_queues_the_final_account() {

		if ( ! is_plugin_active( 'profile-builder/index.php' ) ) {
			$this->markTestSkipped( 'Profile Builder must be active for its activation listener.' );
		}

		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'pb_activated',
				'user_email' => 'activated@example.test',
				'user_pass'  => 'Confirmed password!',
				'first_name' => 'Confirmed',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( $update );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		wp_cache_set( 'wprus_api_password_plain_text_pwd', 'Temporary password!', 'wprus' );
		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'activation-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue( 'https://wprus-peer.test/wprus/update/', HttpMock::response( '{"success":true,"data":true}' ) );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			do_action( 'wppb_activate_user', $user_id, '', array() );
			$update->notify_remote();

			$this->assertCount( 1, $sent );
			$this->assertSame( 'Confirmed', $sent[0]['first_name'] );
			$this->assertSame( get_userdata( $user_id )->user_pass, $sent[0]['user_pass'] );
			$this->assertTrue( $sent[0]['user_pass_is_hash'] );
			$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
			wp_cache_delete( 'wprus_api_password_plain_text_pwd', 'wprus' );
			$this->remove_integration( $integration );
		}
	}

	/**
	 * Pending signups create no account until confirmation and send the saved password afterward.
	 *
	 * @dataProvider activation_cases
	 * @param bool   $manual Whether an administrator confirms the signup.
	 * @param string $login_with Username or email login setting.
	 * @param bool   $update_enabled Whether to send account profile updates.
	 * @return void
	 */
	public function test_email_confirmation_sends_the_saved_password( $manual, $login_with, $update_enabled = true ) {

		if ( ! defined( 'WPPB_PLUGIN_DIR' ) ) {
			$this->markTestSkipped( 'Profile Builder must be loaded for activation tests.' );
		}

		global $wpdb;

		require_once WPPB_PLUGIN_DIR . '/front-end/register.php';

		wp_set_current_user( 0 );
		update_option(
			'wppb_general_settings',
			array(
				'emailConfirmation'  => 'yes',
				'loginWith'          => $login_with,
				'automaticallyLogIn' => 'No',
			)
		);

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $update_enabled;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( $update );
		$email       = 'confirmed-pb@example.test';
		$username    = 'email' === $login_with ? Wordpress_Creation_Kit_PB::wck_generate_slug( $email ) : 'pb_confirmed';
		$hash        = wp_hash_password( 'Chosen registration password!' );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			wppb_signup_user(
				$username,
				$email,
				'No',
				array(
					'user_login' => $username,
					'user_email' => $email,
					'user_pass'  => $hash,
					'first_name' => 'Confirmed',
					'role'       => 'subscriber',
				)
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read the pending signup created in the disposable test database.
			$signup = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}signups WHERE user_login = %s AND active = 0", $username ) );

			$this->assertNotNull( $signup );
			$this->assertFalse( username_exists( $username ) );
			$this->assertSame( array(), $sent );

			// Confirmation is a later request: the registration password is no longer in memory.
			wp_cache_delete( 'wprus_api_password_plain_text_pwd', 'wprus' );

			if ( $manual ) {
				wppb_manual_activate_signup( $signup->activation_key );
			} else {
				wppb_activate_signup( $signup->activation_key );
			}

			$user = get_user_by( 'login', $username );

			$this->assertInstanceOf( WP_User::class, $user );
			$this->assertTrue( wp_check_password( 'Chosen registration password!', $user->user_pass ) );

			HttpMock::queue(
				'https://wprus-peer.test/wprus/token/',
				HttpMock::response(
					wp_json_encode(
						array(
							'nonce'  => 'confirmed-token',
							'expiry' => time() + 600,
						)
					)
				)
			);

			$endpoint = $update_enabled ? 'update' : 'password';

			HttpMock::queue( 'https://wprus-peer.test/wprus/' . $endpoint . '/', HttpMock::response( '{"success":true,"data":true}' ) );
			$update->notify_remote();
			$integration->send_activation_passwords();

			$this->assertCount( 1, $sent );
			$this->assertSame( $hash, $sent[0]['user_pass'] );

			if ( $update_enabled ) {
				$this->assertSame( 'Confirmed', $sent[0]['first_name'] );
			} else {
				$this->assertArrayNotHasKey( 'first_name', $sent[0] );
			}

			$this->assertTrue( $sent[0]['user_pass_is_hash'] );
			$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Remove this test's pending signup from Profile Builder's table.
			$wpdb->delete( $wpdb->prefix . 'signups', array( 'user_login' => $username ) );
			remove_action( 'wprus_after_firing_action', $capture );
			wp_cache_delete( 'wprus_api_password_plain_text_pwd', 'wprus' );
			$this->remove_integration( $integration );
		}
	}

	/**
	 * Sites without Profile Builder register no integration callbacks.
	 *
	 * @return void
	 */
	public function test_inactive_profile_builder_registers_no_callbacks() {
		add_filter( 'pre_option_active_plugins', '__return_empty_array' );
		add_filter( 'pre_site_option_active_sitewide_plugins', '__return_empty_array' );

		try {
			$integration = $this->start_integration();

			$this->assertFalse( has_action( 'wppb_activate_user', array( $integration, 'track_activation' ) ) );
			$this->assertFalse( has_action( 'wprus_validate_user_creation', array( $integration, 'handle_social_creation_result' ) ) );
			$this->assertFalse( has_filter( 'wprus_action_data', array( $integration, 'attach_activation_password' ) ) );
			$this->assertFalse( has_filter( 'wppb_output_field_errors_filter', array( $integration, 'validate_registration' ) ) );
			$this->assertFalse( has_filter( 'wppb_check_form_field_default-e-mail', array( $integration, 'validate_account_email' ) ) );
		} finally {
			remove_filter( 'pre_option_active_plugins', '__return_empty_array' );
			remove_filter( 'pre_site_option_active_sitewide_plugins', '__return_empty_array' );

			if ( isset( $integration ) ) {
				$this->remove_integration( $integration );
			}
		}
	}

	/**
	 * Pro's step checks may supply only the errors or omit the account ID.
	 *
	 * @return void
	 */
	public function test_partial_step_checks_preserve_existing_errors() {
		$integration = new Wprus_Integration_Profile_Builder( false );
		$errors      = array( 'step' => array( 'email' => 'Existing error' ) );

		$this->assertSame( $errors, $integration->validate_registration( $errors ) );
		$this->assertSame( array(), $integration->validate_registration( array() ) );
		$this->assertSame( '', $integration->validate_account_email( '', array(), array(), 'edit_profile' ) );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Prepare an independent integration without its startup callbacks. */
	protected function setUp(): void {
		parent::setUp();

		global $wp_filter;

		$this->startup_callbacks = array();

		foreach ( $wp_filter as $hook => $callbacks ) {

			foreach ( $callbacks->callbacks as $priority => $entries ) {

				foreach ( $entries as $entry ) {
					$function = $entry['function'];

					if ( is_array( $function ) && $function[0] instanceof Wprus_Integration_Profile_Builder ) {
						$this->startup_callbacks[] = array( $hook, $function, $priority, $entry['accepted_args'] );

						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/** Restore the startup integration after this test's request ends. */
	protected function tearDown(): void {

		foreach ( $this->startup_callbacks as $callback ) {
			add_filter( ...$callback );
		}

		parent::tearDown();
	}

	/**
	 * Start an integration with this test's connection permissions.
	 *
	 * @param Wprus_Api_Update|null $update Optional outgoing update sender.
	 * @return Wprus_Integration_Profile_Builder Started integration.
	 */
	protected function start_integration( $update = null ) {
		$integration       = new Wprus_Integration_Profile_Builder( false );
		$context           = new Wprus_Integration();
		$context->settings = $this->settings;
		$context->api      = array(
			'update'   => $update,
			'password' => $this->action( 'password' ),
		);

		$integration->wprus_integration_run( $context );

		return $integration;
	}

	/**
	 * Remove the callbacks installed for this test's request.
	 *
	 * @param Wprus_Integration_Profile_Builder $integration Integration to remove.
	 * @return void
	 */
	protected function remove_integration( $integration ) {
		remove_action( 'wppb_activate_user', array( $integration, 'track_activation' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( $integration, 'send_activation_passwords' ), PHP_INT_MAX - 100 );
		remove_action( 'wprus_validate_user_creation', array( $integration, 'handle_social_creation_result' ), 10 );

		remove_filter( 'wprus_action_data', array( $integration, 'attach_activation_password' ), PHP_INT_MAX );
		remove_filter( 'wppb_output_field_errors_filter', array( $integration, 'validate_registration' ), PHP_INT_MAX );
		remove_filter( 'wppb_check_form_field_default-e-mail', array( $integration, 'validate_account_email' ), PHP_INT_MAX );
	}
}
