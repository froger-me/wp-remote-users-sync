<?php
/**
 * Exercise Easy Digital Downloads account checks and completed saves.
 *
 * @package Wprus
 */

// Load the shared account test helpers and the integration under test.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/easy-digital-downloads/class-wprus-integration-easy-digital-downloads.php';

/** Test native registration, automatic order accounts, checkout and profile editing. */
class EasyDigitalDownloadsIntegrationTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Native account creators and connected-site outcomes.
	 *
	 * @return array Creation cases, including administrator imports.
	 */
	public static function creation_cases() {
		$cases = array();

		foreach ( array( false, true ) as $automatic ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable', 'filtered' ) as $outcome ) {
				$cases[] = array( $automatic, $outcome, false );
			}
		}

		$cases[] = array( true, 'username', true );
		$cases[] = array( true, 'available', true );

		return $cases;
	}

	/**
	 * Checkout validates before accounts and orders are saved.
	 *
	 * @return array Explicit and automatic registration outcomes.
	 */
	public static function checkout_cases() {
		return array( array( false, 'available' ), array( false, 'username' ), array( false, 'email' ), array( false, 'unavailable' ), array( true, 'available' ), array( true, 'username' ), array( true, 'email' ), array( true, 'unavailable' ) );
	}

	/**
	 * Email edits include a value changed by another WordPress callback.
	 *
	 * @return array Remote outcomes and a final-field rejection.
	 */
	public static function profile_cases() {
		return array_merge( self::email_change_outcomes(), array( array( 'filtered' ) ) );
	}

	/**
	 * Explicit and generated accounts reject conflicts without creating extra accounts.
	 *
	 * @dataProvider creation_cases
	 * @param bool   $automatic Whether EDD creates an account for an existing order.
	 * @param string $outcome Connected-site availability.
	 * @param bool   $administrator Whether an administrator imports the order.
	 * @return void
	 */
	public function test_native_creation( $automatic, $outcome, $administrator ) {
		$this->require_plugin( 'edd_get_option' );
		wp_set_current_user( $administrator ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );
		$this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );
		$this->queue_registration( 'filtered' === $outcome ? ( $automatic ? array( 'available', 'email' ) : 'email' ) : ( $administrator && 'available' === $outcome ? array( 'available', 'available' ) : $outcome ) );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$before   = count_users()['total_users'];
		$filter   = static function ( $data, $update ) {

			if ( ! $update ) {
				$data['user_email'] = 'filtered@example.test';
			}

			return $data;
		};

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		if ( 'filtered' === $outcome ) {
			add_filter( 'wp_pre_insert_user_data', $filter, 100, 2 );
		}

		try {

			if ( $automatic ) {
				edd_update_option( 'logged_in_only', 'auto' );

				$customer = edd_add_customer(
					array(
						'email' => 'eddcandidate@example.test',
						'name'  => 'Completed Member',
					)
				);
				$order_id = edd_add_order(
					array(
						'email'       => 'eddcandidate@example.test',
						'customer_id' => $customer,
					)
				);

				( new EDD\Checkout\AutoRegister() )->create_user_during_import( $order_id );
			} else {
				edd_register_and_login_new_user(
					array(
						'user_login' => 'eddcandidate',
						'user_email' => 'eddcandidate@example.test',
						'user_pass'  => 'Chosen password!42',
						'user_first' => 'Completed',
					)
				);
			}

			$this->assertSame( $before + ( 'available' === $outcome ? 1 : 0 ), count_users()['total_users'] );

			if ( 'available' === $outcome ) {
				$this->assertSame( 'Completed', get_user_by( 'email', 'eddcandidate@example.test' )->first_name );
				$this->assertEmpty( edd_get_errors() );
			} else {
				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : ( $automatic || 'username' !== $outcome ? 'email address is already in use' : 'username is already in use' ), implode( ' ', edd_get_errors() ) );
			}
		} finally {
			remove_filter( 'wp_pre_insert_user_data', $filter, 100 );
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * Pre-order checkout checks affect account registration, leaving guest purchases alone.
	 *
	 * @dataProvider checkout_cases
	 * @param bool   $automatic Whether checkout generates email-based usernames.
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_checkout( $automatic, $outcome ) {
		$this->require_plugin( 'edd_get_option' );
		$this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );
		$this->queue_registration( $outcome );
		edd_update_option( 'logged_in_only', $automatic ? 'auto' : '' );
		wp_set_current_user( 0 );

		$data = array(
			'need_new_user'   => ! $automatic,
			'new_user_data'   => array(
				'user_login' => 'checkoutcandidate',
				'user_email' => 'checkoutcandidate@example.test',
			),
			'guest_user_data' => array( 'user_email' => 'checkoutcandidate@example.test' ),
		);

		do_action( 'edd_checkout_error_checks', $data, array() );
		$this->assertSame( 'available' !== $outcome, (bool) edd_get_errors() );

		if ( 'username' === $outcome ) {
			$this->assertStringContainsString( $automatic ? 'email address is already in use' : 'username is already in use', implode( ' ', edd_get_errors() ) );
		}
	}

	/**
	 * Rejected profile edits leave both WordPress and the customer record untouched.
	 *
	 * @dataProvider profile_cases
	 * @param string $outcome Connected-site email availability.
	 * @return void
	 */
	public function test_profile_edit( $outcome ) {
		$this->require_plugin( 'edd_get_option' );

		$user_id     = self::factory()->user->create(
			array(
				'user_login' => 'eddmember',
				'user_email' => 'original@example.test',
				'first_name' => 'Original',
				'user_pass'  => 'Original password!',
			)
		);
		$customer_id = edd_add_customer(
			array(
				'user_id' => $user_id,
				'email'   => 'original@example.test',
				'name'    => 'Original Member',
			)
		);

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );

		if ( 'filtered' === $outcome ) {
			$this->queue_registration( array( 'available', 'email' ) );
		} else {
			$this->queue_email_change_check( $outcome );
		}

		$filter = static function ( $data, $update ) {

			if ( $update ) {
				$data['user_email'] = 'filtered@example.test';
			}

			return $data;
		};

		if ( 'filtered' === $outcome ) {
			add_filter( 'wp_pre_insert_user_data', $filter, 100, 2 );
		}

		$data = array(
			'edd_profile_editor_submit' => 'Save Changes',
			'edd_profile_editor_nonce'  => wp_create_nonce( 'edd-profile-editor-nonce' ),
			'edd_email'                 => 'changed@example.test',
			'edd_first_name'            => 'Changed',
			'edd_new_user_pass1'        => 'Accepted password!42',
			'edd_new_user_pass2'        => 'Accepted password!42',
			'edd_redirect'              => '',
		);

		// Successful native profile saves redirect and terminate; stop at WordPress's redirect.
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );

		try {
			edd_process_profile_editor_updates( $data );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Profile redirect', $error->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
			remove_filter( 'wp_pre_insert_user_data', $filter, 100 );
		}

		$user = get_userdata( $user_id );

		$this->assertSame( 'available' === $outcome ? 'changed@example.test' : 'original@example.test', $user->user_email );
		$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', $user->first_name );
		$this->assertTrue( wp_check_password( 'available' === $outcome ? 'Accepted password!42' : 'Original password!', $user->user_pass ) );

		if ( 'available' !== $outcome ) {
			$this->assertSame( 'Original Member', edd_get_customer( $customer_id )->name );
			$this->assertNotEmpty( edd_get_errors() );
		}
	}

	/**
	 * Native errors and unrelated account insertions retain their original handling.
	 *
	 * @return void
	 */
	public function test_existing_errors_and_other_accounts() {
		$this->require_plugin( 'edd_get_option' );

		$integration = $this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );
		$error       = new WP_Error( 'wprus_email_exists' );

		edd_set_error( 'native', 'Keep the native error.' );
		do_action( 'edd_checkout_error_checks', array( 'need_new_user' => true ), array() );
		$this->assertSame( array( 'native' => 'Keep the native error.' ), edd_get_errors() );
		$this->assertSame( $error, $integration->return_creation_error( $error, 'other', 'other@example.test' ) );
		$this->assertSame( array( 'user_login' => 'other' ), $integration->validate_wordpress_save( array( 'user_login' => 'other' ), false, null, array() ) );

		edd_clear_errors();
		wp_set_current_user( 0 );
		do_action(
			'edd_checkout_error_checks',
			array(
				'need_new_user'   => false,
				'guest_user_data' => array( 'user_email' => 'guest@example.test' ),
			),
			array()
		);
		$this->assertEmpty( edd_get_errors() );
	}

	/**
	 * A rejected imported account must not block a later available account in the same request.
	 *
	 * @return void
	 */
	public function test_multiple_imported_order_accounts() {
		$this->require_plugin( 'edd_get_option' );
		$this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );
		$this->queue_registration( array( 'email', 'available' ) );
		edd_update_option( 'logged_in_only', 'auto' );
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {

			foreach ( array( 'blocked', 'accepted' ) as $name ) {
				$email       = $name . '@example.test';
				$customer_id = edd_add_customer(
					array(
						'email' => $email,
						'name'  => 'Imported Member',
					)
				);
				$order_id    = edd_add_order(
					array(
						'email'       => $email,
						'customer_id' => $customer_id,
					)
				);

				( new EDD\Checkout\AutoRegister() )->create_user_during_import( $order_id );
			}

			$this->assertFalse( email_exists( 'blocked@example.test' ) );
			$this->assertNotFalse( email_exists( 'accepted@example.test' ) );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * Stripe express checkout cannot remove the pre-payment account conflict check.
	 *
	 * @return void
	 */
	public function test_stripe_express_checkout() {
		$this->require_plugin( 'edd_get_option' );
		$this->start_integration( Wprus_Integration_Easy_Digital_Downloads::class );
		$this->queue_registration( 'email' );
		edd_update_option( 'logged_in_only', 'auto' );
		wp_set_current_user( 0 );

		// Load the native express-checkout overrides without contacting Stripe.
		require_once WP_PLUGIN_DIR . '/easy-digital-downloads/includes/gateways/stripe/includes/payment-methods/payment-request/checkout.php';

		global $wp_filter;

		$errors = clone $wp_filter['edd_checkout_error_checks'];
		$users  = clone $wp_filter['edd_checkout_user_error_checks'];
		// phpcs:ignore AnyapeCodingStandard.Security.RequestInput.DirectAccess, WordPress.Security.NonceVerification.Missing -- Save the request before testing EDD's native handler.
		$post = $_POST;
		// phpcs:ignore AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Exercise the native request handler instead of replacing its behavior.
		$_POST = array(
			'edds-gateway'     => 'payment-request',
			'edds-prb-context' => 'download',
		);

		try {
			do_action( 'edd_pre_process_purchase' );
			do_action( 'edd_checkout_error_checks', array( 'guest_user_data' => array( 'user_email' => 'express@example.test' ) ), array() );
			$this->assertStringContainsString( 'email address is already in use', implode( ' ', edd_get_errors() ) );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the callbacks removed by EDD's native checkout handler.
			$wp_filter['edd_checkout_error_checks'] = $errors;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the callbacks removed by EDD's native checkout handler.
			$wp_filter['edd_checkout_user_error_checks'] = $users;
			// phpcs:ignore AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Restore the test request.
			$_POST = $post;

			remove_filter( 'edd_require_billing_address', '__return_false' );
			remove_filter( 'edd_purchase_form_required_fields', 'edds_prb_purchase_form_required_fields', 9999 );
		}
	}

	/**
	 * Stop a native redirect after all saved data and completion callbacks are observable.
	 *
	 * @return never
	 * @throws RuntimeException After the profile has been saved.
	 */
	public function stop_redirect() {
		throw new RuntimeException( 'Profile redirect' );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Prepare independent EDD messages and automatic registration settings. */
	protected function setUp(): void {
		parent::setUp();

		if ( function_exists( 'edd_clear_errors' ) ) {
			edd_clear_errors();
			edd_update_option( 'logged_in_only', '' );
		}
	}
}
