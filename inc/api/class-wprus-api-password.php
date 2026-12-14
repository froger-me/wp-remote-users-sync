<?php
/**
 * Send and receive user password changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Handle the Password action for connected sites. */
class Wprus_Api_Password extends Wprus_Api_Abstract {
	/**
	 * Prepared account fields whose password hash must survive account creation.
	 *
	 * @var array
	 */
	protected $incoming_password_hash = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the hooks that track local password changes.
	 *
	 * @return void No value is returned.
	 */
	public function init_notification_hooks() {
		add_action( 'password_reset', array( $this, 'schedule_shutdown' ), PHP_INT_MAX - 100, 2 );
		add_action( 'wprus_password', array( $this, 'handle_password_creation' ), 10, 2 );
		add_action( 'wp_set_password', array( $this, 'handle_password_set' ), PHP_INT_MAX - 100, 2 );
		add_action( 'wp_update_user', array( $this, 'handle_password_update' ), PHP_INT_MAX - 100, 3 );
	}

	/**
	 * Remember a new password for permitted outgoing synchronization.
	 *
	 * @param string $password New password.
	 * @param string $hash Resulting password hash.
	 * @return void No value is returned.
	 */
	public function handle_password_creation( $password, $hash ) {
		$passwords      = (array) wp_cache_get( 'wprus_api_password_pwds', 'wprus' );
		$plain_text_pwd = $passwords[ $hash ] ?? false;
		$handled        =
			(
				'*' === $password ||
				(
					$plain_text_pwd &&
					(
						0 === strpos( $password, '$P$' ) ||
						0 === strpos( $password, '$wp' )
					)
				)
			);

		if ( apply_filters( 'wprus_password_handled', $handled, $password, $plain_text_pwd ) ) {
			return;
		}

		$passwords[ $hash ] = $password;

		wp_cache_set( 'wprus_api_password_pwds', $passwords, 'wprus' );
	}

	/**
	 * Capture saved passwords when another plugin provides wp_hash_password().
	 *
	 * @param string $password Original password.
	 * @param int    $user_id Account whose password was set.
	 * @return void
	 */
	public function handle_password_set( $password, $user_id ) {
		$user = get_userdata( $user_id );

		if ( $user && wp_check_password( $password, $user->user_pass, $user_id ) ) {
			$this->handle_password_creation( $password, $user->user_pass );
		}
	}

	/**
	 * Remember a password supplied during a user update.
	 *
	 * @param int   $user_id      Updated user ID.
	 * @param array $user_data    Prepared user fields.
	 * @param array $userdata_raw Original user fields.
	 * @return void No value is returned.
	 */
	public function handle_password_update( $user_id, $user_data, $userdata_raw ) {

		if ( isset( $userdata_raw['user_pass'] ) && wp_check_password( $userdata_raw['user_pass'], $user_data['user_pass'], $user_id ) ) {
			$this->handle_password_creation( $userdata_raw['user_pass'], $user_data['user_pass'] );
		}
	}

	/**
	 * Apply password permissions and prepare a password value for the owning API.
	 *
	 * For a hash on a new account, the caller must remove the temporary filter
	 * with clear_incoming_password_hash() in a finally block after saving.
	 *
	 * @param array         $data Incoming user fields.
	 * @param array         $site Sending site settings.
	 * @param WP_User|false $user Existing local user, or false for a new user.
	 * @return array User fields with an allowed or generated password.
	 */
	public function handle_notification_password_data( $data, $site, $user = false ) {
		$this->clear_incoming_password_hash();

		$is_hash = ! empty( $data['user_pass_is_hash'] );

		unset( $data['user_pass_is_hash'], $data['user_pass_hash_type'] );

		if ( empty( $site['incoming_actions']['password'] ) || empty( $data['user_pass'] ) ) {

			if ( $user ) {
				unset( $data['user_pass'] );
			} else {
				$data['user_pass'] = wp_generate_password( 16 );
			}
		} elseif ( $user && ! $is_hash ) {
			$data['user_pass'] = wp_hash_password( $data['user_pass'] );
		} elseif ( ! $user && $is_hash ) {
			$this->incoming_password_hash = $data;

			add_filter( 'wp_pre_insert_user_data', array( $this, 'apply_incoming_password_hash' ), PHP_INT_MAX, 4 );
		}

		return $data;
	}

