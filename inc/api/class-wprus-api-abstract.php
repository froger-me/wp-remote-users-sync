<?php
/**
 * Shared request handling for the plugin's remote user actions.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Provide the transport and authorization used by remote action handlers. */
abstract class Wprus_Api_Abstract {
	const TOKEN_EXPIRY_BUFFER = MINUTE_IN_SECONDS / 2;

	/**
	 * The encryption settings.
	 *
	 * @var array
	 */
	protected static $encryption_settings;
	/**
	 * The browser support settings.
	 *
	 * @var array
	 */
	protected static $browser_support_settings;
	/**
	 * The whitelist of IP ranges.
	 *
	 * @var array
	 */
	protected static $ip_whitelist;
	/**
	 * The settings class.
	 *
	 * @var string
	 */
	protected static $settings_class;
	/**
	 * Whether the token can be requested - used to retry if failed first.
	 *
	 * @var bool
	 */
	protected static $can_request_token = true;

	/**
	 * The settings object.
	 *
	 * @var Wprus_Settings|mixed
	 */
	protected $settings;
	/**
	 * The request method, or an empty string for unsupported methods.
	 *
	 * @var string
	 */
	protected $method;
	/**
	 * The endpoint key.
	 *
	 * @var string
	 */
	protected $endpoint;
	/**
	 * The data received from remote sites.
	 *
	 * @var array
	 */
	protected $data;
	/**
	 * Encrypted message and token from the request's single permitted source.
	 *
	 * @var array
	 */
	protected $request_fields = array();
	/**
	 * HTTP status to use when an action returns false.
	 *
	 * @var int
	 */
	protected $response_status = 422;
	/**
	 * Error returned when an action fails.
	 *
	 * @var array
	 */
	protected $response_error = array();
	/**
	 * The user ID used to save and fire async actions.
	 *
	 * @var int
	 */
	protected $async_user_id;
	/**
	 * Whether the current request is received from a website.
	 *
	 * @var bool
	 */
	protected $doing_remote_action = false;
	/**
	 * The list of async actions to add to the footer.
	 *
	 * @var array
	 */
	protected $async_actions;
	/**
	 * The role handler object.
	 *
	 * @var Wprus_Api_Role|mixed
	 */
	protected $role_handler;
	/**
	 * The password handler object.
	 *
	 * @var Wprus_Api_Password|mixed
	 */
	protected $password_handler;
	/**
	 * Whether the current action is authorized
	 *
	 * @var bool
	 */
	protected $is_authorized_remote;

	/**
	 * Constructor
	 *
	 * @param string               $endpoint The endpoint key of the current instance.
	 * @param Wprus_Settings|mixed $settings The settings object.
	 * @param bool                 $init_hooks Whether to add WordPress action and filter hooks on object creation ; default `false`.
	 */
	public function __construct( $endpoint, $settings, $init_hooks = false ) {
		$this->endpoint            = $endpoint;
		$this->settings            = $settings;
		$this->doing_remote_action = self::is_doing_remote_action();
		$this->async_actions       = array();

		$this->init();
		$this->init_data();

		if ( $init_hooks ) {

			if ( $this->doing_remote_action ) {
				add_action( 'init', array( $this, 'init_remote_hooks_authorization' ), PHP_INT_MIN + 100, 0 );
				add_action( 'init', array( $this, 'init_remote_hooks' ), PHP_INT_MIN + 100, 0 );
			} else {
				add_action( 'init', array( $this, 'init_local_hooks' ), PHP_INT_MIN + 100, 0 );

				if ( $this->has_async_actions() ) {

					if ( ! has_action( 'init', array( $this, 'set_pending_async_actions_user_id' ) ) ) {
						add_action( 'init', array( $this, 'set_pending_async_actions_user_id' ), PHP_INT_MIN + 100, 0 );
					}

					add_action( 'init', array( $this, 'init_async_hooks' ), PHP_INT_MIN + 100, 0 );
				}
			}

			add_filter( 'wprus_wp_endpoints', array( $this, 'add_action_endpoints' ), 10, 1 );
		}
	}

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Determine whether the current request is received from a remote website.
	 *
	 * @return bool whether the current request comes from a remote site
	 */
	public static function is_doing_remote_action() {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		return strpos( $request_uri, '/wprus/' ) !== false;
	}

	/**
	 * Encrypt data to be sent to remote sites
	 *
	 * @param mixed $data The data to encrypt.
	 * @return string|false Encrypted bundle, or false on failure.
	 */
	public function encrypt_data( $data ) {
		$bundle = Wprus_Crypto::encrypt(
			wp_json_encode( $data, JSON_UNESCAPED_UNICODE ),
			self::$encryption_settings['aes_key'],
			self::$encryption_settings['hmac_key']
		);

		return $bundle;
	}

	/**
	 * Decrypt data received from remote sites
	 *
	 * @param string $bundle The bundle to decrypt.
	 * @return mixed The decrypted data
	 */
	public function decrypt_data( $bundle ) {
		$data    = false;
		$payload = false;

		try {
			$payload = Wprus_Crypto::decrypt(
				$bundle,
				self::$encryption_settings['aes_key'],
				self::$encryption_settings['hmac_key']
			);
		} catch ( Exception $e ) {
			Wprus_Logger::log( 'Could not decrypt data: ' . $e->getMessage(), 'alert', 'db_log' );
		}

		if ( $payload ) {
			$data = json_decode( $payload, true );
		} else {
			Wprus_Logger::log( __( 'Could not decrypt data: invalid bundle.', 'wp-remote-users-sync' ) );
		}

		return $data;
	}

