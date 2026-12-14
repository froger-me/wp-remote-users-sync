<?php
/**
 * Exercise native User Registration account creation and accepted updates.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Construct native plugin requests in the disposable test database.
// phpcs:disable WordPress.Security.NonceVerification.Missing -- These tests call the native validated-form handler directly.

require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/user-registration/class-wprus-integration-user-registration.php';
require_once WPRUS_PLUGIN_PATH . 'tests/support/user-registration-form.php';

/** Test native forms and final WordPress writes against independent remote checks. */
class UserRegistrationIntegrationTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Registration checks explicit and generated usernames and administrators.
	 *
	 * @return array Registration outcomes.
	 */
	public static function registration_cases() {
		return array(
			array( 'available', false ),
			array( 'username', false ),
			array( 'email', false ),
			array( 'unavailable', false ),
			array( 'available', true ),
			array( 'username', true ),
			array( 'email', true ),
			array( 'unavailable', true ),
			array( 'username', false, true ),
		);
	}

	/**
	 * Confirmed addresses must remain available locally and on connected sites.
	 *
	 * @return array Confirmation outcomes.
	 */
	public static function confirmation_outcomes() {
		return array_merge( self::email_change_outcomes(), array( 'local' => array( 'local' ) ) );
	}

	/**
	 * Native registration creates one checked account or displays the real conflict.
	 *
	 * @dataProvider registration_cases
	 * @param string $outcome Remote availability.
	 * @param bool   $email_only Whether the username is generated.
	 * @param bool   $administrator Whether an administrator uses the form.
	 * @return void
	 */
	public function test_registration( $outcome, $email_only, $administrator = false ) {
		$this->require_plugin( 'UR' );

		$form_id = wprus_test_user_registration_form( $email_only );
		$admin   = $administrator ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0;

		$this->start_integration( Wprus_Integration_User_Registration::class );
		$this->queue_registration( $outcome );
		wp_set_current_user( $admin );

		$before   = count_users()['total_users'];
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {
			$response = $this->submit_registration( $form_id, $email_only );
			$user     = get_user_by( 'login', 'urcandidate' );

			if ( 'available' === $outcome ) {
				$this->assertInstanceOf( WP_User::class, $user );
				$this->assertSame( $before + 1, count_users()['total_users'] );
				$this->assertSame( 'Completed', $user->first_name );
				$this->assertTrue( wp_check_password( 'Chosen-Account-Password-1843!', $user->user_pass ) );
			} else {
				$this->assertFalse( $user );
				$this->assertSame( $before, count_users()['total_users'] );
				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : ( $email_only || 'email' === $outcome ? 'email address is already in use' : 'username is already in use' ), implode( ' ', (array) $response['data']['message'] ) );
			}
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * A WordPress filter cannot introduce an unchecked final registration address.
	 *
	 * @return void
	 */
	public function test_filtered_registration_is_rechecked() {
		$this->require_plugin( 'UR' );

		$form_id = wprus_test_user_registration_form();

		$this->start_integration( Wprus_Integration_User_Registration::class );
		$this->queue_registration( array( 'available', 'email' ) );
		wp_set_current_user( 0 );

		$change = static fn() => 'changed@example.test';

		add_filter( 'pre_user_email', $change );

		try {
			$response = $this->submit_registration( $form_id );

			$this->assertFalse( username_exists( 'urcandidate' ) );
			$this->assertStringContainsString( 'email address is already in use', $response['data']['message'] );
		} finally {
			remove_filter( 'pre_user_email', $change );
		}
	}

	/**
	 * Existing form errors prevent account creation without remote requests.
	 *
	 * @return void
	 */
	public function test_native_registration_errors_are_preserved() {
		$this->require_plugin( 'UR' );

		$form_id = wprus_test_user_registration_form();

		$this->start_integration( Wprus_Integration_User_Registration::class );
		wp_set_current_user( 0 );

		$reject = static fn( $errors ) => array_merge( $errors, array( 'Keep the native error.' ) );

		add_filter( 'user_registration_response_array', $reject );

		try {
			$response = $this->submit_registration( $form_id );

			$this->assertContains( 'Keep the native error.', $response['data']['message'] );
			$this->assertFalse( username_exists( 'urcandidate' ) );
		} finally {
			remove_filter( 'user_registration_response_array', $reject );
		}
	}

	/**
	 * A fallback submission leaves errors with the native form instead of printing JSON.
	 *
	 * @return void
	 */
	public function test_fallback_registration_error() {
		$this->require_plugin( 'UR' );

		$form_id = wprus_test_user_registration_form();

		$this->start_integration( Wprus_Integration_User_Registration::class );
		$this->queue_registration( 'email' );
		wp_set_current_user( 0 );

		$_POST['ur_fallback_submit'] = '1';

		$response = $this->submit_registration( $form_id );

		$this->assertSame( array(), $response );
		$this->assertFalse( username_exists( 'urcandidate' ) );
		$this->assertStringContainsString( 'email address is already in use', implode( ' ', UR_Frontend_Form_Handler::$response_array ) );
	}

	/**
	 * Profile conflicts stop metadata writes before the plugin saves any fields.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_profile_email( $outcome ) {
		$this->require_plugin( 'UR' );

		$id     = self::factory()->user->create( array( 'first_name' => 'Original' ) );
		$user   = get_userdata( $id );
		$fields = ur_get_non_urm_user_profile_fields( $id );
		$values = array(
			'user_registration_user_email' => 'changed@example.test',
			'user_registration_first_name' => 'Changed',
		);
		$form   = array(
			(object) array(
				'field_name' => 'user_email',
				'value'      => $values['user_registration_user_email'],
			),
			(object) array(
				'field_name' => 'first_name',
				'value'      => 'Changed',
			),
		);

		wp_set_current_user( $id );
		$this->start_integration( Wprus_Integration_User_Registration::class );
		$this->queue_email_change_check( $outcome );
		add_filter( 'user_registration_email_change_confirmation', '__return_false' );

		try {
			urm_process_profile_fields( $fields, $values, $form, 0, $id );

			if ( ! ur_notice_count( 'error' ) ) {
				urm_update_user_profile_data( $user, $fields, $values, 0 );
				do_action( 'user_registration_save_profile_details', $id, 0 );
			}

			$this->assertSame( 'available' === $outcome ? 'changed@example.test' : $user->user_email, get_userdata( $id )->user_email );
			$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', get_userdata( $id )->first_name );
			$this->assertSame( 'available' !== $outcome, ur_notice_count( 'error' ) > 0 );
		} finally {
			remove_filter( 'user_registration_email_change_confirmation', '__return_false' );
		}
	}

	/**
	 * Email confirmation failures preserve the old address and pending change.
	 *
	 * @dataProvider confirmation_outcomes
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_confirmed_email( $outcome ) {
		$this->require_plugin( 'UR' );

		$id     = self::factory()->user->create();
		$before = get_userdata( $id )->user_email;

		if ( 'local' === $outcome ) {
			self::factory()->user->create( array( 'user_email' => 'confirmed@example.test' ) );
		}

		update_user_meta( $id, 'user_registration_pending_email', 'confirmed@example.test' );
		$this->start_integration( Wprus_Integration_User_Registration::class );
		$this->queue_email_change_check( $outcome );
		wp_set_current_user( 0 );

		try {
			do_action( 'user_registration_before_email_change_update', $id );
			wp_update_user(
				array(
					'ID'         => $id,
					'user_email' => get_user_meta( $id, 'user_registration_pending_email', true ),
				)
			);
			UR_Form_Handler::delete_pending_email_change( $id );

			$this->assertSame( 'available', $outcome );
			$this->assertSame( 'confirmed@example.test', get_userdata( $id )->user_email );
		} catch ( WPDieException $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertSame( $before, get_userdata( $id )->user_email );
			$this->assertSame( 'confirmed@example.test', get_user_meta( $id, 'user_registration_pending_email', true ) );
		}
	}

	/**
	 * Only an accepted password change is sent when ordinary updates are disabled.
	 *
	 * @return void
	 */
	public function test_saved_password_change() {
		$this->require_plugin( 'UR' );

		$id = self::factory()->user->create();
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;

		$this->reload_settings();
		wp_set_current_user( $id );

		$integration = $this->start_integration( Wprus_Integration_User_Registration::class );
		$proposal    = (object) array(
			'ID'        => $id,
			'user_pass' => 'Accepted password!',
		);
		$errors      = new WP_Error();

		do_action( 'user_registration_save_account_details_errors', $errors, $proposal );
		wp_update_user( $proposal );
		$this->queue_send( 'password' );

		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$integration->send_saved_passwords();

			$this->assertCount( 1, $sent );
			$this->assertTrue( $sent[0]['user_pass_is_hash'] );
			$this->assertTrue( wp_check_password( 'Accepted password!', $sent[0]['user_pass'] ) );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Clear native notices between independent form submissions. */
	protected function setUp(): void {
		parent::setUp();

		if ( function_exists( 'UR' ) ) {
			require_once UR_ABSPATH . 'includes/functions-ur-notice.php';

			update_option( 'user_registration_enable_successfully_registered_email', 'no' );
			update_option( 'user_registration_enable_admin_email', 'no' );
		}

		if ( function_exists( 'ur_clear_notices' ) ) {
			ur_clear_notices();
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Submit the real native form and capture its JSON response.
	 *
	 * @param int  $form_id Native form ID.
	 * @param bool $email_only Whether the username field is omitted.
	 * @return array Native JSON response.
	 */
	private function submit_registration( $form_id, $email_only = false ) {
		$values = array(
			'user_login'            => 'urcandidate',
			'user_email'            => 'urcandidate@example.test',
			'user_pass'             => 'Chosen-Account-Password-1843!',
			'user_confirm_password' => 'Chosen-Account-Password-1843!',
			'first_name'            => 'Completed',
		);

		if ( $email_only ) {
			unset( $values['user_login'] );
		}

		$form = array();

		foreach ( $values as $key => $value ) {
			$form[] = (object) array(
				'field_name' => $key,
				'value'      => $value,
			);
		}

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		ob_start();

		try {
			UR_Frontend_Form_Handler::handle_form( $form, $form_id );
		} catch ( WPDieException $error ) {
			$this->assertSame( '', $error->getMessage() );
		} finally {
			$output = ob_get_clean();

			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		}

		return json_decode( $output, true ) ?? array();
	}
}