	/**
	 * Preserve the prepared password hash during this account's creation only.
	 *
	 * @param array    $fields Database fields prepared by WordPress.
	 * @param bool     $update Whether WordPress is updating an existing account.
	 * @param int|null $user_id Account ID when updating, or null when creating.
	 * @param array    $userdata Account fields supplied by the owning API handler.
	 * @return array Database fields with the original saved hash for this account.
	 */
	public function apply_incoming_password_hash( $fields, $update, $user_id, $userdata ) {

		if ( ! $update && ! empty( $this->incoming_password_hash ) && $this->incoming_password_hash === $userdata ) {
			$fields['user_pass'] = $this->incoming_password_hash['user_pass'];

			$this->clear_incoming_password_hash();
		}

		return $fields;
	}

	/**
	 * Remove the password filter after the owning API finishes saving the account.
	 *
	 * @return void
	 */
	public function clear_incoming_password_hash() {
		$this->incoming_password_hash = array();

		remove_filter( 'wp_pre_insert_user_data', array( $this, 'apply_incoming_password_hash' ), PHP_INT_MAX );
	}

	/**
	 * Validate the password value and optional declaration of its saved hash format.
	 *
	 * Unmarked values remain original passwords. A marked hash requires a type
	 * supported by WordPress and this PHP installation, matching its stored format.
	 *
	 * @param array $data Incoming request fields.
	 * @return bool Whether the password fields have a supported, unambiguous format.
	 */
	public function validate_password_data( $data ) {

		if ( isset( $data['user_pass'] ) && false !== $data['user_pass'] && ! is_string( $data['user_pass'] ) ) {
			return false;
		}

		if ( array_key_exists( 'user_pass_is_hash', $data ) && ! is_bool( $data['user_pass_is_hash'] ) ) {
			return false;
		}

		if ( empty( $data['user_pass_is_hash'] ) ) {
			return ! array_key_exists( 'user_pass_hash_type', $data );
		}

		if (
			! isset( $data['user_pass'], $data['user_pass_hash_type'] ) ||
			! is_string( $data['user_pass'] ) ||
			! is_string( $data['user_pass_hash_type'] ) ||
			'' === $data['user_pass'] ||
			strlen( $data['user_pass'] ) > 255
		) {
			return false;
		}

		$hash = $data['user_pass'];
		$type = $data['user_pass_hash_type'];

		if ( 'wordpress-bcrypt' === $type ) {
			return str_starts_with( $hash, '$wp' ) && 'bcrypt' === password_get_info( substr( $hash, 3 ) )['algoName'];
		}

		if ( 'phpass' === $type ) {
			return 1 === preg_match( '/^\$P\$[5-9A-S][.\/0-9A-Za-z]{30}$/D', $hash );
		}

		$algorithm = password_get_info( $hash )['algoName'];

		return ( 'bcrypt' === $type || in_array( $type, password_algos(), true ) ) &&
			$type === $algorithm;
	}

	/**
	 * Add the password to outgoing user fields when permitted.
	 *
	 * @param array   $data User fields to send.
	 * @param array   $site Receiving site settings.
	 * @param WP_User $user Account whose fields are being sent.
	 * @return array Updated user fields.
	 */
	public function handle_notify_remote_data( $data, $site, $user ) {

		if ( $site['outgoing_actions']['password'] ) {
			$passwords = wp_cache_get( 'wprus_api_password_pwds', 'wprus' );
			$pass      = $passwords[ $user->user_pass ] ?? false;

			if ( $pass ) {
				$data['user_pass'] = $pass;
			}
		}

		return $data;
	}

