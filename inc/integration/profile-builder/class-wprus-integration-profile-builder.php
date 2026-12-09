<?php
/**
 * Check Profile Builder accounts and synchronize completed email confirmations.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect Profile Builder's form checks and confirmed accounts to WPRUS. */
class Wprus_Integration_Profile_Builder {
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
	 * Register account checks and activation updates for Profile Builder.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->settings = $integration->settings;

		if ( ! is_plugin_active( 'profile-builder/index.php' ) ) {
			return;
		}

		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'wppb_activate_user', array( $this, 'track_activation' ), PHP_INT_MAX, 1 );

		add_filter( 'wprus_action_data', array( $this, 'attach_activation_password' ), PHP_INT_MAX, 3 );

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'wprus_validate_user_creation', array( $this, 'handle_social_creation_result' ), 10, 4 );

			add_filter( 'wppb_output_field_errors_filter', array( $this, 'validate_registration' ), PHP_INT_MAX, 4 );
			add_filter( 'wppb_check_form_field_default-e-mail', array( $this, 'validate_account_email' ), PHP_INT_MAX, 6 );
		}
	}

	/**
	 * Collect the completed account after email confirmation has saved its password.
	 *
	 * @param int $user_id Activated account ID.
	 * @return void
	 */
	public function track_activation( $user_id ) {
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
	 * Show Profile Builder Pro's normal error when Social Connect cannot create an account.
	 *
	 * @param string        $username Username WordPress is about to save.
	 * @param string        $email Email address WordPress is about to save.
	 * @param array         $data User fields WordPress is about to save.
	 * @param true|WP_Error $result WPRUS account availability result.
	 * @return void
	 */
	public function handle_social_creation_result( $username, $email, $data, $result ) {

		if (
			is_wp_error( $result ) &&
			(
				doing_action( 'wp_ajax_wppb_sc_handle_login_click' ) ||
				doing_action( 'wp_ajax_nopriv_wppb_sc_handle_login_click' )
			)
		) {
			wp_die( 'failed' );
		}
	}
}
