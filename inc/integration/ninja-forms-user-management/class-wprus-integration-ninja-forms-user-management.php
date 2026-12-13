<?php
/**
 * Check Ninja Forms account actions before any submission actions save data.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/class-wprus-integration-base.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once __DIR__ . '/class-wprus-integration-ninja-forms-user-management-action.php';

/** Connect registration, profile fields and passwords to WPRUS. */
class Wprus_Integration_Ninja_Forms_User_Management extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;

	/**
	 * Errors returned before submission actions run.
	 *
	 * @var array
	 */
	private $submission_errors = array();
	/**
	 * Profile edits which did not supply a new password, indexed by username.
	 *
	 * @var array
	 */
	private $unchanged_passwords = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register checks for both original and current User Management actions.
	 *
	 * @param Wprus_Integration $integration Shared WPRUS objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_api( $integration );

		if ( ! $this->identity instanceof Wprus_Api_Identity || ! function_exists( 'Ninja_Forms' ) ) {
			return;
		}

		add_filter( 'wprus_action_data', array( $this, 'omit_unchanged_password' ), PHP_INT_MAX, 2 );
		add_filter( 'ninja_forms_register_actions', array( $this, 'wrap_actions' ), PHP_INT_MAX );
		add_filter( 'ninja_forms_submission_actions', array( $this, 'check_submission_actions' ), PHP_INT_MAX, 3 );

		Ninja_Forms()->actions = $this->wrap_actions( Ninja_Forms()->actions );
	}

	/**
	 * Preserve native actions while checking account writes around their process method.
	 *
	 * @param array $actions Registered Ninja Forms actions.
	 * @return array Registered actions with account checks.
	 */
	public function wrap_actions( $actions ) {

		foreach ( array( 'register-user', 'update-profile' ) as $type ) {

			if ( isset( $actions[ $type ] ) && ! $actions[ $type ] instanceof Wprus_Integration_Ninja_Forms_User_Management_Action ) {
				$actions[ $type ] = new Wprus_Integration_Ninja_Forms_User_Management_Action( $actions[ $type ], $this );
			}
		}

		return $actions;
	}

	/**
	 * Reject accounts before earlier payment, submission-save or email actions run.
	 *
	 * @param array $actions Selected server-side action definitions.
	 * @param array $cache Form configuration.
	 * @param array $data Validated submission fields.
	 * @return array Original actions or an action returning normal form errors.
	 */
	public function check_submission_actions( $actions, $cache, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Ninja Forms passes the form cache before the submission data.
		$form_id   = (int) ( $data['form_id'] ?? 0 );
		$processed = array();
		$resuming  =
			doing_action( 'wp_ajax_nf_ajax_resume' ) ||
			doing_action( 'wp_ajax_nopriv_nf_ajax_resume' ) ||
			( doing_action( 'init' ) && null !== filter_input( INPUT_POST, 'nf_resume', FILTER_UNSAFE_RAW ) );

		if ( $resuming ) {
			$saved = Ninja_Forms()->session()->get( 'nf_processing_data' );

			if ( is_array( $saved ) && (int) ( $saved['form_id'] ?? 0 ) === $form_id ) {
				$processed = $saved['processed_actions'] ?? array();
			}
		}

		foreach ( $actions as $action ) {
			$settings = $action['settings'];
			$type     = $settings['type'] ?? '';

			if ( 'register-user' === $type && str_contains( sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) ), 'nf_preview_form=' ) ) {
				continue;
			}

			if ( ! in_array( $type, array( 'register-user', 'update-profile' ), true ) || empty( $settings['active'] ) || in_array( $action['id'], $processed, true ) ) {
				continue;
			}

			$settings['id'] = $action['id'];
			$settings       = apply_filters( 'ninja_forms_run_action_settings', $settings, $form_id, $action['id'], $data['settings'] ?? array() );

			if ( empty( $settings['active'] ) || ! apply_filters( 'ninja_forms_run_action_type_' . $type, true ) ) {
				continue;
			}

			$checked = $this->validate_action( $type, $settings, $form_id, $data );

			if ( ! empty( $checked['errors'] ) ) {
				$this->submission_errors = $checked['errors'];

				Ninja_Forms()->actions['wprus-account-errors'] = $this;

				return array(
					array(
						'id'       => $action['id'],
						'settings' => array(
							'type'   => 'wprus-account-errors',
							'active' => true,
						),
					),
				);
			}
		}

		return $actions;
	}

	/**
	 * Return rejected checks through Ninja Forms' normal response.
	 *
	 * @param array $settings Action settings.
	 * @param int   $form_id Form ID.
	 * @param array $data Submission data.
	 * @return array Submission data containing native form errors.
	 */
	public function process( $settings, $form_id, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Ninja Forms passes settings and form ID before the submission data.
		$data['errors'] = array_replace_recursive( $data['errors'] ?? array(), $this->submission_errors );

		return $data;
	}

	/**
	 * Check final WordPress fields, preserve native errors and collect successful saves.
	 *
	 * @param object $action Original User Management action.
	 * @param array  $settings Resolved action settings.
	 * @param int    $form_id Form ID.
	 * @param array  $data Submission data.
	 * @return array Submission data and account errors.
	 */
	public function process_action( $action, $settings, $form_id, $data ) {
		$type = $action->get_name();

		if ( 'register-user' === $type && str_contains( sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ?? '' ) ), 'nf_preview_form=' ) ) {
			return $action->process( $settings, $form_id, $data );
		}

		$data = $this->validate_action( $type, $settings, $form_id, $data );

		if ( ! empty( $data['errors'] ) ) {
			return $data;
		}

		$is_profile = 'update-profile' === $type;
		$user_id    = $is_profile ? get_current_user_id() : 0;
		$meta_keys  = array_merge( array( 'nickname', 'first_name', 'last_name' ), array_column( $settings['custom_meta'] ?? array(), 'key' ) );
		$before     = $is_profile ? array_replace( array_fill_keys( $meta_keys, array() ), array_intersect_key( get_user_meta( $user_id ), array_flip( $meta_keys ) ) ) : array();
		$saved_id   = 0;
		$failure    = null;
		$remember   = static function ( $id ) use ( &$saved_id, $user_id ) {

			if ( ! $saved_id && ( ! $user_id || $user_id === (int) $id ) ) {
				$saved_id = (int) $id;
			}
		};
		$guard      = function ( $fields, $update, $id ) use ( $is_profile, $user_id, $settings, &$failure ) {

			if ( $is_profile && $update && $user_id === (int) $id ) {
				$result = $this->identity->check_email_change( $user_id, $fields['user_email'] );
			} elseif ( ! $is_profile && ! $update ) {
				$result = $this->check_registration_result( new WP_Error(), $fields['user_login'], $fields['user_email'] );
			} else {
				return $fields;
			}

			if ( ! $is_profile && ( $settings['username'] ?? '' ) === ( $settings['email'] ?? '' ) ) {
				$result = $this->use_email_registration_message( $result );
			}

			if ( is_wp_error( $result ) && $result->has_errors() ) {
				$failure = $result;

				throw new Wprus_Identity_Creation_Exception( $this->identity->get_public_error_message( $result, $is_profile ? 'email_change' : 'registration' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Ninja Forms handles its own error output.
			}

			return $fields;
		};
		$save_hook  = $is_profile ? 'wp_update_user' : 'user_register';

		add_action( $save_hook, $remember, PHP_INT_MAX );

		add_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX - 1, 3 );

		try {
			$result = $action->process( $settings, $form_id, $data );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$result = $this->add_error( $data, $settings, $form_id, $failure ?? new WP_Error( 'wprus_account_rejected', $error->getMessage() ) );
		} finally {
			remove_action( $save_hook, $remember, PHP_INT_MAX );

			remove_filter( 'wp_pre_insert_user_data', $guard, PHP_INT_MAX - 1 );
		}

		$needs_save = ! $is_profile || array_filter( array_intersect_key( $settings, array_flip( array( 'email', 'url', 'role', 'password' ) ) ) );

		if ( ! $saved_id && $needs_save && empty( $result['errors'] ) ) {
			$result = $this->add_error( $result, $settings, $form_id, new WP_Error( 'wprus_account_save_failed', __( 'Could not save your account changes. Please try again.', 'wp-remote-users-sync' ) ) );
		}

		if ( ! empty( $result['errors'] ) ) {

			if ( $is_profile && ! $saved_id ) {
				$this->restore_profile_meta( $user_id, $before );
			}

			return $result;
		}

		$user_id = $is_profile ? $user_id : $saved_id;

		if ( $is_profile && empty( $settings['password'] ) ) {
			$this->unchanged_passwords[ get_userdata( $user_id )->user_login ] = true;
		}

		$this->track_account( $user_id );
		$this->schedule_password( $user_id, $settings['password'] ?? '' );

		return $result;
	}

	/**
	 * Keep a password remembered from another operation out of an ordinary profile edit.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $operation Operation being sent.
	 * @return array Account fields without an unrelated password.
	 */
	public function omit_unchanged_password( $data, $operation ) {

		if ( 'update' === $operation && isset( $this->unchanged_passwords[ $data['username'] ?? '' ] ) ) {
			unset( $data['user_pass'] );
		}

		return $data;
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Check native account fields before any writes.
	 *
	 * @param string $type Account action type.
	 * @param array  $settings Resolved action settings.
	 * @param int    $form_id Form ID.
	 * @param array  $data Submission data and errors.
	 * @return array Submission data and any account error.
	 */
	private function validate_action( $type, $settings, $form_id, $data ) {

		if ( ! empty( $data['errors'] ) ) {
			return $data;
		}

		$email = sanitize_email( $settings['email'] ?? '' );

		if ( 'register-user' === $type ) {
			$errors = new WP_Error();

			if ( username_exists( $settings['username'] ?? '' ) ) {
				$errors->add( 'wprus_username_exists', '' );
			}

			if ( email_exists( $email ) ) {
				$errors->add( 'wprus_email_exists', '' );
			}

			$errors = $this->check_registration( $errors, sanitize_user( $settings['username'] ?? '', true ), $email );

			if ( ( $settings['username'] ?? '' ) === $email ) {
				$errors = $this->use_email_registration_message( $errors );
			}
		} else {
			$user_id    = get_current_user_id();
			$email_user = $email ? email_exists( $email ) : false;

			if ( ! $user_id ) {
				$errors = new WP_Error( 'wprus_account_save_failed', __( 'Could not save your account changes. Please try again.', 'wp-remote-users-sync' ) );
			} elseif ( $email_user && (int) $email_user !== $user_id ) {
				$errors = new WP_Error( 'wprus_email_exists' );
			} elseif ( ! empty( $settings['username_nickname'] ) && username_exists( $settings['username_nickname'] ) && get_user_meta( $user_id, 'nickname', true ) !== $settings['username_nickname'] ) {
				$errors = new WP_Error( 'wprus_username_exists' );
			} else {
				$errors = $email ? $this->identity->check_email_change( $user_id, $email ) : true;
			}
		}

		return is_wp_error( $errors ) && $errors->has_errors() ? $this->add_error( $data, $settings, $form_id, $errors ) : $data;
	}

	/**
	 * Put public errors on the mapped field, or on the form when no field is mapped.
	 *
	 * @param array    $data Submission data.
	 * @param array    $settings Resolved action settings.
	 * @param int      $form_id Form ID.
	 * @param WP_Error $error Account error.
	 * @return array Submission data with native form errors.
	 */
	private function add_error( $data, $settings, $form_id, $error ) {
		$action   = Ninja_Forms()->form( $form_id )->get_action( $settings['id'] );
		$mapping  = NF_UserManagement()->strip_merge_tags( $action->get_settings( 'username', 'username_nickname', 'email' ) );
		$fields   = NF_UserManagement()->get_field_id( Ninja_Forms()->form( $form_id )->get_fields(), $mapping );
		$key      = 'wprus_username_exists' === $error->get_error_code() ? ( 'register-user' === ( $settings['type'] ?? '' ) ? 'username' : 'username_nickname' ) : 'email';
		$context  = 'update-profile' === ( $settings['type'] ?? '' ) ? 'email_change' : 'registration';
		$message  = $this->identity->get_public_error_message( $error, $context );
		$field_id = $fields[ $key ] ?? null;

		if ( $field_id ) {
			$data['errors']['fields'][ $field_id ] = array(
				'message' => $message,
				'slug'    => 'user-management',
			);
		} else {
			$data['errors']['form']['wprus_account'] = $message;
		}

		return $data;
	}

	/**
	 * Restore metadata written before WordPress rejected the profile save.
	 *
	 * @param int   $user_id Account ID.
	 * @param array $before Metadata before the action.
	 * @return void
	 */
	private function restore_profile_meta( $user_id, $before ) {

		foreach ( $before as $key => $values ) {

			if ( array_map( 'maybe_unserialize', $values ) === get_user_meta( $user_id, $key, false ) ) {
				continue;
			}

			delete_user_meta( $user_id, $key );

			foreach ( $values as $value ) {
				add_user_meta( $user_id, $key, wp_slash( maybe_unserialize( $value ) ) );
			}
		}
	}
}
