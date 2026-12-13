<?php
/**
 * Check Gravity Forms user submissions and send completed accounts with their saved passwords.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';

/** Connect User Registration forms and delayed account processing to WPRUS. */
class Wprus_Integration_GravityFormsUserRegistration extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;
	use Wprus_Integration_Registration;

	/**
	 * Mappings last read by get_user_data(), including a background job's saved settings.
	 *
	 * @var array
	 */
	private $feed_meta = array();
	/**
	 * Account fields and metadata before Gravity Forms starts an update.
	 *
	 * @var array
	 */
	private $before_updates = array();
	/**
	 * Accounts whose successful update did not include a password change.
	 *
	 * @var array
	 */
	private $profile_only_users = array();
	/**
	 * Metadata keys restored after a rejected save, indexed by username.
	 *
	 * @var array
	 */
	private $restored_meta = array();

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
		$this->init_user_completion( $integration );

		add_action( 'gform_user_registered', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'gform_user_updated', array( $this, 'track_updated_user' ), PHP_INT_MAX, 4 );

		add_filter( 'wprus_action_data', array( $this, 'remove_rejected_fields' ), PHP_INT_MAX, 2 );
		add_filter( 'wprus_allow_outgoing_action', array( $this, 'skip_restored_metadata' ), PHP_INT_MAX, 4 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'wprus_user_email_change_rejected', array( $this, 'restore_rejected_update' ) );

			add_filter( 'gform_user_registration_update_user_id', array( $this, 'remember_update' ), PHP_INT_MAX, 4 );
			add_filter( 'gform_user_registration_meta_value', array( $this, 'remember_feed_settings' ), PHP_INT_MAX, 5 );
			add_filter( 'gform_disable_registration', array( $this, 'check_before_processing' ), PHP_INT_MAX, 3 );
			add_filter( 'gform_user_registration_validation', array( $this, 'validate_form' ), PHP_INT_MAX, 3 );
			add_filter( 'gform_gravityformsuserregistration_pre_process_feeds', array( $this, 'validate_feeds' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Collect a password only when this update supplied one, including delayed feeds.
	 *
	 * @param int          $user_id Saved account ID.
	 * @param array        $feed Processed feed.
	 * @param array        $entry Saved submission.
	 * @param string|false $password Submitted password, when supplied.
	 * @return void
	 */
	public function track_updated_user( $user_id, $feed, $entry, $password ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Gravity Forms passes the feed before the entry.
		$user = get_userdata( $user_id );

		unset( $this->before_updates[ $user_id ] );

		if ( $password || gform_get_meta( $entry['id'], 'userregistration_password' ) ) {
			unset( $this->profile_only_users[ $user->user_login ] );

			$this->track_completed_user( $user_id );
		} else {
			$this->profile_only_users[ $user->user_login ] = true;

			$this->track_account( $user_id );
		}
	}

	/**
	 * Remember the account before Gravity Forms writes its mapped metadata.
	 *
	 * @param int   $user_id Selected account ID.
	 * @param array $entry Submission being processed.
	 * @param array $form Form definition.
	 * @param array $feed Selected feed.
	 * @return int Unchanged account ID.
	 */
	public function remember_update( $user_id, $entry, $form, $feed ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Gravity Forms supplies entry and form before the feed.

		if ( $user_id && gf_user_registration()->is_update_feed( $feed ) && ! isset( $this->before_updates[ $user_id ] ) ) {
			$this->before_updates[ $user_id ] = array(
				'user' => get_userdata( $user_id ),
				'meta' => get_user_meta( $user_id ),
			);
		}

		return $user_id;
	}

	/**
	 * Restore earlier metadata writes when the final email check rejects the save.
	 *
	 * @param int $user_id Account being updated.
	 * @return void
	 */
	public function restore_rejected_update( $user_id ) {

		if ( ! isset( $this->before_updates[ $user_id ] ) ) {
			return;
		}

		$before   = $this->before_updates[ $user_id ];
		$current  = get_user_meta( $user_id );
		$username = $before['user']->user_login;

		foreach ( array_unique( array_merge( array_keys( $before['meta'] ), array_keys( $current ) ) ) as $key ) {
			$values = $before['meta'][ $key ] ?? array();

			if ( ( $current[ $key ] ?? array() ) === $values ) {
				continue;
			}

			$this->restored_meta[ $username ][ $key ] = true;

			delete_user_meta( $user_id, $key );

			foreach ( $values as $value ) {
				add_user_meta( $user_id, $key, wp_slash( maybe_unserialize( $value ) ) );
			}
		}

		global $wpdb;

		// Gravity Forms can save these two properties while processing custom mappings.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Restore the earlier writes without reapplying the email filter that rejected this save.
		$wpdb->update(
			$wpdb->users,
			array(
				'user_url'      => $before['user']->user_url,
				'user_nicename' => $before['user']->user_nicename,
			),
			array( 'ID' => $user_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		clean_user_cache( $user_id );

		$this->profile_only_users[ $username ] = true;

		$this->track_account( $user_id );
	}

	/**
	 * Exclude unchanged passwords and metadata already restored after rejection.
	 *
	 * @param array  $data Outgoing fields.
	 * @param string $endpoint Operation being sent.
	 * @return array Fields that belong to accepted changes.
	 */
	public function remove_rejected_fields( $data, $endpoint ) {
		$username = $data['username'] ?? '';

		if ( 'update' === $endpoint && isset( $this->profile_only_users[ $username ] ) && ! isset( $this->completed_users[ $username ] ) ) {
			unset( $data['user_pass'], $data['user_pass_is_hash'], $data['user_pass_hash_type'] );
		}

		if ( 'meta' === $endpoint && isset( $this->restored_meta[ $username ] ) ) {

			foreach ( array( 'add', 'update', 'delete' ) as $operation ) {

				foreach ( $this->restored_meta[ $username ] as $key => $unused ) {
					unset( $data[ $operation ][ $key ] );
				}
			}
		}

		return $data;
	}

	/**
	 * Skip Metadata when removing rejected changes leaves nothing to send.
	 *
	 * @param bool   $allowed Earlier sending decision.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving address.
	 * @param array  $data Collected changes.
	 * @return bool Whether an operation remains to be sent.
	 */
	public function skip_restored_metadata( $allowed, $endpoint, $url, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The common filter supplies the receiving address before account fields.

		if ( ! $allowed || 'meta' !== $endpoint || ! isset( $this->restored_meta[ $data['username'] ?? '' ] ) ) {
			return $allowed;
		}

		$data = $this->remove_rejected_fields( $data, $endpoint );

		return ! empty( $data['add'] ) || ! empty( $data['update'] ) || ! empty( $data['delete'] );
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
	 * Check selected feeds, including feeds loaded for pending account activation.
	 *
	 * @param array|false $feeds User Registration feeds selected for processing.
	 * @param array       $entry Saved submission.
	 * @param array       $form Form definition.
	 * @return array|false Unchanged feeds after successful account checks.
	 * @throws Wprus_Identity_Creation_Exception When a selected account is rejected.
	 */
	public function validate_feeds( $feeds, $entry, $form ) {

		// GF selects a feed through this filter before its form validation runs.
		if ( ! is_array( $feeds ) || doing_filter( 'gform_validation' ) ) {
			return $feeds;
		}

		foreach ( $feeds as $feed ) {
			$result = $this->check_feed( $feed, $entry, $form );

			if ( is_wp_error( $result ) ) {
				gf_user_registration()->add_feed_error( $this->identity->get_public_error_message( $result ), $feed, $entry, $form );

				// Removing the feed leaves GF activation without the mappings it needs.
				throw new Wprus_Identity_Creation_Exception( $this->identity->get_public_error_message( $result ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		return $feeds;
	}

	/**
	 * Keep the actual mappings read immediately before process_feed() checks its stop flag.
	 *
	 * A queued job can carry older settings than the feed currently saved in the database.
	 *
	 * @param mixed  $value Mapped field value.
	 * @param string $key Mapped user property.
	 * @param array  $meta Feed mappings.
	 * @param array  $form Form definition.
	 * @param array  $entry Saved submission.
	 * @return mixed Unchanged field value.
	 */
	public function remember_feed_settings( $value, $key, $meta, $form, $entry ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Gravity Forms passes the form before the entry.

		if ( 'email' === $key && ! empty( $entry['id'] ) ) {
			$this->feed_meta[ $entry['id'] ] = $meta;
		}

		return $value;
	}

	/**
	 * Recheck background jobs before Gravity Forms writes any user metadata.
	 *
	 * Feed selection can happen in an earlier request, before the job is queued.
	 *
	 * @param bool  $disabled Whether another callback has stopped processing.
	 * @param array $form Form definition.
	 * @param array $entry Saved submission.
	 * @return bool Whether processing must stop.
	 */
	public function check_before_processing( $disabled, $form, $entry ) {

		if ( $disabled ) {
			return $disabled;
		}

		$addon = gf_user_registration();
		$feed  = $addon->get_single_submission_feed( $entry, $form );

		if ( isset( $this->feed_meta[ $entry['id'] ] ) ) {
			$feed         = $feed ? $feed : array();
			$feed['meta'] = $this->feed_meta[ $entry['id'] ];
		}

		if ( ! $feed ) {
			return $disabled;
		}

		$result = $this->check_feed( $feed, $entry, $form );

		unset( $this->feed_meta[ $entry['id'] ] );

		if ( is_wp_error( $result ) ) {
			$addon->add_feed_error( $this->identity->get_public_error_message( $result ), $feed, $entry, $form );

			return true;
		}

		return $disabled;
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

		$errors = $this->check_registration_result( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( ! empty( $feed['meta']['username'] ) && (string) ( $feed['meta']['email'] ?? '' ) === (string) $feed['meta']['username'] ) {
			$errors = $this->use_email_registration_message( $errors );
		}

		if ( is_wp_error( $errors ) && $errors->has_errors() ) {
			return $errors;
		}

		return true;
	}
}
