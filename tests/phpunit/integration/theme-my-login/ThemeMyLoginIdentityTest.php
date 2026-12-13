<?php
/**
 * Check account forms and synchronization for the installed registration plugin.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Simulate the globals read by Theme My Login itself.

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise the plugin's real account functions and form errors. */
class ThemeMyLoginIdentityTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Network signup availability results.
	 *
	 * @return array Signup cases.
	 */
	public static function signup_cases() {
		return array(
			'available'   => array( 'available' ),
			'username'    => array( 'username' ),
			'email'       => array( 'email' ),
			'unavailable' => array( 'unavailable' ),
		);
	}

	/**
	 * Password synchronization respects both outgoing permissions.
	 *
	 * @return array Registration settings.
	 */
	public static function password_cases() {
		return array(
			'chosen with updates'       => array( true, true, true ),
			'chosen without updates'    => array( true, false, true ),
			'generated with updates'    => array( false, true, true ),
			'generated without updates' => array( false, false, true ),
			'password sending disabled' => array( true, true, false ),
		);
	}

	/**
	 * Both visitors and administrators must pass the signup check.
	 *
	 * @return array Signup outcomes and account roles.
	 */
	public static function actor_cases() {
		$cases = array();

		foreach ( array( false, true ) as $admin ) {

			foreach ( self::signup_cases() as $name => $case ) {
				$cases[ ( $admin ? 'administrator ' : 'visitor ' ) . $name ] = array( $case[0], $admin );
			}
		}

		return $cases;
	}

	/**
	 * Network completion covers new users, new sites, and generated passwords.
	 *
	 * @return array Activation settings.
	 */
	public static function network_password_cases() {
		return array(
			'chosen user with updates'       => array( false, true, true, true ),
			'chosen user without updates'    => array( false, true, false, true ),
			'generated user with updates'    => array( false, false, true, true ),
			'generated user without updates' => array( false, false, false, true ),
			'chosen site with updates'       => array( true, true, true, true ),
			'chosen site without updates'    => array( true, true, false, true ),
			'password sending disabled'      => array( false, true, true, false ),
		);
	}

	/**
	 * TML checks pending network signups without changing other plugins' signup checks.
	 *
	 * @dataProvider actor_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $admin Whether an administrator submits the form.
	 * @return void
	 */
	public function test_theme_my_login_network_signup( $outcome, $admin ) {
		$this->require_plugin( 'tml_is_action' );
		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );
		add_filter( 'tml_is_action', '__return_true' );

		$result = is_multisite() ? wpmu_validate_user_signup( 'networkcandidate', 'candidate@example.test' ) : apply_filters(
			'wpmu_validate_user_signup',
			array(
				'user_name'  => 'networkcandidate',
				'user_email' => 'candidate@example.test',
				'errors'     => new WP_Error(),
			)
		);

		$this->assertSame( 'available' !== $outcome, $result['errors']->has_errors() );

		remove_filter( 'tml_is_action', '__return_true' );

		$result = apply_filters(
			'wpmu_validate_user_signup',
			array(
				'user_name'  => 'othercandidate',
				'user_email' => 'other@example.test',
				'errors'     => new WP_Error(),
			)
		);

		$this->assertFalse( $result['errors']->has_errors() );
	}

	/**
	 * Email-only registration validates the saved username rather than the hidden temporary name.
	 *
	 * @dataProvider actor_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $admin Whether an administrator submits the form.
	 * @return void
	 */
	public function test_theme_my_login_email_registration( $outcome, $admin ) {
		$this->require_plugin( 'tml_set_user_login' );

		update_site_option( 'tml_registration_type', 'email' );
		update_site_option( 'tml_user_passwords', false );
		add_filter( 'tml_is_action', '__return_true' );
		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['user_login']       = 'temporaryusername';
		$_POST['user_email']       = 'candidate@example.test';

		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$checked  = array();
		$observe  = static function ( $response, $arguments, $url ) use ( $identity, &$checked ) {

			if ( 'https://wprus-peer.test/wprus/identity/' === $url ) {
				$body      = json_decode( $arguments['body'], true );
				$checked[] = $identity->decrypt_data( $body['wprusdata'] );
			}

			return $response;
		};

		add_filter( 'pre_http_request', $observe, 1, 3 );

		try {
			$errors = apply_filters( 'registration_errors', new WP_Error(), 'temporaryusername', 'candidate@example.test' );

			$this->assertSame( 'available' !== $outcome, $errors->has_errors(), implode( '; ', $errors->get_error_messages() ) );
			$this->assertCount( 1, $checked );
			$this->assertSame( 'candidate@example.test', $checked[0]['username'] );

			if ( 'username' === $outcome ) {
				$this->assertSame( $identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) ), $errors->get_error_message() );
			}
		} finally {
			remove_filter( 'pre_http_request', $observe, 1 );
			remove_filter( 'tml_is_action', '__return_true' );
		}
	}

	/**
	 * Other form validation finishes before connected sites are checked.
	 *
	 * @return void
	 */
	public function test_registration_preserves_later_form_errors() {
		$this->require_plugin( 'tml_set_user_login' );

		update_site_option( 'tml_user_passwords', false );
		$this->start_integration( Wprus_Integration_Theme_My_Login::class );

		wp_set_current_user( 0 );

		$reject = static function ( $errors ) {
			$errors->add( 'tml_test_invalid_field', 'The form is incomplete.' );

			return $errors;
		};

		add_filter( 'registration_errors', $reject, 20 );

		try {
			$result = apply_filters( 'registration_errors', new WP_Error(), 'tml_candidate', 'tml@example.test' );

			$this->assertSame( array( 'tml_test_invalid_field' ), $result->get_error_codes() );
		} finally {
			remove_filter( 'registration_errors', $reject, 20 );
		}
	}

	/**
	 * Registration sends the final saved password with either account-update setting.
	 *
	 * @dataProvider password_cases
	 * @param bool $chosen Whether the registrant chooses a password.
	 * @param bool $updates Whether outgoing account updates are enabled.
	 * @param bool $passwords Whether outgoing passwords are enabled.
	 * @return void
	 */
	public function test_theme_my_login_registration_sends_chosen_password( $chosen, $updates, $passwords ) {
		$this->require_plugin( 'tml_allow_user_passwords' );

		update_site_option( 'tml_user_passwords', $chosen );
		update_option( 'tml_allow_auto_login', false );
		wp_set_current_user( 0 );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();

		$password            = 'Chosen registration password!';
		$_POST['user_pass1'] = $password;
		$_POST['user_pass2'] = $password;
		$update              = $this->action( 'update' );
		$integration         = $this->start_integration( Wprus_Integration_Theme_My_Login::class, $update );

		$this->queue_registration( 'available' );

		$user_id = register_new_user( 'tml_candidate', 'tml@example.test' );

		$this->assertIsInt( $user_id );

		if ( $chosen ) {
			$this->assertTrue( wp_check_password( $password, get_userdata( $user_id )->user_pass ) );
		}

		$this->assert_completed_password( $integration, $update, $user_id, $updates, $passwords );
	}

	/**
	 * Network activation checks current availability for visitors and administrators.
	 *
	 * @dataProvider actor_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $admin Whether an administrator follows the activation link.
	 * @return void
	 */
	public function test_network_activation_checks_before_creating_user( $outcome, $admin ) {
		$this->require_network();

		global $wpdb;

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );
		wpmu_signup_user( 'tmlnetworkcandidate', 'tml-network@example.test', array() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read only this test's pending signup.
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT activation_key FROM {$wpdb->signups} WHERE user_login = %s AND active = 0", 'tmlnetworkcandidate' ) );

		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( $outcome );
		add_filter( 'tml_is_action', '__return_true' );

		try {
			$result = wpmu_activate_signup( $key );

			$this->assertSame( 'available', $outcome );
			$this->assertIsArray( $result );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertNotEmpty( $error->getMessage() );
		} finally {
			remove_filter( 'tml_is_action', '__return_true' );
		}

		$this->assertSame( 'available' === $outcome, (bool) username_exists( 'tmlnetworkcandidate' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify rejection leaves the signup pending.
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT active FROM {$wpdb->signups} WHERE activation_key = %s", $key ) );

		$this->assertSame( 'available' === $outcome ? '1' : '0', $active );
	}

	/**
	 * Completion uses the saved password even if no original password was captured.
	 *
	 * @dataProvider network_password_cases
	 * @param bool $blog Whether activation also creates a site.
	 * @param bool $chosen Whether the user chooses the activation password.
	 * @param bool $updates Whether account updates are enabled.
	 * @param bool $passwords Whether password sending is enabled.
	 * @return void
	 */
	public function test_network_activation_sends_completed_account( $blog, $chosen, $updates, $passwords ) {
		$this->require_network();

		global $wpdb;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();

		$update = $this->action( 'update' );

		$update->init_notification_hooks();

		$integration = $this->start_integration( Wprus_Integration_Theme_My_Login::class, $update );
		$username    = 'tmlnetworkpassword';
		$password    = 'Chosen network password!';

		update_site_option( 'tml_user_passwords', $chosen );
		wp_set_current_user( 0 );

		if ( $blog ) {
			wpmu_signup_blog( get_network()->domain, '/tml-new-site/', 'Theme My Login site', $username, 'tml-network@example.test', array() );
		} else {
			wpmu_signup_user( $username, 'tml-network@example.test', array() );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read only this test's pending signup.
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT activation_key FROM {$wpdb->signups} WHERE user_login = %s AND active = 0", $username ) );

		$this->queue_registration( 'available' );
		add_filter( 'tml_is_action', '__return_true' );
		tml_set_data( 'activation_password', $chosen ? $password : '' );

		$blog_id = 0;

		try {
			$result = wpmu_activate_signup( $key );

			$this->assertIsArray( $result );

			$blog_id = $result['blog_id'] ?? 0;

			// The native TML handler applies this filter after successful activation.
			$this->assertNull( apply_filters( 'tml_ms_activation_redirect', null, $result['user_id'], $blog_id ) );
			$this->assertSame( (int) username_exists( $username ), $result['user_id'] );

			if ( $chosen ) {
				$this->assertTrue( wp_check_password( $password, get_userdata( $result['user_id'] )->user_pass ) );
			}

			wp_cache_delete( 'wprus_api_password_plain_text_pwd', 'wprus' );

			$this->assert_completed_password( $integration, $update, $result['user_id'], $updates, $passwords );
		} finally {
			remove_action( 'shutdown', array( $update, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_filter( 'tml_is_action', '__return_true' );
			tml_set_data( 'activation_password', '' );

			if ( $blog_id ) {
				wpmu_delete_blog( $blog_id, true );
			}
		}
	}

	/**
	 * Activating a site for an existing account preserves its password and sends no new account.
	 *
	 * @return void
	 */
	public function test_existing_network_user_is_not_synchronized_as_new_account() {
		$this->require_network();

		global $wpdb;

		$user_id = self::factory()->user->create();
		$user    = get_userdata( $user_id );
		$hash    = $user->user_pass;
		$update  = $this->action( 'update' );

		$update->init_notification_hooks();

		$integration = $this->start_integration( Wprus_Integration_Theme_My_Login::class, $update );

		update_site_option( 'tml_user_passwords', true );
		wp_set_current_user( 0 );
		wpmu_signup_blog( get_network()->domain, '/tml-existing-site/', 'Existing member site', $user->user_login, $user->user_email, array() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read only this test's pending site signup.
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT activation_key FROM {$wpdb->signups} WHERE user_login = %s AND active = 0", $user->user_login ) );

		add_filter( 'tml_is_action', '__return_true' );
		tml_set_data( 'activation_password', 'Must not replace the existing password!' );

		$blog_id = 0;
		$count   = count(
			get_users(
				array(
					'blog_id' => 0,
					'fields'  => 'ID',
				)
			)
		);
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_before_firing_action', $capture, 10, 3 );

		try {
			$result = wpmu_activate_signup( $key );

			$this->assertIsArray( $result );

			$blog_id = $result['blog_id'];

			apply_filters( 'tml_ms_activation_redirect', null, $result['user_id'], $blog_id );

			$this->assertSame( $user_id, $result['user_id'] );
			$this->assertSame( $hash, get_userdata( $user_id )->user_pass );
			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( 0, $sent );
			$this->assertCount(
				$count,
				get_users(
					array(
						'blog_id' => 0,
						'fields'  => 'ID',
					)
				)
			);

			// Role changes on the connected site must still synchronize normally.
			$this->queue_send( 'update' );
			$user->set_role( 'editor' );
			$update->notify_remote();

			$this->assertCount( 1, $sent );
			$this->assertSame( $user->user_login, $sent[0]['username'] );
		} finally {
			remove_action( 'shutdown', array( $update, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_before_firing_action', $capture );
			remove_filter( 'tml_is_action', '__return_true' );
			tml_set_data( 'activation_password', '' );

			if ( $blog_id ) {
				wpmu_delete_blog( $blog_id, true );
			}
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Require a disposable WordPress network with Theme My Login loaded. */
	protected function require_network() {
		$this->require_plugin( 'tml_ms_get_activation_password' );

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Network activation requires the network test profile.' );
		}
	}

	/**
	 * Assert that one outgoing request carries the final saved password when permitted.
	 *
	 * @param object           $integration Started Theme My Login integration.
	 * @param Wprus_Api_Update $update Outgoing account update handler.
	 * @param int              $user_id Saved account ID.
	 * @param bool             $updates Whether account updates are enabled.
	 * @param bool             $passwords Whether password sending is enabled.
	 * @return void
	 */
	protected function assert_completed_password( $integration, $update, $user_id, $updates, $passwords ) {
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		$this->queue_send( $updates ? 'update' : 'password' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( 1, $sent );

			if ( $passwords ) {
				$this->assertSame( get_userdata( $user_id )->user_pass, $sent[0]['user_pass'] );
				$this->assertTrue( $sent[0]['user_pass_is_hash'] );
				$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );
			} else {
				$this->assertArrayNotHasKey( 'user_pass', $sent[0] );
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}
}
