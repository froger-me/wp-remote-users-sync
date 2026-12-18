<?php
/**
 * Check Restrict Content and Restrict Content Pro accounts and send completed profile and password changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/class-wprus-integration-base.php';

/** Connect both Restrict Content editions and the older free forms to WPRUS. */
class Wprus_Integration_Restrict_Content_Pro extends Wprus_Integration_Base {
	/**
	 * Registration fields approved before WordPress prepares the insertion.
	 *
	 * @var array
	 */
	private $registration = array();
	/**
	 * Whether the free plugin loaded its older account forms.
	 *
	 * @var bool
	 */
	private $legacy = false;
	/**
	 * Account being edited through the profile form.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;
	/**
	 * Account whose password form has been checked.
	 *
	 * @var int
	 */
	private $password_user_id = 0;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register checks before account writes and collect successful changes afterward.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_api( $integration );

		$this->legacy = ! function_exists( 'rcp_errors' ) && function_exists( 'rc_errors' );

		if ( $this->legacy ) {
			add_action( 'init', array( $this, 'prepare_legacy_password_reset' ), 9 );
			add_action( 'wp_set_password', array( $this, 'track_legacy_password' ), PHP_INT_MAX, 2 );

			if ( $this->identity instanceof Wprus_Api_Identity ) {
				add_action( 'init', array( $this, 'prepare_legacy_registration' ), 9 );
				add_action( 'wp_ajax_rc_process_registration_form', array( $this, 'prepare_legacy_registration' ), 9 );
				add_action( 'wp_ajax_nopriv_rc_process_registration_form', array( $this, 'prepare_legacy_registration' ), 9 );

				add_filter( 'wp_pre_insert_user_data', array( $this, 'check_final_fields' ), PHP_INT_MAX - 1, 4 );
			}

			return;
		}

		add_action( 'rcp_user_profile_updated', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'rcp_password_form_errors', array( $this, 'prepare_password_reset' ), PHP_INT_MAX );
		add_action( 'wp_update_user', array( $this, 'track_password' ), PHP_INT_MAX, 3 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'rcp_edit_profile_form_errors', array( $this, 'validate_profile' ), PHP_INT_MAX, 2 );

