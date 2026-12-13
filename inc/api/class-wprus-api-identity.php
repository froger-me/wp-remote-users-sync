<?php
/**
 * Check user identities across connected sites before creating or changing accounts.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Handle remote identity checks and local registration validation. */
class Wprus_Api_Identity extends Wprus_Api_Abstract {
	/**
	 * Registration check results awaiting insertion, indexed by username and email.
	 *
	 * @var array
	 */
	private static $registration_check_results = array();
	/**
	 * Email checks awaiting an update of the same account and address.
	 *
	 * @var array
	 */
	private static $email_change_results = array();
	/**
	 * User IDs whose outgoing Create action must be skipped.
	 *
	 * @var array
	 */
	private static $blocked_creations = array();
	/**
	 * Original email for each user updated in this request.
	 *
	 * @var array
	 */
	private static $previous_emails = array();
	/**
	 * Exception handler installed before this class.
	 *
	 * @var callable|null
	 */
	private static $previous_exception_handler;
	/**
	 * Configured URL of the authenticated sender, or null during a local request.
	 *
	 * @var string|null
	 */
	private static $incoming_site;

	/**
	 * Set up identity checks that apply to both local and remote requests.
	 *
	 * @param string         $endpoint The endpoint name.
	 * @param Wprus_Settings $settings The connected-site settings.
	 * @param bool           $init_hooks Whether to register WordPress hooks.
	 */
	public function __construct( $endpoint, $settings, $init_hooks = false ) {
		parent::__construct( $endpoint, $settings, $init_hooks );

		if ( $init_hooks ) {
			add_filter( 'wprus_action_data', array( $this, 'attach_identity_email' ), PHP_INT_MAX, 3 );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'require_safe_email_change' ), PHP_INT_MAX, 3 );

