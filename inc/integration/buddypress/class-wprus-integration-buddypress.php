<?php
/**
 * Check BuddyPress signups, activation passwords and account settings.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-wprus-integration-completed-user.php';

/** Connect BuddyPress account checks and completed activations to WPRUS. */
class Wprus_Integration_BuddyPress extends Wprus_Integration_Completed_User {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $identity;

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

		add_action( 'bp_core_activated_user', array( $this, 'track_activation' ), PHP_INT_MAX, 2 );
		add_action( 'bp_core_general_settings_after_save', array( $this, 'send_settings_password' ), PHP_INT_MAX );

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'bp_actions', array( $this, 'validate_settings_email' ), 9 );

			add_filter( 'bp_core_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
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

		$errors = $this->identity->validate_registration( new WP_Error(), $result['user_name'], $result['user_email'] );

		if ( ! $result['errors']->has_errors() && $errors->has_errors() ) {
			$field = 'wprus_username_exists' === $errors->get_error_code() ? 'user_name' : 'user_email';

			$result['errors']->add( $field, $errors->get_error_message() );
		}

		return $result;
	}

	/**
	 * Check new email requests and confirmations before BuddyPress saves or clears pending data.
	 *
	 * @return void
	 */
	public function validate_settings_email() {

		if ( ! bp_is_settings_component() || ! bp_is_current_action( 'general' ) ) {
			return;
		}

		$user_id = bp_displayed_user_id();
		$user    = get_userdata( $user_id );
		$email   = '';

		if ( ! $user ) {
			return;
		}

		if ( isset( $_GET['verify_email_change'] ) && bp_is_my_profile() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- BuddyPress uses the pending change's random hash to verify this request.
			$pending = bp_get_user_meta( $user_id, 'pending_email_change', true );
			$hash    = sanitize_text_field( wp_unslash( $_GET['verify_email_change'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The saved random hash is checked below.

			if ( is_array( $pending ) && isset( $pending['hash'], $pending['newemail'] ) && hash_equals( $pending['hash'], urldecode( $hash ) ) ) {
				$email = trim( $pending['newemail'] );
			}
		} elseif ( bp_is_post_request() && isset( $_POST['submit'], $_POST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bp_settings_general' ) ) {
			// BuddyPress validates the current password before accepting these account changes.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must remain unchanged for verification.
			$password = isset( $_POST['pwd'] ) ? wp_unslash( $_POST['pwd'] ) : '';

			if ( is_super_admin() || wp_check_password( $password, $user->user_pass, $user_id ) ) {
				$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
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
		$password = isset( $_POST['pass1'] ) ? wp_unslash( $_POST['pass1'] ) : '';
		$user     = get_userdata( $user_id );

		if ( $user && '' !== $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}
}