			add_filter( 'rcp_user_registration_data', array( $this, 'validate_registration' ), PHP_INT_MAX );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'check_final_fields' ), PHP_INT_MAX - 1, 4 );
		}
	}

	/**
	 * Check the older free form after its nonce and native field checks, before insertion.
	 *
	 * @return void
	 */
	public function prepare_legacy_registration() {
		$nonce = filter_input( INPUT_POST, 'rc_register_nonce' );

		if ( is_user_logged_in() || ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'rcp-register-nonce' ) ) {
			return;
		}

		$data = filter_input_array(
			INPUT_POST,
			array(
				'rc_user_login'        => FILTER_UNSAFE_RAW,
				'rc_user_email'        => FILTER_UNSAFE_RAW,
				'rc_user_first'        => FILTER_UNSAFE_RAW,
				'rc_user_last'         => FILTER_UNSAFE_RAW,
				'rc_user_pass'         => FILTER_UNSAFE_RAW,
				'rc_user_pass_confirm' => FILTER_UNSAFE_RAW,
			)
		);

		// The native validator trims every field, including optional missing fields.
		$data = array_map( static fn( $value ) => is_string( $value ) ? $value : '', $data ?? array() );
		$user = rc_validate_user_data( $data );

		$this->validate_registration( $user );
	}

	/**
	 * Identify the account authorized by the older form's nonce and password-reset key.
	 *
	 * @return void
	 */
	public function prepare_legacy_password_reset() {
		$this->password_user_id = 0;
		$action                 = filter_input( INPUT_POST, 'rc_action' );
		$nonce                  = filter_input( INPUT_POST, 'rc_password_nonce' );
		$key                    = filter_input( INPUT_POST, 'rc_password_reset_key' );
		$login                  = filter_input( INPUT_POST, 'rc_password_reset_login' );

		if ( 'reset-password' !== $action || ! is_string( $nonce ) || ! wp_verify_nonce( sanitize_text_field( $nonce ), 'rcp-password-nonce' ) || ! is_string( $key ) || ! is_string( $login ) ) {
			return;
		}

		$user = check_password_reset_key( sanitize_text_field( $key ), sanitize_text_field( $login ) );

		if ( $user instanceof WP_User ) {
			$this->password_user_id = $user->ID;
		}
	}

	/**
	 * Collect only a password actually saved for the older form's authorized account.
	 *
	 * @param string $password Saved password.
	 * @param int    $user_id Account whose password changed.
	 * @return void
	 */
	public function track_legacy_password( $password, $user_id ) {
		$this->track_password( $user_id, array(), array( 'user_pass' => $password ) );
	}

	/**
	 * Check RCP's prepared registration values, including values supplied by add-ons.
	 *
	 * @param array $user Prepared account fields.
	 * @return array Unchanged account fields.
	 */
	public function validate_registration( $user ) {
		$this->registration = array();

		if ( empty( $user['need_new'] ) || $this->form_errors()->has_errors() ) {
			return $user;
		}

		$errors = $this->identity->validate_registration( new WP_Error(), $user['login'], $user['email'] );

		if ( $user['login'] === $user['email'] ) {
			$errors = $this->use_email_registration_message( $errors );
		}

		if ( $errors->has_errors() ) {
			$this->form_errors()->add( $errors->get_error_code(), $errors->get_error_message(), 'register' );
		} else {
			$this->registration = $user;
		}

		return $user;
	}

	/**
	 * Check a profile email before names, passwords or other fields can be saved.
	 *
	 * @param array $fields Submitted RCP profile fields.
	 * @param int   $user_id Account being edited.
	 * @return void
	 */
	public function validate_profile( $fields, $user_id ) {
		$this->profile_user_id  = 0;
		$this->password_user_id = 0;
		$email                  = sanitize_text_field( $fields['rcp_email'] ?? '' );

		if ( $this->form_errors()->has_errors() || ! is_email( $email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			$this->form_errors()->add( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ) );

			return;
		}

		$this->profile_user_id  = (int) $user_id;
		$this->password_user_id = (int) $user_id;
	}

	/**
	 * Check WordPress's final fields before its global WPRUS creation guard runs.
	 *
	 * @param array $data Database fields after WordPress filters.
	 * @param bool  $update Whether this is an existing account.
	 * @param int   $user_id Account ID when updating.
	 * @param array $raw Original fields passed to WordPress.
	 * @return array Unchanged accepted account fields.
	 */
	public function check_final_fields( $data, $update, $user_id, $raw ) {

		if (
			! $update && $this->registration &&
			(
				doing_action( 'wp_ajax_rcp_process_register_form' ) ||
				doing_action( 'wp_ajax_nopriv_rcp_process_register_form' ) ||
				(
					( $raw['user_login'] ?? '' ) === $this->registration['login'] &&
					( $raw['user_email'] ?? '' ) === $this->registration['email']
				)
			)
		) {
			$registration       = $this->registration;
			$this->registration = array();

			if ( sanitize_user( $registration['login'], true ) !== $data['user_login'] || sanitize_email( $registration['email'] ) !== $data['user_email'] ) {
				$errors = $this->identity->validate_registration( new WP_Error(), $data['user_login'], $data['user_email'] );

				if ( $data['user_login'] === $data['user_email'] ) {
					$errors = $this->use_email_registration_message( $errors );
				}

				if ( $errors->has_errors() ) {
					$this->form_errors()->add( $errors->get_error_code(), $errors->get_error_message(), 'register' );

					if ( $this->legacy ) {

						if ( wp_doing_ajax() || filter_input( INPUT_POST, 'rc_ajax_registration', FILTER_VALIDATE_BOOLEAN ) ) {
							wp_send_json_error(
								array(
									'success' => false,
									'errors'  => rc_get_error_messages_html( 'register' ),
								)
							);
						}

						wp_die( esc_html( $errors->get_error_message() ), '', array( 'response' => 409 ) );
					}

					wp_send_json_error(
						array(
							'errors' => rcp_get_error_messages_html( 'register' ),
							'nonce'  => wp_create_nonce( 'rcp-register-nonce' ),
						)
					);
				}
			}
		}

		if ( $update && $this->profile_user_id === (int) $user_id ) {
			$this->profile_user_id = 0;

			$this->require_safe_email_change( $user_id, $data['user_email'] );
		}

		return $data;
	}

	/**
	 * Identify a validated password-reset account using RCP's own reset-key check.
	 *
	 * @return void
	 */
	public function prepare_password_reset() {
		$this->password_user_id = 0;

		if ( $this->form_errors()->has_errors() ) {
			return;
		}

		$user = is_user_logged_in() ? wp_get_current_user() : rcp_get_user_resetting_password( apply_filters( 'rcp_resetpass_cookie_name', 'rcp-resetpass-' . COOKIEHASH ) );

		if ( $user ) {
			$this->password_user_id = $user->ID;
		}
	}

	/**
	 * Schedule only passwords successfully saved by an RCP account form.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress fields.
	 * @param array $raw Fields supplied before WordPress hashes the password.
	 * @return void
	 */
	public function track_password( $user_id, $data, $raw ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies saved fields before original fields.

		if ( $this->password_user_id !== (int) $user_id ) {
			return;
		}

		$this->password_user_id = 0;

		if ( ! empty( $raw['user_pass'] ) && $this->password instanceof Wprus_Api_Password ) {
			$this->password->schedule_shutdown( get_userdata( $user_id ), $raw['user_pass'] );
		}
	}
	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Use the errors belonging to the account forms the plugin actually loaded.
	 *
	 * @return WP_Error Native form errors.
	 */
	private function form_errors() {
		return $this->legacy ? rc_errors() : rcp_errors();
	}
}
