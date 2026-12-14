<?php
/**
 * Exercise WP-Members account validation and completed password changes.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- These tests construct requests for WP-Members' native handlers.

// Load the shared account integration test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Test real WP-Members forms and activation with independent remote checks. */
class WpMembersIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/**
	 * Original plugin fields restored after each case.
	 *
	 * @var array
	 */
	private $fields;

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
	 * Registration includes an administrator using the public form.
	 *
	 * @return array Remote availability cases.
	 */
	public static function form_cases() {
		return array_merge( self::registration_cases(), array( array( 'username', true ) ) );
	}

	/**
	 * Activation may generate a password or keep the user-selected one.
	 *
	 * @return array Activation cases.
	 */
	public static function activation_cases() {
		return array( array( true ), array( false ) );
	}

	/**
	 * Front-end registration rejects through its own form message.
	 *
	 * @dataProvider form_cases
	 * @param string $outcome Remote availability.
	 * @param bool   $administrator Whether an administrator submits registration.
	 * @return void
	 */
	public function test_registration( $outcome, $administrator = false ) {
		$this->require_plugin( 'wpmem_init' );
		$this->start_integration( Wprus_Integration_Wp_Members::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

		wp_set_current_user( $administrator ? self::factory()->user->create( array( 'role' => 'administrator' ) ) : 0 );
		$this->form( 'register' );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {
			wpmem_user_register();

			if ( 'available' === $outcome ) {
				$this->assertNotFalse( username_exists( 'wpmcandidate' ), (string) $GLOBALS['wpmem_themsg'] );
			} else {
				$this->assertFalse( username_exists( 'wpmcandidate' ) );
				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : 'already in use', $GLOBALS['wpmem_themsg'] );
			}
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * An email failure prevents all profile fields from being changed.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Remote availability.
	 * @return void
	 */
	public function test_profile_email( $outcome ) {
		$this->require_plugin( 'wpmem_init' );

		$user_id = self::factory()->user->create(
			array(
				'first_name' => 'Original',
				'user_email' => 'original@example.test',
			)
		);

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Wp_Members::class );
		$this->queue_email_change_check( $outcome );
		$this->form( 'update' );

		$_POST['user_email'] = 'changed@example.test';
		$_POST['first_name'] = 'Changed';

		wpmem_user_register( 'update' );

		$this->assertSame( 'available' === $outcome ? 'changed@example.test' : 'original@example.test', get_userdata( $user_id )->user_email );
		$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', get_user_meta( $user_id, 'first_name', true ) );

		if ( 'available' !== $outcome ) {
			$this->assertNotEmpty( $GLOBALS['wpmem_themsg'] );
		}
	}

	/**
	 * Native errors are not replaced with a remote check.
	 *
	 * @return void
	 */
	public function test_existing_errors_are_preserved() {
		$integration = $this->start_integration( Wprus_Integration_Wp_Members::class );

		$GLOBALS['wpmem_themsg'] = 'Keep this native error.';

		$integration->validate_registration( array() );
		$integration->validate_profile( array() );

		$this->assertSame( 'Keep this native error.', $GLOBALS['wpmem_themsg'] );
	}

	/**
	 * The plugin's actual setter runs before the independent Password action is scheduled.
	 *
	 * @return void
	 */
	public function test_password_change() {
		$this->require_plugin( 'wpmem_init' );

		$user_id = self::factory()->user->create();

		wp_set_current_user( $user_id );
		$this->start_integration( Wprus_Integration_Wp_Members::class );
		add_action( 'wpmem_pwd_change', array( $GLOBALS['wpmem']->user, 'set_password' ), 9, 2 );

		$_REQUEST['_wpmem_pwdchange_nonce'] = wp_create_nonce( 'wpmem_shortform_nonce' );

		$result = $GLOBALS['wpmem']->user->password_change(
			array(
				'pass1' => 'New\\password!42',
				'pass2' => 'New\\password!42',
			)
		);

		$this->assertSame( 'pwdchangesuccess', $result );
		$this->assertTrue( wp_check_password( 'New\\password!42', get_userdata( $user_id )->user_pass, $user_id ) );
		$this->assertSame( $user_id, wp_cache_get( 'wprus_api_password_users', 'wprus' )[ $user_id ]->ID );
	}

	/**
	 * Activation sends a generated password without resending an unchanged password.
	 *
	 * @dataProvider activation_cases
	 * @param bool $generate Whether activation generates a password.
	 * @return void
	 */
	public function test_activation_uses_saved_password( $generate ) {
		$this->require_plugin( 'wpmem_init' );

		$user_id = self::factory()->user->create();
		$before  = get_userdata( $user_id )->user_pass;

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = false;

		$this->reload_settings();

		$integration = $this->start_integration( Wprus_Integration_Wp_Members::class );

		$this->form( 'register' );
		wpmem_fields();
		wpmem_activate_user( $user_id, false, $generate );

		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		$this->queue_send( 'password' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$integration->send_saved_passwords();

			if ( $generate ) {
				$this->assertNotSame( $before, get_userdata( $user_id )->user_pass );
				$this->assertCount( 1, $sent );
				$this->assertSame( get_userdata( $user_id )->user_pass, $sent[0]['user_pass'] );
				$this->assertTrue( $sent[0]['user_pass_is_hash'] );
			} else {
				$this->assertSame( $before, get_userdata( $user_id )->user_pass );
				$this->assertSame( array(), $sent );
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/**
	 * A final email conflict cannot be reported as a successful profile save.
	 *
	 * @return void
	 */
	public function test_filtered_profile_email_is_rejected() {
		$this->require_plugin( 'wpmem_init' );

		$id    = self::factory()->user->create();
		$email = get_userdata( $id )->user_email;

		wp_set_current_user( $id );
		$this->start_integration( Wprus_Integration_Wp_Members::class );
		$this->queue_email_change_check( 'wprus_email_exists' );
		$this->form( 'update' );

		$_POST['user_email'] = $email;
		$filter              = static function () {
			return 'taken@example.test';
		};

		add_filter( 'pre_user_email', $filter );

		try {
			wpmem_user_register( 'update' );
			$this->fail( 'A final conflicting address must stop the save.' );
		} catch ( WPDieException $error ) {
			$this->assertSame( $email, get_userdata( $id )->user_email );
		} finally {
			remove_filter( 'pre_user_email', $filter );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Preserve the plugin's global field definitions. */
	protected function setUp(): void {
		parent::setUp();

		if ( is_multisite() ) {
			update_site_option( 'registration', 'user' );
		}

		$this->fields = $GLOBALS['wpmem']->fields ?? array();

		$GLOBALS['wpmem_themsg'] = '';
	}

	/** Restore request and plugin state between tests. */
	protected function tearDown(): void {

		if ( isset( $GLOBALS['wpmem'] ) ) {
			$GLOBALS['wpmem']->fields          = $this->fields;
			$GLOBALS['wpmem']->user->post_data = array();
		}

		$GLOBALS['wpmem_themsg'] = '';

		parent::tearDown();
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Submit a valid minimal native form with real nonce checks.
	 *
	 * @param string $type Registration or profile update.
	 * @return void
	 */
	private function form( $type ) {
		update_option(
			'wpmembers_fields',
			array(
				array(
					1,
					'Email',
					'user_email',
					'email',
					'y',
					'y',
					'y',
					'profile' => 1,
				),
				array(
					2,
					'First Name',
					'first_name',
					'text',
					'y',
					'n',
					'y',
					'profile' => 1,
				),
				array(
					3,
					'Password',
					'password',
					'password',
					'y',
					'y',
					'n',
					'profile' => 0,
				),
			)
		);

		$_POST                                    = array(
			'username'   => 'wpmcandidate',
			'user_email' => 'wpm-candidate@example.test',
			'first_name' => 'Completed',
			'password'   => 'Chosen-Members-Password!42',
		);
		$_REQUEST[ '_wpmem_' . $type . '_nonce' ] = wp_create_nonce( 'wpmem_longform_nonce' );
	}
}
