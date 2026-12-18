<?php
/**
 * Check account availability for the free plugin's older forms.
 *
 * @package Wprus
 */

// Load the existing integration test setup and shared implementation.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/restrict-content/class-wprus-integration-restrict-content.php';

/** Exercise legacy field validation and the final WordPress account check. */
class RestrictContentLegacyIntegrationTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Native field checks and connected-site outcomes.
	 *
	 * @return array Registration outcomes.
	 */
	public static function registration_cases() {
		return array( array( 'available' ), array( 'username' ), array( 'email' ), array( 'unavailable' ), array( 'invalid' ) );
	}

	/**
	 * Validated legacy accounts can be inserted once; refused accounts retain native errors.
	 *
	 * @dataProvider registration_cases
	 * @param string $outcome Remote availability or native validation failure.
	 * @return void
	 */
	public function test_registration( $outcome ) {
		$this->require_plugin( 'rc_errors' );

		$integration = $this->start_integration( Wprus_Integration_Restrict_Content_Pro::class );
		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );

		wp_set_current_user( 0 );
		$this->queue_registration( $outcome );

		$user = rc_validate_user_data(
			array(
				'rc_user_login'        => 'legacycandidate',
				'rc_user_email'        => 'legacy@example.test',
				'rc_user_pass'         => 'Chosen password!42',
				'rc_user_pass_confirm' => 'invalid' === $outcome ? 'Mismatch' : 'Chosen password!42',
			)
		);

		$integration->validate_registration( $user );
		$this->assertSame( 'available' !== $outcome, rc_errors()->has_errors() );

		if ( 'available' === $outcome ) {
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
				$this->assertTrue( wp_check_password( 'Chosen password!42', get_userdata( $id )->user_pass ) );
			} finally {
				remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
			}
		} else {
			$this->assertFalse( username_exists( 'legacycandidate' ) );
			$this->assertStringContainsString( 'invalid' === $outcome ? 'Passwords do not match' : ( 'unavailable' === $outcome ? 'try again later' : 'already in use' ), rc_errors()->get_error_message() );
		}
	}

	/**
	 * A later filter cannot insert an account using a conflicting email.
	 *
	 * @return void
	 */
	public function test_final_registration_fields() {
		$this->require_plugin( 'rc_errors' );

		$integration = $this->start_integration( Wprus_Integration_Restrict_Content_Pro::class );

		wp_set_current_user( 0 );
		$this->queue_registration( 'available' );
		$integration->validate_registration(
			array(
				'need_new' => true,
				'login'    => 'legacyfiltered',
				'email'    => 'legacy@example.test',
			)
		);
		$this->queue_registration( 'email' );

		$filter = static fn() => 'taken@example.test';

		add_filter( 'pre_user_email', $filter );
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		ob_start();

		try {
			wp_insert_user(
				array(
					'user_login' => 'legacyfiltered',
					'user_email' => 'legacy@example.test',
					'user_pass'  => 'Chosen password!42',
				)
			);
			$this->fail( 'A conflicting email must stop insertion.' );
		} catch ( WPDieException $error ) {
			$this->assertFalse( username_exists( 'legacyfiltered' ) );
			$this->assertStringContainsString( 'email address is already in use', rc_errors()->get_error_message() );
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

	/** Clear request-wide legacy errors before each case. */
	protected function setUp(): void {
		parent::setUp();

		if ( function_exists( 'rc_errors' ) ) {

			foreach ( rc_errors()->get_error_codes() as $code ) {
				rc_errors()->remove( $code );
			}
		}
	}

	/**
	 * Keep the shared integration's callbacks independent between cases.
	 *
	 * @param mixed $owner Callback owner.
	 * @return bool Whether the callback belongs to this integration.
	 */
	protected function is_integration( $owner ) {
		return $owner instanceof Wprus_Integration_Restrict_Content_Pro || parent::is_integration( $owner );
	}
}
