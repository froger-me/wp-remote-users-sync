<?php
/**
 * Receive user updates and send local updates to connected sites.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Handle the Update action for a connected site. */
class Wprus_Api_Update extends Wprus_Api_Abstract {
	/**
	 * User fields indexed by receiving site URL and local user ID.
	 *
	 * @var array
	 */
	protected $user_data = array();
	/**
	 * Pending username change for the current update.
	 *
	 * @var array|null
	 */
	protected $username_change = null;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the hooks that send local user changes.
	 *
	 * @return void No value is returned.
	 */
	public function init_notification_hooks() {
		add_action( 'shutdown', array( $this, 'notify_remote' ), PHP_INT_MAX - 100, 0 );
		add_action( 'profile_update', array( $this, 'track_updates' ), PHP_INT_MAX - 100, 1 );
		add_action( 'add_user_role', array( $this, 'track_updates' ), PHP_INT_MAX - 100, 1 );
		add_action( 'remove_user_role', array( $this, 'track_updates' ), PHP_INT_MAX - 100, 1 );
		add_action( 'set_user_role', array( $this, 'track_updates' ), PHP_INT_MAX - 100, 1 );
		add_action( 'wp_update_user', array( $this, 'track_updates' ), PHP_INT_MAX - 100, 1 );

		add_filter( 'pre_user_login', array( $this, 'remove_set_user_role_action' ), 10, 1 );
	}

	/**
	 * Receive an update request.
	 *
	 * @return bool Whether the requested account changes were saved.
	 */
	public function handle_notification() {
		$data = $this->get_data_post();

		return array_key_exists( 'previous_username', $data ) ?
			$this->handle_update_with_username_change( $data ) :
			$this->handle_update( $data );
	}

	/**
	 * Collect fields for a user changed on this site.
	 *
	 * @param int $user_id ID of the changed user.
	 * @return void No value is returned.
	 */
	public function track_updates( $user_id ) {
		$sites = $this->settings->get_sites( $this->endpoint, 'outgoing' );
		$user  = get_user_by( 'ID', $user_id );

		if ( $user && ! empty( $sites ) ) {
			$data = array(
				'username'             => $user->user_login,
				'user_login'           => $user->user_login,
				'user_nicename'        => $user->user_nicename,
				'user_url'             => $user->user_url,
				'user_email'           => $user->user_email,
				'display_name'         => $user->display_name,
				'nickname'             => $user->nickname,
				'first_name'           => $user->first_name,
				'last_name'            => $user->last_name,
				'description'          => $user->description,
				'rich_editing'         => $user->rich_editing,
				'syntax_highlighting'  => $user->syntax_highlighting,
				'comment_shortcuts'    => get_user_meta( $user_id, 'comment_shortcuts', true ),
				'admin_color'          => get_user_meta( $user_id, 'admin_color', true ),
				'use_ssl'              => get_user_meta( $user_id, 'use_ssl', true ),
				'user_registered'      => $user->user_registered,
				'show_admin_bar_front' => get_user_meta( $user_id, 'show_admin_bar_front', true ),
				'locale'               => $user->locale,
				'user_activation_key'  => empty( $user->user_activation_key ) ?
					'' : $user->user_activation_key,
			);

			foreach ( $sites as $site ) {
				$site_data = $this->password_handler->handle_notify_remote_data( $data, $site, $user );
				$site_data = $this->role_handler->handle_notify_remote_data( $site_data, $site, $user );

				$this->user_data[ $site['url'] ][ $user->ID ] = $site_data;
			}
		}
	}

	/**
	 * Send collected user changes to connected sites.
	 *
	 * @return void No value is returned.
	 */
	public function notify_remote() {
		$logged = false;

		if ( ! empty( $this->user_data ) ) {

			foreach ( $this->user_data as $site_url => $user_data ) {

				foreach ( $user_data as $data ) {

					if ( ! $logged ) {
						Wprus_Logger::log(
							sprintf(
								// translators: %s is the username.
								__( 'Update action - firing action for username "%s"', 'wp-remote-users-sync' ),
								$data['user_login']
							),
							'info',
							'db_log'
						);
					}

					$this->fire_action( $site_url, $data );
				}
			}
		}
	}

	/**
	 * Avoid sending the same role change twice during a profile update.
	 *
	 * @param string $user_login Login name being processed.
	 * @return string Unchanged login name.
	 */
	public function remove_set_user_role_action( $user_login ) {
		remove_action( 'set_user_role', array( $this, 'notify_remote' ), PHP_INT_MAX - 100 );

		return $user_login;
	}

