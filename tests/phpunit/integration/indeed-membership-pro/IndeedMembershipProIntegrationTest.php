<?php
/**
 * Exercise native Indeed Membership Pro account forms.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Native handlers read these temporary test requests.
// phpcs:disable WordPress.Security.NonceVerification.Missing -- These tests supply verified requests to the native handlers.

require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Test account checks before native writes and accepted password delivery. */
class IndeedMembershipProIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/**
	 * WordPress guard installed for this test.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $guard;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Both registration forms enforce the same identity checks.
	 *
	 * @return array Registration cases.
	 */
	public static function registration_cases() {
		$cases = array();

		foreach ( array( false, true ) as $short ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
				$cases[] = array( $short, $outcome );
			}
		}

		return $cases;
	}

	/**
	 * Final WordPress filters cannot bypass registration or profile checks.
	 *
	 * @return array Account write cases.
	 */
	public static function final_field_cases() {
		return array( array( false, false ), array( false, true ), array( true, false ), array( false, false, true ) );
	}

	/**
	 * Reject final email changes before any user fields are written.
	 *
	 * @dataProvider final_field_cases
	 * @param bool $update Whether to edit an existing member.
	 * @param bool $administrator Whether an administrator creates the account.
	 * @param bool $email_username Whether registration uses an email as username.
	 * @return void
	 */
	public function test_final_fields( $update, $administrator, $email_username = false ) {
		$this->require_plugin( 'ihc_native_user_field' );

		$id = $update || $administrator ? self::factory()->user->create(
			array(
				'role'       => $administrator ? 'administrator' : 'subscriber',
				'first_name' => 'Original',
			)
		) : 0;

		wp_set_current_user( $id );
		$this->start_indeed();
		$this->queue_registration( array( 'available', $email_username ? 'username' : 'email' ) );

		$data = array(
			'user_login' => 'wprus_test_final',
			'user_email' => 'submitted@example.test',
			'user_pass'  => 'Accepted-Password!42',
			'first_name' => 'Edited',
		);

		if ( $email_username ) {
			$data['user_login'] = $data['user_email'];
		}

		if ( $update ) {
			$data['ID'] = $id;

			apply_filters( 'ump_before_update_user', array() );
			apply_filters( 'ump_filter_public_check_email_message', array( 'status' => 1 ), $data['user_email'] );
		} else {
			apply_filters( 'ump_before_register_new_user', $data );
		}

		$filter = static fn() => 'filtered@example.test';
		$before = count_users()['total_users'];

		add_filter( 'pre_user_email', $filter, 100 );

		try {

			if ( $update ) {
				wp_update_user( $data );
			} else {
				wp_insert_user( $data );
			}

			$this->fail( 'Rejected identity must stop the save.' );
		} catch ( WPDieException $error ) {
			$this->assertSame( $before, count_users()['total_users'] );
			$this->assertStringContainsString( 'email address is already in use', $error->getMessage() );

			if ( $update ) {
				$this->assertSame( 'Original', get_userdata( $id )->first_name );
			}
		} finally {
			remove_filter( 'pre_user_email', $filter, 100 );
		}
	}

	/**
	 * Only an accepted native reset link supplies the saved password for delivery.
	 *
	 * @return void
	 */
	public function test_password_reset() {
		$this->require_plugin( 'ihc_native_user_field' );

		$id   = self::factory()->user->create();
		$hash = get_userdata( $id )->user_pass;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;

		$this->reload_settings();
		$this->start_indeed();
		update_user_meta(
			$id,
			'ihc_reset_password_temp_data',
			array(
				'code' => 'accepted-reset-code',
				'time' => indeed_get_unixtimestamp_with_timezone(),
			)
		);

		$reset = new Indeed\Ihc\ResetPassword();

		$reset->proceed( $id, 'wrong-code' );
		$this->assertSame( $hash, get_userdata( $id )->user_pass );
		$reset->proceed( $id, 'accepted-reset-code' );

		$user = get_userdata( $id );
		$data = apply_filters( 'wprus_action_data', array( 'username' => $user->user_login ), 'password', 'https://wprus-peer.test' );

		$this->assertNotSame( $hash, $user->user_pass );
		$this->assertSame( $user->user_pass, $data['user_pass'] );
		$this->assertTrue( $data['user_pass_is_hash'] );
	}

	/**
	 * Native registration returns errors without creating an account or running completion.
	 *
	 * @dataProvider registration_cases
	 * @param bool   $short Whether to use short registration.
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_registration( $short, $outcome ) {
		$this->start_indeed();

		wp_set_current_user( 0 );

		$this->queue_registration( $outcome );

		$before = count_users()['total_users'];
		$post   = array(
			'ihc_user_add_edit_nonce' => wp_create_nonce( 'ihc_user_add_edit_nonce' ),
			'user_login'              => 'wprus_test_indeed',
			'user_email'              => 'indeed@example.test',
			'pass1'                   => 'Accepted-Member-Password!42',
			'pass2'                   => 'Accepted-Member-Password!42',
			'first_name'              => 'Completed',
		);
		$stop   = static function () {
			throw new RuntimeException( 'Completed native redirect.' );
		};

		add_filter( 'wp_redirect', $stop );

		try {
			$form = new Indeed\Ihc\RegisterForm();

			try {

				if ( $short ) {
					$form->saveRegisterLite( 'register_lite', $post );
				} else {
					$form->save( 'register', $post );
				}
			} catch ( RuntimeException $error ) {
				$this->assertSame( 'Completed native redirect.', $error->getMessage() );
			}

			$this->assertSame( $before + ( 'available' === $outcome ? 1 : 0 ), count_users()['total_users'] );

			if ( 'available' === $outcome ) {
				$user = get_user_by( 'login', $short ? $post['user_email'] : $post['user_login'] );

				$this->assertInstanceOf( WP_User::class, $user );
				$this->assertSame( $post['user_email'], $user->user_email );
			} else {
				$property = new ReflectionProperty( Indeed\Ihc\RegisterForm::class, 'errors' );
				$errors   = implode( ' ', $property->getValue() );

				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : ( 'username' === $outcome && ! $short ? 'username is already in use' : 'email address is already in use' ), $errors );
			}
		} finally {
			remove_filter( 'wp_redirect', $stop );
			remove_action( 'ihc_register_action_after_insert', array( $form, 'sendCustomPassword' ), 1 );
		}
	}

	/**
	 * Native profile errors leave names and custom fields unchanged.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_profile( $outcome ) {
		$this->require_plugin( 'ihc_native_user_field' );

		$id = self::factory()->user->create(
			array(
				'user_email' => 'original@example.test',
				'first_name' => 'Original',
			)
		);

		wp_set_current_user( $id );
		$this->start_indeed();
		$this->queue_registration( 'available' === $outcome ? 'available' : ( 'wprus_email_exists' === $outcome ? 'email' : 'unavailable' ) );

		update_user_meta( $id, 'test_note', 'Original field' );

		$form     = new Indeed\Ihc\ProfileForm();
		$result   = $form->setUid()->setFields()->doUpdate(
			array(
				'ihc_user_add_edit_nonce' => wp_create_nonce( 'ihc_user_add_edit_nonce' ),
				'user_email'              => 'changed@example.test',
				'first_name'              => 'Edited',
				'test_note'               => 'Accepted field',
			)
		);
		$user     = get_userdata( $id );
		$outgoing = apply_filters(
			'wprus_action_data',
			array(
				'username'  => $user->user_login,
				'user_pass' => 'Unrelated password',
			),
			'update',
			'https://wprus-peer.test'
		);

		$this->assertArrayNotHasKey( 'user_pass', $outgoing );
		$this->assertSame( 'available' === $outcome ? 1 : 0, $result );
		$this->assertSame( 'available' === $outcome ? 'changed@example.test' : 'original@example.test', $user->user_email );
		$this->assertSame( 'available' === $outcome ? 'Edited' : 'Original', $user->first_name );
		$this->assertSame( 'available' === $outcome ? 'Accepted field' : 'Original field', get_user_meta( $id, 'test_note', true ) );
	}

	/**
	 * Accepted password changes schedule Password even with Update disabled.
	 *
	 * @return void
	 */
	public function test_password_change() {
		$this->require_plugin( 'ihc_native_user_field' );

		$id = self::factory()->user->create( array( 'user_pass' => 'Original-Password!42' ) );

		wp_set_current_user( $id );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update'] = false;

		$this->reload_settings();
		$this->start_indeed();

		$post  = $_POST;
		$data  = array(
			'ihcchangepnonce' => wp_create_nonce( 'ihc_user_do_change_p_nonce' ),
			'current_pass'    => 'Original-Password!42',
			'new_pass1'       => 'Accepted-Password!79',
			'new_pass2'       => 'Accepted-Password!79',
		);
		$_POST = $data;

		try {
			do_action( 'ihc_action_public_post', 'do_change_pass', $data );

			$this->assertTrue( wp_check_password( $data['new_pass1'], get_userdata( $id )->user_pass, $id ) );
			$this->assertSame( $data['new_pass1'], wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' )[ get_userdata( $id )->user_pass ] );
		} finally {
			$_POST = $post;
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Restore this test's WordPress guard. */
	protected function tearDown(): void {

		if ( $this->guard ) {
			remove_filter( 'wp_pre_insert_user_data', array( $this->guard, 'require_validated_creation' ), PHP_INT_MAX );
		}

		parent::tearDown();
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/** Start the integration with a small native account form and clean form errors. */
	private function start_indeed() {
		$this->require_plugin( 'ihc_native_user_field' );

		foreach ( array( Indeed\Ihc\RegisterForm::class, Indeed\Ihc\ProfileForm::class, Indeed\Ihc\ChangePassword::class ) as $class ) {
			$property = new ReflectionProperty( $class, 'errors' );

			$property->setValue( null, array() );
		}

		$fields = array_filter( ihc_native_user_field(), static fn( $field ) => in_array( $field['name'], array( 'user_login', 'user_email', 'pass1', 'pass2', 'first_name' ), true ) );

		$fields[] = array_merge(
			reset( $fields ),
			array(
				'name'               => 'test_note',
				'type'               => 'text',
				'native_wp'          => 0,
				'req'                => 0,
				'display_public_reg' => 1,
				'display_public_ap'  => 1,
				'label'              => 'Test note',
			)
		);

		update_option( 'ihc_user_fields', $fields );
		update_option( 'ihc_register_new_user_role', 'subscriber' );
		update_option( 'ihc_register_auto_login', 0 );
		update_option( 'ihc_register_lite_auto_login', 0 );

		$this->start_integration( Wprus_Integration_Indeed_Membership_Pro::class );

		$this->guard = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $this->guard, 'require_validated_creation' ), PHP_INT_MAX, 4 );
	}
}
