<?php
/**
 * Show WP-Members account failures in its forms and send completed accounts.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-wprus-integration-completed-user.php';

/** Connect WP-Members registration, profile, activation and password changes to WPRUS. */
class Wprus_Integration_Wp_Members extends Wprus_Integration_Completed_User {
	/**
	 * Shared identity checker.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $identity;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register native form checks and saved-account callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->identity = $integration->api['identity'] ?? null;

		$this->init_user_completion( $integration );
		add_action( 'wpmem_post_register_data', array( $this, 'track_registration' ), PHP_INT_MAX );
		add_action( 'wpmem_post_update_data', array( $this, 'track_profile' ), PHP_INT_MAX, 2 );
		add_action( 'wpmem_user_activated', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'wpmem_pwd_change', array( $this, 'track_password' ), PHP_INT_MAX, 2 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'wpmem_pre_register_data', array( $this, 'validate_registration' ), PHP_INT_MAX );
			add_action( 'wpmem_pre_update_data', array( $this, 'validate_profile' ), PHP_INT_MAX );
		}
	}

	/**
	 * Check final credentials before the front-end form creates an account.
	 *
	 * @param array $data Final registration fields.
	 * @return void
	 */
	public function validate_registration( $data ) {
		global $wpmem_themsg;

		if ( ! empty( $wpmem_themsg ) ) {
			return;
		}

		$errors = $this->identity->validate_registration( new WP_Error(), $data['username'] ?? '', $data['user_email'] ?? '' );

		if ( $errors->has_errors() ) {
			$wpmem_themsg = $errors->get_error_message();
		}
	}

	/**
	 * Reject email changes before WP-Members writes any profile fields.
	 *
	 * @param array $data Final profile fields, including the target ID.
	 * @return void
	 */
	public function validate_profile( $data ) {
		global $wpmem_themsg;

		if ( ! empty( $wpmem_themsg ) || empty( $data['ID'] ) || empty( $data['user_email'] ) || ! is_email( $data['user_email'] ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $data['ID'], $data['user_email'] );

		if ( is_wp_error( $result ) ) {
			$wpmem_themsg = $this->identity->get_public_error_message( $result, 'email_change' );
		}
	}

	/**
	 * Collect ordinary fields saved by registration callbacks.
	 *
	 * @param array $data Saved fields including the account ID.
	 * @return void
	 */
	public function track_registration( $data ) {
		$this->track_profile( $data, $data['ID'] ?? 0 );
	}

	/**
	 * Collect the completed ordinary profile without resending unrelated passwords.
	 *
	 * @param array $data Saved profile fields.
	 * @param int   $user_id Saved account ID.
	 * @return void
	 */
	public function track_profile( $data, $user_id ) {

		if ( $user_id && $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Send a changed password after WP-Members's priority-9 password setter.
	 *
	 * @param int    $user_id Updated account ID.
	 * @param string $password New password.
	 * @return void
	 */
	public function track_password( $user_id, $password ) {
		$user = get_userdata( $user_id );

		if ( $this->password instanceof Wprus_Api_Password && $user && is_string( $password ) && '' !== $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}
}
