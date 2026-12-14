<?php
/**
 * Handle LearnDash registration messages, payment failures and completed imports.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/class-wprus-integration-base.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-saved-password.php';

/** Supplement LearnDash's own operations without replacing other plugins' forms. */
class Wprus_Integration_Sfwd_Lms extends Wprus_Integration_Base {
	use Wprus_Integration_Saved_Password;

	/**
	 * Shared account creation sender.
	 *
	 * @var Wprus_Api_Create|null
	 */
	private $create;
	/**
	 * Whether LearnDash is processing a payment notification.
	 *
	 * @var bool
	 */
	private $payment_processing = false;
	/**
	 * Whether LearnDash's payment code is about to insert its own account.
	 *
	 * @var bool
	 */
	private $creating_payment_user = false;
	/**
	 * Current exported account record, indexed by its old ID.
	 *
	 * @var array
	 */
	private $import_records = array();
	/**
	 * Accounts created by this import, indexed by saved user ID.
	 *
	 * @var array
	 */
	private $imported_users = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register callbacks only for LearnDash operations and their recorded accounts.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_api( $integration );

		$this->create = $integration->api['create'] ?? null;

		add_action( 'learndash_payment_gateway_event_processed', array( $this, 'finish_payment_event' ), PHP_INT_MAX );
		add_action( 'user_register', array( $this, 'remember_imported_user' ), PHP_INT_MIN + 101, 2 );
		add_action( 'learndash_import_importer_processed', array( $this, 'finish_import' ), PHP_INT_MAX );
		add_action( 'learndash_import_task_handled', array( $this, 'finish_import' ), PHP_INT_MAX, 0 );

