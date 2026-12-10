<?php
/**
 * Identity checks for local creation and incoming user actions.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__ ) . '/support/class-wprus-test-create.php';

use AnyapeWPTestTools\HttpMock;

/** Exercise account identity checks with disposable WordPress users. */
class IdentityActionTest extends Wprus_Feature_Test_Case {
	/**
	 * Availability results with and without earlier checks or error handlers.
	 *
	 * @return array Registration cases.
	 */
	public static function creation_results() {
		$cases = array();

		foreach ( array( 'available', 'wprus_username_exists', 'wprus_email_exists', 'wprus_identity_unavailable' ) as $result ) {

			foreach ( array( false, true ) as $earlier ) {

				foreach ( array( false, true ) as $handler ) {
					$cases[ $result . ( $earlier ? ': earlier check' : ': direct creation' ) . ( $handler ? ': handler' : ': no handler' ) ] = array( $result, $earlier, $handler );
				}
			}
		}

		return $cases;
	}

	/**
	 * Registration decisions supplied by another plugin.
	 *
	 * @return array Creation decisions and expected saved-account results.
	 */
	public static function filtered_creation_cases() {
		return array(
			'allow after conflict'     => array( 'wprus_username_exists', 'allow' ),
			'reject after approval'    => array( 'available', 'reject' ),
			'handled conflict'         => array( 'wprus_username_exists', 'handled' ),
			'handled cached approval'  => array( 'available', 'handled' ),
			'invalid handler response' => array( 'available', 'invalid' ),
			'no handler for conflict'  => array( 'wprus_username_exists', 'handled', false ),
			'no handler for approval'  => array( 'available', 'handled', false ),
		);
	}

	/**
	 * Supplied public messages and log reasons, including empty-value fallbacks.
	 *
	 * @return array Account failure details.
	 */
	public static function creation_error_details() {
		return array(
			'policy message and reason' => array( 'registration_policy', 'Use your organization email.', array( 'reason' => 'An organization address is required.' ), 'Use your organization email.', 'An organization address is required.' ),
			'message and string data'   => array( 'wprus_username_exists', 'This name is reserved for support.', 'Reserved by the help desk.', 'This name is reserved for support.', 'Reserved by the help desk.' ),
			'empty supplied details'    => array( 'wprus_email_exists', '', array( 'reason' => '' ), 'This email address is already in use.', 'a connected site already uses this email address' ),
			'unrelated error data'      => array( 'registration_policy', '', array( 'status' => 503 ), 'We could not complete your registration right now. Please try again later.', 'the connected-site check failed' ),
		);
	}

