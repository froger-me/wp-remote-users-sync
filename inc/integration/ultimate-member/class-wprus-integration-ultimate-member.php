<?php
/**
 * Show account check errors in Ultimate Member and send completed profile changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/class-wprus-integration-base.php';

/** Connect Ultimate Member registration, profile and account forms to WPRUS. */
class Wprus_Integration_Ultimate_Member extends Wprus_Integration_Base {
	/**
	 * Account currently being saved through Ultimate Member.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;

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
		$this->init_api( $integration );

		add_action( 'um_user_after_updating_profile', array( $this, 'track_profile' ), PHP_INT_MAX, 2 );
		add_action( 'um_after_user_account_updated', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'um_registration_set_extra_data', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'wp_set_password', array( $this, 'track_password' ), PHP_INT_MAX, 2 );
		add_action( 'wp_update_user', array( $this, 'track_profile_password' ), PHP_INT_MAX, 3 );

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

		add_filter( 'wp_pre_insert_user_data', array( $this, 'check_registration_insert' ), PHP_INT_MAX - 1, 2 );

		try {
			um_submit_form_register( $args, $form_data );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			UM()->form()->add_error( 'user_email', $error->getMessage() );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $this, 'check_registration_insert' ), PHP_INT_MAX - 1 );
		}
	}

	/**
	 * Check final registration fields and report email-based usernames as email conflicts.
	 *
	 * @param array $data WordPress database fields.
	 * @param bool  $update Whether this is an existing account.
	 * @return array Unchanged account fields.
	 * @throws Wprus_Identity_Creation_Exception When registration is rejected.
	 */
	public function check_registration_insert( $data, $update ) {

		if ( ! $update ) {
			$result = Wprus_Api_Identity::can_manage_users()
				? $this->identity->check_remote_identity( $data['user_login'], $data['user_email'] )
				: $this->identity->validate_registration( new WP_Error(), $data['user_login'], $data['user_email'] );

			if ( $data['user_login'] === $data['user_email'] ) {
				$result = $this->use_email_registration_message( $result );
			}

			if ( is_wp_error( $result ) && $result->has_errors() ) {
				throw new Wprus_Identity_Creation_Exception( $this->identity->get_public_error_message( $result ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The form escapes its errors.
			}
		}

		return $data;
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
			$this->require_safe_email_change( $user_id, $changes['user_email'] );
		}

		if ( isset( $changes['user_email'] ) || ! empty( $changes['user_pass'] ) ) {
			$this->profile_user_id = (int) $user_id;

			add_filter( 'wp_pre_insert_user_data', array( $this, 'check_profile_insert' ), PHP_INT_MAX - 1, 3 );
		}

		return $changes;
	}

	/**
	 * Stop a rejected final email from being silently ignored by Ultimate Member.
	 *
	 * @param array $data WordPress database fields after its email filters.
	 * @param bool  $update Whether this is an existing account.
	 * @param int   $user_id Account being saved.
	 * @return array Accepted account fields.
	 */
	public function check_profile_insert( $data, $update, $user_id ) {

		if ( $update && $this->profile_user_id === (int) $user_id ) {
			remove_filter( 'wp_pre_insert_user_data', array( $this, 'check_profile_insert' ), PHP_INT_MAX - 1 );

			$this->require_safe_email_change( $user_id, $data['user_email'] );
		}

		return $data;
	}

	/**
	 * Send passwords only after a profile update has succeeded.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress fields.
	 * @param array $raw Fields supplied to WordPress before hashing.
	 * @return void
	 */
	public function track_profile_password( $user_id, $data, $raw ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies saved fields before original fields.

		if ( $this->profile_user_id !== (int) $user_id ) {
			return;
		}

		$this->profile_user_id = 0;

		if ( ! empty( $raw['user_pass'] ) && $this->password instanceof Wprus_Api_Password ) {
			$this->password->schedule_shutdown( get_userdata( $user_id ), $raw['user_pass'] );
		}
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
