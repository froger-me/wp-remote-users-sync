<?php
/**
 * Check network signups and send passwords chosen after Theme My Login registration.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect Theme My Login's signup and password handling to WPRUS. */
class Wprus_Integration_Theme_My_Login {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $identity;
	/**
	 * Shared password sender.
	 *
	 * @var Wprus_Api_Password|null
	 */
	private $password;

	/**
	 * Register integration startup.
	 *
	 * @param bool $init_hooks Whether to register WordPress hooks.
	 */
	public function __construct( $init_hooks ) {

		if ( $init_hooks ) {
			add_action( 'wprus_integration_run', array( $this, 'wprus_integration_run' ) );
		}
	}

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register checks and completed registration handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->identity = $integration->api['identity'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'register_new_user', array( $this, 'send_registration_password' ), PHP_INT_MAX );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'registration_errors', array( $this, 'validate_email_registration' ), 9, 3 );
			add_filter( 'wpmu_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
		}
	}

	/**
	 * Check the final email username before WordPress validates TML's temporary username.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Temporary username submitted by TML.
	 * @param string   $email Submitted email address.
	 * @return WP_Error Registration errors for the username that will be saved.
	 */
	public function validate_email_registration( $errors, $username, $email ) {
		$final_username = tml_set_user_login( $username );

		if ( $final_username !== $username ) {
			return $this->identity->validate_registration( $errors, $final_username, $email );
		}

		return $errors;
	}

	/**
	 * Check availability before a network signup is saved for activation.
	 *
	 * @param array $result WordPress signup fields and errors.
	 * @return array Signup fields with any connected-site errors.
	 */
	public function validate_signup( $result ) {

		if ( ! tml_is_action( 'signup' ) ) {
			return $result;
		}

		$this->identity->validate_registration( $result['errors'], $result['user_name'], $result['user_email'] );

		return $result;
	}

	/**
	 * Send the chosen password after Theme My Login replaces WordPress's generated one.
	 *
	 * @param int $user_id Newly registered user ID.
	 * @return void
	 */
	public function send_registration_password( $user_id ) {

		if ( ! $this->password instanceof Wprus_Api_Password || ! tml_allow_user_passwords() ) {
			return;
		}

		$password = wp_cache_get( 'wprus_api_password_plain_text_pwd', 'wprus' );
		$user     = get_userdata( $user_id );

		if ( $user && $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}
}
