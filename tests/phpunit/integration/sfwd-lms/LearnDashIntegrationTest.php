<?php
/**
 * Test LearnDash's own account handling without taking over other integrations.
 *
 * @package Wprus
 */

// Load the shared integration helpers and native LearnDash test operations.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/sfwd-lms/class-wprus-integration-sfwd-lms.php';
require_once WPRUS_PLUGIN_PATH . 'tests/support/learndash.php';

use AnyapeWPTestTools\HttpMock;

/** Exercise native LearnDash payment accounts, messages and account imports. */
class LearnDashIntegrationTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Every built-in payment service uses the same native account creator.
	 *
	 * @return array Payment classes and remote outcomes.
	 */
	public static function payment_cases() {
		$cases = array();

		foreach ( array( 'Learndash_Stripe_Gateway', 'Learndash_Paypal_IPN_Gateway', 'Learndash_Razorpay_Gateway' ) as $gateway_class ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
				$cases[] = array( $gateway_class, $outcome );
			}
		}

		return $cases;
	}

	/**
	 * Import delivery follows Create and Password permissions independently of Update.
	 *
	 * @return array Outgoing action settings.
	 */
	public static function import_cases() {
		return array( array( true, true ), array( false, true ), array( true, false ), array( false, false ), array( true, true, true ), array( false, true, false, true ) );
	}

	/**
	 * Registration redirects can display the account errors produced by WPRUS.
	 *
	 * @return void
	 */
	public function test_registration_messages() {
		$this->require_plugin( 'learndash_get_setting' );

		$integration = $this->start_integration( Wprus_Integration_Sfwd_Lms::class );

		$messages = learndash_login_error_conditions();

		foreach ( array( 'wprus_username_exists', 'wprus_email_exists', 'wprus_identity_unavailable' ) as $code ) {
			$this->assertNotEmpty( $messages[ $code ] );
			$this->assertContains( $code, learndash_login_error_conditions( true ) );
		}

		$this->assertArrayHasKey( 'empty_email', $messages );
		$this->assertSame( 'Custom email message', $integration->registration_messages( array( 'wprus_email_exists' => 'Custom email message' ) )['wprus_email_exists'] );
	}

	/**
	 * Payment accounts either pass the shared check or return the real JSON failure.
	 *
	 * @dataProvider payment_cases
	 * @param string $gateway_class Native payment class.
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_payment_account( $gateway_class, $outcome ) {
		$this->require_plugin( 'learndash_get_setting' );
		$this->start_integration( Wprus_Integration_Sfwd_Lms::class );
		$this->queue_registration( $outcome );
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		ob_start();

		try {
			$user = wprus_test_learndash_payment_user( $gateway_class, 'ld-payment@example.test' );

			$this->assertSame( 'available', $outcome );
			$this->assertInstanceOf( WP_User::class, $user );
		} catch ( WPDieException $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertFalse( email_exists( 'ld-payment@example.test' ) );
		} finally {
			$output = ob_get_clean();

			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		}

		if ( 'available' !== $outcome ) {
			$body = json_decode( $output, true );

			$this->assertFalse( $body['success'] );
			$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : 'email address is already in use', $body['data'][0]['message'] );
		}
	}

	/**
	 * Merely loading LearnDash or entering a payment event cannot replace another form's error handling.
	 *
	 * @return void
	 */
	public function test_other_creation_decisions_are_unchanged() {
		$this->start_integration( Wprus_Integration_Sfwd_Lms::class );

		$error = new WP_Error( 'wprus_email_exists' );

		$this->assertSame( $error, apply_filters( 'wprus_validate_user_creation', $error ) );
		apply_filters( 'learndash_payment_gateway_event_ignore', false, 'stripe_connect', array() );
		$this->assertSame( $error, apply_filters( 'wprus_validate_user_creation', $error ) );
		apply_filters( 'learndash_payment_gateway_event_ignore', true, 'stripe_connect', array() );
		apply_filters( 'learndash_payment_gateway_get_username_from_email', false );
		$this->assertSame( $error, apply_filters( 'wprus_validate_user_creation', $error ) );
	}

	/**
	 * New imports send one completed account per user and never replace an existing user's password.
	 *
	 * @dataProvider import_cases
	 * @param bool $updates Whether Update is enabled.
	 * @param bool $passwords Whether Password is enabled.
	 * @param bool $replace Whether another callback changes the completed password.
	 * @param bool $interrupt Whether the task stops after saving its user rows.
	 * @return void
	 */
	public function test_imported_accounts( $updates, $passwords, $replace = false, $interrupt = false ) {
		$this->require_plugin( 'learndash_get_setting' );

		$existing = self::factory()->user->create( array( 'user_login' => 'ld-existing' ) );
		$before   = get_userdata( $existing )->user_pass;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['create']   = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();

		$create      = $this->action( 'create' );
		$integration = $this->start_integration( Wprus_Integration_Sfwd_Lms::class, $this->action( 'update' ), $create );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = array(
				'endpoint' => $endpoint,
				'data'     => $data,
			);
		};
		$records     = array();

		foreach ( array( 'ld-first', 'ld-second', 'ld-existing' ) as $index => $username ) {
			$records[] = array(
				'wp_user'      => array(
					'ID'         => 100 + $index,
					'user_login' => $username,
					'user_email' => $username . '@example.test',
					'user_pass'  => wp_hash_password( 'Imported password!' ),
				),
				'wp_user_meta' => array( 'first_name' => array( 'Imported ' . $index ) ),
			);
		}

		$create->init_notification_hooks();
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		$token = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'import-token',
					'expiry' => time() + 600,
				)
			)
		);
		$reply = HttpMock::response( '{"success":true}' );

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', $token, $token, $token );
		HttpMock::queue( 'https://wprus-peer.test/wprus/create/', $reply, $reply, $reply );

		try {

			try {
				wprus_test_learndash_import(
					$records,
					function () use ( &$sent, $replace, $interrupt ) {
						$this->assertSame( array(), $sent );

						if ( $replace ) {
							wp_set_password( 'Accepted replacement!', get_user_by( 'login', 'ld-first' )->ID );
						}

						wp_insert_user(
							array(
								'user_login' => 'ld-unrelated',
								'user_email' => 'ld-unrelated@example.test',
								'user_pass'  => 'Unrelated password!',
							)
						);

						$this->assertCount( 1, $sent );
						$this->assertSame( 'ld-unrelated', $sent[0]['data']['username'] );

						if ( $interrupt ) {
							throw new RuntimeException( 'Interrupted after imported rows were saved.' );
						}
					}
				);
			} catch ( RuntimeException $error ) {
				$this->assertTrue( $interrupt );
				$this->assertSame( 'Interrupted after imported rows were saved.', $error->getMessage() );
			}

			do_action( 'learndash_import_task_handled' );
			$this->assertCount( 3, $sent );
			$this->assertSame( $before, get_userdata( $existing )->user_pass );

			foreach ( array_slice( $sent, 1 ) as $index => $request ) {
				$data              = $request['data'];
				$user              = get_user_by( 'login', $data['username'] );
				$expected_password = $replace && 0 === $index ? 'Accepted replacement!' : 'Imported password!';

				$this->assertSame( 'create', $request['endpoint'] );
				$this->assertSame( 'Imported ' . $index, $data['first_name'] );
				$this->assertTrue( wp_check_password( $expected_password, $user->user_pass ) );

				if ( $passwords ) {
					$this->assertTrue( $data['user_pass_is_hash'] );
					$this->assertTrue( wp_check_password( $expected_password, $data['user_pass'] ) );
				} else {
					$this->assertArrayNotHasKey( 'user_pass', $data );
				}
			}
		} finally {
			remove_action( 'user_register', array( $create, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}
}
