<?php
/**
 * MemberPress registrations use connected-site checks before saving accounts.
 *
 * @package Wprus
 */

// Load the shared helpers and registration integration.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/memberpress/class-wprus-integration-memberpress.php';

if ( is_file( WPRUS_PLUGIN_PATH . 'dev/wprus-memberpress-temp-integration.php' ) ) {
	require_once WPRUS_PLUGIN_PATH . 'dev/wprus-memberpress-temp-integration.php';
}

use AnyapeWPTestTools\HttpMock;

/** Exercise MemberPress form errors and its WordPress account creation. */
class MemberPressIdentityTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Connected-site replies with both MemberPress username settings.
	 *
	 * @return array Registration cases.
	 */
	public static function registration_results() {
		$cases = array();

		foreach ( array( false, true ) as $email_username ) {

			foreach ( array( 'available', 'username exists', 'email exists', 'unavailable' ) as $result ) {
				$cases[ ( $email_username ? 'email username: ' : 'chosen username: ' ) . $result ] = array( $email_username, $result );
			}
		}

		return $cases;
	}

	/**
	 * Cart account creation during the account step and both Pay Now requests.
	 *
	 * @return array Checkout requests and connected-site replies.
	 */
	public static function cart_registration_results() {
		$cases = array();

		foreach ( array( 'mepr_cart_checkout_validate_step', 'mepr_cart_create_payment_intent', 'mepr_cart_place_order' ) as $action ) {

			foreach ( array( 'available', 'username exists', 'email exists', 'unavailable' ) as $result ) {
				$cases[ $action . ': ' . $result ] = array( $action, $result );
			}
		}

		return $cases;
	}

	/**
	 * MemberPress saves an account only after successful connected-site checks.
	 *
	 * Load MemberPress as a test dependency to exercise its real account model.
	 *
	 * @dataProvider registration_results
	 * @param bool   $email_username Whether MemberPress uses the email as username.
	 * @param string $result Connected-site response to simulate.
	 */
	public function test_registration_checks_before_saving( $email_username, $result ) {

		if ( ! class_exists( 'MeprOptions' ) || ! class_exists( 'MeprUser' ) ) {
			$this->markTestSkipped( 'Load MemberPress as a test dependency to exercise its registration settings and account model.' );
		}

		wp_set_current_user( 0 );

		$identity          = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => $identity );
		$context->settings = $this->settings;
		$params            = array(
			'user_login' => 'memberpress_member',
			'user_email' => 'memberpress@example.test',
		);
		$username          = $email_username ? $params['user_email'] : $params['user_login'];
		$options           = static function ( $options ) use ( $email_username ) {
			$options                    = clone $options;
			$options->username_is_email = $email_username;

			return $options;
		};
		$guard             = array( $identity, 'require_validated_creation' );

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'identity-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue(
			'https://wprus-peer.test/wprus/identity/',
			'unavailable' === $result ? HttpMock::timeout() : HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => 'username exists' === $result,
							'email_exists'    => 'email exists' === $result,
						),
					)
				)
			)
		);
		$integration->wprus_integration_run( $context );

		add_filter( 'mepr_fetch_options', $options );
		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX, 4 );

		try {
			$errors = MeprHooks::apply_filters( 'mepr_validate_signup', array(), wp_slash( $params ) );
			$user   = new MeprUser();

			$user->user_login = $username;
			$user->user_email = $params['user_email'];

			$user->set_password( 'temporary-memberpress-password' );

			if ( 'available' === $result ) {
				$this->assertSame( array(), $errors );

				$id = $user->store();

				$this->assertGreaterThan( 0, $id );
				$this->assertSame( $username, get_userdata( $id )->user_login );
				$this->assertSame( $params['user_email'], get_userdata( $id )->user_email );
			} else {
				$codes = array(
					'username exists' => 'wprus_username_exists',
					'email exists'    => 'wprus_email_exists',
					'unavailable'     => 'wprus_identity_unavailable',
				);
				$code  = $codes[ $result ];

				$this->assertSame( array( $code => $identity->get_public_error_message( new WP_Error( $code ) ) ), $errors );
				$this->assertFalse( username_exists( $username ) );
			}

			if ( 'available' !== $result ) {
				$this->expectException( Wprus_Identity_Creation_Exception::class );
				$identity->require_validated_creation(
					array(
						'user_login' => $username,
						'user_email' => $params['user_email'],
					),
					false,
					null,
					array()
				);
			}
		} finally {
			remove_filter( 'mepr_fetch_options', $options );
			remove_filter( 'mepr_validate_signup', array( $integration, 'validate_registration' ), PHP_INT_MAX );
			remove_action( 'wprus_user_creation_rejected', array( $integration, 'handle_cart_creation_result' ), 10 );
			remove_filter( 'wprus_validate_user_creation', array( $integration, 'validate_cart_creation' ), 10 );
			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX );
		}
	}

	/** Existing form errors and membership purchases by signed-in users need no new account. */
	public function test_existing_errors_and_signed_in_purchases_are_preserved() {
		$identity          = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => $identity );
		$context->settings = $this->settings;
		$errors            = array( 'terms' => 'Please accept the terms.' );

		$integration->wprus_integration_run( $context );

		try {
			wp_set_current_user( 0 );
			$this->assertSame( $errors, apply_filters( 'mepr_validate_signup', $errors, array() ) );

			$id = self::factory()->user->create();

			wp_set_current_user( $id );
			$this->assertSame( array(), apply_filters( 'mepr_validate_signup', array(), array() ) );
		} finally {
			remove_filter( 'mepr_validate_signup', array( $integration, 'validate_registration' ), PHP_INT_MAX );
			remove_action( 'wprus_user_creation_rejected', array( $integration, 'handle_cart_creation_result' ), 10 );
			remove_filter( 'wprus_validate_user_creation', array( $integration, 'validate_cart_creation' ), 10 );
		}
	}

	/**
	 * Run MemberPress's real cart account methods in each checkout request.
	 *
	 * Stop after account creation so these tests do not invoke a payment gateway.
	 *
	 * @dataProvider cart_registration_results
	 * @param string $action Checkout request that creates the account.
	 * @param string $result Connected-site response to simulate.
	 */
	public function test_cart_registration_checks_before_saving( $action, $result ) {

		if ( ! class_exists( 'MeprCartCheckoutCtrl' ) ) {
			$this->markTestSkipped( 'Load MemberPress as a test dependency to exercise cart account creation.' );
		}

		wp_set_current_user( 0 );
		MeprCartSessionService::reset_session_cache();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Save the request for restoration after the test.
		$previous_post     = $_POST;
		$previous_cookie   = $_COOKIE;
		$identity          = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => $identity );
		$context->settings = $this->settings;
		$email             = 'cart-member@example.test';
		$hook              = 'wp_ajax_nopriv_' . $action;
		$guard             = array( $identity, 'require_validated_creation' );
		$controller        = ( new ReflectionClass( MeprCartCheckoutCtrl::class ) )->newInstanceWithoutConstructor();
		$method            = new ReflectionMethod( $controller, 'mepr_cart_checkout_validate_step' === $action ? 'validate_account_step' : 'maybe_create_guest_account_inline' );
		$options           = static function ( $options ) {
			$options                                   = clone $options;
			$options->disable_checkout_password_fields = false;
			$options->require_fname_lname              = false;
			$options->enable_math_captcha              = false;
			$options->enforce_strong_password          = false;

			return $options;
		};
		$die_handler       = static function () {
			return static function () {
				throw new RuntimeException( 'Response sent.' );
			};
		};
		$completed         = false;

		$method->setAccessible( true );
		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'cart-identity-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue(
			'https://wprus-peer.test/wprus/identity/',
			'unavailable' === $result ? HttpMock::timeout() : HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => 'username exists' === $result,
							'email_exists'    => 'email exists' === $result,
						),
					)
				)
			)
		);
		$integration->wprus_integration_run( $context );

		add_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );
		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX, 4 );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );
		add_filter( 'send_auth_cookies', '__return_false' );

		// The actual account methods run under WordPress's checkout action, without payments.
		remove_all_actions( $hook );

		try {
			// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.WP.GlobalVariablesOverride.Prohibited -- Submit account data to MemberPress's account methods and restore the request afterwards.
			$_POST['account'] = array(
				'email'            => $email,
				'password'         => 'temporary-cart-password',
				'password_confirm' => 'temporary-cart-password',
			);

			unset( $_COOKIE['mepr_cart'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.WP.GlobalVariablesOverride.Prohibited

			$session = MeprCartSessionService::current_session();
			$run     = static function () use ( $method, $controller, $session, $action, &$completed ) {

				if ( 'mepr_cart_checkout_validate_step' === $action ) {
					$method->invoke( $controller, $session );
				} else {
					$method->invoke( $controller );
				}

				$completed = true;
			};

			add_action( $hook, $run );
			ob_start();

			try {
				do_action( $hook );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( 'Response sent.', $exception->getMessage() );
			} finally {
				$body = json_decode( ob_get_clean(), true );
			}

			if ( 'available' === $result ) {
				$user = get_user_by( 'email', $email );

				$this->assertInstanceOf( WP_User::class, $user );
				$this->assertSame( $email, $user->user_login );
				$this->assertSame( $user->ID, get_current_user_id() );
				$this->assertNull( MeprCartSession::find_by_key( $session->session_key ) );
				$this->assertSame( $user->ID, (int) MeprCartSessionService::current_session()->user_id );

				if ( 'mepr_cart_checkout_validate_step' === $action ) {
					$this->assertTrue( $body['success'] );
					$this->assertSame( $user->ID, $body['data']['user_id'] );
				} else {
					$this->assertTrue( $completed );
				}
			} else {
				$codes = array(
					'username exists' => 'wprus_username_exists',
					'email exists'    => 'wprus_email_exists',
					'unavailable'     => 'wprus_identity_unavailable',
				);
				$code  = $codes[ $result ];

				$this->assertFalse( $body['success'] );
				$this->assertSame( $code, $body['data']['code'] );
				$this->assertSame(
					$identity->get_public_error_message( new WP_Error( 'unavailable' === $result ? $code : 'wprus_email_exists' ) ),
					$body['data']['message']
				);
				$this->assertFalse( email_exists( $email ) );
				$this->assertNotEmpty( MeprCartSession::find_by_key( $session->session_key ) );
			}
		} finally {
			remove_all_actions( $hook );
			remove_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );
			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX );
			remove_action( 'wprus_user_creation_rejected', array( $integration, 'handle_cart_creation_result' ), 10 );
			remove_filter( 'wprus_validate_user_creation', array( $integration, 'validate_cart_creation' ), 10 );
			remove_filter( 'mepr_validate_signup', array( $integration, 'validate_registration' ), PHP_INT_MAX );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			remove_filter( 'send_auth_cookies', '__return_false' );
			MeprCartSessionService::reset_session_cache();

			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the request after cart account creation.
			$_POST   = $previous_post;
			$_COOKIE = $previous_cookie;
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/** Submitted cart fields cannot select the cart error response outside checkout. */
	public function test_cart_fields_outside_checkout_do_not_select_cart_error_response() {
		wp_set_current_user( 0 );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Save the request for restoration after the test.
		$previous_post     = $_POST;
		$identity          = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => $identity );
		$context->settings = $this->settings;
		$guard             = array( $identity, 'require_validated_creation' );

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'identity-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue(
			'https://wprus-peer.test/wprus/identity/',
			HttpMock::response( '{"success":true,"data":{"username_exists":true,"email_exists":false}}' )
		);
		$integration->wprus_integration_run( $context );
		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX, 4 );

		try {
			// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate submitted cart fields without running a cart action.
			$_POST['action']  = 'mepr_cart_checkout_validate_step';
			$_POST['account'] = array( 'email' => 'unrelated@example.test' );
			// phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.WP.GlobalVariablesOverride.Prohibited

			$this->expectException( Wprus_Identity_Creation_Exception::class );
			wp_create_user( 'unrelated@example.test', 'temporary-password', 'unrelated@example.test' );
		} finally {
			$this->assertFalse( email_exists( 'unrelated@example.test' ) );
			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX );
			remove_action( 'wprus_user_creation_rejected', array( $integration, 'handle_cart_creation_result' ), 10 );
			remove_filter( 'wprus_validate_user_creation', array( $integration, 'validate_cart_creation' ), 10 );
			remove_filter( 'mepr_validate_signup', array( $integration, 'validate_registration' ), PHP_INT_MAX );

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the submitted request.
			$_POST = $previous_post;
		}
	}

	/**
	 * The normal form keeps the email and username together when a check fails.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_account_email_change_checks_before_username_change( $outcome ) {
		$this->check_memberpress_email_change( $outcome, false );
	}

	/**
	 * The background account form uses the same checks before renaming the user.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_background_account_email_change_checks_before_saving( $outcome ) {
		$this->check_memberpress_email_change( $outcome, true );
	}

	/** Invalid ordinary account fields must not leave the username changed alone. */
	public function test_native_account_errors_prevent_username_change() {

		if ( ! class_exists( 'MeprOptions' ) ) {
			$this->markTestSkipped( 'MemberPress must be loaded for account form tests.' );
		}

		$id = self::factory()->user->create(
			array(
				'user_login' => 'old-member@example.test',
				'user_email' => 'old-member@example.test',
			)
		);

		wp_set_current_user( $id );

		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => new Wprus_Api_Identity( 'identity', $this->settings ) );
		$context->settings = $this->settings;
		$options           = static function ( $options ) {
			$options                      = clone $options;
			$options->username_is_email   = true;
			$options->require_fname_lname = true;

			return $options;
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the account form for restoration.
		$previous_post = $_POST;

		add_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );
		remove_all_actions( 'init' );
		$integration->wprus_integration_run( $context );
		add_action( 'init', array( MeprCtrlFactory::fetch( 'account' ), 'maybe_update_username' ) );

		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Submit a verified form without the required first and last names.
			$_POST = array(
				'user_email'           => 'new-member@example.test',
				'mepr-process-account' => 'Y',
				'mepr_account_nonce'   => wp_create_nonce( 'update_account' ),
			);

			do_action( 'init' );

			$this->assertSame( 'old-member@example.test', get_userdata( $id )->user_login );
			$this->assertSame( 'old-member@example.test', get_userdata( $id )->user_email );
		} finally {
			remove_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the account submission.
			$_POST = $previous_post;
		}
	}

	/** The default integration list loads MemberPress support when the plugin is active. */
	public function test_active_memberpress_registers_its_integration() {
		$registered = null;
		$active     = static function ( $plugins ) {
			$plugins[] = 'memberpress/memberpress.php';

			return $plugins;
		};
		$capture    = static function ( $integration, $slug ) use ( &$registered ) {

			if ( 'memberpress' === $slug ) {
				$registered = $integration;
			}
		};

		add_filter( 'option_active_plugins', $active );

		add_action( 'wprus_did_register_integration', $capture, 10, 2 );

		try {
			Wprus_Integration::init();
			$this->assertInstanceOf( Wprus_Integration_MemberPress::class, $registered );
			$this->assertSame( 10, has_action( 'wprus_integration_run', array( $registered, 'wprus_integration_run' ) ) );
		} finally {
			remove_filter( 'option_active_plugins', $active );
			remove_action( 'wprus_did_register_integration', $capture, 10 );

			if ( $registered ) {
				remove_action( 'wprus_integration_run', array( $registered, 'wprus_integration_run' ) );
			}
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Select the integration whose MemberPress behavior is being exercised.
	 *
	 * @return Wprus_Integration_MemberPress|Wprus_MP_Temp_Integration Integration under test.
	 */
	protected function integration() {
		return new Wprus_Integration_MemberPress( false );
	}

	/** Prepare an independent checker when MemberPress was loaded at test startup. */
	protected function setUp(): void {
		parent::setUp();

		global $wp_filter;

		foreach ( array( 'mepr_validate_signup', 'wprus_user_creation_rejected', 'wprus_validate_user_creation', 'mepr_validate_account', 'mepr_validate_account_ajax', 'wprus_action_data', 'wp_pre_insert_user_data', 'init' ) as $hook ) {

			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {

				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];

					if ( is_array( $function ) && ( $function[0] instanceof Wprus_Integration_MemberPress || $function[0] instanceof Wprus_MP_Temp_Integration ) ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Exercise MemberPress's username update and account save using a real user.
	 *
	 * @param string $outcome Connected-site reply.
	 * @param bool   $background Whether to use the background account form.
	 * @return void
	 */
	private function check_memberpress_email_change( $outcome, $background ) {

		if ( ! class_exists( 'MeprAccountCtrl' ) ) {
			$this->markTestSkipped( 'MemberPress must be loaded for account form tests.' );
		}

		$id = self::factory()->user->create(
			array(
				'user_login'   => 'old-member@example.test',
				'user_email'   => 'old-member@example.test',
				'display_name' => 'old-member@example.test',
				'role'         => 'subscriber',
			)
		);

		wp_set_current_user( $id );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		if ( 'available' === $outcome ) {
			HttpMock::reset();

			$token = HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'email-token',
						'expiry' => time() + HOUR_IN_SECONDS,
					)
				)
			);
			$reply = HttpMock::response( '{"success":true,"data":{"username_exists":false,"email_exists":false}}' );

			HttpMock::queue( 'https://wprus-peer.test/wprus/token/', $token, $token );
			HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', $reply, $reply );
		}

		$identity          = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration       = $this->integration();
		$context           = new Wprus_Integration();
		$context->api      = array( 'identity' => $identity );
		$context->settings = $this->settings;
		$controller        = MeprCtrlFactory::fetch( 'account' );
		$options           = static function ( $options ) {
			$options                    = clone $options;
			$options->username_is_email = true;

			return $options;
		};
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Save and restore the account submission.
		$previous_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the request for restoration.
		$previous_request = $_REQUEST;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the original value without changing it.
		$previous_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$die_handler     = static function () {
			return static function () {
				throw new RuntimeException( 'Response sent.' );
			};
		};

		$integration->wprus_integration_run( $context );
		add_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );
		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		try {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Submit and restore a valid MemberPress account form.
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array(
				'user_email'           => 'new-member@example.test',
				'mepr-process-account' => 'Y',
				'mepr_account_nonce'   => wp_create_nonce( 'update_account' ),
			);
			$_REQUEST['nonce']         = wp_create_nonce( 'mepr_account_update' );
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

			if ( $background ) {
				ob_start();

				try {
					$controller->save_profile_fields();
				} catch ( RuntimeException $exception ) {
					$this->assertSame( 'Response sent.', $exception->getMessage() );
				} finally {
					$body = json_decode( ob_get_clean(), true );
				}

				$this->assertSame( 'available' === $outcome, $body['success'] );
			} else {
				remove_all_actions( 'init' );
				add_action( 'init', array( $integration, 'check_email_before_username_change' ), 9 );
				add_action( 'init', array( $controller, 'maybe_update_username' ) );
				do_action( 'init' );

				$user   = MeprUtils::get_currentuserinfo();
				$errors = MeprHooks::apply_filters( 'mepr_validate_account', array(), $user );

				$this->assertSame( 'available' !== $outcome, ! empty( $errors ) );

				if ( empty( $errors ) ) {
					$user->user_email = 'new-member@example.test';

					$user->store();
				} else {
					$this->assertContains( $identity->get_public_error_message( new WP_Error( $outcome ), 'email_change' ), $errors );
				}
			}

			$saved    = get_userdata( $id );
			$expected = 'available' === $outcome ? 'new-member@example.test' : 'old-member@example.test';

			$this->assertSame( $expected, $saved->user_email );
			$this->assertSame( $expected, $saved->user_login );
			$this->assertSame( $expected, $saved->display_name );

			if ( 'available' === $outcome ) {
				$sent = $integration->attach_previous_username( array( 'username' => $saved->user_login ), 'update' );

				$this->assertSame( 'old-member@example.test', $sent['previous_username'] );
				$this->assertSame( 'old-member@example.test', $sent['identity_email'] );
			}
		} finally {
			remove_filter( 'mepr_fetch_options', $options, PHP_INT_MAX );
			remove_filter( 'send_auth_cookies', '__return_false' );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );

			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the request after the account form.
			$_POST                     = $previous_post;
			$_REQUEST                  = $previous_request;
			$_SERVER['REQUEST_METHOD'] = $previous_method;
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}
}
