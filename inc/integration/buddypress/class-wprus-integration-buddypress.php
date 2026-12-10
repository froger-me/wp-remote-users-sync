<?php
/**
 * Check BuddyPress signups, activation passwords and account settings.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect BuddyPress account checks and completed activations to WPRUS. */
class Wprus_Integration_BuddyPress {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity
	 */
	private $identity;
	/**
	 * Shared user update sender.
	 *
	 * @var Wprus_Api_Update|null
	 */
	private $update;
	/**
	 * Shared password action sender.
	 *
	 * @var Wprus_Api_Password|null
	 */
	private $password;
	/**
	 * Connection settings shared with the request handlers.
	 *
	 * @var Wprus_Settings
	 */
	private $settings;
	/**
	 * Activated accounts waiting for their final password to be sent.
	 *
	 * @var array
	 */
	private $activated_users = array();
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
	 * Register signup checks, settings checks and completed activation handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->settings = $integration->settings;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'bp_core_activated_user', array( $this, 'track_activation' ), PHP_INT_MAX, 2 );
		add_action( 'bp_core_general_settings_after_save', array( $this, 'send_settings_password' ), PHP_INT_MAX );

		add_filter( 'wprus_action_data', array( $this, 'attach_activation_password' ), PHP_INT_MAX, 3 );

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'bp_actions', array( $this, 'validate_settings_email' ), 9 );

			add_filter( 'bp_core_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
		}
	}

	/**
	 * Collect the completed account after email confirmation has saved its password.
	 *
	 * @param int    $user_id Activated account ID.
	 * @param string $key BuddyPress activation key.
	 * @return void
	 */
	public function track_activation( $user_id, $key ) {

		// Other plugins also fire this action without a BuddyPress activation key.
		if ( ! is_string( $key ) || '' === $key ) {
			return;
		}

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return;
		}

		$this->activated_users[ $user->user_login ] = $user->ID;

		if ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user->ID );
		}

		add_action( 'shutdown', array( $this, 'send_activation_passwords' ), PHP_INT_MAX - 100 );
	}

	/**
	 * Send the confirmed password separately when account updates are disabled.
	 *
	 * @return void
	 */
	public function send_activation_passwords() {

		if ( ! $this->password instanceof Wprus_Api_Password ) {
			return;
		}

		foreach ( $this->settings->get_sites( 'password', 'outgoing' ) as $site ) {

			// An enabled account update already carries the same final password.
			if ( ! empty( $site['outgoing_actions']['update'] ) ) {
				continue;
			}

			foreach ( $this->activated_users as $username => $user_id ) {
				$this->password->fire_action( $site['url'], array( 'username' => $username ) );
			}
		}
	}

	/**
	 * Add the final saved password only to permitted activation requests.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving site's configured URL.
	 * @return array Account fields with an explicitly identified saved password hash.
	 */
	public function attach_activation_password( $data, $endpoint, $url ) {

		if ( ! in_array( $endpoint, array( 'update', 'password' ), true ) || ! isset( $data['username'], $this->activated_users[ $data['username'] ] ) ) {
			return $data;
		}

		// Never send the temporary password captured during activation.
		unset( $data['user_pass'] );

		$site = $this->settings->get_site( $url );
		$user = get_userdata( $this->activated_users[ $data['username'] ] );

		if ( $user && ! empty( $site['outgoing_actions']['password'] ) ) {
			$type = password_get_info( $user->user_pass )['algoName'];

			if ( str_starts_with( $user->user_pass, '$wp' ) ) {
				$type = 'wordpress-bcrypt';
			} elseif ( str_starts_with( $user->user_pass, '$P$' ) ) {
				$type = 'phpass';
			}

			if ( 'unknown' !== $type ) {
				$data['user_pass']           = $user->user_pass;
				$data['user_pass_is_hash']   = true;
				$data['user_pass_hash_type'] = $type;
			}
		}

		return $data;
	}

	/**
	 * Show connected-site errors in BuddyPress forms and signup API responses.
	 *
	 * @param array $result BuddyPress's validated username, email and WP_Error object.
	 * @return array Signup data with any connected-site error on the matching field.
	 */
	public function validate_signup( $result ) {

		if ( $result['errors']->has_errors() ) {
			return $result;
		}

		$errors = $this->identity->validate_registration( new WP_Error(), $result['user_name'], $result['user_email'] );

		if ( ! $result['errors']->has_errors() && $errors->has_errors() ) {
			$field = 'wprus_username_exists' === $errors->get_error_code() ? 'user_name' : 'user_email';

			$result['errors']->add( $field, $errors->get_error_message() );
		}

		return $result;
	}

	/**
	 * Check new email requests and confirmations before BuddyPress saves or clears pending data.
	 *
	 * @return void
	 */
	public function validate_settings_email() {

		if ( ! bp_is_settings_component() || ! bp_is_current_action( 'general' ) ) {
			return;
		}

		$user_id = bp_displayed_user_id();
		$user    = get_userdata( $user_id );
		$email   = '';

		if ( ! $user ) {
			return;
		}

		if ( isset( $_GET['verify_email_change'] ) && bp_is_my_profile() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- BuddyPress uses the pending change's random hash to verify this request.
			$pending = bp_get_user_meta( $user_id, 'pending_email_change', true );
			$hash    = sanitize_text_field( wp_unslash( $_GET['verify_email_change'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The saved random hash is checked below.

			if ( is_array( $pending ) && isset( $pending['hash'], $pending['newemail'] ) && hash_equals( $pending['hash'], urldecode( $hash ) ) ) {
				$email = trim( $pending['newemail'] );
			}
		} elseif ( bp_is_post_request() && isset( $_POST['submit'], $_POST['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bp_settings_general' ) ) {
			// BuddyPress validates the current password before accepting these account changes.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must remain unchanged for verification.
			$password = isset( $_POST['pwd'] ) ? wp_unslash( $_POST['pwd'] ) : '';

			if ( is_super_admin() || wp_check_password( $password, $user->user_pass, $user_id ) ) {
				$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
			}
		}

		if ( ! is_email( $email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			bp_core_add_message( $this->identity->get_public_error_message( $result, 'email_change' ), 'error' );
			bp_core_redirect( bp_displayed_user_url( bp_members_get_path_chunks( array( bp_get_settings_slug(), 'general' ) ) ) );
		}
	}

	/**
	 * Send a saved settings password even when outgoing account updates are disabled.
	 *
	 * @param int $user_id Account whose settings were saved.
	 * @return void
	 */
	public function send_settings_password( $user_id ) {

		if ( ! $this->password instanceof Wprus_Api_Password ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- BuddyPress has checked the settings nonce and saved the password before this action.
		$password = isset( $_POST['pass1'] ) ? wp_unslash( $_POST['pass1'] ) : '';
		$user     = get_userdata( $user_id );

		if ( $user && '' !== $password && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->password->schedule_shutdown( $user, $password );
		}
	}
}
