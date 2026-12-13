<?php
/**
 * Check Profile Builder accounts and synchronize completed email confirmations.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';

/** Connect Profile Builder's form checks and confirmed accounts to WPRUS. */
class Wprus_Integration_Profile_Builder extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;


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

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'init', array( $this, 'check_email_confirmation' ), 9 );
			add_action( 'wp_ajax_wppb_epaa_approve_values', array( $this, 'check_admin_approved_email' ), 0 );
			add_action( 'wppb_epaa_admin_reviewed_user', array( $this, 'discard_rejected_email' ), PHP_INT_MAX );
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_approval_script' ), PHP_INT_MAX );

			add_action( 'wprus_user_creation_rejected', array( $this, 'handle_social_creation_result' ), 10, 4 );

			add_filter( 'wprus_validate_user_creation', array( $this, 'validate_social_creation' ), 10 );
			add_filter( 'wppb_output_field_errors_filter', array( $this, 'validate_registration' ), PHP_INT_MAX, 4 );
			add_filter( 'wppb_check_form_field_default-e-mail', array( $this, 'validate_account_email' ), PHP_INT_MAX, 6 );
		}
	}

	/**
	 * Check a confirmed email change before Profile Builder removes its pending request.
	 *
	 * @return void
	 */
	public function check_email_confirmation() {
		$action = (string) filter_input( INPUT_GET, 'wppb_email_change_action', FILTER_UNSAFE_RAW );
		$nonce  = (string) filter_input( INPUT_GET, '_wpnonce', FILTER_UNSAFE_RAW );
		$hash   = (string) filter_input( INPUT_GET, 'wppb_new_user_email', FILTER_UNSAFE_RAW );

		if (
			! function_exists( 'wppb_toolbox_handle_email_change' ) ||
			'update_email_address' !== $action ||
			! wp_verify_nonce( sanitize_text_field( $nonce ), 'wppb_email_change_action_nonce' )
		) {
			return;
		}

		$user_id = get_current_user_id();
		$pending = get_user_meta( $user_id, '_wppb_pending_email_change_request', true );

		if ( ! is_array( $pending ) || ! isset( $pending['hash'], $pending['new_email'] ) || ! hash_equals( $pending['hash'], $hash ) ) {
			return;
		}

		$result = $this->check_pending_email( $user_id, sanitize_email( $pending['new_email'] ) );

		if ( is_wp_error( $result ) ) {
			wp_die(
				esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}
	}

	/**
	 * Check every selected email before administrator approval changes any pending fields.
	 *
	 * @return void
	 */
	public function check_admin_approved_email() {

		if (
			! check_ajax_referer( 'wppb_epaa_approve_values', 'nonce', false ) ||
			( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_users' ) )
		) {
			return;
		}

		$user_id = absint( (string) filter_input( INPUT_POST, 'userID', FILTER_UNSAFE_RAW ) );
		$ids     = explode( ',', sanitize_text_field( (string) filter_input( INPUT_POST, 'fieldIDS', FILTER_UNSAFE_RAW ) ) );

		foreach ( get_option( 'wppb_manage_fields', array() ) as $field ) {

			if ( 'Default - E-mail' !== $field['field'] || ! in_array( (string) $field['id'], $ids, true ) ) {
				continue;
			}

			$email  = get_user_meta( $user_id, '_wppb_epaa_email', true );
			$result = $this->check_pending_email( $user_id, $email );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					array(
						'code'    => 'wprus_email_change_rejected',
						'message' => $this->identity->get_public_error_message( $result, 'email_change' ),
					),
					409
				);
			}
		}
	}

	/**
	 * Discard a proposed email when an administrator explicitly declines it.
	 *
	 * @param int $user_id Account reviewed by Profile Builder.
	 * @return void
	 */
	public function discard_rejected_email( $user_id ) {

		if (
			! check_ajax_referer( 'wppb_epaa_approve_values', 'nonce', false ) ||
			( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_users' ) )
		) {
			return;
		}

		$approved = explode( ',', sanitize_text_field( (string) filter_input( INPUT_POST, 'fieldIDS', FILTER_UNSAFE_RAW ) ) );
		$rejected = filter_input( INPUT_POST, 'unapprovedIDS', FILTER_UNSAFE_RAW, FILTER_FORCE_ARRAY );
		$rejected = is_array( $rejected ) ? array_map( 'sanitize_text_field', $rejected ) : array();

		foreach ( get_option( 'wppb_manage_fields', array() ) as $field ) {
			$field_id = (string) $field['id'];

			if ( 'Default - E-mail' === $field['field'] && in_array( $field_id, $rejected, true ) && ! in_array( $field_id, $approved, true ) ) {
				delete_user_meta( $user_id, '_wppb_epaa_email' );
			}
		}
	}

	/**
	 * Load the script that reads approval choices and displays rejected email changes.
	 *
	 * @return void
	 */
	public function enqueue_approval_script() {

		if ( ! wp_script_is( 'wppb-epaa-frontend-js', 'enqueued' ) ) {
			return;
		}

		$debug   = apply_filters( 'wprus_debug', WP_DEBUG );
		$js_ext  = $debug ? '.js' : '.min.js';
		$script  = 'inc/integration/profile-builder/js/approval' . $js_ext;
		$version = filemtime( WPRUS_PLUGIN_PATH . $script );

		wp_enqueue_script( 'wprus-profile-builder-approval', WPRUS_PLUGIN_URL . $script, array( 'wppb-epaa-frontend-js' ), $version, true );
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

		if ( isset( $options['loginWith'] ) && 'email' === $options['loginWith'] ) {
			$result = $this->use_email_registration_message( $result );
		}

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

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Check a pending address against local accounts and connected sites at approval time.
	 *
	 * @param int    $user_id Account being updated.
	 * @param string $email Pending address.
	 * @return true|WP_Error Whether this change can proceed.
	 */
	protected function check_pending_email( $user_id, $email ) {

		if ( ! get_userdata( $user_id ) || ! is_string( $email ) || ! is_email( $email ) ) {
			return new WP_Error( 'wprus_identity_unavailable' );
		}

		$owner_id = email_exists( $email );

		if ( $owner_id && (int) $owner_id !== (int) $user_id ) {
			return new WP_Error( 'wprus_email_exists' );
		}

		return $this->identity->check_email_change( $user_id, $email );
	}
}
