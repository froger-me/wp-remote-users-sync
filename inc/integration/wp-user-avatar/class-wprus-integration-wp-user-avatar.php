<?php
/**
 * Keep ProfilePress account checks in its forms and send completed changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect ProfilePress registration, profile and password forms to WPRUS. */
class Wprus_Integration_Wp_User_Avatar {
	/**
	 * Shared identity checker.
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
	 * Validated checkout password awaiting a successful account save.
	 *
	 * @var array
	 */
	private $checkout_password = array();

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
	 * Register native form checks and completion callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->identity = $integration->api['identity'] ?? null;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'ppress_before_checkout_registration', array( $this, 'prepare_checkout_password' ), PHP_INT_MAX );
		add_action( 'ppress_after_registration', array( $this, 'track_registration' ), PHP_INT_MAX, 3 );
		add_action( 'ppress_after_profile_update', array( $this, 'track_profile' ), PHP_INT_MAX, 3 );
		add_action( 'ppress_myaccount_after_password_change', array( $this, 'track_account_password' ), PHP_INT_MAX );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'ppress_registration_validation', array( $this, 'validate_registration' ), PHP_INT_MAX, 3 );
			add_filter( 'ppress_edit_profile_validation', array( $this, 'validate_profile' ), PHP_INT_MAX );
			add_filter( 'ppress_checkout_registration_validation', array( $this, 'validate_checkout' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Reject registration before ProfilePress uploads files.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param int      $form_id Registration form ID.
	 * @param array    $data Final registration fields.
	 * @return WP_Error Existing and connected-site errors.
	 */
	public function validate_registration( $errors, $form_id, $data ) {
		return $this->identity->validate_registration( $errors, $data['user_login'] ?? '', $data['user_email'] ?? '' );
	}

	/**
	 * Reject an email before uploads or custom profile fields are written.
	 *
	 * @param string|WP_Error $errors Existing profile errors.
	 * @return string|WP_Error Existing errors or a connected-site error.
	 */
	public function validate_profile( $errors ) {

		if ( ( is_wp_error( $errors ) && $errors->has_errors() ) || ( is_string( $errors ) && '' !== $errors ) ) {
			return $errors;
		}

		$email = isset( $_POST['eup_email'] ) && is_string( $_POST['eup_email'] ) ? sanitize_email( wp_unslash( $_POST['eup_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ProfilePress verifies the request before applying this filter.

		return $this->validate_email( $errors, get_current_user_id(), $email );
	}

	/**
	 * Keep checkout's existing registration handling and check logged-in email changes.
	 *
	 * @param WP_Error $errors Existing checkout errors.
	 * @param array    $data Checkout account fields.
	 * @return WP_Error Existing and connected-site errors.
	 */
	public function validate_checkout( $errors, $data ) {

		if ( ! is_user_logged_in() || $errors->has_errors() ) {
			return $errors;
		}

		return $this->validate_email( $errors, get_current_user_id(), $data['user_email'] ?? '' );
	}

	/**
	 * Collect fields saved after WordPress created the account.
	 *
	 * @param int   $form_id Registration form ID.
	 * @param array $data Saved registration fields.
	 * @param int   $user_id Created account ID.
	 * @return void
	 */
	public function track_registration( $form_id, $data, $user_id ) {

		if ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Send completed profile fields and independently send a changed password.
	 *
	 * @param array   $data Saved profile fields.
	 * @param int     $form_id Profile form ID.
	 * @param WP_User $old_user Account before the save.
	 * @return void
	 */
	public function track_profile( $data, $form_id, $old_user ) {
		$this->track_registration( $form_id, $data, $old_user->ID );
		$this->schedule_password( $old_user->ID, $data['user_pass'] ?? '' );
	}

	/**
	 * Send the account-page password only when the submitted password was saved.
	 *
	 * @return void
	 */
	public function track_account_password() {
		$password = isset( $_POST['password_new'] ) && is_string( $_POST['password_new'] ) ? $_POST['password_new'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Match the exact password ProfilePress saved; passwords must not be sanitized.

		$this->schedule_password( get_current_user_id(), $password );
	}

	/**
	 * Observe only the password proposed by a validated logged-in checkout.
	 *
	 * @param array $data Validated checkout account fields.
	 * @return void
	 */
	public function prepare_checkout_password( $data ) {
		$this->checkout_password = array();

		remove_action( 'wp_update_user', array( $this, 'track_checkout_password' ), PHP_INT_MAX );

		if ( is_user_logged_in() && ! empty( $data['user_pass'] ) && is_string( $data['user_pass'] ) ) {
			$this->checkout_password = array(
				'ID'       => get_current_user_id(),
				'password' => $data['user_pass'],
			);

			add_action( 'wp_update_user', array( $this, 'track_checkout_password' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Send a checkout password only after that precise password was saved.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data WordPress account fields.
	 * @param array $raw Fields originally passed to wp_update_user().
	 * @return void
	 */
	public function track_checkout_password( $user_id, $data, $raw ) {

		if ( ( $this->checkout_password['ID'] ?? 0 ) !== $user_id || ( $raw['user_pass'] ?? null ) !== ( $this->checkout_password['password'] ?? null ) ) {
			return;
		}

		$password                = $this->checkout_password['password'];
		$this->checkout_password = array();

		remove_action( 'wp_update_user', array( $this, 'track_checkout_password' ), PHP_INT_MAX );
		$this->schedule_password( $user_id, $password );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Add the connected-site failure without discarding existing form errors.
	 *
	 * @param string|WP_Error $errors Existing errors.
	 * @param int             $user_id Target account ID.
	 * @param string          $email Proposed email address.
	 * @return string|WP_Error Existing errors or the account error.
	 */
	private function validate_email( $errors, $user_id, $email ) {

		if ( ! $user_id || ! is_email( $email ) ) {
			return $errors;
		}

		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			$errors = is_wp_error( $errors ) ? $errors : new WP_Error();

			$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ), $result->get_error_data() );
		}

		return $errors;
	}

	/**
	 * Schedule only the new password that is present in the saved account.
	 *
	 * @param int    $user_id Saved account ID.
	 * @param string $password Submitted password.
	 * @return void
	 */
	private function schedule_password( $user_id, $password ) {
		$user = get_userdata( $user_id );

		if ( $this->password instanceof Wprus_Api_Password && $user && is_string( $password ) && '' !== $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}
}