	/**
	 * Handler to support changing a user's login name
	 *
	 * @param array $fields User fields being saved.
	 * @param bool  $update Whether an existing account is being updated.
	 * @param int   $user_id ID of the account being updated.
	 * @return array User fields.
	 */
	public function handle_username_change( $fields, $update, $user_id ) {

		if (
			$fields &&
			$update &&
			$this->username_change &&
			(int) $user_id === $this->username_change['user_id']
		) {
			$fields['user_login'] = $this->username_change['username'];
		}

		return $fields;
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Update an account by its existing username, creating it when allowed.
	 *
	 * @param array $data Incoming request fields.
	 * @return bool Whether the requested account changes were saved.
	 */
	protected function handle_update( $data ) {
		$site = $this->get_update_site( $data );

		if ( ! $site ) {
			return false;
		}

		$data = $this->sanitize( $data );
		$user = get_user_by( 'login', $data['username'] );

		return $this->save_update( $data, $site, $user );
	}

	/**
	 * Change the username of an existing account while applying its other updates.
	 *
	 * @param array $data Incoming request fields, including the previous username.
	 * @return bool Whether the requested account changes were saved.
	 */
	protected function handle_update_with_username_change( $data ) {

		if (
			! is_string( $data['previous_username'] ) ||
			'' === $data['previous_username'] ||
			! isset( $data['username'] ) ||
			! is_string( $data['username'] ) ||
			! validate_username( $data['username'] ) ||
			strlen( $data['username'] ) > 60 ||
			sanitize_user( $data['username'], true ) !== $data['username']
		) {
			$this->set_response_error( 'invalid_update_request', 400 );
			Wprus_Logger::log(
				__( 'Update action failed - received an invalid username change request.', 'wp-remote-users-sync' ),
				'alert',
				'db_log'
			);

			return false;
		}

		$site = $this->get_update_site( $data );

		if ( ! $site ) {
			return false;
		}

		$user = get_user_by( 'login', $data['previous_username'] );

		if ( ! $user ) {
			$this->set_response_error( 'user_not_found', 404 );
			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the previous username; %2$s is the caller.
					__( 'Update action failed - user "%1$s" from %2$s does not exist locally, so the username cannot be changed.', 'wp-remote-users-sync' ),
					$data['previous_username'],
					$site['url']
				),
				'alert',
				'db_log'
			);

			return false;
		}

