<?php
/**
 * Check BuddyPress signup, activation and account settings with connected sites.
 *
 * @package Wprus
 */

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
	 * Email requests and later confirmations check availability separately.
	 *
	 * @return array Email settings cases.
	 */
	public static function settings_cases() {
		$cases = array();

		foreach ( array( false, true ) as $confirmation ) {

			foreach ( array( 'available', 'wprus_email_exists', 'wprus_identity_unavailable' ) as $outcome ) {
				$cases[ ( $confirmation ? 'confirmation ' : 'request ' ) . $outcome ] = array( $confirmation, $outcome );
			}
		}

		return $cases;
	}

	/**
	 * Native signup errors appear on the fields used by the form and signup API.
	 *
	 * @dataProvider signup_cases
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_signup_checks_connected_sites( $outcome ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( 0 );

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

		wp_cache_delete( 'wprus_api_password_plain_text_pwd', 'wprus' );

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
	 * Rejected emails preserve the account and pending confirmation instead of reporting success.
	 *
	 * @dataProvider settings_cases
	 * @param bool   $confirmation Whether this is the verification link.
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_settings_email_checks_before_saving( $confirmation, $outcome ) {
		$this->require_buddypress();

		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'bp-original@example.test',
				'user_pass'  => 'Current password!',
			)
		);
		$pending = array(
			'hash'     => 'test-confirmation-hash',
			'newemail' => 'bp-changed@example.test',
		);

		$this->set_settings_user( $user_id );

		if ( $confirmation ) {
			bp_update_user_meta( $user_id, 'pending_email_change', $pending );

			$_GET['verify_email_change'] = $pending['hash'];
			$_SERVER['REQUEST_METHOD']   = 'GET';
		} else {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'submit'   => 'Save Changes',
				'_wpnonce' => wp_create_nonce( 'bp_settings_general' ),
				'pwd'      => 'Current password!',
				'email'    => $pending['newemail'],
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification -- Populate PHP's combined request data for BuddyPress's native nonce check.
		$_REQUEST = $confirmation ? $_GET : $_POST;

		$integration = $this->start_integration( Wprus_Integration_BuddyPress::class );
		$redirect    = static function () {
			throw new RuntimeException( 'BuddyPress redirected after its settings check.' );
		};

		$this->queue_email_change_check( $outcome );
		add_filter( 'wp_redirect', $redirect );

		try {
			$integration->validate_settings_email();

			if ( 'available' !== $outcome ) {
				$this->fail( 'An unavailable address must stop before BuddyPress saves settings.' );
			}

			if ( $confirmation ) {
				bp_settings_verify_email_change();
			} else {
				bp_settings_action_general();
			}
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'BuddyPress redirected after its settings check.', $error->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		$this->assertSame( $confirmation && 'available' === $outcome ? $pending['newemail'] : 'bp-original@example.test', get_userdata( $user_id )->user_email );

		if ( $confirmation && 'available' !== $outcome ) {
			$this->assertSame( $pending, bp_get_user_meta( $user_id, 'pending_email_change', true ) );
		}
	}

	/**
	 * Password-only account settings schedule password delivery independently of profile updates.
	 *
	 * @return void
	 */
	public function test_settings_password_schedules_delivery() {
		$this->require_buddypress();

		$user_id = self::factory()->user->create( array( 'user_pass' => 'Saved new password!' ) );

		$this->start_integration( Wprus_Integration_BuddyPress::class );

		$_POST['pass1'] = 'Saved new password!';

		do_action( 'bp_core_general_settings_after_save', $user_id, '' );

		$this->assertSame( $user_id, wp_cache_get( 'wprus_api_password_user', 'wprus' )->ID );
		$this->assertSame( 'Saved new password!', wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' ) );
	}

	/**
	 * Signup API requests use the same connected-site checks before saving pending accounts.
	 *
	 * @dataProvider signup_cases
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_signup_api_checks_connected_sites( $outcome ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( 0 );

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
	 * @dataProvider signup_cases
	 * @param string $outcome Current connected-site availability.
	 * @return void
	 */
	public function test_activation_checks_current_availability( $outcome ) {
		$this->require_buddypress();
		$this->start_integration( Wprus_Integration_BuddyPress::class );

		wp_set_current_user( 0 );
		bp_core_signup_user( 'wprustestbpdelayed', 'Chosen password!', 'bp-delayed@example.test', array() );

		$signups  = BP_Signup::get( array( 'user_login' => 'wprustestbpdelayed' ) );
		$key      = $signups['signups'][0]->activation_key;
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		$this->queue_registration( $outcome );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {
			$result = bp_core_activate_signup( $key );

			$this->assertSame( 'available', $outcome );
			$this->assertIsInt( $result );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertNotEmpty( $error->getMessage() );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}

		$this->assertSame( 'available' === $outcome, (bool) username_exists( 'wprustestbpdelayed' ) );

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
