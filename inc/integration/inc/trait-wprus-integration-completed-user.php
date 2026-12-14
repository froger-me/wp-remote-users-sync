<?php
/**
 * Send completed integration accounts after their final fields and passwords are saved.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wprus-integration-base.php';
require_once __DIR__ . '/trait-wprus-integration-saved-password.php';

/** Share completed-account delivery across registration and activation integrations. */
trait Wprus_Integration_Completed_User {
	use Wprus_Integration_Saved_Password;

	/**
	 * Completed accounts indexed by username.
	 *
	 * @var array
	 */
	private $completed_users = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Collect final metadata and passwords after registration, activation or updates.
	 *
	 * @param int $user_id Completed account ID.
	 * @return void
	 */
	public function track_completed_user( $user_id ) {
		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return;
		}

		$this->completed_users[ $user->user_login ] = $user->ID;

		$this->track_account( $user->ID );

		add_action( 'shutdown', array( $this, 'send_saved_passwords' ), PHP_INT_MAX - 100 );
	}

	/**
	 * Send the final password when account updates are disabled.
	 *
	 * @return void
	 */
	public function send_saved_passwords() {

		if ( ! $this->password instanceof Wprus_Api_Password ) {
			return;
		}

		foreach ( $this->settings->get_sites( 'password', 'outgoing' ) as $site ) {

			if ( ! empty( $site['outgoing_actions']['update'] ) ) {
				continue;
			}

			foreach ( $this->completed_users as $username => $user_id ) {
				$this->password->fire_action( $site['url'], array( 'username' => $username ) );
			}
		}
	}

	/**
	 * Replace temporary passwords with each completed account's final saved password.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving site's configured URL.
	 * @return array Account fields with an explicitly identified saved password hash.
	 */
	public function attach_saved_password( $data, $endpoint, $url ) {

		if ( ! in_array( $endpoint, array( 'update', 'password' ), true ) || ! isset( $data['username'], $this->completed_users[ $data['username'] ] ) ) {
			return $data;
		}

		return $this->with_saved_password( $data, $url, $this->completed_users[ $data['username'] ] );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Register completed-account delivery using the shared API objects.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	protected function init_user_completion( $integration ) {
		$this->init_api( $integration );

		add_filter( 'wprus_action_data', array( $this, 'attach_saved_password' ), PHP_INT_MAX, 3 );
	}
}
