<?php
/**
 * Check Theme My Login accounts and synchronize their final saved passwords.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';

/** Connect Theme My Login's signup and password handling to WPRUS. */
class Wprus_Integration_Theme_My_Login extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;
	use Wprus_Integration_Registration;

	/**
	 * Users created while Theme My Login handles network activation.
	 *
	 * @var array
	 */
	private $network_users = array();
	/**
	 * Site whose WPRUS settings belong to this request.
	 *
	 * @var int
	 */
	private $registration_site_id;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register checks and completed registration handling.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		$this->registration_site_id = get_current_blog_id();

		add_action( 'register_new_user', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'wpmu_new_user', array( $this, 'remember_network_user' ) );

		add_filter( 'tml_ms_activation_redirect', array( $this, 'complete_network_activation' ), PHP_INT_MAX, 2 );

		if ( is_multisite() && $this->update instanceof Wprus_Api_Update ) {
			$this->replace_network_role_tracking( 'update', $this->update );

			add_action( 'wprus_after_init_notification_hooks', array( $this, 'replace_network_role_tracking' ), 10, 2 );
		}

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'wprus_after_init_notification_hooks', array( $this, 'replace_registration_check' ), 10, 2 );

			remove_filter( 'registration_errors', array( $this->identity, 'validate_registration' ), 10 );
			add_filter( 'registration_errors', array( $this, 'validate_registration' ), PHP_INT_MAX, 3 );
			add_filter( 'wpmu_validate_user_signup', array( $this, 'validate_signup' ), PHP_INT_MAX );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_network_account_creation' ), PHP_INT_MAX - 1, 2 );
		}
	}

	/**
	 * Replace the default callback after the identity API has registered its hooks.
	 *
	 * @param string             $endpoint API operation being initialized.
	 * @param Wprus_Api_Abstract $api API object registering its callbacks.
	 * @return void
	 */
	public function replace_registration_check( $endpoint, $api ) {

		if ( 'identity' === $endpoint && $api === $this->identity ) {
			remove_filter( 'registration_errors', array( $api, 'validate_registration' ), 10 );
		}
	}

	/**
	 * Check the site being changed before collecting network activation role updates.
	 *
	 * @param string             $endpoint API operation being initialized.
	 * @param Wprus_Api_Abstract $api API object registering its callbacks.
	 * @return void
	 */
	public function replace_network_role_tracking( $endpoint, $api ) {

		if ( 'update' !== $endpoint || $api !== $this->update ) {
			return;
		}

		foreach ( array( 'add_user_role', 'remove_user_role', 'set_user_role' ) as $hook ) {
			$priority = has_action( $hook, array( $api, 'track_updates' ) );

			if ( false !== $priority ) {
				remove_action( $hook, array( $api, 'track_updates' ), $priority );
				add_action( $hook, array( $this, 'track_network_role_change' ), $priority );
			}
		}
	}

	/**
	 * Keep a new site's administrator role from being sent as an account change elsewhere.
	 *
	 * @param int $user_id Account whose role changed.
	 * @return void
	 */
	public function track_network_role_change( $user_id ) {

		if ( ! tml_is_action( 'activate' ) || get_current_blog_id() === $this->registration_site_id ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Run WordPress's registration check once with the username TML will save.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Submitted username, which TML may replace with the email.
	 * @param string   $email Submitted email address.
	 * @return WP_Error Registration errors for the final username.
	 */
	public function validate_registration( $errors, $username, $email ) {
		$username = tml_set_user_login( $username );

		if ( ! tml_is_action() ) {
			return $this->identity->validate_registration( $errors, $username, $email );
		}

		$errors = $this->check_registration( $errors, $username, $email );

		return tml_is_email_registration_type() ? $this->use_email_registration_message( $errors ) : $errors;
	}

	/**
	 * Check availability before a network signup is saved for activation.
	 *
	 * @param array $result WordPress signup fields and errors.
	 * @return array Signup fields with any connected-site errors.
	 */
	public function validate_signup( $result ) {

		if ( ! tml_is_action( 'signup' ) ) {
			return $result;
		}

		$result['errors'] = $this->check_registration( $result['errors'], $result['user_name'], $result['user_email'] );

		if ( tml_is_email_registration_type() ) {
			$result['errors'] = $this->use_email_registration_message( $result['errors'] );
		}

		return $result;
	}

	/**
	 * Check final account fields before a network activation creates its user.
	 *
	 * @param array $data WordPress user fields ready to save.
	 * @param bool  $update Whether an existing account is being updated.
	 * @return array Unchanged account fields after successful validation.
	 * @throws Wprus_Identity_Creation_Exception When the account is rejected.
	 */
	public function validate_network_account_creation( $data, $update ) {

		if ( $update || ! is_multisite() || ! tml_is_action( 'activate' ) ) {
			return $data;
		}

		$errors = $this->check_registration( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( tml_is_email_registration_type() ) {
			$errors = $this->use_email_registration_message( $errors );
		}

		if ( $errors->has_errors() ) {
			throw new Wprus_Identity_Creation_Exception( $errors->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $data;
	}

	/**
	 * Distinguish new accounts from existing users activating another site.
	 *
	 * @param int $user_id Newly created network user ID.
	 * @return void
	 */
	public function remember_network_user( $user_id ) {

		if ( tml_is_action( 'activate' ) ) {
			$this->network_users[ $user_id ] = true;
		}
	}

	/**
	 * Collect the completed account after successful user or site activation.
	 *
	 * @param string|null $redirect Theme My Login's chosen destination.
	 * @param int         $user_id Activated account ID.
	 * @return string|null Unchanged destination.
	 */
	public function complete_network_activation( $redirect, $user_id ) {

		if ( isset( $this->network_users[ $user_id ] ) ) {
			$this->track_completed_user( $user_id );

			unset( $this->network_users[ $user_id ] );
		}

		return $redirect;
	}
}
