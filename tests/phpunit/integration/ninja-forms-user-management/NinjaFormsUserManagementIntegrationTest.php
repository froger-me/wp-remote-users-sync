<?php
/**
 * Test the original and current Ninja Forms account actions.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Test account checks, native errors and completed profile and password changes. */
class NinjaFormsUserManagementIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/**
	 * Native action registry restored after each test.
	 *
	 * @var array
	 */
	private $native_actions;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Both generations of User Management action support the same account checks.
	 *
	 * @return array Registration cases.
	 */
	public static function registration_cases() {
		$cases = array();

		foreach ( array( false, true ) as $legacy ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
				$cases[] = array( $legacy, $outcome, false );
			}

			$cases[] = array( $legacy, 'username', true );
			$cases[] = array( $legacy, 'available', false, true );
			$cases[] = array( $legacy, 'username', false, true );
		}

		return $cases;
	}

	/**
	 * Profile changes include password-only delivery and rejected final email filters.
	 *
	 * @return array Profile cases.
	 */
	public static function profile_cases() {
		$cases = array();

		foreach ( array( false, true ) as $legacy ) {

			foreach ( array( 'available', 'email', 'unavailable', 'filtered', 'local email', 'local nickname', 'write rejected', 'no password' ) as $outcome ) {
				$cases[] = array( $legacy, $outcome, true, true );
			}

			$cases[] = array( $legacy, 'available', false, true );
			$cases[] = array( $legacy, 'available', true, false );
		}

		return $cases;
	}

	/**
	 * Registration checks final mapped fields and returns native field errors.
	 *
	 * @dataProvider registration_cases
	 * @param bool   $legacy Whether to exercise the original action class.
	 * @param string $outcome Connected-site availability.
	 * @param bool   $email_username Whether both fields use the same email value.
	 * @param bool   $administrator Whether an administrator submits registration.
	 * @return void
	 */
	public function test_registration( $legacy, $outcome, $email_username, $administrator = false ) {
		$this->require_plugin( 'NF_UserManagement' );

		wp_set_current_user( $administrator ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );

		list( $form_id, $settings, $field_ids ) = $this->account_form( false );

		$settings['username'] = $email_username ? $settings['email'] : $settings['username'];
		$native               = $legacy ? new NF_UserManagement_Actions_RegisterUser() : new NF_UserManagement_Actions_SotRegisterUser();
		$update               = $this->action( 'update' );
		$integration          = $this->start_integration( Wprus_Integration_Ninja_Forms_User_Management::class, $update );
		$wrapped              = new Wprus_Integration_Ninja_Forms_User_Management_Action( $native, $integration );

		$this->queue_registration( $administrator && 'available' === $outcome ? array( $outcome, $outcome ) : $outcome );

		$result = $wrapped->process( $settings, $form_id, array() );

		$this->assertSame( $native->get_name(), $wrapped->get_name() );
		$this->assertSame( $native->get_timing(), $wrapped->get_timing() );

		if ( 'available' === $outcome ) {
			$this->assertEmpty( $result['errors'] ?? array(), wp_json_encode( $result['errors'] ?? array() ) );

			$user = get_user_by( 'login', $settings['username'] );

			$this->assertInstanceOf( WP_User::class, $user );
			$this->assertEmpty( $result['errors'] ?? array() );
			$this->assertSame( 'Completed', $user->first_name );
			$this->assertSame( 'Department A', get_user_meta( $user->ID, 'test_department', true ) );
			$this->assertTrue( wp_check_password( $settings['password'], $user->user_pass, $user->ID ) );
		} else {
			$field = 'username' === $outcome ? 'username' : 'email';
			$code  = 'unavailable' === $outcome ? 'wprus_identity_unavailable' : ( $email_username ? 'wprus_email_exists' : 'wprus_' . $outcome . '_exists' );

			$this->assertSame( $this->public_message( $code ), $result['errors']['fields'][ $field_ids[ $field ] ]['message'] );
			$this->assertFalse( username_exists( $settings['username'] ) );
		}
	}

	/**
	 * Rejected account changes cannot save names, custom metadata or passwords.
	 *
	 * @dataProvider profile_cases
	 * @param bool   $legacy Whether to exercise the original action class.
	 * @param string $outcome Connected-site availability or local conflict.
	 * @param bool   $updates Whether outgoing Update is enabled.
	 * @param bool   $passwords Whether outgoing Password is enabled.
	 * @return void
	 */
	public function test_profile( $legacy, $outcome, $updates, $passwords ) {
		$this->require_plugin( 'NF_UserManagement' );

		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'nf_original',
				'user_email' => 'original@example.test',
				'first_name' => 'Original',
				'user_pass'  => 'Original-password!',
			)
		);

		wp_set_current_user( $user_id );

		list( $form_id, $settings ) = $this->account_form( true );

		$settings['email'] = 'changed@example.test';

		if ( 'no password' === $outcome ) {
			$settings['password'] = '';
		}

		$native = $legacy ? new NF_UserManagement_Actions_UpdateProfile() : new NF_UserManagement_Actions_SotUpdateProfile();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( Wprus_Integration_Ninja_Forms_User_Management::class, $update );
		$wrapped     = new Wprus_Integration_Ninja_Forms_User_Management_Action( $native, $integration );
		$filter      = static fn() => 'filtered@example.test';

		if ( str_starts_with( $outcome, 'local ' ) ) {
			self::factory()->user->create(
				array(
					'user_login' => 'occupied',
					'user_email' => 'changed@example.test',
				)
			);

			$settings['username_nickname'] = 'local nickname' === $outcome ? 'occupied' : '';
		}

		if ( 'filtered' === $outcome ) {
			$this->queue_registration( array( 'available', 'email' ) );

			add_filter( 'pre_user_email', $filter );
		} else {
			$this->queue_registration( 'local email' === $outcome ? 'email' : $outcome );
		}

		if ( 'write rejected' === $outcome ) {
			add_filter( 'wp_pre_insert_user_data', '__return_empty_array', PHP_INT_MAX );
		}

		try {
			$result = $wrapped->process( $settings, $form_id, array() );
		} finally {
			remove_filter( 'pre_user_email', $filter );
			remove_filter( 'wp_pre_insert_user_data', '__return_empty_array', PHP_INT_MAX );
		}

		$user = get_userdata( $user_id );

		if ( ! in_array( $outcome, array( 'available', 'no password' ), true ) ) {
			$this->assertNotEmpty( $result['errors'] );
			$this->assertSame( 'original@example.test', $user->user_email );
			$this->assertSame( 'Original', $user->first_name );
			$this->assertSame( '', get_user_meta( $user_id, 'test_department', true ) );
			$this->assertTrue( wp_check_password( 'Original-password!', $user->user_pass, $user_id ) );

			return;
		}

		$this->assertEmpty( $result['errors'] ?? array() );
		$this->assertSame( 'changed@example.test', $user->user_email );
		$this->assertSame( 'Completed', $user->first_name );
		$this->assertSame( 'Department A', get_user_meta( $user_id, 'test_department', true ) );

		$sent    = array();
		$capture = static function ( $operation, $url, $data ) use ( &$sent ) {
			$sent[ $operation ] = $data;
		};

		$this->queue_send( 'password' );

		if ( $updates ) {
			$this->queue_send( 'update' );
		}

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$update->notify_remote();

			if ( wp_cache_get( 'wprus_api_password_users', 'wprus' ) ) {
				$this->action( 'password' )->notify_remote();
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}

		$this->assertSame( $updates, isset( $sent['update'] ) );
		$this->assertSame( $passwords && 'no password' !== $outcome, isset( $sent['password'] ) );

		if ( $updates ) {
			$this->assertSame( 'Completed', $sent['update']['first_name'] );

			if ( 'no password' === $outcome ) {
				$this->assertArrayNotHasKey( 'user_pass', $sent['update'] );
			}
		}

		if ( $passwords && 'no password' !== $outcome ) {
			$this->assertSame( $settings['password'], $sent['password']['user_pass'] );
		}
	}

	/**
	 * Rejected accounts stop the complete action list before any record-saving action.
	 *
	 * @return void
	 */
	public function test_rejection_stops_submission_actions() {
		$this->require_plugin( 'NF_UserManagement' );

		list( $form_id, $settings ) = $this->account_form( false );

		$this->start_integration( Wprus_Integration_Ninja_Forms_User_Management::class );
		$this->queue_registration( 'email' );

		$data    = array(
			'form_id'  => $form_id,
			'settings' => array(),
		);
		$actions = array(
			array(
				'id'       => 999,
				'settings' => array(
					'type'   => 'save',
					'active' => true,
				),
			),
			array(
				'id'       => $settings['id'],
				'settings' => $settings,
			),
		);
		$checked = apply_filters( 'ninja_forms_submission_actions', $actions, array(), $data );

		$this->assertCount( 1, $checked );
		$this->assertSame( 'wprus-account-errors', $checked[0]['settings']['type'] );
		$this->assertNotEmpty( Ninja_Forms()->actions['wprus-account-errors']->process( array(), $form_id, $data )['errors'] );
	}

	/**
	 * Only Ninja Forms' saved resume state can identify completed account actions.
	 *
	 * @return void
	 */
	public function test_resumed_registration_uses_server_state() {
		$this->require_plugin( 'NF_UserManagement' );

		list( $form_id, $settings ) = $this->account_form( false );

		self::factory()->user->create(
			array(
				'user_login' => $settings['username'],
				'user_email' => $settings['email'],
			)
		);
		wp_set_current_user( 0 );

		$this->start_integration( Wprus_Integration_Ninja_Forms_User_Management::class );

		$data    = array(
			'form_id'           => $form_id,
			'settings'          => array(),
			'processed_actions' => array( $settings['id'] ),
		);
		$actions = array(
			array(
				'id'       => $settings['id'],
				'settings' => $settings,
			),
		);
		$checked = apply_filters( 'ninja_forms_submission_actions', $actions, array(), $data );

		$this->assertSame( 'wprus-account-errors', $checked[0]['settings']['type'] );

		global $wp_filter;

		$hook     = 'wp_ajax_nf_ajax_resume';
		$original = isset( $wp_filter[ $hook ] ) ? clone $wp_filter[ $hook ] : null;
		$state    = Ninja_Forms()->session()->get( 'nf_processing_data' );
		$resume   = function () use ( $actions, $data ) {
			$this->assertSame( $actions, apply_filters( 'ninja_forms_submission_actions', $actions, array(), $data ) );
		};

		remove_all_actions( $hook );
		add_action( $hook, $resume );
		Ninja_Forms()->session()->set(
			'nf_processing_data',
			array(
				'form_id'           => $form_id,
				'processed_actions' => array( $settings['id'] ),
			)
		);

		try {
			do_action( $hook );
		} finally {
			Ninja_Forms()->session()->set( 'nf_processing_data', $state );
			remove_all_actions( $hook );

			if ( $original ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore native callbacks after exercising the resume action.
				$wp_filter[ $hook ] = $original;
			}
		}
	}

	/**
	 * Existing form errors prevent account processing and additional remote checks.
	 *
	 * @return void
	 */
	public function test_existing_errors_are_preserved() {
		$this->require_plugin( 'NF_UserManagement' );

		list( $form_id, $settings ) = $this->account_form( false );

		$integration = $this->start_integration( Wprus_Integration_Ninja_Forms_User_Management::class );
		$data        = array( 'errors' => array( 'form' => array( 'required' => 'Please complete the form.' ) ) );
		$wrapped     = Ninja_Forms()->actions['register-user'];

		$this->assertSame( $data, $wrapped->process( $settings, $form_id, $data ) );
		$this->assertSame( Ninja_Forms()->actions, $integration->wrap_actions( Ninja_Forms()->actions ) );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Prepare native action objects without keeping a previous test's wrapper. */
	protected function setUp(): void {
		parent::setUp();

		if ( function_exists( 'NF_UserManagement' ) ) {
			$this->native_actions    = Ninja_Forms()->actions;
			Ninja_Forms()->actions   = NF_UserManagement()->register_actions( Ninja_Forms()->actions );
			$_SERVER['HTTP_REFERER'] = 'https://example.test/account/';
		}
	}

	/** Restore the original native registry. */
	protected function tearDown(): void {

		if ( null !== $this->native_actions ) {
			Ninja_Forms()->actions = $this->native_actions;
		}

		parent::tearDown();
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Build a real form and account action with field mappings.
	 *
	 * @param bool $profile Whether this is a profile action.
	 * @return array Form ID, resolved settings and field IDs.
	 */
	private function account_form( $profile ) {
		$form = Ninja_Forms()->form()->get();

		$form->update_settings( array( 'title' => 'WPRUS account' ) )->save();

		$form_id = (int) $form->get_id();
		$fields  = array();

		foreach ( array(
			'username'   => 'textbox',
			'email'      => 'email',
			'first_name' => 'textbox',
			'password'   => 'password',
		) as $key => $type ) {
			$field = Ninja_Forms()->form( $form_id )->field()->get();

			$field->update_settings(
				array(
					'key'   => $key,
					'type'  => $type,
					'label' => $key,
				)
			)->save();

			$fields[ $key ] = $field->get_id();
		}

		$action   = Ninja_Forms()->form( $form_id )->action()->get();
		$settings = array(
			'type'                         => $profile ? 'update-profile' : 'register-user',
			'active'                       => true,
			'username'                     => 'nf_candidate',
			'username_nickname'            => '',
			'email'                        => 'candidate@example.test',
			'first_name'                   => 'Completed',
			'last_name'                    => 'Account',
			'url'                          => '',
			'role'                         => 'subscriber',
			'password'                     => 'Chosen-Ninja-Password!42',
			'register_user_email'          => 0,
			'login_user_upon_registration' => 0,
			'refresh_upon_registration'    => 0,
			'custom_meta'                  => array(
				array(
					'key'   => 'test_department',
					'value' => 'Department A',
				),
			),
		);

		$action->update_settings(
			array_merge(
				$settings,
				array(
					'username' => '{field:username}',
					'email'    => '{field:email}',
				)
			)
		)->save();

		$settings['id'] = $action->get_id();

		return array( $form_id, $settings, $fields );
	}

	/**
	 * Use the same public message as the account checker.
	 *
	 * @param string $code Account error code.
	 * @return string Public message.
	 */
	private function public_message( $code ) {
		return ( new Wprus_Api_Identity( 'identity', $this->settings ) )->get_public_error_message( new WP_Error( $code ) );
	}
}