	/**
	 * Initialise the current API endpoint with its configuration
	 *
	 * @return void No value is returned.
	 */
	public function init() {
		self::$settings_class = get_class( $this->settings );

		if ( ! isset( self::$encryption_settings ) ) {
			self::$encryption_settings = self::$settings_class::get_option( 'encryption' );
		}

		if ( ! isset( self::$browser_support_settings ) ) {
			self::$browser_support_settings = self::$settings_class::get_option( 'browser_support' );
		}

		if ( ! isset( self::$ip_whitelist ) ) {
			$ip_whitelist = self::$settings_class::get_option( 'ip_whitelist' );

			if ( ! empty( $ip_whitelist ) ) {
				$ip_whitelist       = array_filter( array_map( 'trim', explode( "\n", $ip_whitelist ) ) );
				self::$ip_whitelist = array_map(
					function ( $ip ) {

						return preg_match( '/\//', $ip ) ? $ip : $ip . '/32';
					},
					$ip_whitelist
				);
			} else {
				self::$ip_whitelist = false;
			}
		}
	}

	/**
	 * Handle notifications from remote websites when an action is triggered
	 *
	 * @return null No action in the base implementation.
	 */
	public function handle_notification() {
		return null;
	}

	/**
	 * Initialize the hooks to trigger when the action is triggered
	 *
	 * @return void No value is returned.
	 */
	public function init_notification_hooks() { }

	/**
	 * Handle request for security tokens and reply with JSON data
	 *
	 * @return void No value is returned.
	 */
	public function handle_token_request() {
		$this->check_request_format( 'token' );

		$data          = $this->get_data();
		$token_info    = false;
		$valid_request =
			isset( $data['base_url'], $data['method'] ) &&
			is_string( $data['base_url'] ) &&
			'' !== $data['base_url'] &&
			is_string( $data['action'] ?? '' ) &&
			in_array( $data['method'], array( 'get', 'post' ), true );

		if ( $valid_request && 'get' === $data['method'] ) {
			$valid_request =
				in_array( $data['action'] ?? '', array( 'login', 'logout' ), true ) &&
				is_string( $data['bundle_hash'] ?? null ) &&
				1 === preg_match( '/^[a-f0-9]{64}$/D', $data['bundle_hash'] );

			if ( $valid_request ) {
				$token_info = Wprus_Nonce::create_nonce( true, browser: $data );
			}
		} elseif ( $valid_request ) {
			$valid_request = 'login' !== ( $data['action'] ?? '' ) && ! array_key_exists( 'bundle_hash', $data );

			if ( $valid_request ) {
				$token_info = Wprus_Nonce::create_nonce( true );
			}
		}

		if ( $token_info ) {
			$action_label   = isset( $data['action'] ) ? $data['action'] : __( 'Token', 'wp-remote-users-sync' );
			$settings_class = self::$settings_class;
			$class_vars     = get_class_vars( $settings_class );

			if ( isset( $class_vars['actions'][ $action_label ] ) ) {
				$action_label = $class_vars['actions'][ $action_label ];
			}

			Wprus_Logger::log(
				// translators: %1$s is the remote site ; %2$s is the action.
				sprintf( __( 'Token created: site %1$s - action "%2$s"', 'wp-remote-users-sync' ), $data['base_url'], $action_label ),
				'info',
				'db_log'
			);
			wp_send_json( $token_info );
		}

		Wprus_Logger::log( __( 'Failed to create token - invalid payload', 'wp-remote-users-sync' ), 'alert', 'db_log' );

		wp_send_json_error( array( 'code' => $valid_request ? 'token_creation_failed' : 'invalid_token_request' ), $valid_request ? 500 : 400 );
	}

	/**
	 * Inititialise WordPress action hooks to process remote sites requests
	 *
	 * @return void No value is returned.
	 */
	public function init_remote_hooks() {
		add_action( 'wprus_api_' . $this->endpoint, array( $this, 'handle_request' ), 10, 0 );
		add_action( 'wprus_api_token', array( $this, 'handle_token_request' ), 10, 0 );
	}

	/**
	 * Inititialise WordPress action hooks to authorise remote sites requests
	 *
	 * @return void No value is returned.
	 */
	public function init_remote_hooks_authorization() {
		add_action( 'wprus_api_' . $this->endpoint, array( $this, 'authorize_notification' ), 5, 0 );
	}

	/**
	 * Inititialise the endpoint's role handler object
	 *
	 * @param Wprus_Api_Role $role_api Handler for incoming role changes.
	 * @return void No value is returned.
	 */
	public function init_role_handler( $role_api ) {
		$this->role_handler = $role_api;
	}

	/**
	 * Inititialise the endpoint's password handler object
	 *
	 * @param Wprus_Api_Password $password_api Handler for incoming passwords.
	 * @return void No value is returned.
	 */
	public function init_password_handler( $password_api ) {
		$this->password_handler = $password_api;
	}