	/**
	 * Receive a password change allowed by this site's settings.
	 *
	 * @return bool Whether the password was changed.
	 */
	public function handle_notification() {
		global $wpdb;

		$data   = $this->get_data_post();
		$result = false;

		if ( ! $this->validate( $data ) ) {
			$this->set_response_error( 'invalid_password_request', 400 );
			Wprus_Logger::log(
				__( 'Password action failed - received invalid data.', 'wp-remote-users-sync' ),
				'alert',
				'db_log'
			);

			return $result;
		}

		$data = $this->sanitize( $data );
		$site = $this->get_active_site_for_action( $this->endpoint, $data['base_url'] );

		if ( $site ) {
			$user = get_user_by( 'login', $data['username'] );

			if ( $user ) {

				if ( ! empty( $data['user_pass_is_hash'] ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Follow wp_set_password() for an already hashed password, without changing any profile fields.
					$saved = $wpdb->update(
						$wpdb->users,
						array(
							'user_pass'           => $data['user_pass'],
							'user_activation_key' => '',
						),
						array( 'ID' => $user->ID ),
						array( '%s', '%s' ),
						array( '%d' )
					);

					if ( false === $saved ) {
						$this->set_response_error( 'password_update_failed', 500 );
						Wprus_Logger::log(
							sprintf(
								// translators: %1$s is the username, %2$s is the caller.
								__( 'Password action failed - could not save the password for user "%1$s" from %2$s.', 'wp-remote-users-sync' ),
								$user->user_login,
								$site['url']
							),
							'alert',
							'db_log'
						);

						return false;
					}

					clean_user_cache( $user->ID );
				} else {
					wp_set_password( $data['user_pass'], $user->ID );
				}

				$result = true;

				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username, %2$s is the caller.
						__( 'Password action - password successfully reset for user "%1$s" from %2$s.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url']
					),
					'success',
					'db_log'
				);
			} else {
				$this->set_response_error( 'user_not_found', 404 );
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username, %2$s is the caller.
						__( 'Password action aborted - cannot reset, user "%1$s" from %2$s does not exist locally.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url']
					),
					'warning',
					'db_log'
				);
			}
		} else {
			$this->set_response_error( 'password_not_allowed', 403 );
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the url of the caller.
					__( 'Password action failed - incoming password action not enabled for %s', 'wp-remote-users-sync' ),
					$data['base_url']
				),
				'alert',
				'db_log'
			);
		}

		return $result;
	}

	/**
	 * Send a changed password after the current request completes.
	 *
	 * @param WP_User $user     User whose password changed.
	 * @param string  $new_pass New password.
	 * @return void No value is returned.
	 */
	public function schedule_shutdown( $user, $new_pass ) {
		$this->handle_password_set( $new_pass, $user->ID );

		$users              = wp_cache_get( 'wprus_api_password_users', 'wprus' );
		$users              = false === $users ? array() : $users;
		$users[ $user->ID ] = $user;

		wp_cache_set( 'wprus_api_password_users', $users, 'wprus' );
		add_action( 'shutdown', array( $this, 'notify_remote' ), PHP_INT_MAX - 100 );
	}

	/**
	 * Send a changed password to connected sites.
	 *
	 * @return void No value is returned.
	 */
	public function notify_remote() {
		$sites     = $this->settings->get_sites( $this->endpoint, 'outgoing' );
		$users     = wp_cache_get( 'wprus_api_password_users', 'wprus' );
		$passwords = wp_cache_get( 'wprus_api_password_pwds', 'wprus' );

		if ( $users && ! empty( $sites ) ) {

			foreach ( $users as $scheduled_user ) {
				$user = get_userdata( $scheduled_user->ID );
				$pass = $user ? ( $passwords[ $user->user_pass ] ?? false ) : false;

				if ( ! $user || ! $pass ) {
					continue;
				}

				$data = array(
					'username'  => $user->user_login,
					'user_pass' => $pass,
				);

				Wprus_Logger::log(
					sprintf(
						// translators: %s is the username.
						__( 'Password action - firing action reset for username "%s"', 'wp-remote-users-sync' ),
						$user->user_login
					),
					'info',
					'db_log'
				);

				foreach ( $sites as $index => $site ) {
					$this->fire_action( $site['url'], $data );
				}
			}
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Require a password in incoming Password action requests.
	 *
	 * @param array $data Received request data.
	 * @return bool Whether the request contains the required fields.
	 */
	protected function validate( $data ) {
		$valid =
			parent::validate( $data ) &&
			! empty( $data['user_pass'] ) &&
			$this->validate_password_data( $data );

		return $valid;
	}
}
