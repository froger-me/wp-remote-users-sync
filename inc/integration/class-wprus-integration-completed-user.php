<?php
/**
 * Send completed integration accounts after their final fields and passwords are saved.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Share completed-account delivery across registration and activation integrations. */
abstract class Wprus_Integration_Completed_User {
	/**
	 * Shared user update sender.
	 *
	 * @var Wprus_Api_Update|null
	 */
	protected $update;
	/**
	 * Shared password sender.
	 *
	 * @var Wprus_Api_Password|null
	 */
	protected $password;
	/**
	 * Configured connected sites and their permissions.
	 *
	 * @var Wprus_Settings
	 */
	protected $settings;
	/**
	 * Completed accounts indexed by username.
	 *
	 * @var array
	 */
	private $completed_users = array();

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
	 * Register the third-party plugin's account callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	abstract public function wprus_integration_run( $integration );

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

		if ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user->ID );
		}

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

		unset( $data['user_pass'] );

		$site = $this->settings->get_site( $url );
		$user = get_userdata( $this->completed_users[ $data['username'] ] );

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
		$this->settings = $integration->settings;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_filter( 'wprus_action_data', array( $this, 'attach_saved_password' ), PHP_INT_MAX, 3 );
	}
}
