<?php
/**
 * Share registration checks for forms that must also check administrators.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Preserve form errors and check the final username and email for registration. */
trait Wprus_Integration_Registration {

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Check registrations without the general administrator bypass.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param string   $username Username that will be saved.
	 * @param string   $email Email address that will be saved.
	 * @return WP_Error Existing and connected-site errors.
	 */
	protected function check_registration( $errors, $username, $email ) {
		$result = $this->check_registration_result( $errors, $username, $email );

		// Ordinary validation fills the supplied errors; copy a separate remote error into it.
		if ( is_wp_error( $result ) && $result !== $errors ) {
			$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result ) );
		}

		return $errors;
	}

	/**
	 * Choose the same registration check while preserving its original result.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param string   $username Username that will be saved.
	 * @param string   $email Email address that will be saved.
	 * @return true|WP_Error Remote availability or the supplied validation errors.
	 */
	protected function check_registration_result( $errors, $username, $email ) {
		return $errors->has_errors() || ! Wprus_Api_Identity::can_manage_users()
			? $this->identity->validate_registration( $errors, $username, $email )
			: $this->identity->check_remote_identity( $username, $email );
	}
}
