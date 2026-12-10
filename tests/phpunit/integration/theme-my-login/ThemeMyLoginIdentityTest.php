<?php
/**
 * Check account forms and synchronization for the installed registration plugin.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise the plugin's real account functions and form errors. */
class ThemeMyLoginIdentityTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Network signup availability results.
	 *
	 * @return array Signup cases.
	 */
	public static function signup_cases() {
		return array(
			'available'   => array( 'available' ),
			'username'    => array( 'username' ),
			'email'       => array( 'email' ),
			'unavailable' => array( 'unavailable' ),
		);
	}

	/**
	 * TML checks pending network signups without changing other plugins' signup checks.
	 *
	 * @dataProvider signup_cases
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_theme_my_login_network_signup( $outcome ) {
		$this->require_plugin( 'tml_is_action' );
		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( $outcome );

		wp_set_current_user( 0 );
		add_filter( 'tml_is_action', '__return_true' );

		$result = is_multisite() ? wpmu_validate_user_signup( 'networkcandidate', 'candidate@example.test' ) : apply_filters(
			'wpmu_validate_user_signup',
			array(
				'user_name'  => 'networkcandidate',
				'user_email' => 'candidate@example.test',
				'errors'     => new WP_Error(),
			)
		);

		$this->assertSame( 'available' !== $outcome, $result['errors']->has_errors() );

		remove_filter( 'tml_is_action', '__return_true' );

		$result = apply_filters(
			'wpmu_validate_user_signup',
			array(
				'user_name'  => 'othercandidate',
				'user_email' => 'other@example.test',
				'errors'     => new WP_Error(),
			)
		);

		$this->assertFalse( $result['errors']->has_errors() );
	}

	/**
	 * Email-only registration validates the saved username rather than the hidden temporary name.
	 *
	 * @dataProvider signup_cases
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_theme_my_login_email_registration( $outcome ) {
		$this->require_plugin( 'tml_set_user_login' );

		update_site_option( 'tml_registration_type', 'email' );
		update_site_option( 'tml_user_passwords', false );
		wp_set_current_user( 0 );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['user_login']       = 'temporaryusername';
		$_POST['user_email']       = 'candidate@example.test';

		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$checked  = array();
		$observe  = static function ( $response, $arguments, $url ) use ( $identity, &$checked ) {

			if ( 'https://wprus-peer.test/wprus/identity/' === $url ) {
				$body      = json_decode( $arguments['body'], true );
				$checked[] = $identity->decrypt_data( $body['wprusdata'] );
			}

			return $response;
		};

		add_filter( 'pre_http_request', $observe, 1, 3 );

		try {
			$errors = apply_filters( 'registration_errors', new WP_Error(), 'temporaryusername', 'candidate@example.test' );

			$this->assertSame( 'available' !== $outcome, $errors->has_errors(), implode( '; ', $errors->get_error_messages() ) );
			$this->assertCount( 1, $checked );
			$this->assertSame( 'candidate@example.test', $checked[0]['username'] );
		} finally {
			remove_filter( 'pre_http_request', $observe, 1 );
		}
	}

	/**
	 * Theme My Login sends its final chosen registration password separately.
	 *
	 * @return void
	 */
	public function test_theme_my_login_registration_sends_chosen_password() {
		$this->require_plugin( 'tml_allow_user_passwords' );

		update_site_option( 'tml_user_passwords', true );
		remove_action( 'register_post', 'MeprUsersCtrl::maybe_disable_wp_registration_form', 10 );
		update_option( 'tml_allow_auto_login', false );
		wp_set_current_user( 0 );

		$password = 'Chosen registration password!';

		$_POST['user_pass1'] = $password;
		$_POST['user_pass2'] = $password;

		$this->start_integration( Wprus_Integration_Theme_My_Login::class );
		$this->queue_registration( 'available' );

		$user_id = register_new_user( 'tml_candidate', 'tml@example.test' );

		$this->assertIsInt( $user_id );
		$this->assertTrue( wp_check_password( $password, get_userdata( $user_id )->user_pass ) );
		$this->assertSame( $user_id, wp_cache_get( 'wprus_api_password_user', 'wprus' )->ID );
		$this->assertSame( $password, wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' ) );
	}
}
