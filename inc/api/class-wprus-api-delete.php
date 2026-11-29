<?php
/**
 * Send and receive user deletion requests.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/** Handle the Delete action for connected sites. */
class Wprus_Api_Delete extends Wprus_Api_Abstract {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the hook that sends local user deletions.
	 *
	 * @return void No value is returned.
	 */
	public function init_notification_hooks() {
		add_action( 'delete_user', array( $this, 'notify_remote' ), PHP_INT_MAX - 100, 2 );
	}

	/**
	 * Receive a user deletion allowed by this site's settings.
	 *
	 * @return bool Whether the user was deleted.
	 */
	public function handle_notification() {
		$data = $this->get_data_post();

		if ( ! $this->validate( $data ) ) {
			$this->set_response_error( 'invalid_delete_request', 400 );
			Wprus_Logger::log(
				__( 'Delete action failed - received invalid data.', 'wp-remote-users-sync' ),
				'alert',
				'db_log'
			);

			return false;
		}

		$data          = $this->sanitize( $data );
		$site          = $this->get_active_site_for_action( $this->endpoint, $data['base_url'] );
		$user          = null;
		$user_reassign = null;

		if ( $site ) {
			$reassign      = null;
			$user          = get_user_by( 'login', $data['username'] );
			$user_reassign = ( $data['reassign_username'] ) ? get_user_by( 'login', $data['reassign_username'] ) : false;

			if ( $user_reassign ) {
				$reassign = $user_reassign->ID;
			}

			if ( $user && ! wp_delete_user( $user->ID, $reassign ) ) {
				$this->set_response_error( 'user_deletion_failed', 422 );

				return false;
			}

			if ( ! $user ) {
				$this->set_response_error( 'user_not_found', 404 );
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username ; %2$s is the caller.
						__( 'Delete action failed - user "%1$s" from %2$s was not found locally.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url']
					),
					'alert',
					'db_log'
				);
			} elseif ( ! $user_reassign && $data['reassign_username'] ) {
				$this->set_response_error(
					'reassignment_user_not_found',
					422,
					array(
						'account_deleted'    => true,
						'content_reassigned' => false,
					)
				);
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username, %2$s is the caller, %3$s is the reassign username.
						__( 'Delete action - successfully deleted user "%1$s" from %2$s but failed to reassign content to %3$s.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url'],
						$data['reassign_username']
					),
					'warning',
					'db_log'
				);
			} elseif ( $user_reassign ) {
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username, %2$s is the caller, %3$s is the reassign username.
						__( 'Delete action - successfully deleted user "%1$s" from %2$s and reassigned content to %3$s.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url'],
						$data['reassign_username']
					),
					'success',
					'db_log'
				);
			} else {
				Wprus_Logger::log(
					sprintf(
						// translators: %1$s is the username, %2$s is the caller.
						__( 'Delete action - successfully deleted user "%1$s" from %2$s.', 'wp-remote-users-sync' ),
						$data['username'],
						$site['url']
					),
					'success',
					'db_log'
				);
			}
		} else {
			$this->set_response_error( 'delete_not_allowed', 403 );
			Wprus_Logger::log(
				sprintf(
					// translators: %s is the url of the caller.
					__( 'Delete action failed - incoming delete action not enabled for %s', 'wp-remote-users-sync' ),
					$data['base_url']
				),
				'alert',
				'db_log'
			);
		}

		return $site && $user && ( $user_reassign || ! $data['reassign_username'] );
	}

	/**
	 * Send a local user deletion to connected sites.
	 *
	 * @param int      $user_id  ID of the deleted user.
	 * @param int|null $reassign ID of the user receiving that user's content.
	 * @return void No value is returned.
	 */
	public function notify_remote( $user_id, $reassign ) {
		$sites = $this->settings->get_sites( $this->endpoint, 'outgoing' );

		if ( ! empty( $sites ) ) {
			$user          = get_user_by( 'ID', $user_id );
			$user_reassign = get_user_by( 'ID', $reassign );

			Wprus_Logger::log(
				sprintf(
					// translators: %s is the username.
					__( 'Delete action - firing action for username "%s"', 'wp-remote-users-sync' ),
					$user->user_login
				),
				'info',
				'db_log'
			);

			foreach ( $sites as $index => $site ) {
				$this->fire_action(
					$site['url'],
					array(
						'username'          => $user->user_login,
						'reassign_username' => ( $user_reassign ) ? $user_reassign->user_login : false,
					)
				);
			}
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Supply the optional content reassignment name.
	 *
	 * @param array $data Received request data.
	 * @return array Request data with a reassignment name or false.
	 */
	protected function sanitize( $data ) {
		$data['reassign_username'] = isset( $data['reassign_username'] ) ? $data['reassign_username'] : false;

		return $data;
	}
}