	/** WordPress saves a new email only after the receiving site confirms it is unused. */
	public function test_local_email_changes_require_a_clear_reply_from_receiving_sites() {
		$id = self::factory()->user->create( array( 'user_email' => 'current@example.test' ) );
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$guard = array( new Wprus_Api_Identity( 'identity', $this->settings ), 'require_safe_email_change' );
		$token = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'test-token',
					'expiry' => time() + HOUR_IN_SECONDS,
				)
			)
		);
		$url   = 'https://wprus-peer.test/wprus/';

		HttpMock::queue( $url . 'token/', $token, $token, $token );
		HttpMock::queue(
			$url . 'identity/',
			HttpMock::response( '{"success":true,"data":{"username_exists":true,"email_exists":true}}' ),
			HttpMock::timeout(),
			HttpMock::response( '{"success":true,"data":{"username_exists":true,"email_exists":false}}' )
		);
		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX, 3 );

		try {
			$this->assertSame(
				$id,
				wp_update_user(
					array(
						'ID'           => $id,
						'display_name' => 'Updated profile',
					)
				)
			);
			$this->assertWPError(
				wp_update_user(
					array(
						'ID'         => $id,
						'user_email' => 'in-use@example.test',
					)
				)
			);
			$this->assertSame( 'current@example.test', get_userdata( $id )->user_email );
			$this->assertWPError(
				wp_update_user(
					array(
						'ID'         => $id,
						'user_email' => 'unconfirmed@example.test',
					)
				)
			);
			$this->assertSame( 'current@example.test', get_userdata( $id )->user_email );
			$this->assertSame(
				$id,
				wp_update_user(
					array(
						'ID'         => $id,
						'user_email' => 'available@example.test',
					)
				)
			);
			$this->assertSame( 'available@example.test', get_userdata( $id )->user_email );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX );
		}
	}

	/** An earlier email check is reused once, then another update must check again. */
	public function test_email_check_is_reused_until_one_update_attempt() {
		$id = self::factory()->user->create( array( 'user_email' => 'original@example.test' ) );
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( 'available' );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$data     = array( 'user_email' => 'new@example.test' );

		$this->assertTrue( $identity->check_email_change( $id, $data['user_email'] ) );
		$this->assertTrue( $identity->check_email_change( $id, $data['user_email'] ) );
		$this->assertSame( $data, $identity->require_safe_email_change( $data, true, $id ) );
		$this->assertSame( array(), $identity->require_safe_email_change( $data, true, $id ) );
		$this->assertSame( 'original@example.test', get_userdata( $id )->user_email );
	}

	/** A matching existing account can receive a legitimate email change. */
	public function test_email_change_uses_previous_email_for_verification() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'identity_email_change',
				'user_email' => 'old@example.test',
			)
		);

		$this->action( 'update' )->receive_checked(
			$this->payload( 'identity_email_change' ) + array(
				'identity_email' => 'OLD@example.test',
				'user_email'     => 'new@example.test',
				'display_name'   => 'Updated',
			)
		);

		$this->assertSame( 'new@example.test', get_userdata( $id )->user_email );
		$this->assertSame( 'Updated', get_userdata( $id )->display_name );
		$this->assertTrue( Wprus_Api_Identity::verify_incoming_identity( $this->payload( 'identity_email_change' ) + array( 'identity_email' => 'new@example.test' ), 'password' ) );
	}

	/** A conflicting account cannot be changed through Update or Password. */
	public function test_conflicting_account_cannot_be_changed() {
		$id      = self::factory()->user->create(
			array(
				'user_login' => 'identity_admin',
				'user_email' => 'owner@example.test',
				'user_pass'  => 'original-password',
				'role'       => 'administrator',
			)
		);
		$payload = $this->payload( 'identity_admin' ) + array(
			'identity_email' => 'attacker@example.test',
			'user_email'     => 'attacker2@example.test',
			'user_pass'      => 'attacker-password',
			'display_name'   => 'Changed',
			'roles'          => array( 'set' => 'subscriber' ),
		);

		$this->action( 'update' )->receive_checked( $payload );
		$this->action( 'password' )->receive_checked( $payload );

		$user = get_userdata( $id );

		$this->assertSame( 'owner@example.test', $user->user_email );
		$this->assertNotSame( 'Changed', $user->display_name );
		$this->assertSame( array( 'administrator' ), $user->roles );
		$this->assertTrue( wp_check_password( 'original-password', $user->user_pass, $id ) );
		$this->assertFalse( wp_check_password( 'attacker-password', $user->user_pass, $id ) );
	}

	/** Every user action stops before its handler when an existing identity differs. */
	public function test_all_incoming_handlers_reject_mismatched_existing_identity() {
		$id       = self::factory()->user->create(
			array(
				'user_login' => 'identity_target',
				'user_email' => 'owner@example.test',
			)
		);
		$handled  = 0;
		$callback = static function () use ( &$handled ) {
			++$handled;
		};

		add_action( 'wprus_before_handle_action_notification', $callback );

		try {

			foreach ( array( 'create', 'update', 'password', 'meta', 'login', 'logout', 'delete' ) as $endpoint ) {
				$this->action( $endpoint )->receive_checked( $this->payload( 'identity_target' ) + array( 'identity_email' => 'different@example.test' ) );
			}
		} finally {
			remove_action( 'wprus_before_handle_action_notification', $callback );
		}

		$this->assertSame( 0, $handled );
		$this->assertInstanceOf( WP_User::class, get_userdata( $id ) );
	}

	/** Existing accounts require both strings, while missing users reach normal action rules. */
	public function test_missing_identity_fields_are_rejected_for_existing_users() {
		self::factory()->user->create(
			array(
				'user_login' => 'identity_fields',
				'user_email' => 'owner@example.test',
			)
		);
		$this->assertFalse( Wprus_Api_Identity::verify_incoming_identity( $this->payload( 'identity_fields' ), 'password' ) );
		$this->assertFalse( Wprus_Api_Identity::verify_incoming_identity( $this->payload( 'identity_fields' ) + array( 'identity_email' => '' ), 'password' ) );
		$this->assertFalse( Wprus_Api_Identity::verify_incoming_identity( array( 'identity_email' => 'owner@example.test' ), 'password' ) );
		$this->assertTrue( Wprus_Api_Identity::verify_incoming_identity( $this->payload( 'identity_new' ), 'create' ) );
	}

	/**
	 * Every creation is checked, and a returning handler cannot allow a failure.
	 *
	 * @dataProvider creation_results
	 * @param string $result Connected-site response.
	 * @param bool   $earlier Whether the form already checked the same values.
	 * @param bool   $handler Whether a handler receives the result and returns.
	 */
	public function test_creation_checks_and_reuses_earlier_results( $result, $earlier, $handler ) {
		wp_set_current_user( 0 );

		$identity                   = new Wprus_Api_Identity( 'identity', $this->settings );
		$guard                      = array( $identity, 'require_validated_creation' );
		$previous_log_settings      = Wprus_Logger::$log_settings;
		Wprus_Logger::$log_settings = array(
			'enable'  => true,
			'min_num' => 100,
		);
		$requests                   = 0;
		$received                   = null;
		$observe                    = static function ( $response, $arguments, $url ) use ( &$requests ) {

			if ( 'https://wprus-peer.test/wprus/identity/' === $url ) {
				++$requests;
			}

			return $response;
		};
		$callback                   = static function ( $checked ) use ( &$received ) {
			$received = $checked;

			return $checked;
		};

		$this->queue_identity_checks( array( $result ) );
		add_filter( 'pre_http_request', $observe, 1, 3 );
		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX, 4 );

		if ( $handler ) {
			add_filter( 'wprus_validate_user_creation', $callback, 10, 4 );
		}

		try {

			if ( $earlier ) {

				for ( $attempt = 0; $attempt < 2; ++$attempt ) {
					$errors = $identity->validate_registration( new WP_Error(), 'identity_candidate', 'candidate@example.test' );

					$this->assertSame( 'available' !== $result, $errors->has_errors() );
				}
			}

			try {
				$id = wp_create_user( 'identity_candidate', 'private-test-password', 'candidate@example.test' );

				$this->assertSame( 'available', $result );
				$this->assertGreaterThan( 0, $id );
				$this->assertInstanceOf( WP_User::class, get_userdata( $id ) );
			} catch ( Wprus_Identity_Creation_Exception $exception ) {
				$this->assertNotSame( 'available', $result );
				$this->assertSame( $identity->get_public_error_message( new WP_Error( $result ) ), $exception->getMessage() );
				$this->assertFalse( username_exists( 'identity_candidate' ) );
				$this->assertStringContainsString( $result, Wprus_Logger::get_logs() );
				$this->assertStringNotContainsString( 'private-test-password', Wprus_Logger::get_logs() );
			}

			$this->assertSame( 1, $requests );

			if ( $handler ) {

				if ( 'available' === $result ) {
					$this->assertTrue( $received );
				} else {
					$this->assertWPError( $received );
					$this->assertSame( $result, $received->get_error_code() );
				}
			}
		} finally {
			remove_filter( 'pre_http_request', $observe, 1 );
			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX );
			remove_filter( 'wprus_validate_user_creation', $callback, 10 );

			Wprus_Logger::$log_settings = $previous_log_settings;
		}
	}

	/**
	 * A plugin may change the decision or handle rejection without the default exception.
	 *
	 * @dataProvider filtered_creation_cases
	 * @param string $remote Connected-site availability.
	 * @param string $decision Another plugin's creation decision.
	 * @param bool   $handler Whether the rejection action has a handler.
	 * @return void
	 */
	public function test_registration_filter_controls_saved_accounts( $remote, $decision, $handler = true ) {
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$reported = new WP_Error();
		$filter   = static function () use ( $decision ) {

			if ( 'allow' === $decision ) {
				return true;
			}

			if ( 'reject' === $decision ) {
				return new WP_Error( 'wprus_email_exists' );
			}

			if ( 'handled' === $decision ) {
				return false;
			}

			return null;
		};
		$reject   = static function ( $username, $email, $data, $checked ) use ( $reported ) {
			$reported->add( 'registration', $username, array( $email, $data['user_login'], $checked ) );
		};

		$this->queue_identity_checks( array( $remote ) );
		// An earlier successful check must still allow the filter to reject insertion.
		$identity->validate_registration( new WP_Error(), 'filtered_candidate', 'filtered@example.test' );

		$callbacks = array();
		$handled   = $handler && 'handled' === $decision;
		$allowed   = 'allow' === $decision;

		if ( $handler ) {
			add_action( 'wprus_user_creation_rejected', $reject, 10, 4 );
		} else {
			global $wp_filter;

			foreach ( $wp_filter['wprus_user_creation_rejected']->callbacks ?? array() as $priority => $entries ) {

				foreach ( $entries as $entry ) {
					$callbacks[] = array( $entry['function'], $priority, $entry['accepted_args'] );
				}
			}

			remove_all_actions( 'wprus_user_creation_rejected' );
		}

		add_filter( 'wprus_validate_user_creation', $filter, 10, 4 );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {

			try {
				$user_id = wp_create_user( 'filtered_candidate', 'Private test password!', 'filtered@example.test' );

				if ( $allowed ) {
					$this->assertIsInt( $user_id );
				} else {
					$this->assertTrue( $handled );
					$this->assertWPError( $user_id );
					$this->assertSame( 'filtered_candidate', $reported->get_error_message( 'registration' ) );

					$reported_data = $reported->get_error_data( 'registration' );

					$this->assertSame( array( 'filtered@example.test', 'filtered_candidate' ), array_slice( $reported_data, 0, 2 ) );

					if ( 'available' === $remote ) {
						$this->assertTrue( $reported_data[2] );
					} else {
						$this->assertWPError( $reported_data[2] );
						$this->assertSame( $remote, $reported_data[2]->get_error_code() );
					}
				}
			} catch ( Wprus_Identity_Creation_Exception $error ) {
				$expected = 'reject' === $decision ? 'wprus_email_exists' : 'wprus_identity_unavailable';

				$this->assertFalse( $allowed || $handled );
				$this->assertSame( $identity->get_public_error_message( new WP_Error( $expected ) ), $error->getMessage() );
			}

			$this->assertSame( $handled, $reported->has_errors() );
			$this->assertSame( $allowed, (bool) username_exists( 'filtered_candidate' ) );
		} finally {
			remove_action( 'wprus_user_creation_rejected', $reject, 10 );
			remove_filter( 'wprus_validate_user_creation', $filter, 10 );
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );

			foreach ( $callbacks as $callback ) {
				add_action( 'wprus_user_creation_rejected', ...$callback );
			}
		}
	}

	/**
	 * Registration failures retain their own public message and logging reason.
	 *
	 * @dataProvider creation_error_details
	 * @param string       $code Error code supplied by the registration policy.
	 * @param string       $message Public message supplied by the policy.
	 * @param string|array $data Error details supplied by the policy.
	 * @param string       $expected_message Message displayed to the user.
	 * @param string       $expected_reason Reason written to the log.
	 * @return void
	 */
	public function test_creation_errors_preserve_supplied_details( $code, $message, $data, $expected_message, $expected_reason ) {
		wp_set_current_user( 0 );

		$identity                   = new Wprus_Api_Identity( 'identity', $this->settings );
		$error                      = new WP_Error( $code, $message, $data );
		$previous_log_settings      = Wprus_Logger::$log_settings;
		Wprus_Logger::$log_settings = array(
			'enable'  => true,
			'min_num' => 100,
		);
		$reject                     = static function () use ( $error ) {
			return $error;
		};

		$this->queue_identity_checks( array( 'available' ) );
		add_filter( 'wprus_validate_user_creation', $reject );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {

			try {
				wp_create_user( 'detailed_candidate', 'Private test password!', 'details@example.test' );
				$this->fail( 'The policy must reject account creation.' );
			} catch ( Wprus_Identity_Creation_Exception $exception ) {
				$this->assertSame( $expected_message, $exception->getMessage() );
			}

			$this->assertFalse( username_exists( 'detailed_candidate' ) );
			$this->assertStringContainsString( $expected_reason, Wprus_Logger::get_logs() );
			$this->assertStringContainsString( $code, Wprus_Logger::get_logs() );

			if ( '' !== $message ) {
				$this->assertSame( $message, $identity->get_public_error_message( $error, 'email_change' ) );
			}
		} finally {
			remove_filter( 'wprus_validate_user_creation', $reject );
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );

			Wprus_Logger::$log_settings = $previous_log_settings;
		}
	}

	/** Changed values and a second insertion must obtain their own availability result. */
	public function test_creation_results_match_both_fields_and_are_used_once() {
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$data     = array(
			'user_login' => 'identity_candidate',
			'user_email' => 'candidate@example.test',
		);

		$this->queue_identity_checks( array( 'available', 'wprus_username_exists', 'wprus_email_exists', 'wprus_username_exists' ) );
		$this->assertFalse( $identity->validate_registration( new WP_Error(), $data['user_login'], $data['user_email'] )->has_errors() );

		foreach ( array( array( 'user_login' => 'different_username' ), array( 'user_email' => 'different@example.test' ) ) as $change ) {

			try {
				$identity->require_validated_creation( array_merge( $data, $change ), false, null, array() );
				$this->fail( 'Changed account values must be checked separately.' );
			} catch ( Wprus_Identity_Creation_Exception $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}

		$this->assertSame( $data, $identity->require_validated_creation( $data, false, null, array() ) );
		$this->expectException( Wprus_Identity_Creation_Exception::class );
		$identity->require_validated_creation( $data, false, null, array() );
	}

	/** A verified incoming Create can insert a new account through the shared handler. */
	public function test_incoming_create_is_allowed_through_final_creation_check() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );
		wp_set_current_user( 0 );

		try {
			$this->action( 'create' )->receive_checked(
				$this->payload( 'identity_incoming' ) + array(
					'identity_email' => 'incoming@example.test',
					'user_email'     => 'incoming@example.test',
				)
			);
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}

		$this->assertInstanceOf( WP_User::class, get_user_by( 'login', 'identity_incoming' ) );
	}

	/** A third-party callback receives the result and can reject through its own error flow. */
	public function test_other_registration_callback_receives_remote_conflict() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
			HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => true,
							'email_exists'    => false,
						),
					)
				)
			)
		);

		$received_result = null;
		$callback        = static function ( $result ) use ( &$received_result ) {
			$received_result = $result;

			if ( is_wp_error( $result ) ) {
				throw new Wprus_Identity_Creation_Exception( 'Handled by the registration system.' );
			}

			return $result;
		};

		add_filter( 'wprus_validate_user_creation', $callback, 10, 4 );

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );
		wp_set_current_user( 0 );

		try {
			wp_insert_user(
				array(
					'user_login' => 'identity_third_party',
					'user_email' => 'thirdparty@example.test',
					'user_pass'  => 'password',
				)
			);
			$this->fail( 'The registration system should reject the conflict.' );
		} catch ( Wprus_Identity_Creation_Exception $exception ) {
			$this->assertSame( 'Handled by the registration system.', $exception->getMessage() );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
			remove_filter( 'wprus_validate_user_creation', $callback, 10 );
		}

		$this->assertWPError( $received_result );
		$this->assertSame( 'wprus_username_exists', $received_result->get_error_code() );
		$this->assertFalse( get_user_by( 'login', 'identity_third_party' ) );
	}

	/** Remote checks accept only complete, trustworthy replies. */
	public function test_remote_identity_check_rejects_malformed_reply() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', HttpMock::response( '{"success":true,"data":{"username_exists":"false","email_exists":false}}' ) );

		$result = $identity->check_remote_identity( 'identity_candidate', 'candidate@example.test' );

		$this->assertWPError( $result );
		$this->assertSame( 'wprus_identity_unavailable', $result->get_error_code() );
	}

	/** A connected site's existing username rejects registration. */
	public function test_remote_username_conflict_rejects_registration() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
			HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => true,
							'email_exists'    => false,
						),
					)
				)
			)
		);
		wp_set_current_user( 0 );

		$errors = $identity->validate_registration( new WP_Error(), 'identity_candidate', 'candidate@example.test' );

		$this->assertSame( 'wprus_username_exists', $errors->get_error_code() );
		$this->assertStringContainsString( 'username is already in use', $errors->get_error_message() );
	}

	/** A matching email on another site also rejects registration. */
	public function test_remote_email_conflict_rejects_registration() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
			HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => false,
							'email_exists'    => true,
						),
					)
				)
			)
		);

		$result = $identity->check_remote_identity( 'identity_candidate', 'candidate@example.test' );

		$this->assertWPError( $result );
		$this->assertSame( 'wprus_email_exists', $result->get_error_code() );
	}

	/** Registration works when there is no connected site to check. */
	public function test_no_connected_sites_allows_validated_registration() {
		$GLOBALS['wprus_test_settings']['sites'] = array();

		$this->reload_settings();

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		wp_set_current_user( 0 );
		$this->assertFalse( $identity->validate_registration( new WP_Error(), 'identity_alone', 'alone@example.test' )->has_errors() );

		$data = array(
			'user_login' => 'identity_alone',
			'user_email' => 'alone@example.test',
		);

		$this->assertSame( $data, $identity->require_validated_creation( $data, false, null, array() ) );
	}

	/** Only account creation and editing permissions bypass registration checks. */
	public function test_each_user_management_capability_bypasses_remote_creation_checks() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $id );

		$user                  = get_userdata( $id );
		$capabilities          = array( 'manage_network_users', 'edit_users', 'add_users', 'create_users' );
		$allow_each_capability = static function ( $required, $requested ) use ( $capabilities ) {
			return in_array( $requested, $capabilities, true ) ? array( $requested ) : $required;
		};

		add_filter( 'map_meta_cap', $allow_each_capability, 10, 2 );

		foreach ( $capabilities as $capability ) {
			$user->add_cap( $capability );
			wp_set_current_user( 0 );
			wp_set_current_user( $id );
			$this->assertTrue( Wprus_Api_Identity::can_manage_users(), $capability );
			$user->remove_cap( $capability );
		}

		foreach ( array( 'promote_users', 'remove_users', 'delete_users' ) as $capability ) {
			$user->add_cap( $capability );
			wp_set_current_user( 0 );
			wp_set_current_user( $id );
			$this->assertFalse( Wprus_Api_Identity::can_manage_users(), $capability );
			$user->remove_cap( $capability );
		}

		remove_filter( 'map_meta_cap', $allow_each_capability, 10 );
		wp_set_current_user( 0 );
		wp_set_current_user( $id );
		$this->assertFalse( Wprus_Api_Identity::can_manage_users() );
	}

	/** A failed second check skips only this user's outgoing Create action. */
	public function test_post_creation_conflict_suppresses_create_without_user_metadata() {
		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		$this->queue_identity_checks( array( 'available', 'wprus_username_exists' ) );
		wp_set_current_user( 0 );
		$this->assertFalse( $identity->validate_registration( new WP_Error(), 'identity_postcheck', 'postcheck@example.test' )->has_errors() );

		$id = self::factory()->user->create(
			array(
				'user_login' => 'identity_postcheck',
				'user_email' => 'postcheck@example.test',
			)
		);

		wp_set_current_user( 0 );
		$identity->check_created_user( $id );

		$this->assertTrue( Wprus_Api_Identity::is_creation_blocked( $id ) );
		$this->assertFalse( metadata_exists( 'user', $id, 'wprus_identity_blocked' ) );
		$this->assertInstanceOf( WP_User::class, get_userdata( $id ) );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['create'] = true;

		$this->reload_settings();

		$sent     = 0;
		$callback = static function () use ( &$sent ) {
			++$sent;
		};

		add_action( 'wprus_before_firing_action', $callback );

		try {
			$this->action( 'create' )->notify_remote( $id );
		} finally {
			remove_action( 'wprus_before_firing_action', $callback );
		}

		$this->assertSame( 0, $sent );
	}

	/** Different local and remote roles do not affect identity matching. */
	public function test_matching_identity_accepts_different_roles() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'identity_roles',
				'user_email' => 'same@example.test',
				'role'       => 'administrator',
			)
		);

		$this->assertTrue(
			Wprus_Api_Identity::verify_incoming_identity(
				$this->payload( 'identity_roles' ) + array(
					'identity_email' => 'same@example.test',
					'roles'          => array( 'customer' ),
				),
				'update'
			)
		);
		$this->assertInstanceOf( WP_User::class, get_userdata( $id ) );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Queue one remote check for each supplied outcome.
	 *
	 * @param array $results Availability outcomes in request order.
	 * @return void
	 */
	private function queue_identity_checks( $results ) {
		$tokens  = array();
		$replies = array();

		foreach ( $results as $result ) {
			$tokens[]  = HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'identity-token',
						'expiry' => time() + HOUR_IN_SECONDS,
					)
				)
			);
			$replies[] = 'wprus_identity_unavailable' === $result ? HttpMock::timeout() : HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => 'wprus_username_exists' === $result,
							'email_exists'    => 'wprus_email_exists' === $result,
						),
					)
				)
			);
		}

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', ...$tokens );
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', ...$replies );
	}
}