			self::$previous_exception_handler = set_exception_handler( array( self::class, 'handle_uncaught_exception' ) );
		}
	}

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/** Whether the current user can manage other users. */
	public static function can_manage_users() {

		foreach ( array( 'manage_network_users', 'edit_users', 'add_users', 'create_users' ) as $capability ) {

			if ( current_user_can( $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current request blocked this user's outgoing Create action.
	 *
	 * @param int $user_id User ID to check.
	 * @return bool Whether Create should be skipped.
	 */
	public static function is_creation_blocked( $user_id ) {
		return ! empty( self::$blocked_creations[ $user_id ] );
	}

	/**
	 * Preserve the sender's identity when an action is queued.
	 *
	 * @param array  $data Outgoing action data.
	 * @param string $endpoint Action name.
	 * @return array Action data with the source email.
	 */
	public static function attach_source_identity( $data, $endpoint ) {

		if ( ! is_array( $data ) || ! isset( $data['username'] ) || 'identity' === $endpoint || isset( $data['identity_email'] ) ) {
			return $data;
		}

		$user = get_user_by( 'login', $data['username'] );

		if ( ! $user ) {
			return $data;
		}

		$data['identity_email'] = 'update' === $endpoint && isset( self::$previous_emails[ $user->ID ] )
			? self::$previous_emails[ $user->ID ]
			: $user->user_email;

		return $data;
	}

	/**
	 * Reject operations against an existing account with another identity.
	 *
	 * @param array  $data Incoming action data.
	 * @param string $endpoint Action name.
	 * @return bool Whether the account identity matches or does not exist locally.
	 */
	public static function verify_incoming_identity( $data, $endpoint ) {

		if ( ! is_array( $data ) || ! isset( $data['username'] ) || ! is_string( $data['username'] ) || '' === $data['username'] ) {
			return false;
		}

		$username = 'update' === $endpoint && array_key_exists( 'previous_username', $data ) ? $data['previous_username'] : $data['username'];

		if ( ! is_string( $username ) || '' === $username ) {
			return false;
		}

		$user = get_user_by( 'login', $username );

		if ( ! $user ) {
			return true;
		}

		return isset( $data['identity_email'] ) &&
			is_string( $data['identity_email'] ) &&
			'' !== $data['identity_email'] &&
			$user->user_login === $username &&
			0 === strcasecmp( $user->user_email, $data['identity_email'] );
	}

	/**
	 * Mark the authenticated incoming action while its handler runs.
	 *
	 * @param string|null $site_url Configured URL of the sender, or null when done.
	 */
	public static function set_incoming_site( $site_url ) {
		self::$incoming_site = $site_url;
	}

	/**
	 * Display a normal WordPress error page for uncaught creation failures.
	 *
	 * @param Throwable $exception Uncaught exception.
	 * @throws Throwable When no earlier exception handler exists.
	 */
	public static function handle_uncaught_exception( Throwable $exception ) {

		if ( $exception instanceof Wprus_Identity_Creation_Exception ) {
			wp_die(
				esc_html( $exception->getMessage() ),
				esc_html( apply_filters( 'wprus_identity_error_message', __( 'Account not created', 'wp-remote-users-sync' ), 'creation_error_title' ) ),
				array( 'response' => 409 )
			);

			return;
		}

		$previous_handler = self::$previous_exception_handler;

		if ( null !== $previous_handler ) {
			$previous_handler( $exception );

			return;
		}

		throw $exception;
	}

	/** Register validation for local WordPress registrations. */
	public function init_notification_hooks() {
		add_action( 'user_profile_update_errors', array( $this, 'validate_admin_registration' ), 10, 3 );
		add_action( 'user_register', array( $this, 'check_created_user' ), PHP_INT_MIN + 100, 1 );
		add_action( 'profile_update', array( $this, 'remember_previous_email' ), PHP_INT_MIN + 100, 2 );

		add_filter( 'rest_pre_insert_user', array( $this, 'validate_rest_registration' ), 10, 2 );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'require_validated_creation' ), PHP_INT_MAX, 4 );
		add_filter( 'registration_errors', array( $this, 'validate_registration' ), 10, 3 );
	}

	/** Answer an authenticated request with only username and email existence. */
	public function handle_notification() {
		$data = $this->get_data_post();

		if (
			! is_array( $data ) ||
			! isset( $data['username'], $data['user_email'], $data['base_url'] ) ||
			! is_string( $data['username'] ) ||
			'' === $data['username'] ||
			! is_string( $data['user_email'] ) ||
			! is_email( $data['user_email'] ) ||
			! is_string( $data['base_url'] ) ||
			! $this->settings->get_site( $data['base_url'] )
		) {
			wp_send_json_error( array( 'code' => 'invalid_identity_request' ), 400 );
		}

		wp_send_json_success(
			array(
				'username_exists' => (bool) username_exists( $data['username'] ),
				'email_exists'    => (bool) email_exists( $data['user_email'] ),
			)
		);
	}

	/**
	 * Check one connected site, rejecting unreliable replies.
	 *
	 * @param array  $site Connected-site settings.
	 * @param string $username Username to check.
	 * @param string $email Email address to check.
	 * @return array|WP_Error Existence results or an error.
	 */
	public function check_remote_site( $site, $username, $email ) {

		if ( ! is_array( $site ) || empty( $site['url'] ) ) {
			return new WP_Error( 'wprus_identity_unavailable' );
		}

		$token_info = $this->get_remote_token(
			array(
				'action'   => 'identity',
				'method'   => 'post',
				'base_url' => $site['url'],
			)
		);

		if ( ! $token_info || empty( $token_info['nonce'] ) ) {
			return new WP_Error( 'wprus_identity_unavailable' );
		}

		$response = wp_safe_remote_post(
			trailingslashit( $site['url'] ) . 'wprus/identity/',
			array(
				'timeout' => 5,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'wprusdata' => $this->encrypt_data(
							array(
								'username'   => $username,
								'user_email' => $email,
								'base_url'   => home_url(),
							)
						),
						'token'     => $token_info['nonce'],
					)
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'wprus_identity_unavailable' );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if (
			! is_array( $body ) ||
			! isset( $body['success'], $body['data'] ) ||
			true !== $body['success'] ||
			! is_array( $body['data'] ) ||
			! isset( $body['data']['username_exists'], $body['data']['email_exists'] ) ||
			! is_bool( $body['data']['username_exists'] ) ||
			! is_bool( $body['data']['email_exists'] )
		) {
			return new WP_Error( 'wprus_identity_unavailable' );
		}

		return $body['data'];
	}

	/**
	 * Check every connected site, regardless of its action settings.
	 *
	 * @param string $username Username to check.
	 * @param string $email Email address to check.
	 * @return true|WP_Error True when clear everywhere, or an error.
	 */
	public function check_remote_identity( $username, $email ) {

		foreach ( $this->settings->get_sites() as $site ) {
			$result = $this->check_remote_site( $site, $username, $email );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( $result['username_exists'] ) {
				return new WP_Error( 'wprus_username_exists' );
			}

			if ( $result['email_exists'] ) {
				return new WP_Error( 'wprus_email_exists' );
			}
		}

		return true;
	}

	/**
	 * Check a new address before it can become the account's identity on later requests.
	 *
	 * @param int    $user_id Account being updated.
	 * @param string $email Address about to be saved.
	 * @return true|WP_Error Whether the address can be saved.
	 */
	public function check_email_change( $user_id, $email ) {
		$user = get_userdata( $user_id );

		if ( ! $user || 0 === strcasecmp( $user->user_email, $email ) ) {
			return true;
		}

		$key = $this->build_email_change_check_key( $user_id, $email );

		if ( isset( self::$email_change_results[ $key ] ) ) {
			return self::$email_change_results[ $key ];
		}

		$result = true;

		foreach ( $this->settings->get_sites() as $site ) {

			// The sender has already made this change. Check the other sites this account can affect.
			if ( self::$incoming_site === $site['url'] || ! array_filter( $site['outgoing_actions'] ) ) {
				continue;
			}

			$checked = $this->check_remote_site( $site, $user->user_login, $email );

			if ( is_wp_error( $checked ) ) {
				$result = $checked;

				break;
			}

			if ( $checked['email_exists'] ) {
				$result = new WP_Error( 'wprus_email_exists' );

				break;
			}
		}

		self::$email_change_results[ $key ] = $result;

		return $result;
	}

	/**
	 * Stop WordPress before it writes a rejected email change.
	 *
	 * @param array    $data User fields ready to save.
	 * @param bool     $update Whether the account already exists.
	 * @param int|null $user_id Existing user ID.
	 * @return array User fields, or an empty array so WordPress returns an error.
	 */
	public function require_safe_email_change( $data, $update, $user_id ) {

		if ( ! $update || ! isset( $data['user_email'] ) ) {
			return $data;
		}

		$result = $this->check_email_change( $user_id, $data['user_email'] );
		$key    = $this->build_email_change_check_key( $user_id, $data['user_email'] );

		unset( self::$email_change_results[ $key ] );

		if ( is_wp_error( $result ) ) {
			Wprus_Logger::log(
				sprintf( 'Email change for user %d rejected: %s.', $user_id, $result->get_error_code() ),
				'alert',
				'db_log'
			);

			do_action( 'wprus_user_email_change_rejected', $user_id, $result, $data );

			return array();
		}

		return $data;
	}

	/**
	 * Validate a registration through WordPress's normal error handling.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Username being registered.
	 * @param string   $email Email address being registered.
	 * @return WP_Error Registration errors.
	 */
	public function validate_registration( $errors, $username, $email ) {

		if ( $errors->has_errors() || self::can_manage_users() ) {
			return $errors;
		}

		$result = $this->get_registration_check_result( $username, $email );

		if ( is_wp_error( $result ) ) {
			$errors->add( $result->get_error_code(), $this->get_public_error_message( $result ) );
		}

		return $errors;
	}

	/**
	 * Choose the public feedback for an account failure.
	 *
	 * @param WP_Error $error Account failure, optionally with its own public message.
	 * @param string   $context Either registration or email_change.
	 * @return string Message suitable for an account form.
	 */
	public function get_public_error_message( $error, $context = 'registration' ) {

		switch ( $error->get_error_code() ) {
			case 'wprus_username_exists':
				$type    = 'username_exists';
				$message = __( 'This username is already in use. Please choose another.', 'wp-remote-users-sync' );

				break;
			case 'wprus_email_exists':
				$type    = 'email_exists';
				$message = __( 'This email address is already in use.', 'wp-remote-users-sync' );

				break;
			default:
				$type    = 'email_change' === $context ? 'email_change_unavailable' : 'registration_unavailable';
				$message = 'email_change' === $context
					? __( 'We could not verify your new email address. Please try again later.', 'wp-remote-users-sync' )
					: __( 'We could not complete your registration right now. Please try again later.', 'wp-remote-users-sync' );
		}

		$provided_message = $error->get_error_message();

		if ( '' !== $provided_message ) {
			$message = $provided_message;
		}

		return apply_filters( 'wprus_identity_error_message', $message, $type );
	}

	/**
	 * Validate a user created from the WordPress administration screen.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param bool     $update Whether this is an existing account.
	 * @param WP_User  $user Proposed user data.
	 */
	public function validate_admin_registration( $errors, $update, $user ) {

		if ( ! $update ) {
			$this->validate_registration( $errors, $user->user_login, $user->user_email );
		}
	}

	/**
	 * Validate a user created through the WordPress REST API.
	 *
	 * @param WP_User|WP_Error $prepared_user Proposed user or earlier error.
	 * @param WP_REST_Request  $request The REST request.
	 * @return WP_User|WP_Error Proposed user or registration error.
	 */
	public function validate_rest_registration( $prepared_user, $request ) {

		if ( ! is_wp_error( $prepared_user ) && ! $request->get_param( 'id' ) ) {
			$errors = $this->validate_registration( new WP_Error(), $prepared_user->user_login, $prepared_user->user_email );

			if ( $errors->has_errors() ) {
				return $errors;
			}
		}

		return $prepared_user;
	}

	/**
	 * Check account availability before any local unprivileged user is inserted.
	 *
	 * @param array $data WordPress user fields after sanitizing.
	 * @param bool  $update Whether this is an existing account.
	 * @param int   $user_id Existing user ID, when updating.
	 * @param array $userdata Original user fields supplied to WordPress.
	 * @return array User fields when allowed, or empty fields after a handled rejection.
	 * @throws Wprus_Identity_Creation_Exception When a connected-site check fails.
	 */
	public function require_validated_creation( $data, $update, $user_id, $userdata ) {

		if ( $update || null !== self::$incoming_site || self::can_manage_users() ) {
			return $data;
		}

		$username       = isset( $data['user_login'] ) ? $data['user_login'] : '';
		$email          = isset( $data['user_email'] ) ? $data['user_email'] : '';
		$key            = $this->build_registration_check_key( $username, $email );
		$checked_result = $this->get_registration_check_result( $username, $email );

		unset( self::$registration_check_results[ $key ] );

		$result = apply_filters( 'wprus_validate_user_creation', $checked_result, $username, $email, $data );

		if ( true === $result ) {
			return $data;
		}

		if ( false === $result && has_action( 'wprus_user_creation_rejected' ) ) {
			do_action( 'wprus_user_creation_rejected', $username, $email, $data, $checked_result );

			return array();
		}

		if ( ! is_wp_error( $result ) ) {
			$result = new WP_Error( 'wprus_identity_unavailable' );
		}

		$code           = $result->get_error_code();
		$public_message = $this->get_public_error_message( $result );
		$reasons        = array(
			'wprus_username_exists'      => 'a connected site already uses this username',
			'wprus_email_exists'         => 'a connected site already uses this email address',
			'wprus_identity_unavailable' => 'a connected site could not be checked',
		);
		$error_data     = $result->get_error_data( $code );
		$reason         = is_array( $error_data ) ? ( $error_data['reason'] ?? '' ) : $error_data;

		if ( ! is_string( $reason ) || '' === trim( $reason ) ) {
			$reason = $reasons[ $code ] ?? 'the connected-site check failed';
		}

		$message = sprintf( 'WPRUS blocked account creation for "%s": %s (%s).', $username, $reason, $code );

		$this->log_creation_failure( $message );
		throw new Wprus_Identity_Creation_Exception( $public_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Check again after insertion and skip Create if the result is uncertain.
	 *
	 * @param int $user_id Newly created user's ID.
	 */
	public function check_created_user( $user_id ) {

		if ( null !== self::$incoming_site || self::can_manage_users() ) {
			return;
		}

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return;
		}

		$result = $this->check_remote_identity( $user->user_login, $user->user_email );

		if ( is_wp_error( $result ) ) {
			self::$blocked_creations[ $user_id ] = true;

			Wprus_Logger::log(
				sprintf( 'Outgoing Create action for user %d was skipped: %s.', $user_id, $result->get_error_code() ),
				'alert',
				'db_log'
			);
		}
	}

	/**
	 * Keep the email from before the first profile update in this request.
	 *
	 * @param int     $user_id Updated user's ID.
	 * @param WP_User $old_user_data User data before the update.
	 */
	public function remember_previous_email( $user_id, $old_user_data ) {

		if ( $old_user_data instanceof WP_User && ! isset( self::$previous_emails[ $user_id ] ) ) {
			self::$previous_emails[ $user_id ] = $old_user_data->user_email;
		}
	}

	/**
	 * Add the sender's identifying email to outgoing action data.
	 *
	 * @param array  $data Outgoing action data.
	 * @param string $endpoint Action name.
	 * @param string $url Connected-site URL.
	 * @return array Action data with the source email.
	 */
	public function attach_identity_email( $data, $endpoint, $url ) {
		return self::attach_source_identity( $data, $endpoint );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Reuse an earlier registration check for the same values until insertion.
	 *
	 * The check after account creation calls check_remote_identity() directly.
	 * It must contact connected sites again, even if an earlier check succeeded.
	 *
	 * @param string $username Username that WordPress will save.
	 * @param string $email Email address that WordPress will save.
	 * @return true|WP_Error Availability result for this registration.
	 */
	private function get_registration_check_result( $username, $email ) {
		$username = sanitize_user( (string) $username, true );
		$email    = sanitize_email( (string) $email );
		$key      = $this->build_registration_check_key( $username, $email );

		if ( ! isset( self::$registration_check_results[ $key ] ) ) {
			self::$registration_check_results[ $key ] = $this->check_remote_identity( $username, $email );
		}

		return self::$registration_check_results[ $key ];
	}

	/**
	 * Build a key for the saved check using the sanitized username and email.
	 *
	 * @param string $username Username supplied to WordPress.
	 * @param string $email Email address supplied to WordPress.
	 * @return string Key for the username and email being checked.
	 */
	private function build_registration_check_key( $username, $email ) {
		return wp_json_encode( array( sanitize_user( (string) $username, true ), sanitize_email( (string) $email ) ) );
	}

	/**
	 * Keep email checks separate for each account, site, address, and sender.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $email Proposed email address.
	 * @return string Key for the saved email check.
	 */
	private function build_email_change_check_key( $user_id, $email ) {
		return wp_json_encode( array( get_current_blog_id(), (int) $user_id, (string) $email, self::$incoming_site ) );
	}

	/**
	 * Log a failed account check even when its caller catches the exception.
	 *
	 * @param string $message Technical reason for the rejection.
	 */
	private function log_creation_failure( $message ) {
		Wprus_Logger::log( $message );
		Wprus_Logger::log( $message, 'alert', 'db_log' );
	}
}
