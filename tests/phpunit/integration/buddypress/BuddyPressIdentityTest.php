<?php
/**
 * Check BuddyPress signup, activation and account settings with connected sites.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- These tests construct and restore requests for the third-party plugin handlers.

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise BuddyPress's real account functions and saved signup data. */
class BuddyPressIdentityTest extends Wprus_Registration_Plugin_Test_Case {

	/**
	 * BuddyPress request state restored after each test.
	 *
	 * @var array
	 */
	private $bp_state = array();
	/**
	 * WordPress screen restored after each test.
	 *
	 * @var WP_Screen|null
	 */
	private $screen;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Connected-site signup results.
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
	 * Activation must preserve the password with either account-update setting.
	 *
	 * @return array Activation cases.
	 */
	public static function activation_cases() {
		return array(
			'with account updates'    => array( true ),
			'without account updates' => array( false ),
		);
	}

	/**
	 * Signup checks apply to visitors and administrators.
	 *
	 * @return array Account-check cases.
	 */
	public static function signup_actor_cases() {
		$cases = array();

		foreach ( array( false, true ) as $admin ) {

			foreach ( self::signup_cases() as $name => $case ) {
				$cases[ ( $admin ? 'administrator ' : 'visitor ' ) . $name ] = array( $case[0], $admin );
			}
		}

		return $cases;
	}

	/**
	 * Direct activation, the signup API, and administrator approvals check pending accounts.
	 *
	 * @return array Activation checks.
	 */
	public static function pending_activation_cases() {
		$cases = array();

		foreach ( self::signup_actor_cases() as $name => $case ) {

			foreach ( array( 'direct', 'api', 'bulk' ) as $method ) {
				$cases[ $method . ' ' . $name ] = array( $case[0], $case[1], $method );
			}
		}

		return $cases;
	}

	/**
	 * Native signup errors appear on the fields used by the form and signup API.
	 *
	 * @dataProvider signup_actor_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $admin Whether an administrator submits the signup.
	 * @return void
	 */
	public function test_signup_checks_connected_sites( $outcome, $admin ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$result = bp_core_validate_user_signup( 'wprustestbpcandidate', 'bp-candidate@example.test' );

		$this->assertSame( 'available' !== $outcome, $result['errors']->has_errors(), implode( '; ', $result['errors']->get_error_messages() ) );

		if ( 'available' !== $outcome ) {
			$this->assertContains( 'username' === $outcome ? 'user_name' : 'user_email', $result['errors']->get_error_codes() );
		}
	}

