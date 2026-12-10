<?php
/**
 * Check Profile Builder accounts and synchronize completed email confirmations.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-wprus-integration-completed-user.php';

/** Connect Profile Builder's form checks and confirmed accounts to WPRUS. */
class Wprus_Integration_Profile_Builder extends Wprus_Integration_Completed_User {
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
	 * Register account checks and activation updates for Profile Builder.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		add_action( 'wppb_activate_user', array( $this, 'track_completed_user' ), PHP_INT_MAX, 1 );

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'wprus_user_creation_rejected', array( $this, 'handle_social_creation_result' ), 10, 4 );

			add_filter( 'wprus_validate_user_creation', array( $this, 'validate_social_creation' ), 10 );
			add_filter( 'wppb_output_field_errors_filter', array( $this, 'validate_registration' ), PHP_INT_MAX, 4 );
			add_filter( 'wppb_check_form_field_default-e-mail', array( $this, 'validate_account_email' ), PHP_INT_MAX, 6 );
		}
	}

	/**
	 * Check the account fields after Profile Builder's form validation.
	 *
	 * @param array  $errors Existing errors indexed by form field ID.
	 * @param array  $fields Form field definitions.
	 * @param array  $request Submitted fields, still slashed by WordPress.
	 * @param string $form_type Form being submitted.
	 * @return array Form errors, including any connected-site failure.
	 */
	public function validate_registration( $errors, $fields = array(), $request = array(), $form_type = '' ) {

		if ( ! empty( $errors ) || 'register' !== $form_type ) {
			return $errors;
		}

		$data     = apply_filters(
			'wppb_build_userdata',
			array(),
			$request,
			array(
				'form_fields' => $fields,
				'form_type'   => $form_type,
			)
		);
		$options  = get_option( 'wppb_general_settings' );
		$email    = $data['user_email'] ?? '';
		$username = $data['user_login'] ?? '';

		if ( isset( $options['loginWith'] ) && 'email' === $options['loginWith'] ) {
			$username = apply_filters( 'wppb_generated_random_username', Wordpress_Creation_Kit_PB::wck_generate_slug( trim( $email ) ), $email );
		}

		$result = $this->identity->validate_registration( new WP_Error(), wp_unslash( $username ), wp_unslash( $email ) );

		if ( $result->has_errors() ) {

			foreach ( $fields as $field ) {

				if ( 'Default - E-mail' === $field['field'] ) {
					$errors[ $field['id'] ] = '<span class="wppb-form-error">' . esc_html( $result->get_error_message() ) . '</span>';

					break;
				}
			}
		}

		return $errors;
	}

	/**
	 * Check email changes before Profile Builder saves any profile fields.
	 *
	 * @param string $message Existing email field error.
	 * @param array  $field Email field definition.
	 * @param array  $request Submitted fields, still slashed by WordPress.
	 * @param string $form_type Form being submitted.
	 * @param string $role Form's assigned role.
	 * @param int    $user_id Account being edited.
	 * @return string Email field error, or the unchanged message.
	 */
	public function validate_account_email( $message, $field, $request, $form_type, $role = '', $user_id = 0 ) {

		if ( ! empty( $message ) || 'edit_profile' !== $form_type || ! $user_id || empty( $request['email'] ) ) {
			return $message;
		}

		$data  = wppb_userdata_add_email(
			array(),
			$request,
			array(
				'form_fields' => array( $field ),
				'form_type'   => $form_type,
			)
		);
		$email = wp_unslash( $data['user_email'] ?? '' );

		if ( ! is_email( $email ) ) {
			return $message;
		}

		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			return esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) );
		}

		return $message;
	}

	/**
	 * Select Social Connect's feedback after the default creation check fails.
	 *
	 * @param true|WP_Error|false $result Current creation decision.
	 * @return true|WP_Error|false False for a rejected social signup, otherwise unchanged.
	 */
	public function validate_social_creation( $result ) {

		if (
			is_wp_error( $result ) &&
			(
				doing_action( 'wp_ajax_wppb_sc_handle_login_click' ) ||
				doing_action( 'wp_ajax_nopriv_wppb_sc_handle_login_click' )
			)
		) {
			return false;
		}

		return $result;
	}

	/**
	 * Show Profile Builder Pro's normal error when Social Connect cannot create an account.
	 *
	 * @param string        $username Final username.
	 * @param string        $email Final email address.
	 * @param array         $data User fields WordPress was about to save.
	 * @param true|WP_Error $checked_result Connected-site availability result.
	 * @return void
	 */
	public function handle_social_creation_result( $username, $email, $data, $checked_result ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress passes the checked result as the fourth argument.

		if ( false === $this->validate_social_creation( $checked_result ) ) {
			wp_die( 'failed' );
		}
	}
}
