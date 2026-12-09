<?php
/**
 * Validate WooCommerce customer registrations and email changes against connected sites.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Show account validation errors in WooCommerce's normal flow. */
class Wprus_Integration_WooCommerce {
	/**
	 * Identity checker shared with WordPress registration.
	 *
	 * @var Wprus_Api_Identity
	 */
	private $identity;

	/**
	 * Register validation after WooCommerce has chosen the final username.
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
	 * Run the integration - set the properties needed for other filters
	 *
	 * @param Wprus_Integration $integration Main integration object.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {

		if (
			isset( $integration->api['identity'] ) &&
			$integration->api['identity'] instanceof Wprus_Api_Identity
		) {
			$this->identity = $integration->api['identity'];

			add_action( 'woocommerce_save_account_details_errors', array( $this, 'validate_account_email' ), 10, 2 );
			add_action( 'woocommerce_before_customer_object_save', array( $this, 'validate_customer_email' ), 10 );

			add_filter( 'woocommerce_registration_errors', array( $this, 'woocommerce_registration_errors' ), 10, 3 );
		}
	}

	/**
	 * Validate My Account and checkout registration, including generated usernames.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Username chosen by WooCommerce.
	 * @param string   $email Email address being registered.
	 * @return WP_Error Registration errors.
	 */
	public function woocommerce_registration_errors( $errors, $username, $email ) {
		return $this->identity->validate_registration( $errors, $username, $email );
	}

	/**
	 * Show an error before WooCommerce tries to save a rejected email change.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param stdClass $user Proposed account fields.
	 */
	public function validate_account_email( $errors, $user ) {

		if ( $errors->has_errors() || ! isset( $user->ID, $user->user_email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user->ID, $user->user_email );

		if ( is_wp_error( $result ) ) {
			$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ) );
		}
	}

	/**
	 * Stop customer saves that would otherwise ignore WordPress's rejected update.
	 *
	 * @param WC_Customer $customer Customer being saved.
	 * @return void
	 * @throws WC_Data_Exception When the proposed email cannot be used.
	 */
	public function validate_customer_email( $customer ) {

		if ( ! $customer->get_id() || ! array_key_exists( 'email', $customer->get_changes() ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $customer->get_id(), $customer->get_email() );

		if ( is_wp_error( $result ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce formats this message for its account forms and responses.
			throw new WC_Data_Exception(
				$result->get_error_code(),
				$this->identity->get_public_error_message( $result, 'email_change' ),
				409
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
