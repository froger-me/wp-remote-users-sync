<?php
/**
 * Test BuddyBoss signup, activation and account settings with connected sites.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise BuddyBoss's own signup functions and account-settings API. */
class BuddyBossPlatformIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/**
	 * WordPress creation guard installed for the current test.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $guard;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Signup conflicts are checked for visitors and administrators.
	 *
	 * @return array Signup cases.
	 */
	public static function signup_cases() {
		$cases = array();

		foreach ( array( false, true ) as $admin ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
				$cases[] = array( $outcome, $admin );
			}
		}

		return $cases;
	}

	/**
	 * Completed passwords follow the Password switch with either Update setting.
	 *
	 * @return array Update cases.
	 */
	public static function update_cases() {
		return array( array( true, false ), array( false, false ), array( true, true ), array( false, true ) );
	}

	/**
	 * Settings reject remote conflicts, outages and incorrect current passwords.
	 *
	 * @return array Settings cases.
	 */
	public static function settings_cases() {
		return array( array( 'available' ), array( 'email' ), array( 'unavailable' ), array( 'password' ), array( 'wrong password' ) );
	}

	/**
	 * Signup validation reports native field errors before creating any account.
	 *
	 * @dataProvider signup_cases
	 * @param string $outcome Connected-site availability.
	 * @param bool   $admin Whether an administrator checks the signup.
	 * @return void
	 */
	public function test_signup( $outcome, $admin ) {
		$this->require_buddyboss();

		$id = $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0;

		wp_set_current_user( $id );
		$this->start_buddyboss();
		$this->queue_registration( $outcome );

		$before = count_users()['total_users'];
		$result = bp_core_validate_user_signup( 'wprustestbbcandidate', 'bb-candidate@example.test' );

		$this->assertSame( 'available' !== $outcome, $result['errors']->has_errors(), implode( '; ', $result['errors']->get_error_messages() ) );
		$this->assertSame( $before, count_users()['total_users'] );

		if ( 'available' !== $outcome ) {
			$this->assertContains( 'username' === $outcome ? 'user_name' : 'user_email', $result['errors']->get_error_codes() );
		}
	}

	/**
	 * Activation reuses BuddyBoss's pending WordPress user and sends its final password.
	 *
	 * @dataProvider update_cases
	 * @param bool $updates Whether outgoing Update is enabled.
	 * @param bool $bulk Whether an administrator activates the pending account.
	 * @return void
	 */
	public function test_activation( $updates, $bulk ) {
		$this->require_buddyboss();

		$admin_id = $bulk ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->start_buddyboss();
		$this->queue_registration( 'available' );
		wp_set_current_user( 0 );

		$result   = bp_core_validate_user_signup( 'wprustestbbactivated', 'bb-activated@example.test' );
		$password = 'Chosen-Account-Password-1843!';

		$this->assertFalse( $result['errors']->has_errors() );

		$before = count(
			get_users(
				array(
					'blog_id' => 0,
					'fields'  => 'ID',
				)
			)
		);
		$id     = bp_core_signup_user( $result['user_name'], $password, $result['user_email'], array( 'password' => wp_hash_password( $password ) ) );

		$this->assertIsInt( $id );
		$this->assertCount(
			$before + 1,
			get_users(
				array(
					'blog_id' => 0,
					'fields'  => 'ID',
				)
			)
		);
		$this->assertSame( 2, BP_Signup::check_user_status( $id ) );

		$pending = BP_Signup::get( array( 'user_login' => $result['user_name'] ) );
		$key     = $pending['signups'][0]->activation_key;

		if ( $bulk ) {
			wp_set_current_user( $admin_id );

			$activated = BP_Signup::activate( array( $pending['signups'][0]->signup_id ) );

			$this->assertSame( array( $id ), $activated['activated'] ?? array() );
		} else {
			$this->assertSame( $id, bp_core_activate_signup( $key ) );
		}

		$this->assertCount(
			$before + 1,
			get_users(
				array(
					'blog_id' => 0,
					'fields'  => 'ID',
				)
			)
		);
		$this->assertTrue( wp_check_password( $password, get_userdata( $id )->user_pass, $id ) );

		$data = apply_filters( 'wprus_action_data', array( 'username' => $result['user_name'] ), $updates ? 'update' : 'password', 'https://wprus-peer.test' );

		$this->assertSame( get_userdata( $id )->user_pass, $data['user_pass'] );
		$this->assertTrue( $data['user_pass_is_hash'] );
	}

	/**
	 * Settings API errors leave pending emails and passwords untouched.
	 *
	 * @dataProvider settings_cases
	 * @param string $outcome Connected-site availability or password case.
	 * @return void
	 */
	public function test_settings_api( $outcome ) {
		$this->require_buddyboss();

		$password = 'Chosen-Account-Password-1843!';
		$id       = self::factory()->user->create(
			array(
				'user_email' => 'bb-original@example.test',
				'user_pass'  => $password,
			)
		);

		wp_set_current_user( $id );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;

		$this->reload_settings();
		$this->start_buddyboss();
		$this->queue_registration( in_array( $outcome, array( 'available', 'email', 'unavailable' ), true ) ? $outcome : 'available' );

		$request = new WP_REST_Request( 'POST', '/' . bp_rest_namespace() . '/' . bp_rest_version() . '/account-settings/general' );
		$fields  = array(
			'current_password' => 'wrong password' === $outcome ? 'Incorrect password' : $password,
			'account_email'    => 'password' === $outcome ? 'bb-original@example.test' : 'bb-changed@example.test',
			'pass1'            => 'password' === $outcome ? 'Accepted-BuddyBoss-Password!42' : '',
			'pass2'            => 'password' === $outcome ? 'Accepted-BuddyBoss-Password!42' : '',
		);

		$request->set_param( 'fields', $fields );

		$response = rest_get_server()->dispatch( $request );
		$user     = get_userdata( $id );
		$pending  = bp_get_user_meta( $id, 'pending_email_change', true );

		$this->assertSame( in_array( $outcome, array( 'email', 'unavailable' ), true ) ? 409 : 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'bb-original@example.test', $user->user_email );
		$this->assertSame( 'available' === $outcome ? 'bb-changed@example.test' : null, $pending['newemail'] ?? null );
		$this->assertTrue( wp_check_password( 'password' === $outcome ? $fields['pass1'] : $password, $user->user_pass, $id ) );

		if ( 'password' === $outcome ) {
			$this->assertSame( $fields['pass1'], wp_cache_get( 'wprus_api_password_pwds', 'wprus' )[ get_userdata( $id )->user_pass ] );
		}
	}

	/**
	 * Filters cannot change a validated signup to a conflicting final email.
	 *
	 * @return void
	 */
	public function test_final_signup_fields() {
		$this->require_buddyboss();
		$this->start_buddyboss();
		$this->queue_registration( array( 'available', 'email' ) );
		wp_set_current_user( 0 );

		$result = bp_core_validate_user_signup( 'wprustestbbfiltered', 'bb-submitted@example.test' );
		$filter = static fn() => 'bb-filtered@example.test';
		$before = count_users()['total_users'];

		$this->assertFalse( $result['errors']->has_errors() );
		add_filter( 'pre_user_email', $filter, 100 );

		try {
			bp_core_signup_user( $result['user_name'], 'Chosen password!', $result['user_email'], array() );
			$this->fail( 'A conflicting final email must stop account creation.' );
		} catch ( WPDieException $error ) {
			$this->assertStringContainsString( 'email address is already in use', $error->getMessage() );
			$this->assertSame( $before, count_users()['total_users'] );
		} finally {
			remove_filter( 'pre_user_email', $filter, 100 );
		}
	}

	/**
	 * The members API ignores unsupported email input while saving accepted passwords.
	 *
	 * @return void
	 */
	public function test_member_api_ignores_unsupported_email() {
		$this->require_buddyboss();

		$id = self::factory()->user->create( array( 'user_email' => 'bb-member@example.test' ) );

		wp_set_current_user( $id );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;

		$this->reload_settings();
		$this->start_buddyboss();
		$this->queue_registration( 'unavailable' );

		$request = new WP_REST_Request( 'POST', '/' . bp_rest_namespace() . '/' . bp_rest_version() . '/members/' . $id );

		$request->set_param( 'email', 'bb-member-changed@example.test' );
		$request->set_param( 'password', 'Accepted-Member-Password!42' );

		$response = rest_get_server()->dispatch( $request );
		$user     = get_userdata( $id );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'bb-member@example.test', $user->user_email );
		$this->assertTrue( wp_check_password( 'Accepted-Member-Password!42', $user->user_pass, $id ) );
		$this->assertSame( 'Accepted-Member-Password!42', wp_cache_get( 'wprus_api_password_pwds', 'wprus' )[ get_userdata( $id )->user_pass ] );
	}

	/**
	 * Account deletion sends exactly one request on ordinary sites and networks.
	 *
	 * @return void
	 */
	public function test_account_deletion() {
		$this->require_buddyboss();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['delete'] = true;

		$this->reload_settings();

		$id          = self::factory()->user->create();
		$delete      = $this->action( 'delete' );
		$integration = new Wprus_Integration_BuddyBoss_Platform( false );
		$context     = new Wprus_Integration();
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {

			if ( 'delete' === $endpoint ) {
				$sent[] = $data;
			}
		};

		$context->settings = $this->settings;
		$context->api      = array( 'delete' => $delete );

		$integration->wprus_integration_run( $context );
		$delete->init_notification_hooks();
		wp_set_current_user( $id );

		$previous = buddypress()->loggedin_user->id;

		buddypress()->loggedin_user->id = $id;

		$this->queue_send( 'delete' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$this->assertTrue( bp_core_delete_account( $id ) );
			$this->assertFalse( get_userdata( $id ) );
			$this->assertCount( 1, $sent );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
			remove_action( 'delete_user', array( $delete, 'notify_remote' ), PHP_INT_MAX - 100 );

			buddypress()->loggedin_user->id = $previous;
		}
	}

	/**
	 * No account data may leave before activation; Create then includes the chosen password.
	 *
	 * @return void
	 */
	public function test_pending_signup_is_not_sent() {
		$this->require_buddyboss();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['create'] = true;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['meta'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_meta']            = array( 'bb_custom' );

		$this->reload_settings();

		$create      = $this->action( 'create' );
		$meta        = $this->action( 'meta' );
		$integration = $this->start_buddyboss( $create, $meta );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = array( $endpoint, $data );
		};

		$create->init_notification_hooks();
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );
		$this->queue_registration( 'available' );
		wp_set_current_user( 0 );

		try {
			$result = bp_core_validate_user_signup( 'wprustestbbpending', 'bb-pending@example.test' );
			$id     = bp_core_signup_user( $result['user_name'], 'Chosen password!', $result['user_email'], array( 'password' => wp_hash_password( 'Chosen password!' ) ) );

			$this->assertIsInt( $id );
			update_user_meta( $id, 'bb_custom', 'Saved before activation' );
			$integration->send_activated_accounts();
			$this->assertSame( array(), $sent );

			foreach ( array( 'create', 'update', 'password', 'meta' ) as $endpoint ) {
				$this->assertFalse( apply_filters( 'wprus_allow_outgoing_action', true, $endpoint, 'https://wprus-peer.test', array( 'username' => $result['user_name'] ) ) );
			}

			$pending = BP_Signup::get( array( 'user_login' => $result['user_name'] ) );

			$this->assertSame( $id, bp_core_activate_signup( $pending['signups'][0]->activation_key ) );
			$this->queue_send( 'create' );
			$integration->send_activated_accounts();
			$integration->send_activated_accounts();
			$this->assertCount( 1, $sent );
			$this->assertSame( 'create', $sent[0][0] );
			$this->assertTrue( $sent[0][1]['user_pass_is_hash'] );
			$this->assertTrue( wp_check_password( 'Chosen password!', $sent[0][1]['user_pass'] ) );
			$this->queue_send( 'meta' );
			$meta->notify_remote();
			$this->assertCount( 2, $sent );
			$this->assertSame( 'meta', $sent[1][0] );
			$this->assertSame( 'Saved before activation', $sent[1][1]['update']['bb_custom'][0]['meta_value'] );
		} finally {
			remove_action( 'user_register', array( $create, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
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
		$this->require_buddyboss();
		$this->assert_bulk_activation_delivery( Wprus_Integration_BuddyBoss_Platform::class, $updates );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Remove the current test's creation guard. */
	protected function tearDown(): void {

		if ( $this->guard ) {
			remove_filter( 'wp_pre_insert_user_data', array( $this->guard, 'require_validated_creation' ), PHP_INT_MAX );
		}

		parent::tearDown();
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/** Require BuddyBoss rather than a different plugin exposing BuddyPress functions. */
	private function require_buddyboss() {

		if ( ! defined( 'BP_PLATFORM_VERSION' ) ) {
			$this->markTestSkipped( 'BuddyBoss Platform must be loaded for its account tests.' );
		}
	}

	/**
	 * Start the integration with WordPress's creation guard enabled.
	 *
	 * @param Wprus_Api_Create|null $create Optional Create sender.
	 * @param Wprus_Api_Meta|null   $meta Optional Metadata sender.
	 * @return Wprus_Integration_BuddyBoss_Platform Started integration.
	 */
	private function start_buddyboss( $create = null, $meta = null ) {
		$integration = $this->start_integration( Wprus_Integration_BuddyBoss_Platform::class, null, $create, $meta );

		$this->guard = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $this->guard, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		return $integration;
	}
}