	/**
	 * Process a remote site request
	 *
	 * @return void No value is returned.
	 */
	public function handle_request() {
		$this->response_status = 422;
		$this->response_error  = array();
		$data                  = $this->get_data();
		$is_remote_post        = $this->doing_remote_action && 'post' === $this->method;

		if (
			! in_array( $this->endpoint, array( 'identity', 'admin' ), true ) &&
			! $data
		) {

			if ( $is_remote_post ) {
				$this->set_response_error( 'invalid_' . $this->endpoint . '_request', 400 );
				$this->send_response( false, 400 );
			} else {
				status_header( 400 );
			}
		} elseif (
			! in_array( $this->endpoint, array( 'identity', 'admin' ), true ) &&
			! Wprus_Api_Identity::verify_incoming_identity( $data, $this->endpoint )
		) {
			Wprus_Logger::log(
				sprintf( 'Incoming %s action rejected: user identity mismatch.', $this->endpoint ),
				'alert',
				'db_log'
			);

			if ( $is_remote_post ) {
				$this->set_response_error( 'identity_mismatch', 409 );
				$this->send_response( false, 409 );
			} else {
				status_header( 409 );
			}
		} elseif ( method_exists( $this, 'handle_notification' ) ) {
			$site = isset( $data['base_url'] ) && is_string( $data['base_url'] ) ? $this->settings->get_site( $data['base_url'] ) : false;

			do_action( 'wprus_before_handle_action_notification', $this->endpoint, $data );
			Wprus_Api_Identity::set_incoming_site( $site['url'] ?? null );

			try {
				$result = $this->handle_notification();
			} finally {
				Wprus_Api_Identity::set_incoming_site( null );
			}

			do_action( 'wprus_after_handle_action_notification', $this->endpoint, $data, $result );

			if ( $this->needs_redirect() ) {
				$url = isset( $data['callback_url'] ) ? $data['callback_url'] : home_url();

				wp_redirect( $url, 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect

				exit();
			}

			add_filter( 'wprus_api_needs_redirect', array( $this, 'needs_redirect' ), 10, 0 );

			if ( $is_remote_post ) {
				$this->send_response( $result );
			} elseif ( $this->doing_remote_action ) {
				status_header( $this->get_response_status( $result ) );
			}
		}
	}

	/**
	 * Authorise or deny a remote site request
	 *
	 * @return void No value is returned.
	 */
	public function authorize_notification() {
		$this->check_request_format( $this->endpoint );

		$token                = $this->request_fields['token'] ?? null;
		$is_authorized_remote = false;
		$error_code           = 'method_not_allowed';
		$origin               = false;
		$remote_data          = $this->get_data();
		$remote_addr          = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		if ( isset( $remote_data['base_url'] ) ) {
			$origin = $remote_data['base_url'];
		}

		$browser = null;

		if ( 'get' === $this->method ) {
			$browser = array(
				'action'      => $this->endpoint,
				'bundle_hash' => $remote_data ? hash( 'sha256', $this->request_fields['wprusdata'] ) : null,
			);
		}

		if ( ! Wprus_Nonce::validate_nonce( $token, $browser ) ) {
			$error_code = 'invalid_token';
			$message    = __( 'Unauthorized access (invalid token)', 'wp-remote-users-sync' );
		} else {

			if ( 'get' === $this->method ) {
				$is_authorized_remote = true;
			} elseif ( 'post' === $this->method ) {

				if ( self::$ip_whitelist ) {

					foreach ( self::$ip_whitelist as $range ) {

						if ( $this->cidr_match( $remote_addr, $range ) ) {
							$is_authorized_remote = true;

							break;
						}
					}
				} else {
					$is_authorized_remote = true;
				}
			}

			$is_authorized_remote = apply_filters(
				'wprus_is_authorized_remote',
				$is_authorized_remote,
				$this->method,
				$remote_addr,
				self::$ip_whitelist
			);

			if ( $is_authorized_remote ) {
				$message = __( 'Access granted', 'wp-remote-users-sync' );
			} elseif ( 'post' === $this->method && self::$ip_whitelist ) {
				$error_code = 'ip_not_allowed';
				// translators: %s is the remote IP address.
				$message = sprintf( __( 'Unauthorized access (invalid remote IP address %s)', 'wp-remote-users-sync' ), $remote_addr );
			} else {
				$error_code = 'method_not_allowed';
				$message    = __( 'Unauthorized access (invalid method)', 'wp-remote-users-sync' );
			}
		}

		$message                   .= ( $origin ) ? ' - ' . $origin : '';
		$log_type                   = ( $is_authorized_remote ) ? 'success' : 'alert';
		$this->is_authorized_remote = $is_authorized_remote;

		Wprus_Logger::log( $message, $log_type, 'db_log' );

		if ( ! $is_authorized_remote ) {
			do_action( 'wprus_unauthorized_access', $this->endpoint, $remote_data, $token, $this );

			if ( 'post' === $this->method ) {
				wp_send_json_error(
					array(
						'code'    => $error_code,
						'message' => __( 'The remote website encountered the following error: ', 'wp-remote-users-sync' ) . $message,
					),
					403
				);
			} elseif ( $this->needs_redirect() ) {
				wp_redirect( isset( $remote_data['callback_url'] ) ? $remote_data['callback_url'] : home_url(), 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect

				exit();
			} else {
				status_header( 403 );

				exit();
			}
		}

		do_action( 'wprus_authorized_access', $this->endpoint, $remote_data, $token, $this );
	}

	/**
	 * Inititialise WordPress action hooks to send requests to remote sites
	 *
	 * @return void No value is returned.
	 */
	public function init_local_hooks() {
		$init_notification_hooks = apply_filters( 'wprus_init_notification_hooks', true );

		if ( ! $init_notification_hooks ) {
			return;
		}

		if ( method_exists( $this, 'init_notification_hooks' ) ) {
			do_action( 'wprus_before_init_notification_hooks', $this->endpoint, $this );
			$this->init_notification_hooks();
			do_action( 'wprus_after_init_notification_hooks', $this->endpoint, $this );
		}
	}

	/**
	 * Inititialise WordPress action hooks used to process redirected async actions
	 *
	 * @return void No value is returned.
	 */
	public function init_async_redirect_hooks() {

		if ( ! $this->is_silent_async_action_redirect() ) {

			if ( ! has_action( 'wp_head', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'wp_head', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}

			if ( ! has_action( 'admin_head', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'admin_head', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}

			if ( ! has_action( 'login_head', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'login_head', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}
		} else {
			$this->init_silent_async_redirect_hooks();
		}
	}

	/**
	 * Inititialise WordPress action hooks used to process async actions
	 *
	 * @return void No value is returned.
	 */
	public function init_async_hooks() {
		$init_notification_hooks = apply_filters( 'wprus_init_notification_hooks', true );

		if ( ! $init_notification_hooks ) {
			return;
		}

		if ( ! $this->needs_redirect() ) {

			if ( ! has_action( 'wp_footer', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'wp_footer', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}

			if ( ! has_action( 'admin_footer', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'admin_footer', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}

			if ( ! has_action( 'login_footer', array( $this, 'fire_async_actions' ) ) ) {
				add_action( 'login_footer', array( $this, 'fire_async_actions' ), PHP_INT_MIN + 100, 0 );
			}
		} else {
			$this->init_async_redirect_hooks();
		}

		if ( ! has_action( 'shutdown', array( $this, 'save_async_actions' ) ) ) {
			add_action( 'shutdown', array( $this, 'save_async_actions' ), 10, 0 );
		}
	}

	/**
	 * Inititialise WordPress action hooks used to process silent redirected async actions
	 *
	 * @return void No value is returned.
	 */
	public function init_silent_async_redirect_hooks() {}

	/**
	 * Determine whether the endpoint can handle async actions.
	 *
	 * @return bool whether the endpoint can handle async actions
	 */
	public function has_async_actions() {
		return false;
	}

	/**
	 * Determines wether the endpoint needs to redirect the current page
	 *
	 * @return bool wether the endpoint needs to redirect the current page
	 */
	public function needs_redirect() {
		return false;
	}

	/**
	 * Determines wether the endpoint redirections need to be silent or output content
	 *
	 * @return bool wether the endpoint redirections need to be silent or output content
	 */
	public function is_silent_async_action_redirect() {
		return false;
	}

	/**
	 * Read one encrypted message from the source selected by the request method.
	 *
	 * @return void No value is returned.
	 */
	public function init_data() {
		$this->method = match ( $_SERVER['REQUEST_METHOD'] ?? '' ) {
			'GET'   => 'get',
			'POST'  => 'post',
			default => '',
		};

		$this->request_fields = array();
		$this->data           = array();

		if ( 'get' === $this->method ) {
			$this->request_fields = array(
				'wprusdata' => filter_input( INPUT_GET, 'wprusdata', FILTER_UNSAFE_RAW ),
				'token'     => filter_input( INPUT_GET, 'token', FILTER_UNSAFE_RAW ),
			);
		} elseif ( 'post' === $this->method ) {
			$content_type = explode( ';', sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ?? '' ) ) )[0];

			if ( 'application/json' === strtolower( trim( $content_type ) ) ) {
				$decoded = json_decode( file_get_contents( 'php://input' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the incoming HTTP request.

				if ( is_array( $decoded ) ) {
					$this->request_fields = $decoded;
				}
			}
		}

		$bundle = $this->request_fields['wprusdata'] ?? null;

		if ( is_string( $bundle ) && '' !== $bundle ) {
			$this->data[ $this->method ] = $this->decrypt_data( $bundle );
		}
	}

	/**
	 * Add endpoint entries to a list of endpoints
	 *
	 * @param array $endpoints The list of endpoints.
	 * @return array The list of endpoints
	 */
	public function add_action_endpoints( $endpoints ) {
		return array_merge( $endpoints, $this->get_endpoints() );
	}

	/**
	 * Get the site information where the specified endpoint is active for the specify direction
	 *
	 * @param string $endpoint The endpoints key.
	 * @param string $site_url The URL of the site ; `false` will use the URL of the local site.
	 * @param string $direction The direction for which the endpoint is active - 'incoming' or 'outgoing' ; 'incoming by default'.
	 * @return array|bool The site information ; `false` if no corresponding site information
	 */
	public function get_active_site_for_action( $endpoint, $site_url = false, $direction = 'incoming' ) {
		$site_url = ( $site_url ) ? $site_url : get_option( 'home' );

		return $this->settings->get_site( $site_url, $endpoint, $direction );
	}

	/**
	 * Persist the user ID used to save and fire async actions.
	 *
	 * @return void No value is returned.
	 */
	public function set_pending_async_actions_user_id() {

		if ( 0 !== get_current_user_id() ) {
			$this->async_user_id = get_current_user_id();

			$this->setcookie(
				'wprus_user_pending_async_actions',
				bin2hex( $this->encrypt_data( get_current_user_id() ) )
			);
		}
	}

	/**
	 * Add async action to the list of async actions to add to the footer
	 *
	 * @param string $url  Remote site URL.
	 * @param array  $data Action data to send.
	 * @return void No value is returned.
	 */
	public function add_async_action( $url, $data ) {
		$data             = Wprus_Api_Identity::attach_source_identity( $data, $this->endpoint );
		$data['base_url'] = get_option( 'home' );
		$data['url']      = $url;

		$this->async_actions[] = $data;
	}

	/**
	 * Persist the list of async actions to add to the footer
	 *
	 * @return void No value is returned.
	 */
	public function save_async_actions() {

		if ( ! empty( $this->async_actions ) && $this->async_user_id ) {
			update_user_meta(
				$this->async_user_id,
				'wprus_' . $this->endpoint . '_pending_async_actions',
				$this->async_actions
			);
		}
	}

	/**
	 * Fire the async actions
	 *
	 * @return void No value is returned.
	 */
	public function fire_async_actions() {
		$location_headers = preg_grep( '/^Location:/i', headers_list() );

		if ( ! empty( $location_headers ) ) {
			return;
		}

		if ( ! empty( $this->async_actions ) ) {
			$user_id = get_current_user_id() ? get_current_user_id() : $this->async_user_id;
			$actions = $this->async_actions;
		} else {

			if ( is_user_logged_in() ) {
				$user_id = get_current_user_id();
			} else {
				$cookie  = filter_input( INPUT_COOKIE, 'wprus_user_pending_async_actions' );
				$user_id = ( $cookie ) ? $this->decrypt_data( hex2bin( $cookie ) ) : false;
			}

			$user    = ( $user_id ) ? get_user_by( 'ID', $user_id ) : false;
			$actions = ( $user ) ? get_user_meta( $user->ID, 'wprus_' . $this->endpoint . '_pending_async_actions', true ) : false;
		}

		if ( $actions && $user_id ) {
			do_action( 'wprus_before_firing_async_actions', $this->endpoint, $actions, $user_id );

			if ( $this->needs_redirect() ) {
				$this->do_async_actions_redirect( $actions, $user_id );
				do_action( 'wprus_after_firing_async_actions', $this->endpoint, $actions, $user_id );

				exit();
			} else {
				$this->print_async_actions_markup( $actions, $user_id );
				do_action( 'wprus_after_firing_async_actions', $this->endpoint, $actions, $user_id );
			}
		}
	}

	/**
	 * Fire a sync action
	 *
	 * @param string $url The remote website's URL.
	 * @param mixed  $data The data to send.
	 * @param bool   $blocking whether the request needs to wait for a response - default `false`.
	 * @param int    $timeout the maximum time to wait for a response in seconds - default `1`.
	 * @param string $endpoint the endpoint to send the request to - default `null` ; will use the $endpoint attribute value of the instance.
	 * @return array Response data
	 */
	public function fire_action( $url, $data, $blocking = false, $timeout = 1, $endpoint = null ) {
		$endpoint = $endpoint ? $endpoint : $this->endpoint;

		if ( ! apply_filters( 'wprus_allow_outgoing_action', true, $endpoint, $url, $data ) ) {
			return array(
				'headers'          => array(),
				'response_code'    => 0,
				'response_message' => '',
				'body'             => '',
			);
		}

		$data['base_url'] = get_option( 'home' );
		$timeout          = apply_filters( 'wprus_fire_action_timeout', $timeout, $endpoint, $url, $blocking );

		do_action( 'wprus_before_firing_action', $endpoint, $url, $data );

		$data  = apply_filters( 'wprus_action_data', $data, $endpoint, $url );
		$token = $this->get_token( $url, $data['username'] );

		if ( false === $token ) {
			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the username; %2$s is the action; %3$s is the remote site URL.
					__( 'Could not obtain a token for username "%1$s"; action "%2$s" was not sent to %3$s.', 'wp-remote-users-sync' ),
					$data['username'],
					$endpoint,
					$url
				),
				'warning',
				'db_log'
			);

			return array(
				'headers'          => array(),
				'response_code'    => 0,
				'response_message' => __( 'Action not sent because a security token could not be obtained.', 'wp-remote-users-sync' ),
				'body'             => '',
			);
		}

		$body     = array(
			'wprusdata' => $this->encrypt_data( $data ),
			'token'     => $token,
		);
		$response = wp_safe_remote_post(
			trailingslashit( $url ) . 'wprus/' . trailingslashit( $endpoint ),
			array(
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( $body ),
				'blocking' => $blocking,
				'compress' => true,
				'timeout'  => $timeout,
			)
		);
		$headers  = wp_remote_retrieve_headers( $response );

		if ( ! empty( $headers ) ) {
			$headers = $headers->getAll();
		}

		do_action( 'wprus_after_firing_action', $endpoint, $url, $data, $response );

		return array(
			'headers'          => $headers,
			'response_code'    => wp_remote_retrieve_response_code( $response ),
			'response_message' => wp_remote_retrieve_response_message( $response ),
			'body'             => wp_remote_retrieve_body( $response ),
		);
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Encrypt once so the token covers exactly what the browser will send.
	 *
	 * @param string $url Receiving site.
	 * @param array  $data Browser action after applying outgoing filters.
	 * @return array|false Encoded query values or false if no token was issued.
	 */
	protected function get_browser_query( $url, $data ) {
		$bundle = $this->encrypt_data( $data );

		if ( ! $bundle || ! get_user_by( 'login', $data['username'] ) ) {
			return false;
		}

		$token = $this->get_remote_token(
			array(
				'action'      => $this->endpoint,
				'method'      => 'get',
				'base_url'    => $url,
				'bundle_hash' => hash( 'sha256', $bundle ),
			)
		);

		if ( ! $token ) {
			return false;
		}

		return array(
			'wprusdata' => rawurlencode( $bundle ),
			'token'     => rawurlencode( $token['nonce'] ),
		);
	}

	/**
	 * Get a reusable token for a server request.
	 *
	 * @param string $url The remote website's URL.
	 * @param string $username The WordPress user login name.
	 * @return string|bool The security token or false on failure.
	 */
	protected function get_token( $url, $username ) {
		$user        = get_user_by( 'login', $username );
		$tokens_info = ( $user ) ? get_user_meta( $user->ID, 'wprus_api_tokens', true ) : null;
		$tokens_info = ( null !== $tokens_info && ! $tokens_info ) ? array() : $tokens_info;

		if ( null === $tokens_info ) {
			return false;
		}

		if (
			! isset( $tokens_info[ $url ]['nonce'], $tokens_info[ $url ]['expiry'] ) ||
			! is_string( $tokens_info[ $url ]['nonce'] ) ||
			'' === $tokens_info[ $url ]['nonce'] ||
			! is_numeric( $tokens_info[ $url ]['expiry'] ) ||
			$tokens_info[ $url ]['expiry'] <= time() + self::TOKEN_EXPIRY_BUFFER
		) {
			$payload    = array(
				'action'   => $this->endpoint,
				'method'   => 'post',
				'base_url' => $url,
			);
			$token_info = $this->get_remote_token( $payload );

			if ( $token_info ) {
				$tokens_info[ $url ] = $token_info;
			} elseif ( isset( $tokens_info[ $url ] ) ) {
				unset( $tokens_info[ $url ] );
			}

			update_user_meta( $user->ID, 'wprus_api_tokens', $tokens_info );
		}

		return isset( $tokens_info[ $url ]['nonce'] ) ? $tokens_info[ $url ]['nonce'] : false;
	}

	/**
	 * Renew the security token for a specific payload
	 *
	 * @param array $payload The payload to send to the remote site.
	 * @return array|bool The security token information on success - `false` on failure
	 */
	protected function get_remote_token( $payload ) {

		if ( self::$can_request_token ) {
			$timeout = apply_filters( 'wprus_request_token_timeout', 1 );

			// translators: %s is the url of the caller.
			Wprus_Logger::log( sprintf( __( 'Renewing token for %s', 'wp-remote-users-sync' ), $payload['base_url'] ), 'info', 'db_log' );
		} else {
			$timeout = apply_filters( 'wprus_request_token_retry_timeout', 5 );
		}

		$token_info = false;
		$response   = wp_remote_post(
			trailingslashit( $payload['base_url'] ) . 'wprus/token/',
			array(
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode( array( 'wprusdata' => $this->encrypt_data( $payload ) ) ),
				'compress' => true,
				'timeout'  => $timeout,
			)
		);

		$body = wp_remote_retrieve_body( $response );

		if ( $body && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$token_info = json_decode( $body, true );

			if ( ! is_array( $token_info ) || empty( $token_info['nonce'] ) || ! is_string( $token_info['nonce'] ) || ! isset( $token_info['expiry'] ) || ! is_numeric( $token_info['expiry'] ) || $token_info['expiry'] <= time() ) {
				$token_info = false;
			}
		} elseif ( self::$can_request_token ) {
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the url of the caller.
					__( 'Failed to renew token for %s - retrying...', 'wp-remote-users-sync' ),
					$payload['base_url']
				),
				'warning',
				'db_log'
			);

			self::$can_request_token = false;
			$token_info              = $this->get_remote_token( $payload );
		}

		if ( ! $token_info && ! self::$can_request_token ) {
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the url of the caller.
					__( 'Failed to renew token for %s', 'wp-remote-users-sync' ),
					$payload['base_url']
				),
				'alert',
				'db_log'
			);

			if ( is_wp_error( $response ) ) {
				Wprus_Logger::log(
					array(
						'message' => 'A WordPress error was triggered: ',
						$response->get_error_code() . ' ' . $response->get_error_message(),
					),
					'info',
					'db_log'
				);
			} else {
				$headers = wp_remote_retrieve_headers( $response );

				if ( ! empty( $headers ) ) {
					$headers = $headers->getAll();
				}

				Wprus_Logger::log(
					array(
						'message' => 'Response data received from the remote site: ',
						array(
							'headers'          => $headers,
							'response_code'    => wp_remote_retrieve_response_code( $response ),
							'response_message' => wp_remote_retrieve_response_message( $response ),
							'body'             => wp_remote_retrieve_body( $response ),
						),
					),
					'info',
					'db_log'
				);
			}
		}

		return $token_info;
	}

	/**
	 * Choose an HTTP status from an action result.
	 *
	 * @param mixed    $result Action result.
	 * @param int|null $status Status chosen before the action ran.
	 * @return int HTTP status.
	 */
	protected function get_response_status( $result, $status = null ) {

		if ( null === $status ) {

			if ( is_wp_error( $result ) ) {
				$error_data = $result->get_error_data();
				$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? absint( $error_data['status'] ) : 422;
				$status     = $status >= 400 && $status <= 599 ? $status : 422;
			} else {
				$status = null === $result ? 500 : ( false === $result ? $this->response_status : 200 );
			}
		}

		return $status;
	}

	/**
	 * Set the error returned when an action fails.
	 *
	 * @param string $code Error code.
	 * @param int    $status HTTP status.
	 * @param array  $details Optional result details.
	 * @return void
	 */
	protected function set_response_error( $code, $status, $details = array() ) {
		$this->response_status = $status;
		$this->response_error  = array( 'code' => $code );

		if ( $details ) {
			$this->response_error['details'] = $details;
		}
	}

	/**
	 * Send a JSON response and end the request.
	 *
	 * @param mixed    $result Action result.
	 * @param int|null $status Status chosen before the action ran.
	 * @return void This method ends the request.
	 */
	protected function send_response( $result, $status = null ) {
		$status = $this->get_response_status( $result, $status );

		if ( $status >= 200 && $status < 300 ) {
			wp_send_json_success( $result, $status );
		}

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			$details    = is_array( $error_data ) ? ( $error_data['details'] ?? array_diff_key( $error_data, array( 'status' => true ) ) ) : array();
			$error      = array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);

			if ( $details ) {
				$error['details'] = $details;
			}

			wp_send_json_error( $error, $status );
		}

		$error = $this->response_error;

		if ( ! $error ) {
			$error = array( 'code' => 'action_failed' );
		}

		wp_send_json_error( $error, $status );
	}