	/**
	 * A saved activation restores the chosen password after WordPress creates the account.
	 *
	 * @dataProvider activation_cases
	 * @param bool $updates Whether outgoing account updates are enabled.
	 * @return void
	 */
	public function test_activation_sends_final_password_and_profile( $updates ) {
		$this->require_buddypress();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( Wprus_Integration_BuddyPress::class, $update );
		$username    = 'wprustestbpactivated';
		$hash        = wp_hash_password( 'Chosen activation password!' );
		$field_id    = bp_xprofile_fullname_field_id();
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		wp_set_current_user( 0 );
		bp_core_signup_user(
			$username,
			'Chosen activation password!',
			'bp-activated@example.test',
			array(
				'password'           => $hash,
				'profile_field_ids'  => (string) $field_id,
				'field_' . $field_id => 'Confirmed Member',
			)
		);

		$signups = BP_Signup::get( array( 'user_login' => $username ) );

		$this->assertFalse( username_exists( $username ) );
		$this->assertCount( 1, $signups['signups'] );

		wp_cache_delete( 'wprus_api_password_pwds', 'wprus' );

		$user_id = bp_core_activate_signup( $signups['signups'][0]->activation_key );

		$this->assertIsInt( $user_id );
		$this->assertSame( $hash, get_userdata( $user_id )->user_pass );

		$this->queue_send( $updates ? 'update' : 'password' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( 1, $sent );
			$this->assertSame( $hash, $sent[0]['user_pass'] );
			$this->assertTrue( $sent[0]['user_pass_is_hash'] );
			$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );

			if ( $updates ) {
				$this->assertSame( get_userdata( $user_id )->display_name, $sent[0]['display_name'] );
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/**
	 * Signup API requests use the same connected-site checks before saving pending accounts.
	 *
	 * @dataProvider signup_actor_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $admin Whether an administrator submits the signup.
	 * @return void
	 */
	public function test_signup_api_checks_connected_sites( $outcome, $admin ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$request = new WP_REST_Request( 'POST' );

		$request->set_body_params(
			array(
				'user_login'        => 'wprustestbprest',
				'user_email'        => 'bp-rest@example.test',
				'password'          => 'Chosen API password!',
				'signup_field_data' => array(
					array(
						'field_id' => bp_xprofile_fullname_field_id(),
						'value'    => 'API Member',
					),
				),
			)
		);

		$response = ( new BP_REST_Signup_Endpoint() )->create_item( $request );

		if ( 'available' === $outcome ) {
			$this->assertInstanceOf( WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_message() : '' );
			$this->assertSame( 200, $response->get_status() );
		} else {
			$this->assertWPError( $response );
			$this->assertSame( 'bp_rest_signup_validation_failed', $response->get_error_code() );
		}

		$this->assertFalse( username_exists( 'wprustestbprest' ) );
	}

	/**
	 * Activation checks availability again before creating an account from an earlier signup.
	 *
	 * @dataProvider pending_activation_cases
	 * @param string $outcome Current connected-site availability.
	 * @param bool   $admin Whether an administrator activates the account.
	 * @param string $method Activation entry point.
	 * @return void
	 */
	public function test_activation_checks_current_availability( $outcome, $admin, $method ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );

		wp_set_current_user( 0 );
		bp_core_signup_user( 'wprustestbpdelayed', 'Chosen password!', 'bp-delayed@example.test', array() );

		$signups  = BP_Signup::get( array( 'user_login' => 'wprustestbpdelayed' ) );
		$key      = $signups['signups'][0]->activation_key;
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );
		$this->queue_registration( $outcome );

		$filtered_signup = $admin && 'direct' === $method;
		$username        = $filtered_signup ? 'wprustestbpfiltered' : 'wprustestbpdelayed';
		$change_login    = static function ( $login ) {

			return 'wprustestbpdelayed' === $login ? 'wprustestbpfiltered' : $login;
		};
		$change_email    = static function ( $email ) {

			return 'bp-delayed@example.test' === $email ? 'bp-final@example.test' : $email;
		};

		// Check the values WordPress will save, including another plugin's username and email filters.
		if ( $filtered_signup ) {
			add_filter( 'pre_user_login', $change_login );
			add_filter( 'pre_user_email', $change_email );
		}

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {

			if ( 'api' === $method ) {
				$request = new WP_REST_Request( 'PUT' );

				$request->set_param( 'activation_key', $key );

				$result = ( new BP_REST_Signup_Endpoint() )->activate_item( $request );

				$this->assertInstanceOf( WP_REST_Response::class, $result );
			} elseif ( 'bulk' === $method ) {
				$result = BP_Signup::activate( array( $signups['signups'][0]->signup_id ) );

				$this->assertCount( 1, $result['activated'] );
			} else {
				$result = bp_core_activate_signup( $key );

				$this->assertIsInt( $result );
			}

			$this->assertSame( 'available', $outcome );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertNotEmpty( $error->getMessage() );
		} finally {
			remove_filter( 'pre_user_login', $change_login );
			remove_filter( 'pre_user_email', $change_email );
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}

		$this->assertSame( 'available' === $outcome, (bool) username_exists( $username ) );

		if ( $filtered_signup && 'available' === $outcome ) {
			$this->assertSame( 'bp-final@example.test', get_user_by( 'login', $username )->user_email );
		}

		bp_members_delete_signup_cache( $signups['signups'][0]->signup_id );

		$signups = BP_Signup::get( array( 'activation_key' => $key ) );

		$this->assertSame( 'available' === $outcome, (bool) $signups['signups'][0]->active );
	}

	/**
	 * Native BuddyPress profile edits keep the WordPress profile and outgoing update aligned.
	 *
	 * @return void
	 */
	public function test_profile_fields_reach_outgoing_updates() {
		$this->require_buddypress();

		$user_id = self::factory()->user->create();
		$update  = $this->action( 'update' );
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		$update->init_notification_hooks();
		$this->queue_send( 'update' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$this->assertNotEmpty( xprofile_get_field( bp_xprofile_fullname_field_id() )->id, 'The BuddyPress name field must exist.' );
			$this->assertTrue( xprofile_set_field_data( bp_xprofile_fullname_field_id(), $user_id, 'Updated Member' ) );
			$update->notify_remote();

			$this->assertSame( 'Updated Member', xprofile_get_field_data( bp_xprofile_fullname_field_id(), $user_id ) );
			$this->assertCount( 1, $sent );
			$this->assertSame( get_userdata( $user_id )->display_name, $sent[0]['display_name'] );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
			remove_action( 'shutdown', array( $update, 'notify_remote' ), PHP_INT_MAX - 100 );
		}
	}