		if ( ! isset( $data['identity_email'] ) || ! is_string( $data['identity_email'] ) || 0 !== strcasecmp( $user->user_email, $data['identity_email'] ) ) {
			$this->set_response_error( 'identity_mismatch', 409 );
			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the previous username; %2$s is the caller.
					__( 'Update action failed - user "%1$s" from %2$s does not match the identifying email address.', 'wp-remote-users-sync' ),
					$data['previous_username'],
					$site['url']
				),
				'alert',
				'db_log'
			);

			return false;
		}

		$owner = get_user_by( 'login', $data['username'] );

		if ( $owner && $owner->ID !== $user->ID ) {
			$this->set_response_error( 'existing_user_login', 409 );
			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the new username; %2$s is the caller.
					__( 'Update action failed - username "%1$s" from %2$s is already in use locally.', 'wp-remote-users-sync' ),
					$data['username'],
					$site['url']
				),
				'alert',
				'db_log'
			);

			return false;
		}

		$this->username_change = array(
			'user_id'  => $user->ID,
			'username' => $data['username'],
		);

		$data = $this->sanitize( $data );

		add_filter( 'wp_pre_insert_user_data', array( $this, 'handle_username_change' ), PHP_INT_MAX, 3 );

		try {
			return $this->save_update( $data, $site, $user );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $this, 'handle_username_change' ), PHP_INT_MAX );

			$this->username_change = null;

			clean_user_cache( $user );
			clean_user_cache( $user->ID );
		}
	}

	/**
	 * Check incoming Update data and the sending site's permission.
	 *
	 * @param array $data Incoming request fields.
	 * @return array|false Connected site settings, or false on failure.
	 */
	protected function get_update_site( $data ) {

		if ( ! $this->validate( $data ) ) {
			$this->set_response_error( 'invalid_update_request', 400 );
			Wprus_Logger::log(
				__( 'Update action failed - received invalid data.', 'wp-remote-users-sync' ),
				'alert',
				'db_log'
			);

			return false;
		}

		$site = $this->get_active_site_for_action( $this->endpoint, $data['base_url'] );

		if ( ! $site ) {
			$this->set_response_error( 'update_not_allowed', 403 );
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the URL of the caller.
					__( 'Update action failed - incoming update action not enabled for %s', 'wp-remote-users-sync' ),
					$data['base_url']
				),
				'alert',
				'db_log'
			);

			return false;
		}

		return $site;
	}

	/**
	 * Save account fields and roles for either type of Update request.
	 *
	 * @param array         $data Accepted user fields.
	 * @param array         $site Connected site settings.
	 * @param WP_User|false $user Existing account, if found.
	 * @return bool Whether the requested account changes were saved.
	 */
	protected function save_update( $data, $site, $user ) {
		$result            = false;
		$incoming_roles    = isset( $data['roles'] ) && ! empty( $data['roles'] ) ? $data['roles'] : false;
		$incoming_username = $data['username'];

		unset( $data['username'] );
		unset( $data['base_url'] );
		unset( $data['roles'] );

		if ( $user ) {
			$data['ID']         = $user->ID;
			$data['user_login'] = $user->user_login;
		} else {
			$data['user_login'] = $incoming_username;
		}

		if ( $user || ( $site['incoming_actions']['create'] && ! $user ) ) {
			$data = $this->password_handler->handle_notification_password_data( $data, $site, $user );

			try {
				$maybe_user_id = wp_insert_user( $data );
			} finally {
				$this->password_handler->clear_incoming_password_hash();
			}
		} else {
			$this->set_response_error( 'user_not_found', 404 );
			Wprus_Logger::log(
				sprintf(
					// translators: %1$s is the username; %2$s is the caller.
					__( 'Update action failed - "%1$s" from %2$s does not exist locally and the incoming Create action is not enabled.', 'wp-remote-users-sync' ),
					$incoming_username,
					$site['url']
				),
				'alert',
				'db_log'
			);

			return false;
		}

		if ( isset( $data['user_pass'] ) ) {
			$data['user_pass'] = '** HIDDEN **';
		}

		if ( is_wp_error( $maybe_user_id ) ) {
			$error_code = $maybe_user_id->get_error_code();
			$error_code = in_array( $error_code, array( 'existing_user_login', 'existing_user_email' ), true ) ? $error_code : 'user_update_failed';

			$this->set_response_error( $error_code, in_array( $error_code, array( 'existing_user_login', 'existing_user_email' ), true ) ? 409 : 422 );
			Wprus_Logger::log(
				array(
					'message' => sprintf(
						// translators: %1$s is the error; %2$s is the username; %3$s is the caller.
						__( 'Update action failed - "%1$s" for user "%2$s" from %3$s.', 'wp-remote-users-sync' ),
						$maybe_user_id->get_error_message(),
						$incoming_username,
						$site['url']
					),
					'data'    => $maybe_user_id,
				),
				'alert',
				'db_log'
			);
		} elseif ( $user ) {
			$result = true;

			Wprus_Logger::log(
				array(
					'message' => sprintf(
						// translators: %1$s is the username, %2$s is the caller.
						__( 'Update action - successfully updated user "%1$s" from %2$s.', 'wp-remote-users-sync' ),
						$incoming_username,
						$site['url']
					),
					'data'    => $data,
				),
				'success',
				'db_log'
			);
		} else {
			$result = true;

			Wprus_Logger::log(
				array(
					'message' => sprintf(
						// translators: %1$s is the username; %2$s is the caller.
						__( 'Update action aborted - performed Create action instead: "%1$s" from %2$s was not found locally.', 'wp-remote-users-sync' ),
						$incoming_username,
						$site['url']
					),
					'data'    => $data,
				),
				'warning',
				'db_log'
			);
		}

		if ( ! is_wp_error( $maybe_user_id ) && $incoming_roles ) {
			$user = get_user_by( 'ID', $maybe_user_id );

			if ( ! $this->role_handler->handle_notification_roles( $site, $user, $incoming_roles, $error ) ) {
				$result                            = false;
				$error['details']['account_saved'] = true;

				$this->set_response_error( $error['code'], $error['status'], $error['details'] );
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username; %2$s is the caller.
						__( 'Update action - user "%1$s" from %2$s was saved, but the requested roles could not all be applied.', 'wp-remote-users-sync' ),
						$incoming_username,
						$site['url']
					),
					'warning',
					'db_log'
				);
			}
		}

		return $result;
	}

	/**
	 * Validate account fields and any explicit password hash declaration.
	 *
	 * @param array $data Incoming request fields.
	 * @return bool Whether the request and its password fields are valid.
	 */
	protected function validate( $data ) {
		return parent::validate( $data ) && $this->password_handler->validate_password_data( $data );
	}

	/**
	 * Keep only user fields that the Update action sends.
	 *
	 * @param array $data Received user fields.
	 * @return array Accepted user fields.
	 */
	protected function sanitize( $data ) {
		$accepted_fields   = array(
			'username',
			'base_url',
			'user_nicename',
			'user_url',
			'user_email',
			'display_name',
			'nickname',
			'first_name',
			'last_name',
			'description',
			'rich_editing',
			'syntax_highlighting',
			'comment_shortcuts',
			'admin_color',
			'use_ssl',
			'user_registered',
			'show_admin_bar_front',
			'locale',
			'user_activation_key',
			'user_pass',
			'user_pass_is_hash',
			'user_pass_hash_type',
			'roles',
		);
		$data              = array_intersect_key( $data, array_fill_keys( $accepted_fields, true ) );
		$data['user_pass'] = isset( $data['user_pass'] ) ? $data['user_pass'] : false;
		$data['roles']     = isset( $data['roles'] ) && is_array( $data['roles'] ) ? $data['roles'] : array();

		return $data;
	}
}
