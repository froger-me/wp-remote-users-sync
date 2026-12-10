<?php
/**
 * Show account check errors in Ultimate Member and send completed profile changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect Ultimate Member registration, profile and account forms to WPRUS. */
class Wprus_Integration_Ultimate_Member {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $identity;
	/**
	 * Shared update sender.
	 *
	 * @var Wprus_Api_Update|null
	 */
	private $update;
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
	 * Register form checks and completed profile handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->identity = $integration->api['identity'] ?? null;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'um_user_after_updating_profile', array( $this, 'track_profile' ), PHP_INT_MAX, 2 );
		add_action( 'um_after_user_account_updated', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'um_registration_set_extra_data', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'wp_set_password', array( $this, 'track_password' ), PHP_INT_MAX, 2 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			// Use UM's final generated username and let its form display a rejected insertion.
			remove_action( 'um_submit_form_register', 'um_submit_form_register', 10 );
			add_action( 'um_submit_form_register', array( $this, 'register_user' ), 10, 2 );
			add_action( 'um_submit_form_errors_hook__profile', array( $this, 'validate_profile' ), PHP_INT_MAX );
			add_action( 'um_submit_account_errors_hook', array( $this, 'validate_account' ), PHP_INT_MAX );

			add_filter( 'um_before_update_profile', array( $this, 'require_safe_profile' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Keep rejected registrations in UM's normal form, including generated usernames.
	 *
	 * @param array $args Sanitized registration fields.
	 * @param array $form_data Registration form settings.
	 * @return void
	 */
	public function register_user( $args, $form_data ) {

		try {
			um_submit_form_register( $args, $form_data );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			UM()->form()->add_error( 'user_email', $error->getMessage() );
		}
	}

	/**
	 * Check a profile form before any fields are saved.
	 *
	 * @param array $args Submitted profile fields.
	 * @return void
	 */
	public function validate_profile( $args ) {
		$this->validate_email( $args, (int) ( $args['user_id'] ?? $args['_user_id'] ?? 0 ) );
	}

	/**
	 * Check the account form before any fields are saved.
	 *
	 * @param array $args Submitted account fields.
	 * @return void
	 */
	public function validate_account( $args ) {
		$this->validate_email( $args, get_current_user_id() );
	}

	/**
	 * Stop direct profile saves before UM can write metadata and ignore a rejected email.
	 *
	 * @param array $changes Proposed profile fields.
	 * @param int   $user_id Account being updated.
	 * @return array Unchanged profile fields.
	 */
	public function require_safe_profile( $changes, $user_id ) {

		if ( ! empty( $changes['user_email'] ) && is_email( $changes['user_email'] ) ) {
			$result = $this->identity->check_email_change( $user_id, $changes['user_email'] );

			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) ), '', array( 'response' => 409 ) );
			}
		}

		return $changes;
	}

	/**
	 * Collect completed profile changes, including changes made only to metadata.
	 *
	 * @param array $changes Saved profile fields.
	 * @param int   $user_id Updated account ID.
	 * @return void
	 */
	public function track_profile( $changes, $user_id ) {
		$this->track_account( $user_id );
	}

	/**
	 * Collect the completed account.
	 *
	 * @param int $user_id Updated account ID.
	 * @return void
	 */
	public function track_account( $user_id ) {

		if ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Schedule passwords changed on UM's account page even when profile updates are off.
	 *
	 * @param string $password New password.
	 * @param int    $user_id Account being updated.
	 * @return void
	 */
	public function track_password( $password, $user_id ) {

		if ( doing_action( 'um_submit_account_details' ) && $this->password instanceof Wprus_Api_Password ) {
			$this->password->schedule_shutdown( get_userdata( $user_id ), $password );
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Add an email error without replacing existing form errors.
	 *
	 * @param array $args Submitted fields.
	 * @param int   $user_id Account being edited.
	 * @return void
	 */
	private function validate_email( $args, $user_id ) {

		if ( ! $user_id || ! empty( UM()->form()->errors ) || empty( $args['user_email'] ) || ! is_email( $args['user_email'] ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user_id, $args['user_email'] );

		if ( is_wp_error( $result ) ) {
			UM()->form()->add_error( 'user_email', $this->identity->get_public_error_message( $result, 'email_change' ) );
		}
	}
}
