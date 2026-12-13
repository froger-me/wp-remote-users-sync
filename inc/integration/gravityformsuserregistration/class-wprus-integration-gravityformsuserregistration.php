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
		add_action( 'gform_user_updated', array( $this, 'track_completed_user' ), PHP_INT_MAX );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'gform_user_registration_meta_value', array( $this, 'remember_feed_settings' ), PHP_INT_MAX, 5 );
			add_filter( 'gform_disable_registration', array( $this, 'check_before_processing' ), PHP_INT_MAX, 3 );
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