	/**
	 * Set cookie helper
	 *
	 * @param string $name The name of the cookie.
	 * @param mixed  $value The cookie value.
	 * @param int    $expire The time the cookie expires ; this is a Unix timestamp so is in number of seconds since the epoch - default `0`.
	 * @return void No value is returned.
	 */
	protected function setcookie( $name, $value, $expire = 0 ) {

		if ( ! headers_sent( $file, $line ) ) {

			if ( PHP_VERSION_ID < 70300 ) {
				setcookie( $name, $value, $expire, COOKIEPATH ? COOKIEPATH . '; SameSite=None' : '/; SameSite=None', COOKIE_DOMAIN, true, false );
			} else {
				setcookie(
					$name,
					$value,
					array(
						'expires'  => $expire,
						'path'     => COOKIEPATH ? COOKIEPATH : '/',
						'domain'   => COOKIE_DOMAIN,
						'secure'   => true,
						'httponly' => false,
						'samesite' => 'None',
					)
				);
			}
		} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			trigger_error(  // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
				esc_html( $name . 'cookie cannot be set - headers already sent by ' . $file . 'on line' . $line ),
				E_USER_NOTICE
			);
		}
	}

	/**
	 * Get data received from remote site with GET method
	 *
	 * @return mixed The data
	 */
	protected function get_data_get() {
		return 'get' === $this->method ? $this->get_data() : array();
	}

	/**
	 * Get data received from remote site with POST method
	 *
	 * @return mixed The data
	 */
	protected function get_data_post() {
		return 'post' === $this->method ? $this->get_data() : array();
	}

	/**
	 * Read the same account information for authorization, identity checks and execution.
	 *
	 * @return array Decrypted request fields.
	 */
	protected function get_data() {
		return is_array( $this->data[ $this->method ] ?? null ) ? $this->data[ $this->method ] : array();
	}

	/**
	 * Reject ambiguous requests before consuming a token or changing an account.
	 *
	 * @param string $endpoint Operation being requested.
	 * @return void Ends the request on failure.
	 */
	protected function check_request_format( $endpoint ) {
		$allowed = match ( $endpoint ) {
			'login'  => array( 'get' ),
			'logout' => array( 'get', 'post' ),
			default  => array( 'post' ),
		};

		$has_query_fields = filter_has_var( INPUT_GET, 'wprusdata' ) || filter_has_var( INPUT_GET, 'token' );

		if (
			( 'post' === $this->method && $has_query_fields ) ||
			( 'get' === $this->method && '' !== file_get_contents( 'php://input' ) ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Browser actions cannot carry a second message.
		) {
			wp_send_json_error( array( 'code' => 'mixed_request_data' ), 400 );
		}

		if ( ! in_array( $this->method, $allowed, true ) ) {
			header( 'Allow: ' . strtoupper( implode( ', ', $allowed ) ) );
			wp_send_json_error( array( 'code' => 'method_not_allowed' ), 405 );
		}
	}

	/**
	 * Check whether the data received from remote site is valid
	 *
	 * @param array $data The data to validate.
	 * @return bool Whether the data is valid
	 */
	protected function validate( $data ) {
		$valid =
			isset( $data['username'] ) &&
			! empty( $data['username'] ) &&
			isset( $data['base_url'] ) &&
			! empty( $data['base_url'] );

		return $valid;
	}

	/**
	 * Sanitize data received from remote site
	 *
	 * @param array $data The data to sanitize.
	 * @return array The sanitized data
	 */
	protected function sanitize( $data ) {
		return $data;
	}

	/**
	 * Get endpoints entries for this instance
	 *
	 * @return array The instance's endpoint entries
	 */
	protected function get_endpoints() {
		return array( $this->endpoint => $this->endpoint );
	}

	/**
	 * Get the URL to redirect to when performing async actions requiring redirections
	 *
	 * @param string $ajax_fallback The URL to fallback to in case we're in an ajax request ; default false, which will result to home_url().
	 * @return string the current URL
	 */
	protected function get_redirect_url( $ajax_fallback = false ) {
		$parts = wp_parse_url( home_url() );
		$url   = $parts['scheme'] . '://' . $parts['host'] . add_query_arg( null, null );

		if ( false !== strpos( $url, 'admin-ajax.php' ) ) {
			$ajax_fallback = ( $ajax_fallback ) ? $ajax_fallback : home_url();
			$url           = apply_filters( 'wprus_get_redirect_url_ajax', $ajax_fallback, $this->endpoint );
		}

		return $url;
	}

	/**
	 * Redirect the page to perform asyn actions with fallback output for javascript redirection
	 *
	 * @param array $actions The async actions to fire.
	 * @param int   $user_id The ID of the user for which the actions are to be fired.
	 * @return void No value is returned.
	 */
	protected function do_async_actions_redirect( $actions, $user_id ) {
		$data                 = array_pop( $actions );
		$data['callback_url'] = $this->get_redirect_url();
		$url                  = trailingslashit( $data['url'] );
		$async_url            = $url . 'wprus/' . trailingslashit( $this->endpoint );

		unset( $data['url'] );

		$data = apply_filters( 'wprus_action_data', $data, $this->endpoint, $url );
		$args = $this->get_browser_query( $url, $data );

		if ( false === $args ) {
			update_user_meta( $user_id, 'wprus_' . $this->endpoint . '_pending_async_actions', $actions );

			if ( $actions ) {
				$this->do_async_actions_redirect( $actions, $user_id );
			}

			return;
		}

		$async_url = apply_filters( 'wprus_async_url', add_query_arg( $args, $async_url ), $this->endpoint );
		$output    = $this->get_async_action_output( $async_url, true );

		update_user_meta( $user_id, 'wprus_' . $this->endpoint . '_pending_async_actions', $actions );
		Wprus_Logger::log(
			sprintf(
				// translators: %1$s is the url of the endpoint ; %2$s is the action called.
				__( 'Ready to redirect to %1$s async URL in %2$s', 'wp-remote-users-sync' ),
				$url,
				current_filter()
			),
			'info',
			'db_log'
		);

		if ( $this->is_silent_async_action_redirect() ) {
			wp_redirect( $async_url, 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		}

		echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Print the markup used by async actions
	 *
	 * @param array $actions The async actions to fire.
	 * @param int   $user_id The ID of the user for which the actions are to be fired.
	 * @return void No value is returned.
	 */
	protected function print_async_actions_markup( $actions, $user_id ) {
		$output = '';

		foreach ( $actions as $action_index => $data ) {
			$url       = trailingslashit( $data['url'] );
			$async_url = $url . 'wprus/' . trailingslashit( $this->endpoint );

			unset( $data['url'] );

			$data = apply_filters( 'wprus_action_data', $data, $this->endpoint, $url );
			$args = $this->get_browser_query( $url, $data );

			if ( false === $args ) {
				continue;
			}

			$async_url = apply_filters( 'wprus_async_url', add_query_arg( $args, $async_url ), $this->endpoint );
			$output   .= $this->get_async_action_output( $async_url );

			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the url of the script ; %2$s is the action called.
					__( 'Added %1$s async URL in %2$s', 'wp-remote-users-sync' ),
					$url,
					current_filter()
				),
				'info',
				'db_log'
			);
		}

		echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		do_action( 'wprus_after_firing_async_actions', $this->endpoint, $actions, $user_id );
		delete_user_meta( $user_id, 'wprus_' . $this->endpoint . '_pending_async_actions' );

		$this->async_actions = array();
	}

	/**
	 * Get the output needed to perform an async action
	 *
	 * @param string $async_url The URL of an action.
	 * @param bool   $redirect Whether the page needs to be redirected - if true, gets the fallback output for javascript redirection ; if false, gets the iframe used to perform the action ; default false.
	 * @return string HTML used for the asynchronous action.
	 */
	protected function get_async_action_output( $async_url, $redirect = false ) {

		if ( ! $redirect ) {
			return '<iframe style="display:none" src="' . $async_url . '"></iframe>'; // phpcs:ignor.
		}

		ob_start();
		wprus_get_template( 'redirect-processing.php' );

		$output  = ob_get_clean();
		$search  = array(
			'/\>[^\S ]+/s',
			'/[^\S ]+\</s',
			'/(\s)+/s',
			'/<!--(.|\s)*?-->/',
		);
		$replace = array(
			'>',
			'<',
			'\\1',
			'',
		);
		$output  = preg_replace( $search, $replace, $output );

		ob_start();
		wprus_get_template(
			'redirect-processing-script.php',
			array(
				'async_url' => $async_url,
				'output'    => $output,
			)
		);

		return ob_get_clean();
	}

	/**
	 * Check if an IP address is in a range.
	 *
	 * @param string $ip The ip address to check against the range.
	 * @param string $range The CIDR.
	 * @return bool True if the ip is in range, false otherwise
	 */
	protected function cidr_match( $ip, $range ) {
		$parts = explode( '/', $range );

		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[1] ) || (int) $parts[1] > 32 ) {
			return false;
		}

		$ip     = ip2long( $ip );
		$subnet = ip2long( $parts[0] );
		$bits   = (int) $parts[1];

		if ( false === $ip || false === $subnet ) {
			return false;
		}

		if ( 0 === $bits ) {
			return true;
		}

		$mask    = -1 << ( 32 - $bits );
		$subnet &= $mask; // in case the supplied subnet was not correctly aligned.

		return ( $ip & $mask ) === $subnet;
	}
}
