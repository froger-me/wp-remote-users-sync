<?php
/**
 * Check Paid Memberships Pro accounts before saving and collect accepted changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';

/** Integrate checkout, member profiles, password changes and API account creation. */
class Wprus_Integration_Paid_Memberships_Pro extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;
	use Wprus_Integration_Completed_User;

	/**
	 * Native account fields waiting for WordPress insertion.
	 *
	 * @var array
	 */
	private $creating = array();
	/**
	 * Checkout or API responsible for the pending creation.
	 *
	 * @var string
	 */
	private $creation_source = '';
	/**
	 * Public error from the last rejected native account creation.
	 *
	 * @var WP_Error|null
	 */
	private $creation_error;
	/**
	 * Final identity whose rejection WordPress must return to the native caller.
	 *
	 * @var array
	 */
	private $rejected_identity = array();
	/**
	 * Final identity of the account waiting for user_register.
	 *
	 * @var array
	 */
	private $creating_checked_user = array();
	/**
	 * Member profile whose fields will be saved after account validation succeeds.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;
	/**
	 * Prevent recursive collection when custom fields update WordPress user fields.
	 *
	 * @var bool
	 */
	private $saving_profile_fields = false;
	/**
	 * Account authorized to use the native password form in this request.
	 *
	 * @var int
	 */
	private $password_user_id = 0;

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

		add_action( 'pmpro_after_checkout', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'pmpro_before_send_to_paypal_standard', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'pmpro_before_send_to_twocheckout', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'pmpro_before_send_to_payfast', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'pmpro_before_send_to_gourl', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'init', array( $this, 'prepare_password_change' ), 9 );
		add_action( 'wp_set_password', array( $this, 'track_password_change' ), PHP_INT_MAX, 2 );

		if ( ! $this->identity instanceof Wprus_Api_Identity ) {
			return;
		}

		// PMPro normally saves custom fields before it validates the profile form.
		remove_action( 'pmpro_personal_options_update', 'pmpro_save_user_fields_in_profile' );

		add_action( 'pmpro_personal_options_update', array( $this, 'defer_profile_fields' ) );
		add_action( 'pmpro_user_profile_update_errors', array( $this, 'validate_profile' ), PHP_INT_MAX, 3 );
		add_action( 'profile_update', array( $this, 'save_profile_fields' ), PHP_INT_MAX );
		add_action( 'user_register', array( $this, 'track_created_user' ), PHP_INT_MAX );
		add_action( 'wprus_user_creation_rejected', array( $this, 'finish_rejected_creation' ), PHP_INT_MAX, 2 );
		add_action( 'pmpro_after_checkout_preheader', array( $this, 'show_creation_error' ), PHP_INT_MAX );

		add_filter( 'pmpro_checkout_user_creation_checks', array( $this, 'validate_checkout' ), PHP_INT_MAX );
		add_filter( 'pmpro_checkout_new_user_array', array( $this, 'prepare_creation' ), PHP_INT_MAX );
		add_filter( 'pmpro_api_new_user_array', array( $this, 'prepare_creation' ), PHP_INT_MAX );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_wordpress_save' ), PHP_INT_MAX - 1, 4 );
		add_filter( 'wprus_validate_user_creation', array( $this, 'return_creation_error' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'return_api_error' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Check final prepared checkout fields before any account or order is created.
	 *
	 * @param bool $okay Whether earlier checkout checks succeeded.
	 * @return bool Whether account creation may proceed.
	 */
	public function validate_checkout( $okay ) {
		global $username, $bemail, $pmpro_msgt;

		if ( ! $okay || 'pmpro_error' === $pmpro_msgt ) {
			return $okay;
		}

		$result = $this->registration_result( $username, $bemail, true );

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			$this->set_checkout_error( $result );

			return false;
		}

		return true;
	}

	/**
	 * Scope the final WordPress check to PMPro's own account creation.
	 *
	 * @param array $data Account fields passed to WordPress.
	 * @return array Unchanged account fields.
	 */
	public function prepare_creation( $data ) {
		$this->creating        = array( $data['user_login'], $data['user_email'] );
		$this->creation_source = 'pmpro_api_new_user_array' === current_filter() ? 'api' : 'checkout';
		$this->creation_error  = null;

		return $data;
	}

	/**
	 * Check fields after WordPress filters, including changes made by extensions.
	 *
	 * @param array $data Prepared WordPress account fields.
	 * @param bool  $update Whether this updates an existing user.
	 * @param int   $user_id Account being updated.
	 * @param array $raw Fields originally supplied to WordPress.
	 * @return array Account fields, or empty fields for a rejected administrator creation.
	 */
	public function validate_wordpress_save( $data, $update, $user_id, $raw ) {

		if ( $update ) {

			if ( (int) $user_id === $this->profile_user_id ) {
				$this->require_safe_email_change( $user_id, $data['user_email'] );
			}

			return $data;
		}

		if ( ! $this->creating || array( $raw['user_login'] ?? '', $raw['user_email'] ?? '' ) !== $this->creating ) {
			return $data;
		}

		$this->creating = array();
		$result         = $this->registration_result( $data['user_login'], $data['user_email'], 'checkout' === $this->creation_source );

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			$this->creation_error    = $result;
			$this->rejected_identity = array( $data['user_login'], $data['user_email'] );

			// Administrators bypass WPRUS's general guard; return WordPress's native error.
			if ( Wprus_Api_Identity::can_manage_users() ) {
				$this->rejected_identity = array();

				return array();
			}
		} else {
			$this->creating_checked_user = array( $data['user_login'], $data['user_email'] );
		}

		return $data;
	}

	/**
	 * Let the native caller handle a rejected insertion instead of an uncaught exception.
	 *
	 * @param true|WP_Error $result Shared creation check result.
	 * @param string        $username Final username.
	 * @param string        $email Final email address.
	 * @return bool|WP_Error Unchanged result or a handled rejection.
	 */
	public function return_creation_error( $result, $username, $email ) {
		return array( $username, $email ) === $this->rejected_identity ? false : $result;
	}

	/**
	 * Consume only this integration's rejection before WordPress returns WP_Error.
	 *
	 * @param string $username Rejected username.
	 * @param string $email Rejected email address.
	 * @return void
	 */
	public function finish_rejected_creation( $username, $email ) {

		if ( array( $username, $email ) === $this->rejected_identity ) {
			$this->rejected_identity = array();
		}
	}

	/**
	 * Collect the new account and its saved password without creating another account.
	 *
	 * @param int $user_id Created account ID.
	 * @return void
	 */
	public function track_created_user( $user_id ) {

		$user = get_userdata( $user_id );

		if ( $user && array( $user->user_login, $user->user_email ) === $this->creating_checked_user ) {
			$this->creating_checked_user = array();

			$this->track_completed_user( $user_id );
		}
	}

	/**
	 * Replace PMPro's generic insertion failure with the actual public account error.
	 *
	 * @return void
	 */
	public function show_creation_error() {

		if ( 'checkout' === $this->creation_source && $this->creation_error ) {
			$this->set_checkout_error( $this->creation_error );

			$this->creation_error = null;
		}
	}

	/**
	 * Return API account conflicts with their public message and conflict status.
	 *
	 * @param WP_HTTP_Response $response Native REST response.
	 * @param WP_REST_Server   $server REST server.
	 * @param WP_REST_Request  $request Native API request.
	 * @return WP_HTTP_Response Response with a public error when this creation failed.
	 */
	public function return_api_error( $response, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies the server before the request.

		if ( 'api' === $this->creation_source && $this->creation_error && '/pmpro/v1/change_membership_level' === untrailingslashit( $request->get_route() ) ) {
			$response = new WP_REST_Response( $this->identity->get_public_error_message( $this->creation_error ), 409 );

			$this->creation_error = null;
		}

		return $response;
	}

	/**
	 * Remember the authenticated profile form whose custom fields must wait.
	 *
	 * @param int $user_id Current member account.
	 * @return void
	 */
	public function defer_profile_fields( $user_id ) {

		if ( get_current_user_id() === (int) $user_id && current_user_can( 'edit_user', $user_id ) ) {
			$this->profile_user_id = (int) $user_id;
		}
	}

	/**
	 * Add remote email errors to the native profile errors before WordPress saves.
	 *
	 * @param array    $errors Existing form errors, passed by reference.
	 * @param bool     $update Whether this edits an account.
	 * @param stdClass $user Proposed account fields.
	 * @return void
	 */
	public function validate_profile( &$errors, $update, $user ) {

		if ( $update && ! $errors && $this->profile_user_id === (int) $user->ID ) {
			$result = $this->identity->check_email_change( $user->ID, $user->user_email );

			if ( is_wp_error( $result ) ) {
				$errors[] = $this->identity->get_public_error_message( $result, 'email_change' );
			}
		}

		if ( $errors ) {
			$this->profile_user_id = 0;
		}
	}

	/**
	 * Save native custom fields only after the account update has succeeded.
	 *
	 * @param int $user_id Updated account ID.
	 * @return void
	 */
	public function save_profile_fields( $user_id ) {

		if ( (int) $user_id !== $this->profile_user_id || $this->saving_profile_fields ) {
			return;
		}

		$this->saving_profile_fields = true;

		try {
			pmpro_save_user_fields_in_profile( $user_id );
		} finally {
			$this->saving_profile_fields = false;
			$this->profile_user_id       = 0;
		}

		$this->track_account( $user_id );
	}

	/**
	 * Identify the authorized password form before PMPro processes it at init 10.
	 *
	 * @return void
	 */
	public function prepare_password_change() {
		$user_id = filter_input( INPUT_POST, 'user_id', FILTER_VALIDATE_INT );
		$action  = filter_input( INPUT_POST, 'action' );
		$nonce   = filter_input( INPUT_POST, 'change_password_user_nonce' );

		if ( 'change-password' === $action && $user_id && get_current_user_id() === $user_id && is_string( $nonce ) && wp_verify_nonce( sanitize_key( $nonce ), 'change-password-user_' . $user_id ) ) {
			$this->password_user_id = $user_id;
		}
	}

	/**
	 * Send only a password actually accepted and saved by PMPro's authorized form.
	 *
	 * @param string $password Saved password from WordPress.
	 * @param int    $user_id Updated account ID.
	 * @return void
	 */
	public function track_password_change( $password, $user_id ) {

		if ( $this->password_user_id === (int) $user_id ) {
			$this->password_user_id = 0;

			$this->schedule_password( $user_id, $password );
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Check registration and use email wording when the form has no username field.
	 *
	 * @param string $username Prepared username.
	 * @param string $email Prepared email address.
	 * @param bool   $checkout Whether the source is the native checkout form.
	 * @return true|WP_Error Account availability result.
	 */
	private function registration_result( $username, $email, $checkout ) {
		global $skip_account_fields;

		$result = $this->check_registration_result( new WP_Error(), $username, $email );

		return ( $checkout && $skip_account_fields ) || $username === $email ? $this->use_email_registration_message( $result ) : $result;
	}

	/**
	 * Display the public rejection using PMPro's own checkout message and fields.
	 *
	 * @param WP_Error $error Rejected account check.
	 * @return void
	 */
	private function set_checkout_error( $error ) {
		global $pmpro_error_fields, $skip_account_fields;

		pmpro_setMessage( $this->identity->get_public_error_message( $error ), 'pmpro_error', true );

		$pmpro_error_fields   = (array) $pmpro_error_fields;
		$pmpro_error_fields[] = 'wprus_username_exists' === $error->get_error_code() && ! $skip_account_fields ? 'username' : 'bemail';
	}
}
