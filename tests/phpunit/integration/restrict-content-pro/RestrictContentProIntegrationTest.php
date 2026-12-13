<?php
/**
 * Exercise Restrict Content Pro account checks and successful password changes.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- RCP's native validator reads these temporary test requests.
// phpcs:disable WordPress.Security.NonceVerification.Missing -- These tests construct requests for RCP's data validator, not its public handler.

require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/restrict-content-pro/class-wprus-integration-restrict-content-pro.php';

/** Test real RCP registration preparation and WordPress account writes. */
class RestrictContentProIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Registration enforces account availability rules.
	 *
	 * @return array Registration cases.
	 */
	public static function registration_cases() {
		return array( array( 'available' ), array( 'username' ), array( 'email' ), array( 'unavailable' ), array( 'username', true ) );
	}

	/**
	 * Existing accounts skip new-registration checks and passwords reach the peer.
	 *
	 * @return array Existing-account cases.
	 */
	public static function account_cases() {
		return array( array( 'available' ), array( 'wprus_email_exists' ), array( 'wprus_identity_unavailable' ) );
	}

	/**
	 * Both RCP password entry points send saved passwords.
	 *
	 * @return array Password cases.
	 */
	public static function password_cases() {
		return array( array( false, false ), array( true, false ), array( true, true ) );
	}

	/**
	 * Final email checks cover creation and updates.
	 *
	 * @return array Account write cases.
	 */
	public static function final_field_cases() {
		return array( array( false ), array( true ) );
	}

	/**
	 * Native registration preparation reports remote errors before account insertion.
	 *
	 * @dataProvider registration_cases
	 * @param string $outcome Remote availability result.
	 * @param bool   $email_only Whether checkout uses the email as username.
	 * @return void
	 */
	public function test_registration( $outcome, $email_only = false ) {
		$this->start_rcp();
		$this->queue_registration( $outcome );

		$before = count_users()['total_users'];
		$post   = $_POST;

		wp_set_current_user( 0 );

		$_POST = array(
			'rcp_user_login'        => $email_only ? 'rcp-candidate@example.test' : 'rcp_candidate',
			'rcp_user_email'        => 'rcp-candidate@example.test',
			'rcp_user_pass'         => 'Chosen-Account-Password-1843!',
			'rcp_user_pass_confirm' => 'Chosen-Account-Password-1843!',
		);

		try {
			$user = rcp_validate_user_data();

			$this->assertSame( 'available' !== $outcome, rcp_errors()->has_errors() );

			if ( $email_only ) {
				$identity = new Wprus_Api_Identity( 'identity', $this->settings );

				$this->assertSame( $identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) ), rcp_errors()->get_error_message() );
			}

			if ( 'available' === $outcome ) {
				$identity = new Wprus_Api_Identity( 'identity', $this->settings );

				add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

				try {
					$id = wp_insert_user(
						array(
							'user_login' => $user['login'],
							'user_email' => $user['email'],
							'user_pass'  => $user['password'],
						)
					);

					$this->assertIsInt( $id );
					$this->assertSame( $before + 1, count_users()['total_users'] );
				} finally {
					remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
				}
			} else {
				$this->assertFalse( username_exists( 'rcp_candidate' ) );
				$this->assertSame( $before, count_users()['total_users'] );
			}
		} finally {
			$_POST = $post;
		}
	}

	/**
	 * Renewals reuse the signed-in account without checking its username as new.
	 *
	 * @return void
	 */
	public function test_existing_account_registration() {
		$this->start_rcp();

		$id     = self::factory()->user->create();
		$before = count_users()['total_users'];

		wp_set_current_user( $id );

		$user = rcp_validate_user_data();

		$this->assertFalse( $user['need_new'] );
		$this->assertSame( $id, $user['id'] );
		$this->assertFalse( rcp_errors()->has_errors() );
		$this->assertSame( $before, count_users()['total_users'] );
	}

	/**
	 * Profile conflicts preserve the address, name and password together.
	 *
	 * @dataProvider account_cases
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_profile_email( $outcome ) {
		$this->start_rcp();

		$id       = self::factory()->user->create(
			array(
				'first_name' => 'Original',
				'user_email' => 'rcp-original@example.test',
			)
		);
		$password = get_userdata( $id )->user_pass;

		wp_set_current_user( $id );
		$this->queue_email_change_check( $outcome );
		do_action( 'rcp_edit_profile_form_errors', array( 'rcp_email' => 'rcp-changed@example.test' ), $id );

		$this->assertSame( 'available' !== $outcome, rcp_errors()->has_errors() );

		if ( ! rcp_errors()->has_errors() ) {
			$result = wp_update_user(
				array(
					'ID'         => $id,
					'user_email' => 'rcp-changed@example.test',
					'first_name' => 'Completed',
				)
			);

			$this->assertSame( $id, $result );
		}

		$this->assertSame( 'available' === $outcome ? 'rcp-changed@example.test' : 'rcp-original@example.test', get_userdata( $id )->user_email );
		$this->assertSame( 'available' === $outcome ? 'Completed' : 'Original', get_user_meta( $id, 'first_name', true ) );
		$this->assertSame( $password, get_userdata( $id )->user_pass );
	}

	/**
	 * Password-only and profile forms send successfully saved passwords with updates disabled.
	 *
	 * @dataProvider password_cases
	 * @param bool $reset Whether this is the password-reset form.
	 * @param bool $anonymous Whether a reset key identifies a logged-out account.
	 * @return void
	 */
	public function test_password_delivery( $reset, $anonymous ) {
		$this->require_plugin( 'rcp_errors' );

		$id = self::factory()->user->create();

		wp_set_current_user( $id );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->start_rcp();
		$this->queue_send( 'password' );

		$cookie          = apply_filters( 'rcp_resetpass_cookie_name', 'rcp-resetpass-' . COOKIEHASH );
		$previous_cookie = $_COOKIE[ $cookie ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact pre-test cookie for restoration.

		if ( $anonymous ) {
			$_COOKIE[ $cookie ] = get_userdata( $id )->user_login . ':' . get_password_reset_key( get_userdata( $id ) );

			wp_set_current_user( 0 );
		}

		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {

			if ( $reset ) {
				do_action( 'rcp_password_form_errors', array() );
			} else {
				do_action( 'rcp_edit_profile_form_errors', array( 'rcp_email' => get_userdata( $id )->user_email ), $id );
			}

			wp_update_user(
				array(
					'ID'        => $id,
					'user_pass' => 'Changed-Account-Password-1843!',
				)
			);
			$this->action( 'password' )->notify_remote();

			$this->assertCount( 1, $sent );
			$this->assertSame( get_userdata( $id )->user_login, $sent[0]['username'] );
			$this->assertSame( 'Changed-Account-Password-1843!', $sent[0]['user_pass'] );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );

			if ( null === $previous_cookie ) {
				unset( $_COOKIE[ $cookie ] );
			} else {
				$_COOKIE[ $cookie ] = $previous_cookie;
			}
		}
	}

	/**
	 * Filtered account fields still receive the final remote email check.
	 *
	 * @dataProvider final_field_cases
	 * @param bool $update Whether this is a profile update.
	 * @return void
	 */
	public function test_filtered_account_email( $update ) {
		$this->start_rcp();

		$id     = $update ? self::factory()->user->create() : 0;
		$email  = $update ? get_userdata( $id )->user_email : 'rcp-filtered@example.test';
		$fields = array(
			'user_login' => 'rcp_filtered',
			'user_email' => $email,
			'user_pass'  => 'Chosen-Account-Password-1843!',
		);

		wp_set_current_user( $id );

		if ( $update ) {
			do_action( 'rcp_edit_profile_form_errors', array( 'rcp_email' => $email ), $id );
			$this->queue_email_change_check( 'wprus_email_exists' );
		} else {
			$this->queue_registration( 'available' );
			apply_filters(
				'rcp_user_registration_data',
				array(
					'need_new' => true,
					'login'    => $fields['user_login'],
					'email'    => $email,
				)
			);
			$this->queue_registration( 'email' );
		}

		$filter = static function () {
			return 'taken@example.test';
		};

		add_filter( 'pre_user_email', $filter );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		ob_start();

		try {

			if ( $update ) {
				wp_update_user(
					array(
						'ID'         => $id,
						'user_email' => $email,
					)
				);
			} else {
				wp_insert_user( $fields );
			}

			$this->fail( 'A final conflicting email must stop the write.' );
		} catch ( WPDieException $error ) {

			if ( $update ) {
				$this->assertSame( $email, get_userdata( $id )->user_email );
			} else {
				$this->assertFalse( username_exists( 'rcp_filtered' ) );
				$this->assertNotEmpty( rcp_errors()->get_error_messages() );
			}
		} finally {
			ob_end_clean();
			remove_filter( 'pre_user_email', $filter );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Prepare RCP's request-wide form errors. */
	protected function setUp(): void {
		parent::setUp();

		if ( function_exists( 'rcp_errors' ) ) {

			foreach ( rcp_errors()->get_error_codes() as $code ) {
				rcp_errors()->remove( $code );
			}
		}
	}

	/** Clear request-wide RCP errors before other test classes run. */
	protected function tearDown(): void {

		if ( function_exists( 'rcp_errors' ) ) {

			foreach ( rcp_errors()->get_error_codes() as $code ) {
				rcp_errors()->remove( $code );
			}
		}

		parent::tearDown();
	}

	/**
	 * Include this integration's callbacks in the shared test isolation.
	 *
	 * @param mixed $owner Callback owner.
	 * @return bool Whether the callback belongs to an integration under test.
	 */
	protected function is_integration( $owner ) {
		return $owner instanceof Wprus_Integration_Restrict_Content_Pro || parent::is_integration( $owner );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Start the included integration with the installed RCP functions.
	 *
	 * @return void
	 */
	private function start_rcp() {
		$this->require_plugin( 'rcp_errors' );

		$this->start_integration( Wprus_Integration_Restrict_Content_Pro::class );
	}
}
