<?php
/**
 * Check BuddyBoss accounts and synchronize completed registrations and settings.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-buddypress-signups.php';

/** Integrate BuddyBoss signup, activation, profiles and account settings. */
class Wprus_Integration_BuddyBoss_Platform extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;
	use Wprus_Integration_Registration;
	use Wprus_Integration_BuddyPress_Signups;

	/**
	 * Validated registrations indexed by the username passed to WordPress.
	 *
	 * @var array
	 */
	private $signups = array();
	/**
	 * Account being updated by the settings form or API.
	 *
	 * @var int
	 */
	private $settings_user_id = 0;
	/**
	 * Shared account deletion sender.
	 *
	 * @var Wprus_Api_Delete|null
	 */
	private $delete;
	/**
	 * Create sender, used once BuddyBoss has activated an account.
	 *
	 * @var Wprus_Api_Create|null
	 */
	private $create;
	/**
	 * Metadata sender for fields saved while the account was pending.
	 *
	 * @var Wprus_Api_Meta|null
	 */
	private $meta;
	/**
	 * Newly created accounts awaiting the end of signup processing.
	 *
	 * @var array
	 */
	private $deferred_creations = array();
	/**
	 * Account whose delayed Create is currently being sent.
	 *
	 * @var int
	 */
	private $creating_user_id = 0;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register shared signup checks and BuddyBoss-specific settings handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		$this->create = $integration->api['create'] ?? null;
		$this->meta   = $integration->api['meta'] ?? null;
		$this->delete = $integration->api['delete'] ?? null;

		add_action( 'shutdown', array( $this, 'send_activated_accounts' ), PHP_INT_MAX - 101 );

		add_action( 'bp_core_activated_user', array( $this, 'track_activation' ), PHP_INT_MAX, 2 );
		add_action( 'xprofile_updated_profile', array( $this, 'track_account' ), PHP_INT_MAX );
		add_action( 'wp_update_user', array( $this, 'track_settings_password' ), PHP_INT_MAX, 3 );

		add_filter( 'wprus_allow_outgoing_action', array( $this, 'hold_pending_account' ), PHP_INT_MAX, 4 );
		add_filter( 'wprus_action_data', array( $this, 'attach_creation_password' ), PHP_INT_MAX, 3 );

		if ( is_multisite() && $this->delete instanceof Wprus_Api_Delete ) {
			add_action( 'bp_core_pre_delete_account', array( $this, 'send_network_deletion' ), PHP_INT_MAX );
		}

		if ( ! $this->identity instanceof Wprus_Api_Identity ) {
			return;
		}

		add_action( 'bp_actions', array( $this, 'validate_settings_email' ), 9 );
		add_action( 'bp_core_signup_before_activate', array( $this, 'validate_new_activations' ), 10 );

		add_filter( 'bp_core_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
		add_filter( 'bp_core_validate_user_signup', array( $this, 'remember_signup' ), PHP_INT_MAX );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_wordpress_save' ), PHP_INT_MAX - 2, 4 );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_pending_account_creation' ), PHP_INT_MAX - 1, 4 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'validate_settings_api' ), PHP_INT_MAX, 3 );
		add_filter( 'bp_rest_members_pre_insert_value', array( $this, 'validate_member_api' ), PHP_INT_MAX );
	}

	/**
	 * Remember successful signup checks before BuddyBoss creates its pending user.
	 *
	 * @param array $result Validated BuddyBoss signup fields and errors.
	 * @return array Unchanged signup result.
	 */
	public function remember_signup( $result ) {

		if ( ! $result['errors']->has_errors() ) {
			$key = strtolower( preg_replace( '/\s+/', '', sanitize_user( $result['user_name'], true ) ) );

			$this->signups[ $key ] = sanitize_email( $result['user_email'] );
		}

		return $result;
	}

	/**
	 * Check approvals that will create accounts, without rejecting existing pending users.
	 *
	 * @param array $signup_ids Pending signup IDs selected for activation.
	 * @return void
	 */
	public function validate_new_activations( $signup_ids ) {
		$signups = BP_Signup::get( array( 'include' => $signup_ids ) );

		foreach ( $signups['signups'] as $signup ) {

			if ( ! username_exists( $signup->user_login ) ) {
				$this->validate_pending_activations( array( $signup->signup_id ) );
			}
		}
	}

	/**
	 * Collect the final password and profile after account activation.
	 *
	 * @param int    $user_id Activated account ID.
	 * @param string $key BuddyBoss activation key.
	 * @return void
	 */
	public function track_activation( $user_id, $key ) {

		if ( is_string( $key ) && '' !== $key ) {
			$user = get_userdata( $user_id );

			unset( $this->signups[ $user->user_login ] );

			$this->deferred_creations[ $user_id ] = true;

			$this->track_completed_user( $user_id );

			if ( $this->meta instanceof Wprus_Api_Meta ) {
				$keys = array();

				foreach ( $this->settings->get_sites( 'meta', 'outgoing' ) as $site ) {
					$keys = array_merge( $keys, $site['outgoing_meta'] );
				}

				foreach ( array_unique( $keys ) as $meta_key ) {

					foreach ( get_user_meta( $user_id, $meta_key, false ) as $index => $value ) {

						if ( 0 === $index ) {
							$this->meta->track_user_meta_update( null, $user_id, $meta_key, $value );
						} else {
							$this->meta->track_user_meta_add( null, $user_id, $meta_key, $value );
						}
					}
				}
			}
		}
	}

	/**
	 * Delay Create until BuddyBoss has set user_status; keep pending accounts local.
	 *
	 * @param bool   $allowed Earlier sending decision.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving address.
	 * @param array  $data Account fields.
	 * @return bool Whether sending is allowed.
	 */
	public function hold_pending_account( $allowed, $endpoint, $url, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The common filter supplies the receiving address before account fields.
		$user = get_user_by( 'login', $data['username'] ?? '' );

		if ( ! $allowed || ! $user ) {
			return $allowed;
		}

		if ( 'create' === $endpoint && $this->creating_user_id !== (int) $user->ID ) {
			$this->deferred_creations[ $user->ID ] = true;

			return false;
		}

		$pending = 2 === BP_Signup::check_user_status( $user->ID );

		return ! $pending;
	}

	/**
	 * Send Create only after signup processing leaves an active account.
	 *
	 * @return void
	 */
	public function send_activated_accounts() {

		if ( ! $this->create instanceof Wprus_Api_Create ) {
			return;
		}

		foreach ( $this->deferred_creations as $user_id => $unused ) {
			$user = get_userdata( $user_id );

			if ( ! $user || 2 === BP_Signup::check_user_status( $user_id ) ) {
				continue;
			}

			unset( $this->signups[ $user->user_login ], $this->deferred_creations[ $user_id ] );

			$this->completed_users[ $user->user_login ] = $user_id;

			$this->creating_user_id = (int) $user_id;

			try {
				$this->create->notify_remote( $user_id );
			} finally {
				$this->creating_user_id = 0;
			}
		}
	}

	/**
	 * Include the activated account's saved password in its delayed Create.
	 *
	 * @param array  $data Account fields.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving address.
	 * @return array Account fields with the final password when permitted.
	 */
	public function attach_creation_password( $data, $endpoint, $url ) {
		return 'create' === $endpoint ? $this->attach_saved_password( $data, 'update', $url ) : $data;
	}

	/**
	 * Check settings submissions and email confirmation before pending data is changed.
	 *
	 * @return void
	 */
	public function validate_settings_email() {

		if ( ! bp_is_settings_component() ) {
			return;
		}

		$user_id = bp_displayed_user_id();
		$user    = get_userdata( $user_id );
		$hash    = filter_input( INPUT_GET, 'verify_email_change' );
		$email   = '';

		if ( ! $user ) {
			return;
		}

		if ( is_string( $hash ) && bp_is_my_profile() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- BuddyBoss authorizes confirmation with the saved random hash.
			$pending = bp_get_user_meta( $user_id, 'pending_email_change', true );

			if ( is_array( $pending ) && isset( $pending['hash'], $pending['newemail'] ) && hash_equals( $pending['hash'], urldecode( sanitize_text_field( $hash ) ) ) ) {
				$email = trim( $pending['newemail'] );
			}
		} elseif ( bp_is_current_action( 'general' ) && bp_is_post_request() && null !== filter_input( INPUT_POST, 'submit' ) ) {
			$nonce = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce' ) );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must remain unchanged for verification.
			$password = (string) filter_input( INPUT_POST, 'pwd' );

			if ( wp_verify_nonce( $nonce, 'bp_settings_general' ) && ( is_super_admin() || wp_check_password( $password, $user->user_pass, $user_id ) ) ) {
				$this->settings_user_id = $user_id;
				$email                  = sanitize_email( (string) filter_input( INPUT_POST, 'email' ) );
			}
		}

		if ( ! is_email( $email ) ) {
			return;
		}

		$this->settings_user_id = $user_id;
		$error                  = $this->email_error( $user_id, $email );

		if ( $error ) {
			bp_core_add_message( $error->get_error_message(), 'error' );
			bp_core_redirect( trailingslashit( bp_core_get_user_domain( $user_id ) . bp_get_settings_slug() . '/general' ) );
		}
	}

	/**
	 * Check the account-settings API after its permissions check and before any writes.
	 *
	 * @param mixed           $response Earlier REST error or response.
	 * @param array           $handler Matched REST callback.
	 * @param WP_REST_Request $request Authorized request.
	 * @return mixed Earlier response or a public account error.
	 */
	public function validate_settings_api( $response, $handler, $request ) {

		if ( null !== $response || ! is_array( $handler['callback'] ) || ! $handler['callback'][0] instanceof BP_REST_Account_Settings_Options_Endpoint || 'update_item' !== $handler['callback'][1] || 'general' !== $request->get_param( 'nav' ) ) {
			return $response;
		}

		$fields = $request->get_param( 'fields' );
		$user   = wp_get_current_user();

		if ( ! is_array( $fields ) || ! $user->exists() || ( ! is_super_admin() && ! wp_check_password( $fields['current_password'] ?? '', $user->user_pass, $user->ID ) ) ) {
			return $response;
		}

		$this->settings_user_id = $user->ID;
		$email                  = sanitize_email( $fields['account_email'] ?? '' );

		return is_email( $email ) ? ( $this->email_error( $user->ID, $email ) ?? $response ) : $response;
	}

	/**
	 * Validate the members API's prepared fields before WordPress saves the account.
	 *
	 * @param stdClass|WP_Error $user Prepared user fields or earlier error.
	 * @return stdClass|WP_Error Accepted fields or public account error.
	 */
	public function validate_member_api( $user ) {

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		if ( ! empty( $user->ID ) ) {
			$this->settings_user_id = (int) $user->ID;

			return isset( $user->user_email ) ? ( $this->email_error( $user->ID, $user->user_email ) ?? $user ) : $user;
		}

		if ( ! isset( $user->user_login, $user->user_email ) ) {
			return $user;
		}

		$result = $this->check_registration_result( new WP_Error(), $user->user_login, $user->user_email );

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			return new WP_Error( $result->get_error_code(), $this->identity->get_public_error_message( $result ), array( 'status' => 409 ) );
		}

		$this->remember_signup(
			array(
				'user_name'  => $user->user_login,
				'user_email' => $user->user_email,
				'errors'     => new WP_Error(),
			)
		);

		return $user;
	}

	/**
	 * Stop rejected final fields when BuddyBoss would treat WP_Error as a successful save.
	 *
	 * @param array $data Prepared WordPress fields.
	 * @param bool  $update Whether this updates an account.
	 * @param int   $user_id Existing account ID.
	 * @param array $raw Fields originally passed to WordPress.
	 * @return array Accepted WordPress fields.
	 */
	public function validate_wordpress_save( $data, $update, $user_id, $raw ) {

		if ( $update ) {

			if ( $this->settings_user_id === (int) $user_id ) {
				$this->require_safe_email_change( $user_id, $data['user_email'] );
			}

			return $data;
		}

		$key = strtolower( preg_replace( '/\s+/', '', sanitize_user( $raw['user_login'] ?? '', true ) ) );

		if ( ! isset( $this->signups[ $key ] ) || ( $raw['user_email'] ?? '' ) !== $this->signups[ $key ] ) {
			return $data;
		}

		unset( $this->signups[ $key ] );

		$result = $this->check_registration_result( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			wp_die( esc_html( $this->identity->get_public_error_message( $result ) ), '', array( 'response' => 409 ) );
		}

		return $data;
	}

	/**
	 * Send only passwords actually saved by the account form or API.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress fields.
	 * @param array $raw Original wp_update_user() fields.
	 * @return void
	 */
	public function track_settings_password( $user_id, $data, $raw ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress supplies saved fields before the original input.

		if ( $this->settings_user_id === (int) $user_id && isset( $raw['user_pass'] ) ) {
			$this->schedule_password( $user_id, $raw['user_pass'] );
		}
	}

	/**
	 * Send a network deletion before BuddyBoss removes the account's data.
	 *
	 * @param int $user_id Account being deleted.
	 * @return void
	 */
	public function send_network_deletion( $user_id ) {

		if ( get_userdata( $user_id ) ) {
			$this->delete->notify_remote( $user_id, null );
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Return a public REST-compatible email error after checking connected sites.
	 *
	 * @param int    $user_id Account being updated.
	 * @param string $email Proposed email address.
	 * @return WP_Error|null Public error or no error.
	 */
	private function email_error( $user_id, $email ) {
		$result = $this->identity->check_email_change( $user_id, $email );

		return is_wp_error( $result ) ? new WP_Error( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ), array( 'status' => 409 ) ) : null;
	}
}
