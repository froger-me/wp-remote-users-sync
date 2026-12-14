<?php
/**
 * Check User Registration accounts before saving and send accepted changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';

/** Connect native registration, profile, email confirmation and password forms. */
class Wprus_Integration_User_Registration extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;
	use Wprus_Integration_Completed_User;

	/**
	 * Native account fields waiting for WordPress insertion.
	 *
	 * @var array
	 */
	private $creating = array();
	/**
	 * Validated form fields used by the native error response, including fallback submissions.
	 *
	 * @var array
	 */
	private $registration_form = array();
	/**
	 * Whether the registration form omitted its username field.
	 *
	 * @var bool
	 */
	private $generated_username = false;
	/**
	 * Account being edited by an authorized native handler.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register native validation and successful-save callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		add_action( 'user_registration_after_user_meta_update', array( $this, 'track_registration' ), PHP_INT_MAX, 3 );
		add_action( 'user_registration_save_profile_details', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'profile_update', array( $this, 'track_password_change' ), PHP_INT_MAX, 2 );

		add_filter( 'query_vars', array( $this, 'allow_profile_form_action' ), PHP_INT_MAX );

		if ( ! $this->identity instanceof Wprus_Api_Identity ) {
			return;
		}

		add_action( 'user_registration_validate_profile_update', array( $this, 'validate_profile' ), PHP_INT_MAX, 4 );
		add_action( 'user_registration_before_email_change_update', array( $this, 'validate_confirmed_email' ), PHP_INT_MAX );
		add_action( 'user_registration_save_account_details_errors', array( $this, 'prepare_password_change' ), PHP_INT_MAX, 2 );
		add_action( 'template_redirect', array( $this, 'prepare_basic_profile' ), 9 );

		add_filter( 'user_registration_before_insert_user', array( $this, 'validate_registration' ), PHP_INT_MAX, 2 );
		add_filter( 'user_registration_reorganize_form_data', array( $this, 'remember_registration_fields' ), PHP_INT_MAX );
		add_filter( 'user_registration_response_array', array( $this, 'validate_registration_form' ), PHP_INT_MAX );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_final_fields' ), PHP_INT_MAX - 1, 4 );
	}

	/**
	 * Let the native profile handler read its different URL and POST actions.
	 *
	 * WPRUS registers action as a query value; WordPress otherwise rejects this
	 * form's action=edit URL and action=save_profile_details POST before validation.
	 *
	 * @param array $vars Public WordPress query values.
	 * @return array Query values without the conflicting action on this form only.
	 */
	public function allow_profile_form_action( $vars ) {
		global $wp;

		if ( 'edit' === filter_input( INPUT_GET, 'action' ) && 'save_profile_details' === filter_input( INPUT_POST, 'action' ) && ! str_contains( $wp->matched_query ?? '', '__wprus_api' ) ) {
			$vars = array_values( array_diff( $vars, array( 'action' ) ) );
		}

		return $vars;
	}

	/**
	 * Remember sanitized fields after the native field checks have finished.
	 *
	 * @param array $form Validated native form fields.
	 * @return array Unchanged form fields.
	 */
	public function remember_registration_fields( $form ) {
		$this->registration_form = $form;

		return $form;
	}

	/**
	 * Return availability errors through both AJAX and traditional form submissions.
	 *
	 * @param array $errors Existing native form errors.
	 * @return array Existing errors and any account conflict.
	 */
	public function validate_registration_form( $errors ) {

		if ( $errors || empty( $this->registration_form['user_email']->value ) ) {
			return $errors;
		}

		$email                    = $this->registration_form['user_email']->value;
		$username                 = $this->registration_form['user_login']->value ?? '';
		$this->generated_username = '' === $username;
		$username                 = $this->generated_username ? check_username( explode( '@', $email )[0] ) : $username;
		$result                   = $this->registration_result(
			array(
				'user_login' => $username,
				'user_email' => $email,
			)
		);

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			$errors[] = $this->identity->get_public_error_message( $result );
		}

		return $errors;
	}

	/**
	 * Check final account fields after the plugin generates any missing username.
	 *
	 * @param array $data Fields passed to WordPress.
	 * @param array $form Validated native form fields.
	 * @return array Accepted account fields.
	 */
	public function validate_registration( $data, $form ) {
		$this->generated_username = empty( $form['user_login']->value );

		$this->require_registration( $data );

		$this->creating = array( $data['user_login'], $data['user_email'] );

		return $data;
	}

	/**
	 * Recheck fields changed by WordPress filters before the general WPRUS guard.
	 *
	 * @param array $data Final WordPress fields.
	 * @param bool  $update Whether this updates an account.
	 * @param int   $user_id Account being updated.
	 * @param array $raw Fields supplied to WordPress.
	 * @return array Accepted account fields.
	 */
	public function validate_final_fields( $data, $update, $user_id, $raw ) {

		if ( $update && $this->profile_user_id === (int) $user_id ) {
			$this->require_safe_email_change( $user_id, $data['user_email'] );
		} elseif ( ! $update && $this->creating && array( $raw['user_login'] ?? '', $raw['user_email'] ?? '' ) === $this->creating ) {
			$this->creating = array();

			$this->require_registration( $data );
		}

		return $data;
	}

	/**
	 * Reject email conflicts before the native handler writes profile metadata.
	 *
	 * @param array $profile Native field definitions.
	 * @param array $form Submitted, sanitized form fields.
	 * @param int   $form_id Registration form ID.
	 * @param int   $user_id Account being edited.
	 * @return void
	 */
	public function validate_profile( $profile, $form, $form_id, $user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Native hook supplies definitions and form ID before the user ID.

		if ( ur_notice_count( 'error' ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$this->profile_user_id = (int) $user_id;

		foreach ( $form as $key => $field ) {
			$name = $field->field_name ?? $key;

			if ( 'user_email' === str_replace( 'user_registration_', '', $name ) ) {
				$result = $this->identity->check_email_change( $user_id, sanitize_email( $field->value ?? '' ) );

				if ( is_wp_error( $result ) ) {
					ur_add_notice( $this->identity->get_public_error_message( $result, 'email_change' ), 'error' );
				}
			}
		}
	}

	/**
	 * Check the basic form used for accounts without a registration form ID.
	 *
	 * @return void
	 */
	public function prepare_basic_profile() {
		$action  = filter_input( INPUT_POST, 'action' );
		$nonce   = filter_input( INPUT_POST, '_wpnonce' );
		$user_id = get_current_user_id();

		if ( 'save_profile_details' !== $action || ! $user_id || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'save_profile_details' ) || get_user_meta( $user_id, 'ur_form_id', true ) ) {
			return;
		}

		$this->profile_user_id = $user_id;
		$email                 = filter_input( INPUT_POST, 'user_registration_user_email' );

		if ( is_string( $email ) ) {
			$this->require_safe_email_change( $user_id, sanitize_email( $email ) );
		}
	}

	/**
	 * Recheck a confirmed address before the plugin saves it or removes its key.
	 *
	 * @param int $user_id Account whose email confirmation key was accepted.
	 * @return void
	 */
	public function validate_confirmed_email( $user_id ) {
		$this->profile_user_id = (int) $user_id;
		$email                 = get_user_meta( $user_id, 'user_registration_pending_email', true );
		$owner                 = email_exists( $email );

		if ( $owner && (int) $owner !== (int) $user_id ) {
			wp_die( esc_html( $this->identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) ) ), '', array( 'response' => 409 ) );
		}

		$this->require_safe_email_change( $user_id, $email );
	}

	/**
	 * Scope saved-password collection to the native authenticated password form.
	 *
	 * @param WP_Error $errors Existing password form errors.
	 * @param object   $user Proposed account fields.
	 * @return void
	 */
	public function prepare_password_change( $errors, $user ) {

		if ( ! $errors->has_errors() && ! empty( $user->user_pass ) && get_current_user_id() === (int) $user->ID ) {
			$this->profile_user_id = (int) $user->ID;
		}
	}

	/**
	 * Collect the final account only when its saved password actually changed.
	 *
	 * @param int     $user_id Saved account ID.
	 * @param WP_User $before Account fields before the save.
	 * @return void
	 */
	public function track_password_change( $user_id, $before ) {
		$user = get_userdata( $user_id );

		if ( $this->profile_user_id === (int) $user_id && $user && $before->user_pass !== $user->user_pass ) {
			$this->track_completed_user( $user_id );
		}
	}

	/**
	 * Collect registration metadata after the plugin has saved all its fields.
	 *
	 * @param array $form Saved form fields.
	 * @param int   $form_id Registration form ID.
	 * @param int   $user_id Created account ID.
	 * @return void
	 */
	public function track_registration( $form, $form_id, $user_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Native hook supplies the form before the account ID.
		$this->track_account( $user_id );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Display registration failures through the native JSON response format.
	 *
	 * @param array $data Final account fields.
	 * @return void
	 */
	private function require_registration( $data ) {
		$result = $this->registration_result( $data );

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			wp_send_json_error( array( 'message' => $this->identity->get_public_error_message( $result ) ) );
		}
	}

	/**
	 * Use email wording when the form has no username field.
	 *
	 * @param array $data Account fields to check.
	 * @return true|WP_Error Registration result.
	 */
	private function registration_result( $data ) {
		$result = $this->check_registration_result( new WP_Error(), $data['user_login'], $data['user_email'] );

		return $this->generated_username ? $this->use_email_registration_message( $result ) : $result;
	}
}
