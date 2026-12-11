<?php
/**
 * Exercise ProfilePress account checks and successful password saves.
 *
 * @package Wprus
 */

// Load the shared account integration test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

use ProfilePress\Core\Classes\RegistrationAuth;
use ProfilePress\Core\Classes\EditUserProfile;

/** Test the installed plugin's real account functions and native errors. */
class ProfilePressIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Registration outcomes.
	 *
	 * @return array Remote availability cases.
	 */
	public static function registration_cases() {
		return array( array( 'available' ), array( 'username' ), array( 'email' ), array( 'unavailable' ) );
	}

	/**
	 * Native registration returns useful messages before creating an account.
	 *
	 * @dataProvider registration_cases
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_registration( $outcome ) {
		$this->require_plugin( 'ppress_get_setting' );
		add_filter( 'ppress_activate_auto_login_after_signup', '__return_false' );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		update_option( 'users_can_register', true );
		wp_set_current_user( 0 );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {
			$response = RegistrationAuth::register_new_user(
				array(
					'reg_username' => 'pp_candidate',
					'reg_email'    => 'pp-candidate@example.test',
					'reg_password' => 'Chosen-Profile-Password!42',
				)
			);

			if ( 'available' === $outcome ) {
				$this->assertNotFalse( username_exists( 'pp_candidate' ) );
			} else {
				$this->assertFalse( username_exists( 'pp_candidate' ) );
				$this->assertStringContainsString( 'profilepress-reg-status', $response );
				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : 'already in use', $response );
			}
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * Native profile validation rejects before custom fields or uploads are touched.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_profile_email( $outcome ) {
		$this->require_plugin( 'ppress_get_setting' );

		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'original@example.test',
				'first_name' => 'Original',
			)
		);

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$this->queue_email_change_check( $outcome );

		$_POST = array(
			'_wpnonce'       => wp_create_nonce( 'pp_plugin_nonce' ),
			'eup_email'      => 'changed@example.test',
			'eup_first_name' => 'Changed',
		);

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'pp_plugin_nonce' );

		// Successful profile saves redirect; catch the redirect after the account has been saved.
		$stop = static function () {
			throw new RuntimeException( 'profile saved' );
		};

		add_filter( 'wp_redirect', $stop );

		try {
			$response = EditUserProfile::update_user_profile( 0 );

			$this->assertNotSame( 'available', $outcome );
			$this->assertStringContainsString( 'wprus_email_exists' === $outcome ? 'already in use' : 'try again later', $response );
			$this->assertSame( 'original@example.test', get_userdata( $user_id )->user_email );
			$this->assertSame( 'Original', get_user_meta( $user_id, 'first_name', true ) );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'available', $outcome );
			$this->assertSame( 'changed@example.test', get_userdata( $user_id )->user_email );
			$this->assertSame( 'Changed', get_user_meta( $user_id, 'first_name', true ) );
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
	}

	/**
	 * ProfilePress preserves another validator's error and performs no account check.
	 *
	 * @return void
	 */
	public function test_existing_errors_are_preserved() {
		$integration = $this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$errors      = new WP_Error( 'existing', 'Keep this form error.' );

		$this->assertSame( $errors, $integration->validate_registration( $errors, 0, array() ) );
		$this->assertSame( $errors, $integration->validate_profile( $errors ) );
		$this->assertSame( 'Keep this form error.', $integration->validate_profile( 'Keep this form error.' ) );
		$this->assertSame( $errors, $integration->validate_checkout( $errors, array() ) );
	}

	/**
	 * A saved account-page password schedules Password without Update.
	 *
	 * @return void
	 */
	public function test_account_password_requires_an_actual_save() {
		$user_id = self::factory()->user->create( array( 'user_pass' => 'Original!42' ) );

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );

		$_POST['password_new'] = 'New\\password!42';

		do_action( 'ppress_myaccount_after_password_change' );

		$this->assertFalse( wp_cache_get( 'wprus_api_password_user', 'wprus' ) );

		wp_update_user(
			array(
				'ID'        => $user_id,
				'user_pass' => 'New\\password!42',
			)
		);
		do_action( 'ppress_myaccount_after_password_change' );

		$this->assertSame( $user_id, wp_cache_get( 'wprus_api_password_user', 'wprus' )->ID );
		$this->assertSame( 'New\\password!42', wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' ) );
	}

	/**
	 * Logged-in checkout errors remain in the native error collection.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_checkout_email( $outcome ) {
		$user_id = self::factory()->user->create();

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$this->queue_email_change_check( $outcome );

		$errors = apply_filters( 'ppress_checkout_registration_validation', new WP_Error(), array( 'user_email' => 'changed@example.test' ) );

		$this->assertSame( 'available' !== $outcome, $errors->has_errors() );
	}

	/**
	 * Checkout creates accounts through the same final insertion guard.
	 *
	 * @dataProvider registration_cases
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_real_checkout_registration( $outcome ) {
		$this->require_plugin( 'ppress_get_setting' );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		update_option( 'users_can_register', true );
		wp_set_current_user( 0 );
		add_filter( 'ppress_checkout_billing_validation', '__return_false' );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		$_POST = array(
			'ppmb_username'   => 'pp_checkout',
			'ppmb_email'      => 'checkout@example.test',
			'ppmb_password'   => 'Checkout-Password!42',
			'ppmb_first_name' => 'Checkout',
			'ppmb_last_name'  => 'Account',
		);

		try {
			$controller = new \ProfilePress\Core\Membership\Controllers\CheckoutController();
			$result     = $controller->register_update_user();

			$this->assertFalse( is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertSame( 'available', $outcome );
			$this->assertNotFalse( username_exists( 'pp_checkout' ) );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : 'already in use', $error->getMessage() );
			$this->assertFalse( username_exists( 'pp_checkout' ) );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
			remove_filter( 'ppress_checkout_billing_validation', '__return_false' );
		}
	}

	/**
	 * Registration checks the username generated by the installed plugin.
	 *
	 * @return void
	 */
	public function test_generated_registration_username() {
		$this->require_plugin( 'ppress_get_setting' );
		$this->start_integration( Wprus_Integration_Wp_User_Avatar::class );
		$this->queue_registration( 'username' );

		update_option( 'users_can_register', true );
		wp_set_current_user( 0 );
		add_filter( 'ppress_registration_username_value', static fn() => 'actual_generated_name' );

		$response = RegistrationAuth::register_new_user(
			array(
				'reg_username' => 'temporary',
				'reg_email'    => 'generated@example.test',
				'reg_password' => 'Generated-Password!42',
			)
		);

		$this->assertStringContainsString( 'already in use', $response );
		$this->assertFalse( username_exists( 'actual_generated_name' ) );
		$this->assertFalse( username_exists( 'temporary' ) );
	}

	/**
	 * Logged-in checkout sends only its own successfully saved password.
	 *
	 * @return void
	 */
	public function test_checkout_password_waits_for_matching_saved_fields() {
		$user_id = self::factory()->user->create( array( 'user_pass' => 'Original-Password!42' ) );

		wp_set_current_user( $user_id );

		$integration = $this->start_integration( Wprus_Integration_Wp_User_Avatar::class );

		do_action( 'ppress_before_checkout_registration', array( 'user_pass' => 'Checkout-New-Password!42' ) );
		wp_update_user(
			array(
				'ID'         => $user_id,
				'first_name' => 'Another save',
			)
		);

		$this->assertFalse( wp_cache_get( 'wprus_api_password_user', 'wprus' ) );

		wp_update_user(
			array(
				'ID'        => $user_id,
				'user_pass' => 'Checkout-New-Password!42',
			)
		);

		$this->assertSame( $user_id, wp_cache_get( 'wprus_api_password_user', 'wprus' )->ID );
		$this->assertSame( 'Checkout-New-Password!42', wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' ) );
		$this->assertFalse( has_action( 'wp_update_user', array( $integration, 'track_checkout_password' ) ) );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Keep optional WP-Members fields from being required on another plugin's forms. */
	protected function setUp(): void {
		parent::setUp();

		if ( is_multisite() ) {
			update_site_option( 'registration', 'user' );
		}

		$fields = get_option( 'wpmembers_fields', array() );

		foreach ( $fields as &$field ) {
			$field[5] = 'n';
		}

		unset( $field );

		update_option( 'wpmembers_fields', $fields );
	}
}
