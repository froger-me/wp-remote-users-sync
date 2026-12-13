<?php
/**
 * Show WP-Members account failures in its forms and send completed accounts.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';

/** Connect WP-Members registration, profile, activation and password changes to WPRUS. */
class Wprus_Integration_Wp_Members extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;
	use Wprus_Integration_Registration;

	/**
	 * Accounts whose passwords were saved during this request.
	 *
	 * @var array
	 */
	private $changed_passwords = array();
	/**
	 * Account being saved through the profile form.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;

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

		$this->init_user_completion( $integration );
		add_action( 'wpmem_post_register_data', array( $this, 'track_registration' ), PHP_INT_MAX );
		add_action( 'wpmem_post_update_data', array( $this, 'track_profile' ), PHP_INT_MAX, 2 );
		add_action( 'wpmem_user_activated', array( $this, 'track_activation' ), PHP_INT_MAX );
		add_action( 'wpmem_pwd_change', array( $this, 'schedule_password' ), PHP_INT_MAX, 2 );
		add_action( 'wp_set_password', array( $this, 'remember_password_change' ), PHP_INT_MAX, 2 );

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

		$errors = $this->check_registration_result( new WP_Error(), $data['username'] ?? '', $data['user_email'] ?? '' );

		if ( is_wp_error( $errors ) && $errors->has_errors() ) {
			$wpmem_themsg = $this->identity->get_public_error_message( $errors );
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

		$this->profile_user_id = 0;

		if ( ! empty( $wpmem_themsg ) || empty( $data['ID'] ) || empty( $data['user_email'] ) || ! is_email( $data['user_email'] ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $data['ID'], $data['user_email'] );

		if ( is_wp_error( $result ) ) {
			$wpmem_themsg = $this->identity->get_public_error_message( $result, 'email_change' );
		} else {
			$this->profile_user_id = (int) $data['ID'];

			add_filter( 'wp_pre_insert_user_data', array( $this, 'check_final_profile_email' ), PHP_INT_MAX - 1, 3 );
		}
	}

	/**
	 * Stop a rejected WordPress-filtered email from becoming a false success.
	 *
	 * @param array $data Final WordPress fields.
	 * @param bool  $update Whether this is an existing account.
	 * @param int   $user_id Account being saved.
	 * @return array Accepted fields.
	 */
	public function check_final_profile_email( $data, $update, $user_id ) {

		if ( $update && $this->profile_user_id === (int) $user_id ) {
			$this->profile_user_id = 0;

			remove_filter( 'wp_pre_insert_user_data', array( $this, 'check_final_profile_email' ), PHP_INT_MAX - 1 );

			$this->require_safe_email_change( $user_id, $data['user_email'] );
		}

		return $data;
	}

	/**
	 * Remember successful password writes before WP-Members announces activation.
	 *
	 * @param string $password Password supplied to WordPress.
	 * @param int    $user_id Account whose password was saved.
	 * @return void
	 */
	public function remember_password_change( $password, $user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies the password before the account ID.
		$this->changed_passwords[ $user_id ] = true;
	}

	/**
	 * Send an activation password only when activation actually changed it.
	 *
	 * @param int $user_id Activated account ID.
	 * @return void
	 */
	public function track_activation( $user_id ) {

		if ( isset( $this->changed_passwords[ $user_id ] ) ) {
			$this->track_completed_user( $user_id );
		} elseif ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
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
}