		add_filter( 'learndash_import_decoded_file_line_data', array( $this, 'remember_import_record' ), PHP_INT_MAX );
		add_filter( 'wprus_allow_outgoing_action', array( $this, 'wait_for_import' ), PHP_INT_MAX, 4 );
		add_filter( 'wprus_action_data', array( $this, 'attach_imported_password' ), PHP_INT_MAX, 3 );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'learndash_registration_errors', array( $this, 'registration_messages' ), PHP_INT_MAX );
			add_filter( 'learndash_payment_gateway_event_ignore', array( $this, 'begin_payment_event' ), PHP_INT_MAX );
			add_filter( 'learndash_payment_gateway_get_username_from_email', array( $this, 'prepare_payment_user' ), PHP_INT_MAX );
			add_filter( 'wprus_validate_user_creation', array( $this, 'return_payment_error' ), PHP_INT_MAX );
		}
	}

	/**
	 * Make WPRUS error codes visible after LearnDash redirects a rejected signup.
	 *
	 * @param array $messages LearnDash's recognized error codes and messages.
	 * @return array Existing messages and WPRUS account errors.
	 */
	public function registration_messages( $messages ) {

		foreach ( array( 'wprus_username_exists', 'wprus_email_exists', 'wprus_identity_unavailable' ) as $code ) {
			$messages += array( $code => $this->identity->get_public_error_message( new WP_Error( $code ) ) );
		}

		return $messages;
	}

	/**
	 * Remember the LearnDash payment operation without skipping any validation.
	 *
	 * @param bool $ignore Whether earlier callbacks rejected payment processing.
	 * @return bool Unchanged processing decision.
	 */
	public function begin_payment_event( $ignore ) {
		$this->payment_processing    = ! $ignore;
		$this->creating_payment_user = false;

		return $ignore;
	}

	/**
	 * Identify the account insertion inside LearnDash's own payment code.
	 *
	 * @param bool $shorten Whether LearnDash should shorten the generated username.
	 * @return bool Unchanged username setting.
	 */
	public function prepare_payment_user( $shorten ) {
		$this->creating_payment_user = $this->payment_processing;

		return $shorten;
	}

	/**
	 * Stop a rejected LearnDash payment account with a JSON error instead of an exception.
	 *
	 * @param true|false|WP_Error $result WPRUS's existing account creation decision.
	 * @return true|false|WP_Error Unchanged decision when creation may continue.
	 */
	public function return_payment_error( $result ) {

		if ( ! $this->creating_payment_user ) {
			return $result;
		}

		$this->creating_payment_user = false;

		if ( is_wp_error( $result ) ) {
			$result = $this->use_email_registration_message( $result );
			$code   = $result->get_error_code();

			wp_send_json_error(
				new WP_Error( $code, $this->identity->get_public_error_message( $result ) ),
				'wprus_identity_unavailable' === $code ? 503 : 409
			);
		}

		return $result;
	}

	/**
	 * End payment-specific error handling after the LearnDash operation finishes.
	 *
	 * @return void
	 */
	public function finish_payment_event() {
		$this->payment_processing    = false;
		$this->creating_payment_user = false;
	}

	/**
	 * Remember only user records read by LearnDash's own import file handler.
	 *
	 * @param array $record Decoded import record.
	 * @return array Unchanged record.
	 */
	public function remember_import_record( $record ) {

		if ( isset( $record['wp_user']['ID'], $record['wp_user']['user_login'], $record['wp_user']['user_email'], $record['wp_user']['user_pass'] ) ) {
			$this->import_records = array( $record['wp_user']['ID'] => $record['wp_user'] );
		}

		return $record;
	}

	/**
	 * Delay sending only accounts inserted from a remembered LearnDash import record.
	 *
	 * @param int   $user_id Newly created account ID.
	 * @param array $data Original WordPress insertion fields.
	 * @return void
	 */
	public function remember_imported_user( $user_id, $data ) {
		$old_id = $data['meta_input']['learndash_imported_from_user_id'] ?? 0;
		$record = $this->import_records[ $old_id ] ?? null;
		$login  = $data['user_login'] ?? '';
		$email  = $data['user_email'] ?? '';

		if ( ! $record || $login !== $record['user_login'] || $email !== $record['user_email'] ) {
			return;
		}

		$this->imported_users[ $user_id ] = array(
			'hash'  => $record['user_pass'],
			'ready' => false,
		);

		unset( $this->import_records[ $old_id ] );
	}

	/**
	 * Hold account and password operations until the imported password is restored.
	 *
	 * @param bool   $allowed Earlier permission decision.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving site's URL.
	 * @param array  $data Outgoing fields.
	 * @return bool Whether this operation may be sent now.
	 */
	public function wait_for_import( $allowed, $endpoint, $url, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WPRUS supplies the URL before the account fields.

		if ( ! $this->imported_users ) {
			return $allowed;
		}

		$user     = get_user_by( 'login', $data['username'] ?? '' );
		$imported = $user ? ( $this->imported_users[ $user->ID ] ?? null ) : null;

		return $allowed && ( ! $imported || $imported['ready'] || ! in_array( $endpoint, array( 'create', 'update', 'password' ), true ) );
	}

	/**
	 * Send each completed imported account once, with its final saved fields.
	 *
	 * @param Learndash_Admin_Import|null $importer Completed importer, or null after the whole task.
	 * @return void
	 */
	public function finish_import( $importer = null ) {

		if ( null !== $importer && ! $importer instanceof Learndash_Admin_Import_Users ) {
			return;
		}

		foreach ( $this->imported_users as $user_id => $imported ) {
			$user = get_userdata( $user_id );

			if ( $imported['ready'] || ! $user || ( null === $importer && $user->user_pass !== $imported['hash'] ) ) {
				continue;
			}

			$this->imported_users[ $user_id ]['ready'] = true;

			if ( $this->create instanceof Wprus_Api_Create ) {
				$this->create->notify_remote( $user->ID );
			}
		}

		$this->import_records = array();
	}

	/**
	 * Identify the saved imported hash instead of sending it as an original password.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Receiving site's URL.
	 * @return array Fields with the completed imported account's saved password.
	 */
	public function attach_imported_password( $data, $endpoint, $url ) {

		if ( ! $this->imported_users ) {
			return $data;
		}

		$user     = get_user_by( 'login', $data['username'] ?? '' );
		$imported = $user ? ( $this->imported_users[ $user->ID ] ?? null ) : null;

		return $imported && $imported['ready'] && in_array( $endpoint, array( 'create', 'update', 'password' ), true )
			? $this->with_saved_password( $data, $url, $user->ID )
			: $data;
	}
}
