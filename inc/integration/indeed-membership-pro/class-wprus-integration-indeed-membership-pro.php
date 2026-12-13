<?php
/**
 * Check Indeed Membership Pro accounts and send accepted account changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';

/** Integrate normal and short registration, member profiles and passwords. */
class Wprus_Integration_Indeed_Membership_Pro extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;
	use Wprus_Integration_Completed_User;

	/**
	 * Registration fields waiting for WordPress insertion.
	 *
	 * @var array
	 */
	private $creating = array();
	/**
	 * Registration errors waiting for the native form's error filter.
	 *
	 * @var array
	 */
	private $registration_errors = array();
	/**
	 * Account being edited through the native member form.
	 *
	 * @var int
	 */
	private $editing_user_id = 0;
	/**
	 * Account authorized to use the native password form.
	 *
	 * @var int
	 */
	private $password_user_id = 0;
	/**
	 * Profile accounts whose passwords were not changed in this request.
	 *
	 * @var array
	 */
	private $unchanged_passwords = array();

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

		add_filter( 'wprus_action_data', array( $this, 'omit_unchanged_password' ), PHP_INT_MAX, 2 );

		add_action( 'ihc_register_action_after_insert', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'ihc_action_update_user', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'ihc_action_approve_user_account', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'ihc_action_password_has_been_reset', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'ihc_action_public_post', array( $this, 'prepare_password_change' ), 1, 2 );
		add_action( 'wp_update_user', array( $this, 'track_password_change' ), PHP_INT_MAX, 3 );

		if ( ! $this->identity instanceof Wprus_Api_Identity ) {
			return;
		}

		add_filter( 'ump_before_register_new_user', array( $this, 'validate_registration' ), PHP_INT_MAX );
		add_filter( 'ump_before_printing_errors', array( $this, 'registration_errors' ), PHP_INT_MAX );
		add_filter( 'ihc_filter_register_lite_process_check_errors', array( $this, 'validate_short_registration' ), PHP_INT_MAX, 2 );
		add_filter( 'ihc_filter_register_role', array( $this, 'prepare_short_registration' ), PHP_INT_MAX, 4 );
		add_filter( 'ump_before_update_user', array( $this, 'prepare_profile' ), PHP_INT_MAX );
		add_filter( 'ump_filter_public_check_email_message', array( $this, 'validate_profile_email' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_wordpress_save' ), PHP_INT_MAX - 1, 4 );
	}

	/**
	 * Check final normal-registration fields after native validation and mapping.
	 *
	 * @param array $data Account fields passed to WordPress.
	 * @return array Unchanged account fields.
	 */
	public function validate_registration( $data ) {
		$this->creating            = array( $data['user_login'], $data['user_email'] );
		$this->registration_errors = $this->check_account( $data['user_login'], $data['user_email'] );

		return $data;
	}

	/**
	 * Add public account errors without replacing earlier form errors.
	 *
	 * @param array $errors Existing native errors indexed by field.
	 * @return array Native form errors.
	 */
	public function registration_errors( $errors ) {
		$errors                    = $errors + $this->registration_errors;
		$this->registration_errors = array();

		return $errors;
	}

	/**
	 * Check short registration, which uses the email address as its username.
	 *
	 * @param array $errors Existing native form errors.
	 * @param array $post Native request fields.
	 * @return array Native form errors with any remote conflict.
	 */
	public function validate_short_registration( $errors, $post ) {

		if ( $errors || empty( $post['user_email'] ) || ! is_email( $post['user_email'] ) ) {
			return $errors;
		}

		return $this->check_account( sanitize_text_field( $post['user_email'] ), sanitize_email( $post['user_email'] ) );
	}

	/**
	 * Remember the short form's actual fields immediately before insertion.
	 *
	 * @param string $role Native role.
	 * @param array  $post Native request fields.
	 * @param array  $attributes Native shortcode settings.
	 * @param string $type Registration form type.
	 * @return string Unchanged role.
	 */
	public function prepare_short_registration( $role, $post, $attributes, $type ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The native filter supplies shortcode settings before the form type.

		if ( 'register_lite' === $type ) {
			$this->creating = array( sanitize_text_field( $post['user_email'] ), sanitize_email( $post['user_email'] ) );
		}

		return $role;
	}

	/**
	 * Scope profile checks to the account that the native form will update.
	 *
	 * @param array $data Frontend form definitions or administrator account fields.
	 * @return array Unchanged native fields.
	 */
	public function prepare_profile( $data ) {
		$this->editing_user_id = isset( $data['ID'] ) ? (int) $data['ID'] : get_current_user_id();
		$user                  = get_userdata( $this->editing_user_id );

		if ( $user ) {
			$this->unchanged_passwords[ $user->user_login ] = true;
		}

		return $data;
	}

	/**
	 * Show email conflicts through the native profile validator before any write.
	 *
	 * @param array  $response Native email-validation response.
	 * @param string $email Proposed email address.
	 * @return array Native response with any public account error.
	 */
	public function validate_profile_email( $response, $email ) {

		if ( empty( $response['status'] ) || ! $this->editing_user_id ) {
			return $response;
		}

		$result = $this->identity->check_email_change( $this->editing_user_id, sanitize_textarea_field( $email ) );

		if ( is_wp_error( $result ) ) {
			$response['status']  = 0;
			$response['message'] = $this->identity->get_public_error_message( $result, 'email_change' );
		}

		return $response;
	}

	/**
	 * Stop rejected final fields before native callers can ignore a WordPress error.
	 *
	 * @param array $data Prepared WordPress account fields.
	 * @param bool  $update Whether this updates an account.
	 * @param int   $user_id Account being updated.
	 * @param array $raw Fields originally supplied to WordPress.
	 * @return array Accepted WordPress fields.
	 */
	public function validate_wordpress_save( $data, $update, $user_id, $raw ) {

		if ( $update ) {

			if ( $this->editing_user_id === (int) $user_id ) {
				$this->require_safe_email_change( $user_id, $data['user_email'] );
			}

			return $data;
		}

		if ( ! $this->creating || array( $raw['user_login'] ?? '', $raw['user_email'] ?? '' ) !== $this->creating ) {
			return $data;
		}

		$email_username = $this->creating[0] === $this->creating[1];
		$this->creating = array();
		$errors         = $this->check_account( $data['user_login'], $data['user_email'], $email_username );

		if ( $errors ) {
			// These callers do not consistently handle WP_Error or preserve exception messages.
			wp_die( esc_html( reset( $errors ) ), '', array( 'response' => 409 ) );
		}

		return $data;
	}

	/**
	 * Identify the authorized password form before its native handler runs.
	 *
	 * @param string $action Native form action.
	 * @param array  $post Native request fields.
	 * @return void
	 */
	public function prepare_password_change( $action, $post ) {

		if ( 'do_change_pass' === $action && is_user_logged_in() && ! empty( $post['ihcchangepnonce'] ) && wp_verify_nonce( $post['ihcchangepnonce'], 'ihc_user_do_change_p_nonce' ) ) {
			$this->password_user_id = get_current_user_id();
		}
	}

	/**
	 * Send only passwords accepted and saved by a scoped member form.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress fields.
	 * @param array $raw Fields originally passed to wp_update_user().
	 * @return void
	 */
	public function track_password_change( $user_id, $data, $raw ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies saved fields before the original input.

		if ( isset( $raw['user_pass'] ) && '' !== $raw['user_pass'] && ( $this->editing_user_id === (int) $user_id || $this->password_user_id === (int) $user_id ) ) {
			$user = get_userdata( $user_id );

			unset( $this->unchanged_passwords[ $user->user_login ] );

			$this->schedule_password( $user_id, $raw['user_pass'] );
		}
	}

	/**
	 * Keep a password remembered from another operation out of ordinary profile edits.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $operation Operation being sent.
	 * @return array Account fields with no unrelated password.
	 */
	public function omit_unchanged_password( $data, $operation ) {

		if ( 'update' === $operation && isset( $this->unchanged_passwords[ $data['username'] ?? '' ] ) ) {
			unset( $data['user_pass'], $data['user_pass_is_hash'], $data['user_pass_hash_type'] );
		}

		return $data;
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Convert shared registration checks into native field messages.
	 *
	 * @param string $username Prepared username.
	 * @param string $email Prepared email address.
	 * @param bool   $email_username Whether the original username was the email address.
	 * @return array Public errors indexed by form field.
	 */
	private function check_account( $username, $email, $email_username = false ) {
		$result         = $this->check_registration_result( new WP_Error(), $username, $email );
		$email_username = $email_username || $username === $email;

		if ( $email_username ) {
			$result = $this->use_email_registration_message( $result );
		}

		if ( ! is_wp_error( $result ) || ! $result->has_errors() ) {
			return array();
		}

		$field = 'wprus_username_exists' === $result->get_error_code() && ! $email_username ? 'user_login' : 'user_email';

		return array( $field => $this->identity->get_public_error_message( $result ) );
	}
}
