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
	 * Register account checks before SWPM and WordPress save records.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 */
	public function wprus_integration_run( $integration ) {

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'swpm_front_end_edit_profile_form_submitted', array( $this, 'validate_profile_email' ), PHP_INT_MAX );

			add_filter( 'swpm_registration_data_before_save', array( $this, 'validate_registration_before_member_save' ), PHP_INT_MAX );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_registration_before_wordpress_save' ), PHP_INT_MAX - 1, 2 );
		}
	}

	/**
	 * Check registration when SWPM saves its member record first.
	 *
	 * @param array $member_info Member fields about to be saved by SWPM.
	 * @return array Unchanged member fields.
	 */
	public function validate_registration_before_member_save( $member_info ) {
		$this->validate_registration( $member_info['user_name'], $member_info['email'] );

		return $member_info;
	}

	/**
	 * Check registration when SWPM creates the WordPress account first.
	 *
	 * Some SWPM registration forms create the WordPress account before preparing
	 * the member data. The member-save check runs too late for those forms.
	 * Use WordPress's prepared values so add-on field names do not affect checks.
	 *
	 * @param array $data User fields WordPress is about to save.
	 * @param bool  $update Whether this is an existing account.
	 * @return array Unchanged user fields.
	 */
	public function validate_registration_before_wordpress_save( $data, $update ) {

		if ( $update || ! SwpmUtils::is_rego_form_submitted() ) {
			return $data;
		}

		$this->validate_registration( $data['user_login'], $data['user_email'] );

		return $data;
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

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Apply the same account checks regardless of which record SWPM saves first.
	 *
	 * @param string $username Username being registered.
	 * @param string $email Email address being registered.
	 * @return void
	 */
	private function validate_registration( $username, $email ) {
		$errors = $this->identity->validate_registration( new WP_Error(), $username, $email );

		if ( $errors->has_errors() ) {
			wp_die( esc_html( $errors->get_error_message() ), '', array( 'response' => 409 ) );
		}
	}
}
