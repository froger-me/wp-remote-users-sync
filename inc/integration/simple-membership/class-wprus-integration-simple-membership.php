<?php
/**
 * Check Simple WP Membership registrations and email changes before saving records.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Check account details before WordPress and membership records are saved. */
class Wprus_Integration_Simple_Membership {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity
	 */
	private $identity;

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
	 * Check registration data after other filters have finished changing it.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 */
	public function wprus_integration_run( $integration ) {

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'swpm_front_end_edit_profile_form_submitted', array( $this, 'validate_profile_email' ), PHP_INT_MAX );

			add_filter( 'swpm_registration_data_before_save', array( $this, 'validate_registration' ), PHP_INT_MAX );
		}
	}

	/**
	 * Return an error before SWPM saves a conflicting member record.
	 *
	 * @param array $member_info Member fields about to be saved by SWPM.
	 * @return array Unchanged member fields.
	 */
	public function validate_registration( $member_info ) {
		$errors = $this->identity->validate_registration( new WP_Error(), $member_info['user_name'], $member_info['email'] );

		if ( $errors->has_errors() ) {
			wp_die( esc_html( $errors->get_error_message() ), '', array( 'response' => 409 ) );
		}

		return $member_info;
	}

	/**
	 * Stop a rejected email change before either the user or member record is saved.
	 *
	 * @return void
	 */
	public function validate_profile_email() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- SWPM checks the member login and profile form nonce before this action.
		$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$user  = get_user_by( 'login', SwpmAuth::get_instance()->get( 'user_name' ) );

		if ( ! $user || ! is_email( $email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user->ID, $email );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) ), '', array( 'response' => 409 ) );
		}
	}
}
