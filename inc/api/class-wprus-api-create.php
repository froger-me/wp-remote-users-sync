<?php
/**
 * Receive user creation requests and send local creations to connected sites.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Handle the Create action for a connected site. */
class Wprus_Api_Create extends Wprus_Api_Abstract {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the hooks that send local user changes.
	 *
	 * @return void No value is returned.
	 */
	public function init_notification_hooks() {
		add_action( 'user_register', array( $this, 'notify_remote' ), PHP_INT_MAX - 100, 1 );
	}

	/**
	 * Receive a Create request after checking the sending site's settings.
	 *
	 * @return bool Whether the user was created.
	 */
	public function handle_notification() {
		$data   = $this->get_data_post();
		$result = false;

		if ( ! $this->validate( $data ) ) {
			$this->set_response_error( 'invalid_create_request', 400 );
			Wprus_Logger::log(
				__( 'Create action failed - received invalid data.', 'wp-remote-users-sync' ),
				'alert',
				'db_log'
			);

			return $result;
		}

		$data = $this->sanitize( $data );
		$site = $this->get_active_site_for_action( $this->endpoint, $data['base_url'] );

		if ( $site ) {
			$incoming_roles    = isset( $data['roles'] ) && ! empty( $data['roles'] ) ? $data['roles'] : false;
			$incoming_username = $data['username'];

			unset( $data['username'] );
			unset( $data['base_url'] );
			unset( $data['roles'] );

			$data = $this->password_handler->handle_notification_password_data( $data, $site );

			try {
				$maybe_user_id = wp_insert_user( $data );
			} finally {
				$this->password_handler->clear_incoming_password_hash();
			}

			if ( isset( $data['user_pass'] ) ) {
				$data['user_pass'] = '** HIDDEN **';
			}

			if ( is_wp_error( $maybe_user_id ) ) {
				$error_code  = $maybe_user_id->get_error_code();
				$is_conflict = in_array( $error_code, array( 'existing_user_login', 'existing_user_email' ), true );

				$this->set_response_error( $is_conflict ? $error_code : 'user_creation_failed', $is_conflict ? 409 : 422 );
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the error; %2$s is the username; %3$s is the caller.
						__( 'Create action failed - "%1$s" for user "%2$s" from %3$s.', 'wp-remote-users-sync' ),
						$maybe_user_id->get_error_message(),
						$incoming_username,
						$site['url']
					),
					'alert',
					'db_log'
				);
			} else {
				$result = true;

				Wprus_Logger::log(
					array(
						'message' => sprintf(
							// translators: %1$s is the username, %2$s is the caller.
							__( 'Create action - successfully created user "%1$s" from %2$s.', 'wp-remote-users-sync' ),
							$incoming_username,
							$site['url']
						),
						'data'    => $data,
					),
					'success',
					'db_log'
				);
			}

			if ( ! is_wp_error( $maybe_user_id ) && $incoming_roles ) {
				$user = get_user_by( 'ID', $maybe_user_id );

				if ( ! $this->role_handler->handle_notification_roles( $site, $user, $incoming_roles, $error ) ) {
					$result                            = false;
					$error['details']['account_saved'] = true;

					$this->set_response_error( $error['code'], $error['status'], $error['details'] );
				}
			}
		} else {
			$this->set_response_error( 'create_not_allowed', 403 );
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the URL of the caller.
					__( 'Create action failed - incoming create action not enabled for %s', 'wp-remote-users-sync' ),
					$data['base_url']
				),
				'alert',
				'db_log'
			);
		}

		return $result;
	}

	/**
	 * Send a newly registered user to connected sites.
	 *
	 * @param int $user_id ID of the new user.
	 * @return void No value is returned.
	 */
	public function notify_remote( $user_id ) {

		if ( Wprus_Api_Identity::is_creation_blocked( $user_id ) ) {
			return;
		}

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
			);

			Wprus_Logger::log(
				sprintf(
					// translators: %s is the username.
					__( 'Create action - firing action for username "%s"', 'wp-remote-users-sync' ),
					$user->user_login
				),
				'info',
				'db_log'
			);

			foreach ( $sites as $index => $site ) {
				$data = $this->password_handler->handle_notify_remote_data( $data, $site, $user );
				$data = $this->role_handler->handle_notify_remote_data( $data, $site, $user );

				$this->fire_action( $site['url'], $data );
			}
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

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
	 * Keep only user fields that the Create action sends.
	 *
	 * @param array $data Received user fields.
	 * @return array Accepted user fields.
	 */
	protected function sanitize( $data ) {
		$accepted_fields    = array(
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
			'user_pass',
			'user_pass_is_hash',
			'user_pass_hash_type',
			'roles',
		);
		$data               = array_intersect_key( $data, array_fill_keys( $accepted_fields, true ) );
		$data['user_pass']  = isset( $data['user_pass'] ) ? $data['user_pass'] : false;
		$data['roles']      = isset( $data['roles'] ) && is_array( $data['roles'] ) ? $data['roles'] : array();
		$data['user_login'] = $data['username'];

		return $data;
	}
}
