<?php
/**
 * WooCommerce registration uses the shared remote identity check.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

use AnyapeWPTestTools\HttpMock;

/** Exercise WooCommerce's registration error filter. */
class WooCommerceIdentityTest extends Wprus_Registration_Plugin_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Registration checks explicit and generated usernames for every caller.
	 *
	 * @return array Creation cases.
	 */
	public static function customer_creation_cases() {
		$cases = array();

		foreach ( array( false, true ) as $admin ) {

			foreach ( array( false, true ) as $generated ) {

				foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
					$cases[ ( $admin ? 'administrator ' : 'visitor ' ) . ( $generated ? 'generated ' : 'explicit ' ) . $outcome ] = array( $admin, $generated, $outcome );
				}
			}
		}

		return $cases;
	}

	/**
	 * Completed saves respect account-update and password permissions.
	 *
	 * @return array Saved account cases.
	 */
	public static function completed_customer_cases() {
		$cases = array();

		foreach ( array( false, true ) as $existing ) {

			foreach ( array( true, false ) as $updates ) {
				$cases[ ( $existing ? 'update ' : 'create ' ) . ( $updates ? 'with updates' : 'without updates' ) ] = array( $existing, $updates, true );
			}
		}

		$cases['name edit with updates']             = array( true, true, true, false, false );
		$cases['name edit without updates']          = array( true, false, true, false, false );
		$cases['password sending disabled']          = array( true, true, false );
		$cases['generated password with updates']    = array( false, true, true, true );
		$cases['generated password without updates'] = array( false, false, true, true );

		return $cases;
	}

	/**
	 * Availability outcomes for mapped registration fields.
	 *
	 * @return array Connected-site outcomes.
	 */
	public static function mapped_registration_cases() {
		return array(
			'available'                           => array( 'available', false ),
			'username'                            => array( 'username', false ),
			'email'                               => array( 'email', false ),
			'unavailable'                         => array( 'unavailable', false ),
			'checkout API available'              => array( 'available', true ),
			'checkout API email'                  => array( 'email', true ),
			'checkout API unavailable'            => array( 'unavailable', true ),
			'WordPress visitor available'         => array( 'available', false, true, false ),
			'WordPress visitor username'          => array( 'username', false, true, false ),
			'WordPress visitor email'             => array( 'email', false, true, false ),
			'WordPress visitor unavailable'       => array( 'unavailable', false, true, false ),
			'WordPress administrator available'   => array( 'available', false, true, true ),
			'WordPress administrator username'    => array( 'username', false, true, true ),
			'WordPress administrator email'       => array( 'email', false, true, true ),
			'WordPress administrator unavailable' => array( 'unavailable', false, true, true ),
		);
	}

	/**
	 * Native creation returns an account error before any rejected user is inserted.
	 *
	 * @dataProvider customer_creation_cases
	 * @param bool   $admin Whether an administrator creates the customer.
	 * @param bool   $generated Whether WooCommerce generates the username.
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_customer_creation_checks_connected_sites( $admin, $generated, $outcome ) {
		$this->require_plugin( 'wc_create_new_customer' );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$code     = 'username' === $outcome ? ( $generated ? 'wprus_email_exists' : 'wprus_username_exists' ) : ( 'email' === $outcome ? 'wprus_email_exists' : 'wprus_identity_unavailable' );

		$this->start_woocommerce_integration( $identity );
		$this->queue_registration( $outcome );

		try {
			$result = wc_create_new_customer( 'woo-candidate@example.test', $generated ? '' : 'woo_candidate', 'Chosen-WooCommerce-Password!' );

			if ( 'available' === $outcome ) {
				$this->assertIsInt( $result );
				$this->assertSame( $generated ? 'woo-candidate' : 'woo_candidate', get_userdata( $result )->user_login );
			} else {
				$this->assertWPError( $result );
				$this->assertSame( $identity->get_public_error_message( new WP_Error( $code ) ), $result->get_error_message() );
			}
		} catch ( WC_Data_Exception $error ) {
			$this->assertNotSame( 'available', $outcome, $error->getMessage() );
			$this->assertSame( 409, $error->getCode() );
			$this->assertSame( $identity->get_public_error_message( new WP_Error( $code ) ), $error->getMessage() );
		}

		$this->assertSame( 'available' === $outcome, (bool) email_exists( 'woo-candidate@example.test' ) );
	}

	/**
	 * Registration validates fields changed by WooCommerce extensions before insertion.
	 *
	 * @dataProvider mapped_registration_cases
	 * @param string $outcome Availability of the final account fields.
	 * @param bool   $store Whether checkout API error handling is required.
	 * @param bool   $wordpress Whether WordPress filters change the fields.
	 * @param bool   $admin Whether an administrator creates the customer.
	 * @return void
	 */
	public function test_registration_checks_final_customer_data( $outcome, $store, $wordpress = false, $admin = false ) {
		$this->require_plugin( 'wc_create_new_customer' );

		wp_set_current_user( $admin ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		$this->start_woocommerce_integration( new Wprus_Api_Identity( 'identity', $this->settings ) );
		$this->queue_registration_results( array( 'available', $outcome ) );

		if ( $store ) {
			do_action( 'woocommerce_store_api_checkout_update_customer_from_request', new WC_Customer() );
		}

		$map = static function ( $data ) {
			$data['user_login'] = 'woo_final_customer';
			$data['user_email'] = 'woo-final@example.test';

			return $data;
		};

		$map_login = static function ( $login ) {

			return 'woo_original' === $login ? 'woo_final_customer' : $login;
		};
		$map_email = static function ( $email ) {

			return 'woo-original@example.test' === $email ? 'woo-final@example.test' : $email;
		};

		if ( $wordpress ) {
			add_filter( 'pre_user_login', $map_login, 20 );
			add_filter( 'pre_user_email', $map_email, 20 );
		} else {
			add_filter( 'woocommerce_new_customer_data', $map, 20 );
		}

		try {
			$result = wc_create_new_customer( 'woo-original@example.test', 'woo_original', 'Chosen-WooCommerce-Password!' );

			$this->assertSame( 'available', $outcome );
			$this->assertIsInt( $result );
			$this->assertSame( 'woo_final_customer', get_userdata( $result )->user_login );
		} catch ( Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertInstanceOf( $store ? Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class : WC_Data_Exception::class, $error );
			$this->assertSame( 409, $error->getCode() );
		} finally {
			remove_filter( 'woocommerce_new_customer_data', $map, 20 );
			remove_filter( 'pre_user_login', $map_login, 20 );
			remove_filter( 'pre_user_email', $map_email, 20 );
		}

		$this->assertFalse( username_exists( 'woo_original' ) );
		$this->assertSame( 'available' === $outcome, (bool) email_exists( 'woo-final@example.test' ) );
	}

	/**
	 * WooCommerce's customer API returns meaningful errors before changing related fields.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site email availability.
	 * @return void
	 */
	public function test_customer_api_preserves_rejected_account_changes( $outcome ) {
		$this->require_plugin( 'wc_create_new_customer' );

		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'woo-original@example.test',
				'first_name' => 'Original',
			)
		);
		$hash    = get_userdata( $user_id )->user_pass;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->start_woocommerce_integration( new Wprus_Api_Identity( 'identity', $this->settings ) );
		$this->queue_email_change_check( $outcome );

		$request = new WP_REST_Request( 'PUT' );

		$request->set_body_params(
			array(
				'id'         => $user_id,
				'email'      => 'woo-final@example.test',
				'first_name' => 'Changed',
				'password'   => 'Changed-WooCommerce-Password!',
			)
		);

		$response = ( new WC_REST_Customers_Controller() )->update_item( $request );

		if ( 'available' === $outcome ) {
			$this->assertInstanceOf( WP_REST_Response::class, $response );
			$this->assertSame( 200, $response->get_status() );
		} else {
			$this->assertWPError( $response );
			$this->assertSame( 409, $response->get_error_data()['status'] );
			$this->assertSame( $hash, get_userdata( $user_id )->user_pass );
		}

		$this->assertSame( 'available' === $outcome ? 'woo-final@example.test' : 'woo-original@example.test', get_userdata( $user_id )->user_email );
		$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', get_userdata( $user_id )->first_name );
	}

	/**
	 * WordPress email filters cannot cause WooCommerce to save rejected metadata or passwords.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Availability of the filtered address.
	 * @return void
	 */
	public function test_customer_save_checks_wordpress_filtered_email( $outcome ) {
		$this->require_plugin( 'wc_create_new_customer' );

		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'woo-original@example.test',
				'first_name' => 'Original',
			)
		);
		$hash    = get_userdata( $user_id )->user_pass;

		$this->start_woocommerce_integration( new Wprus_Api_Identity( 'identity', $this->settings ) );

		$final = array(
			'available'                  => 'available',
			'wprus_email_exists'         => 'email',
			'wprus_identity_unavailable' => 'unavailable',
		);

		$this->queue_registration_results( array( 'available', $final[ $outcome ] ) );

		$map      = static function ( $email ) {

			return 'woo-submitted@example.test' === $email ? 'woo-final@example.test' : $email;
		};
		$customer = new WC_Customer( $user_id );

		$customer->set_email( 'woo-submitted@example.test' );
		$customer->set_first_name( 'Changed' );
		$customer->set_password( 'Changed-WooCommerce-Password!' );
		add_filter( 'pre_user_email', $map, 20 );

		try {
			$customer->save();

			$this->assertSame( 'available', $outcome );
		} catch ( WC_Data_Exception $error ) {
			$this->assertSame( $outcome, $error->getErrorCode() ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- WooCommerce's public method name.
		} finally {
			remove_filter( 'pre_user_email', $map, 20 );
		}

		$this->assertSame( 'available' === $outcome ? 'woo-final@example.test' : 'woo-original@example.test', get_userdata( $user_id )->user_email );
		$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', get_userdata( $user_id )->first_name );

		if ( 'available' !== $outcome ) {
			$this->assertSame( $hash, get_userdata( $user_id )->user_pass );
		}
	}

	/**
	 * Customer fields are collected after WooCommerce saves names and the password.
	 *
	 * @dataProvider completed_customer_cases
	 * @param bool $existing Whether the account already exists.
	 * @param bool $updates Whether outgoing account updates are enabled.
	 * @param bool $passwords Whether outgoing passwords are enabled.
	 * @param bool $generated Whether WooCommerce generates the password.
	 * @param bool $change_password Whether an existing password is changed.
	 * @return void
	 */
	public function test_completed_customer_sends_saved_fields( $existing, $updates, $passwords, $generated = false, $change_password = true ) {
		$this->require_plugin( 'wc_create_new_customer' );

		$user_id = $existing ? self::factory()->user->create( array( 'first_name' => 'Original' ) ) : 0;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();
		wp_set_current_user( 0 );

		$update      = $this->action( 'update' );
		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration = $this->start_woocommerce_integration( $identity, $update );
		$customer    = new WC_Customer( $user_id );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		if ( ! $existing ) {
			$customer->set_username( 'woo_saved_customer' );
			$customer->set_email( 'woo-saved@example.test' );
			$this->queue_registration( 'available' );
		}

		$customer->set_first_name( 'Completed' );
		$customer->set_last_name( 'Customer' );

		if ( ! $generated && $change_password ) {
			$customer->set_password( 'Chosen-WooCommerce-Password!' );
		}

		if ( ! $change_password ) {
			wp_cache_set( 'wprus_api_password_plain_text_pwd', 'An unrelated or rejected password!', 'wprus' );
		}

		$customer->save();

		$this->assertSame( 'Completed', get_userdata( $customer->get_id() )->first_name );

		if ( ! $generated && $change_password ) {
			$this->assertTrue( wp_check_password( 'Chosen-WooCommerce-Password!', get_userdata( $customer->get_id() )->user_pass ) );
		}

		$send_password = $passwords && ( ! $existing || $change_password );
		$requests      = $updates || $send_password ? 1 : 0;

		if ( $requests ) {
			$this->queue_send( $updates ? 'update' : 'password' );
		}

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( $requests, $sent );

			if ( $updates ) {
				$this->assertSame( 'Completed', $sent[0]['first_name'] );
				$this->assertSame( 'Customer', $sent[0]['last_name'] );
			}

			if ( $send_password ) {
				$this->assertSame( get_userdata( $customer->get_id() )->user_pass, $sent[0]['user_pass'] );
				$this->assertTrue( $sent[0]['user_pass_is_hash'] );
				$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );
			} elseif ( $requests ) {
				$this->assertArrayNotHasKey( 'user_pass', $sent[0] );
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/**
	 * Account form errors prevent the original address from being replaced.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_account_form_email_change( $outcome ) {
		$id = self::factory()->user->create(
			array(
				'user_email' => 'old-customer@example.test',
				'role'       => 'subscriber',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration = $this->start_woocommerce_integration( $identity );
		$user        = (object) array(
			'ID'         => $id,
			'user_email' => 'new-customer@example.test',
		);
		$errors      = new WP_Error();

		try {
			do_action( 'woocommerce_save_account_details_errors', $errors, $user );
			$this->assertSame( 'available' !== $outcome, $errors->has_errors() );

			if ( ! $errors->has_errors() ) {
				$this->assertSame( $id, wp_update_user( (array) $user ) );
			} else {
				$this->assertSame( $outcome, $errors->get_error_code() );
			}

			$this->assertSame( 'available' === $outcome ? $user->user_email : 'old-customer@example.test', get_userdata( $id )->user_email );
		} finally {
			remove_action( 'woocommerce_save_account_details_errors', array( $integration, 'validate_account_email' ), PHP_INT_MAX );
			remove_action( 'woocommerce_before_customer_object_save', array( $integration, 'validate_customer_email' ), PHP_INT_MAX );
			remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ), PHP_INT_MAX );
		}
	}

	/**
	 * Account forms cannot ignore a rejected address supplied by WordPress filters.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Availability of the filtered address.
	 * @return void
	 */
	public function test_account_form_checks_wordpress_filtered_email( $outcome ) {
		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'woo-original@example.test',
				'first_name' => 'Original',
			)
		);
		$hash    = get_userdata( $user_id )->user_pass;

		$this->start_woocommerce_integration( new Wprus_Api_Identity( 'identity', $this->settings ) );

		$final = array(
			'available'                  => 'available',
			'wprus_email_exists'         => 'email',
			'wprus_identity_unavailable' => 'unavailable',
		);

		$this->queue_registration_results( array( 'available', $final[ $outcome ] ) );

		$user   = (object) array(
			'ID'         => $user_id,
			'user_email' => 'woo-submitted@example.test',
			'first_name' => 'Changed',
			'user_pass'  => 'Changed-WooCommerce-Password!',
		);
		$errors = new WP_Error();
		$map    = static function ( $email ) {

			return 'woo-submitted@example.test' === $email ? 'woo-final@example.test' : $email;
		};

		do_action( 'woocommerce_save_account_details_errors', $errors, $user );
		$this->assertFalse( $errors->has_errors() );
		add_filter( 'pre_user_email', $map, 20 );

		try {
			$this->assertSame( $user_id, wp_update_user( (array) $user ) );
			$this->assertSame( 'available', $outcome );
		} catch ( WPDieException $error ) {
			$this->assertNotSame( 'available', $outcome );
		} finally {
			remove_filter( 'pre_user_email', $map, 20 );
		}

		$this->assertSame( 'available' === $outcome ? 'woo-final@example.test' : 'woo-original@example.test', get_userdata( $user_id )->user_email );
		$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', get_userdata( $user_id )->first_name );

		if ( 'available' !== $outcome ) {
			$this->assertSame( $hash, get_userdata( $user_id )->user_pass );
		}
	}

	/**
	 * Customer saves cannot ignore a rejected email and save related fields anyway.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_customer_email_change_stops_before_related_fields( $outcome ) {

		if ( ! class_exists( 'WC_Customer' ) ) {
			$this->markTestSkipped( 'WooCommerce must be loaded for customer save tests.' );
		}

		$id = self::factory()->user->create(
			array(
				'user_email' => 'old-customer@example.test',
				'first_name' => 'Original',
				'role'       => 'subscriber',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration = $this->start_woocommerce_integration( $identity );
		$customer    = new WC_Customer( $id );
		$unchanged   = new WC_Customer( $id );

		$customer->set_email( 'new-customer@example.test' );
		$customer->set_first_name( 'Changed' );

		try {

			try {
				$customer->save();
				$this->assertSame( 'available', $outcome );
			} catch ( WC_Data_Exception $exception ) {
				$this->assertSame( $outcome, $exception->getErrorCode() );
				$this->assertSame( $identity->get_public_error_message( new WP_Error( $outcome ), 'email_change' ), $exception->getMessage() );
			}

			// WooCommerce also saves previously loaded customers at shutdown, without an email edit.
			$unchanged->save();

			$saved = new WC_Customer( $id );

			$this->assertSame( 'available' === $outcome ? 'new-customer@example.test' : 'old-customer@example.test', $saved->get_email() );
			$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', $saved->get_first_name() );
		} finally {
			remove_action( 'woocommerce_save_account_details_errors', array( $integration, 'validate_account_email' ), PHP_INT_MAX );
			remove_action( 'woocommerce_before_customer_object_save', array( $integration, 'validate_customer_email' ), PHP_INT_MAX );
			remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ), PHP_INT_MAX );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Remove the integration registered at startup before installing each test's checker. */
	protected function setUp(): void {
		parent::setUp();
		remove_filter( 'wp_pre_insert_user_data', array( $GLOBALS['wprus_test_ready'][1]['identity'], 'require_safe_email_change' ), PHP_INT_MAX );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Queue separate replies for checks before and after registration fields change.
	 *
	 * @param array $outcomes Ordered connected-site outcomes.
	 * @return void
	 */
	private function queue_registration_results( $outcomes ) {
		$tokens  = array();
		$replies = array();

		foreach ( $outcomes as $outcome ) {
			$tokens[]  = HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'woo-token',
						'expiry' => time() + 600,
					)
				)
			);
			$replies[] = 'unavailable' === $outcome ? HttpMock::timeout() : HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => 'username' === $outcome,
							'email_exists'    => 'email' === $outcome,
						),
					)
				)
			);
		}

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', ...$tokens );
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', ...$replies );
	}

	/**
	 * Start WooCommerce through the same registration path used by the plugin.
	 *
	 * @param Wprus_Api_Identity    $identity Account identity checker.
	 * @param Wprus_Api_Update|null $update Optional outgoing account sender.
	 * @return Wprus_Integration_WooCommerce Started integration.
	 */
	private function start_woocommerce_integration( $identity, $update = null ) {
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_safe_email_change' ), PHP_INT_MAX, 3 );

		$integration    = null;
		$active_plugins = static function ( $plugins ) {
			$plugins[] = 'woocommerce/woocommerce.php';

			return $plugins;
		};
		$capture        = static function ( $registered, $slug ) use ( &$integration ) {

			if ( 'woocommerce' === $slug ) {
				$integration = $registered;
			}
		};

		add_filter( 'option_active_plugins', $active_plugins );

		add_action( 'wprus_did_register_integration', $capture, 10, 2 );

		try {
			Wprus_Integration::init();
		} finally {
			remove_action( 'wprus_did_register_integration', $capture, 10 );
			remove_filter( 'option_active_plugins', $active_plugins );
		}

		$this->assertInstanceOf( Wprus_Integration_WooCommerce::class, $integration );
		$this->assertSame( 10, has_action( 'wprus_integration_run', array( $integration, 'wprus_integration_run' ) ) );

		$contexts        = array();
		$capture_context = static function ( $context ) use ( &$contexts ) {

			if ( $context instanceof Wprus_Integration && get_class( $context ) === Wprus_Integration::class ) {
				$contexts[] = $context;
			}
		};

		add_action( 'wprus_integration_run', $capture_context );

		$previous_ready = $GLOBALS['wprus_test_ready'];

		try {
			do_action(
				'wprus_ready',
				null,
				array(
					'identity' => $identity,
					'update'   => $update,
					'password' => $this->action( 'password' ),
				),
				$this->settings,
				null
			);
		} finally {
			remove_action( 'wprus_integration_run', $capture_context );

			$GLOBALS['wprus_test_ready'] = $previous_ready;
		}

		$this->assertNotEmpty( $contexts );
		$this->assertSame( PHP_INT_MAX, has_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ) ) );

		foreach ( $contexts as $context ) {
			$this->assertSame( $identity, $context->api['identity'] );
			remove_action( 'wprus_ready', array( $context, 'run' ), 10 );
		}

		remove_action( 'wprus_integration_run', array( $integration, 'wprus_integration_run' ), 10 );

		return $integration;
	}
}
