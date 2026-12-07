<?php
/**
 * Check Simple WP Membership registrations before saving member records.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validate and approve the WordPress account associated with a new member. */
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

			add_filter( 'swpm_registration_data_before_save', array( $this, 'validate_registration' ), PHP_INT_MAX );
		}
	}

	/**
	 * Stop conflicts before SWPM saves a member, and approve one account creation.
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
}
