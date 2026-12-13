<?php
/**
 * Share integration startup, account services and identical save checks.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Supply common account operations without registering plugin-specific hooks. */
abstract class Wprus_Integration_Base {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	protected $identity;
	/**
	 * Shared account update sender.
	 *
	 * @var Wprus_Api_Update|null
	 */
	protected $update;
	/**
	 * Shared password sender.
	 *
	 * @var Wprus_Api_Password|null
	 */
	protected $password;
	/**
	 * Connected sites and their permissions.
	 *
	 * @var Wprus_Settings|null
	 */
	protected $settings;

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
	 * Register the integration's own hooks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	abstract public function wprus_integration_run( $integration );

	/**
	 * Collect the completed account for outgoing profile updates.
	 *
	 * @param int $user_id Saved account ID.
	 * @return void
	 */
	public function track_account( $user_id ) {

		if ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Send a proposed password only when it matches the saved account password.
	 *
	 * @param int    $user_id Saved account ID.
	 * @param string $password Proposed password.
	 * @return void
	 */
	public function schedule_password( $user_id, $password ) {
		$user = get_userdata( $user_id );

		if ( $this->password instanceof Wprus_Api_Password && $user && is_string( $password ) && '' !== $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Receive the shared objects before an integration registers its callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	protected function init_api( $integration ) {
		$this->identity = $integration->api['identity'] ?? null;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;
		$this->settings = $integration->settings;
	}

	/**
	 * Explain a username conflict as an email conflict for email-only forms.
	 *
	 * @param true|WP_Error $errors Registration check result.
	 * @return true|WP_Error Result with the email message and original error code.
	 */
	protected function use_email_registration_message( $errors ) {

		if ( ! is_wp_error( $errors ) || ! in_array( 'wprus_username_exists', $errors->get_error_codes(), true ) ) {
			return $errors;
		}

		$errors = clone $errors;
		$data   = $errors->get_error_data( 'wprus_username_exists' );

		$errors->remove( 'wprus_username_exists' );
		$errors->add( 'wprus_username_exists', $this->identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) ), $data );

		return $errors;
	}

	/**
	 * Stop a save when the shared email check rejects the proposed address.
	 *
	 * @param int    $user_id Account being updated.
	 * @param string $email Proposed email address.
	 * @return void
	 */
	protected function require_safe_email_change( $user_id, $email ) {
		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) ), '', array( 'response' => 409 ) );
		}
	}
}
