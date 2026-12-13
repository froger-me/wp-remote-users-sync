<?php
/**
 * Share BuddyPress and BuddyBoss signup validation and pending account checks.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Check signup identities through the hooks supported by both community plugins. */
trait Wprus_Integration_BuddyPress_Signups {
	/**
	 * Accounts checked before the current administrator approval starts.
	 *
	 * @var array
	 */
	private $approved_signups = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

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
}