	/**
	 * BuddyPress deletion sends one request on both ordinary sites and networks.
	 *
	 * @return void
	 */
	public function test_account_deletion_reaches_connected_site() {
		$this->require_buddypress();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['delete'] = true;

		$this->reload_settings();

		$user_id           = self::factory()->user->create();
		$username          = get_userdata( $user_id )->user_login;
		$delete            = $this->action( 'delete' );
		$integration       = new Wprus_Integration_BuddyPress( false );
		$context           = new Wprus_Integration();
		$context->settings = $this->settings;
		$context->api      = array( 'delete' => $delete );
		$sent              = array();
		$capture           = static function ( $endpoint, $url, $data ) use ( &$sent ) {

			if ( 'delete' === $endpoint ) {
				$sent[] = $data;
			}
		};

		$integration->wprus_integration_run( $context );
		$delete->init_notification_hooks();
		$this->set_settings_user( $user_id );
		$this->queue_send( 'delete' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$this->assertTrue( bp_core_delete_account( $user_id ) );
			$this->assertFalse( get_userdata( $user_id ) );
			$this->assertCount( 1, $sent );
			$this->assertSame( $username, $sent[0]['username'] );
			$this->assertFalse( $sent[0]['reassign_username'] );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
			remove_action( 'delete_user', array( $delete, 'notify_remote' ), PHP_INT_MAX - 100 );
		}
	}

	/**
	 * Bulk activation sends both completed accounts and their chosen passwords.
	 *
	 * @dataProvider bulk_delivery_cases
	 * @param bool $updates Whether outgoing Update is enabled.
	 * @return void
	 */
	public function test_bulk_activation_sends_every_completed_account( $updates ) {
		$this->require_buddypress();
		$this->assert_bulk_activation_delivery( Wprus_Integration_BuddyPress::class, $updates );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Preserve the shared BuddyPress request objects. */
	protected function setUp(): void {
		parent::setUp();

		$this->bp_state = array();
		$this->screen   = get_current_screen();

		if ( function_exists( 'buddypress' ) ) {
			$bp = buddypress();

			foreach ( array( 'current_component', 'current_action', 'displayed_user', 'loggedin_user' ) as $key ) {
				$value                  = $bp->$key;
				$this->bp_state[ $key ] = is_object( $value ) ? clone $value : $value;
			}
		}
	}

	/** Restore BuddyPress's request before the next test. */
	protected function tearDown(): void {

		if ( $this->bp_state ) {
			$bp = buddypress();

			foreach ( $this->bp_state as $key => $value ) {
				$bp->$key = $value;
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the screen saved before this test's front-end request.
		$GLOBALS['current_screen'] = $this->screen;

		parent::tearDown();
	}

	/**
	 * Require the installed BuddyPress functions and its disposable test tables.
	 *
	 * @return void
	 */
	protected function require_buddypress() {

		if ( defined( 'BP_PLATFORM_VERSION' ) ) {
			$this->markTestSkipped( 'These tests require BuddyPress; BuddyBoss has separate account tests.' );
		}

		$this->require_plugin( 'bp_core_validate_user_signup' );

		set_current_screen( 'front' );

		require_once buddypress()->plugin_dir . 'bp-core/admin/bp-core-admin-schema.php';
		require_once buddypress()->plugin_dir . 'bp-settings/actions/general.php';
	}

	/**
	 * Select the same displayed account used by BuddyPress's settings handlers.
	 *
	 * @param int $user_id Account being edited.
	 * @return void
	 */
	protected function set_settings_user( $user_id ) {
		wp_set_current_user( $user_id );

		$bp                           = buddypress();
		$bp->current_component        = 'settings';
		$bp->current_action           = 'general';
		$bp->displayed_user           = new stdClass();
		$bp->displayed_user->id       = $user_id;
		$bp->displayed_user->userdata = get_userdata( $user_id );
		$bp->loggedin_user->id        = $user_id;
	}
}
