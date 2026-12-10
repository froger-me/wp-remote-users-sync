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
			add_action( 'wprus_after_init_notification_hooks', array( $this, 'replace_registration_check' ), 10, 2 );

			remove_filter( 'registration_errors', array( $this->identity, 'validate_registration' ), 10 );
			add_filter( 'registration_errors', array( $this, 'validate_registration' ), 10, 3 );
			add_filter( 'wpmu_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
		}
	}

	/**
	 * Replace the default callback after the identity API has registered its hooks.
	 *
	 * @param string             $endpoint API operation being initialized.
	 * @param Wprus_Api_Abstract $api API object registering its callbacks.
	 * @return void
	 */
	public function replace_registration_check( $endpoint, $api ) {

		if ( 'identity' === $endpoint && $api === $this->identity ) {
			remove_filter( 'registration_errors', array( $api, 'validate_registration' ), 10 );
		}
	}

	/**
	 * Run WordPress's registration check once with the username TML will save.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Submitted username, which TML may replace with the email.
	 * @param string   $email Submitted email address.
	 * @return WP_Error Registration errors for the final username.
	 */
	public function validate_registration( $errors, $username, $email ) {
		return $this->identity->validate_registration( $errors, tml_set_user_login( $username ), $email );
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
