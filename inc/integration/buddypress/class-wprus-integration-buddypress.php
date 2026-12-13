<?php
/**
 * Check BuddyPress signups, activation passwords and account settings.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';

/** Connect BuddyPress account checks and completed activations to WPRUS. */
class Wprus_Integration_BuddyPress extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;
	use Wprus_Integration_Registration;

	/**
	 * Accounts checked before the current administrator approval starts.
	 *
	 * @var array
	 */
	private $approved_signups = array();
	/**
	 * Shared account deletion sender.
	 *
	 * @var Wprus_Api_Delete|null
	 */
	private $delete;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register signup checks, settings checks and completed activation handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		$this->delete = $integration->api['delete'] ?? null;

		add_action( 'bp_core_activated_user', array( $this, 'track_activation' ), PHP_INT_MAX, 2 );
		add_action( 'bp_core_general_settings_after_save', array( $this, 'send_settings_password' ), PHP_INT_MAX );

		if ( is_multisite() && $this->delete instanceof Wprus_Api_Delete ) {
			add_action( 'bp_core_pre_delete_account', array( $this, 'send_network_account_deletion' ), PHP_INT_MAX );
		}

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'bp_actions', array( $this, 'validate_settings_email' ), 9 );
			add_action( 'bp_core_signup_before_activate', array( $this, 'validate_pending_activations' ), 10 );

			add_filter( 'bp_core_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_pending_account_creation' ), PHP_INT_MAX - 1, 4 );
		}
	}

	/**
	 * Collect the completed account after email confirmation has saved its password.
	 *
	 * @param int    $user_id Activated account ID.
	 * @param string $key BuddyPress activation key.
	 * @return void
	 */
	public function track_activation( $user_id, $key ) {

		// Other plugins also fire this action without a BuddyPress activation key.
		if ( ! is_string( $key ) || '' === $key ) {
			return;
		}

		$this->track_completed_user( $user_id );
	}

	/**
	 * Show connected-site errors in BuddyPress forms and signup API responses.
	 *
	 * @param array $result BuddyPress's validated username, email and WP_Error object.
	 * @return array Signup data with any connected-site error on the matching field.
	 */
	public function validate_signup( $result ) {

		if ( $result['errors']->has_errors() ) {
			return $result;
		}

		$errors = $this->check_registration( new WP_Error(), $result['user_name'], $result['user_email'] );

		if ( ! $result['errors']->has_errors() && $errors->has_errors() ) {
			$field = 'wprus_username_exists' === $errors->get_error_code() ? 'user_name' : 'user_email';

			$result['errors']->add( $field, $errors->get_error_message() );
		}

		return $result;
	}

	/**
	 * Check administrator approvals before BuddyPress activates any pending accounts.
	 *
	 * @param array $signup_ids Pending signup IDs selected for activation.
	 * @return void
	 * @throws Wprus_Identity_Creation_Exception When a selected signup is rejected.
	 */
	public function validate_pending_activations( $signup_ids ) {
		$signups = BP_Signup::get( array( 'include' => $signup_ids ) );

		foreach ( $signups['signups'] as $signup ) {
			$errors = $this->check_registration( new WP_Error(), $signup->user_login, $signup->user_email );

			if ( $errors->has_errors() ) {
				throw new Wprus_Identity_Creation_Exception( $errors->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$this->approved_signups[ $signup->user_login ] = $signup->user_email;
		}
	}

	/**
	 * Check direct and API activation when an administrator creates the pending account.
	 *
	 * Ordinary activation is protected by WPRUS's creation check. Administrators bypass
	 * that general check, but approving a BuddyPress signup still needs validation.
	 *
	 * @param array    $data WordPress user fields ready to save.
	 * @param bool     $update Whether an existing account is being updated.
	 * @param int|null $user_id Existing user ID when updating.
	 * @param array    $userdata Original fields supplied by BuddyPress.
	 * @return array Unchanged account fields.
	 * @throws Wprus_Identity_Creation_Exception When the pending account is rejected.
	 */
	public function validate_pending_account_creation( $data, $update, $user_id, $userdata ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress passes the existing user ID before the original account fields.

		if ( $update || ! Wprus_Api_Identity::can_manage_users() || Wprus_Api_Abstract::is_doing_remote_action() ) {
			return $data;
		}

		if ( isset( $this->approved_signups[ $data['user_login'] ] ) && $this->approved_signups[ $data['user_login'] ] === $data['user_email'] ) {
			unset( $this->approved_signups[ $data['user_login'] ] );

			return $data;
		}

		$signups = BP_Signup::get(
			array(
				'user_login' => $userdata['user_login'],
				'active'     => 0,
			)
		);

		if ( empty( $signups['signups'] ) ) {
			return $data;
		}

		$errors = $this->check_registration( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( $errors->has_errors() ) {
			throw new Wprus_Identity_Creation_Exception( $errors->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $data;
	}

	/**
	 * Check new email requests and confirmations before BuddyPress saves or clears pending data.
	 *
	 * @return void
	 */
	public function validate_settings_email() {

		if ( ! bp_is_settings_component() ) {
			return;
		}

		$user_id = bp_displayed_user_id();
		$user    = get_userdata( $user_id );
		$email   = '';
		$hash    = filter_input( INPUT_GET, 'verify_email_change', FILTER_UNSAFE_RAW );
		$submit  = filter_input( INPUT_POST, 'submit', FILTER_UNSAFE_RAW );
		$nonce   = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce', FILTER_UNSAFE_RAW ) );

		if ( ! $user ) {
			return;
		}

		if ( is_string( $hash ) && bp_is_my_profile() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- BuddyPress uses the pending change's random hash to verify this request.
			$pending = bp_get_user_meta( $user_id, 'pending_email_change', true );
			$hash    = sanitize_text_field( $hash );

			if ( is_array( $pending ) && isset( $pending['hash'], $pending['newemail'] ) && hash_equals( $pending['hash'], urldecode( $hash ) ) ) {
				$email = trim( $pending['newemail'] );
			}
		} elseif ( bp_is_current_action( 'general' ) && bp_is_post_request() && null !== $submit && wp_verify_nonce( $nonce, 'bp_settings_general' ) ) {
			// BuddyPress validates the current password before accepting these account changes.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must remain unchanged for verification.
			$password = (string) filter_input( INPUT_POST, 'pwd', FILTER_UNSAFE_RAW );

			if ( is_super_admin() || wp_check_password( $password, $user->user_pass, $user_id ) ) {
				$email = sanitize_email( (string) filter_input( INPUT_POST, 'email', FILTER_UNSAFE_RAW ) );
			}
		}

		if ( ! is_email( $email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			bp_core_add_message( $this->identity->get_public_error_message( $result, 'email_change' ), 'error' );
			bp_core_redirect( bp_displayed_user_url( bp_members_get_path_chunks( array( bp_get_settings_slug(), 'general' ) ) ) );
		}
	}

	/**
	 * Send a saved settings password even when outgoing account updates are disabled.
	 *
	 * @param int $user_id Account whose settings were saved.
	 * @return void
	 */
	public function send_settings_password( $user_id ) {

		if ( ! $this->password instanceof Wprus_Api_Password ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- BuddyPress has checked the settings nonce and saved the password before this action.
		$password = (string) filter_input( INPUT_POST, 'pass1', FILTER_UNSAFE_RAW );

		$this->schedule_password( $user_id, $password );
	}

	/**
	 * Send BuddyPress network deletions before the account's data is removed.
	 *
	 * BuddyPress uses wpmu_delete_user() on networks, which does not fire the
	 * delete_user action used by WPRUS for ordinary WordPress deletions.
	 *
	 * @param int $user_id Account being deleted.
	 * @return void
	 */
	public function send_network_account_deletion( $user_id ) {

		if ( get_userdata( $user_id ) ) {
			$this->delete->notify_remote( $user_id, null );
		}
	}
}
