<?php
/**
 * Check Gravity Forms user submissions and send completed accounts with their saved passwords.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Connect User Registration forms and delayed account processing to WPRUS. */
class Wprus_Integration_GravityFormsUserRegistration {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity|null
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
	 * Register form checks and collect completed user records.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->settings = $integration->settings;
		$this->identity = $integration->api['identity'] ?? null;
		$this->update   = $integration->api['update'] ?? null;
		$this->password = $integration->api['password'] ?? null;

		add_action( 'gform_user_registered', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'gform_user_updated', array( $this, 'track_completed_user' ), PHP_INT_MAX );

		add_filter( 'wprus_action_data', array( $this, 'attach_saved_password' ), PHP_INT_MAX, 3 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'gform_user_registration_validation', array( $this, 'validate_form' ), PHP_INT_MAX, 3 );
			add_filter( 'gform_gravityformsuserregistration_pre_process_feeds', array( $this, 'validate_feeds' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Check the final mapped values before saving a submission or pending signup.
	 *
	 * @param array $form Form fields and validation errors.
	 * @param array $feed User Registration settings.
	 * @param int   $page Submitted page number.
	 * @return array Form with any account error on its email field.
	 */
	public function validate_form( $form, $feed, $page ) {
		$addon = gf_user_registration();

		if ( ! $addon->is_form_valid( $form ) ) {
			return $form;
		}

		$email_field = GFFormsModel::get_field( $form, $feed['meta']['email'] ?? '' );

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms defines this public field property.
		if ( ! $email_field || $email_field->pageNumber > $page || GFFormsModel::is_field_hidden( $form, $email_field, array() ) ) {
			return $form;
		}

		$entry = GFFormsModel::get_current_lead( $form );

		if ( ! is_array( $entry ) ) {
			return $form;
		}

		$result = $this->check_feed( $feed, $entry, $form );

		if ( is_wp_error( $result ) ) {
			$form = $addon->add_validation_error( $email_field->id, $form, $this->identity->get_public_error_message( $result, $addon->is_update_feed( $feed ) ? 'email_change' : 'registration' ) );
		}

		return $form;
	}

	/**
	 * Check delayed and resubmitted feeds before they can write user metadata.
	 *
	 * @param array|false $feeds User Registration feeds selected for processing.
	 * @param array       $entry Saved submission.
	 * @param array       $form Form definition.
	 * @return array|false Feeds whose accounts can be saved safely.
	 */
	public function validate_feeds( $feeds, $entry, $form ) {

		// GF selects a feed through this filter before its form validation runs.
		if ( ! is_array( $feeds ) || doing_filter( 'gform_validation' ) ) {
			return $feeds;
		}

		foreach ( $feeds as $key => $feed ) {
			$result = $this->check_feed( $feed, $entry, $form );

			if ( is_wp_error( $result ) ) {
				gf_user_registration()->add_feed_error( $this->identity->get_public_error_message( $result ), $feed, $entry, $form );

				unset( $feeds[ $key ] );
			}
		}

		return $feeds;
	}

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
	 * Private methods
	 *******************************************************************/

	/**
	 * Check the same mapped account values used when this feed saves its user.
	 *
	 * @param array $feed User Registration settings.
	 * @param array $entry Submitted or saved entry.
	 * @param array $form Form definition.
	 * @return true|WP_Error Whether the account values are available.
	 */
	private function check_feed( $feed, $entry, $form ) {
		$addon   = gf_user_registration();
		$user_id = $addon->is_update_feed( $feed ) ? $addon->get_update_user_id( $form, $feed, $entry ) : 0;
		$data    = $addon->get_user_data( $entry, $form, $feed, $user_id );

		if ( ! $data ) {
			return true;
		}

		if ( $addon->is_update_feed( $feed ) ) {
			return $this->identity->check_email_change( $user_id, $data['user_email'] );
		}

		$errors = $this->identity->validate_registration( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( $errors->has_errors() ) {
			return $errors;
		}

		return true;
	}
}
