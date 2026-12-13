<?php
/**
 * Validate WooCommerce customer registrations and email changes against connected sites.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';

/** Check customer accounts before saving and synchronize their completed fields. */
class Wprus_Integration_WooCommerce extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;
	use Wprus_Integration_Completed_User {
		attach_saved_password as private attach_completed_password;
	}

	/**
	 * Email addresses indexed by usernames generated in this request.
	 *
	 * @var array
	 */
	private $generated_usernames = array();
	/**
	 * Customer whose WooCommerce data store is about to update WordPress.
	 *
	 * @var int
	 */
	private $saving_customer_id = 0;
	/**
	 * Account form whose next WordPress update must preserve validated identity.
	 *
	 * @var int
	 */
	private $saving_account_id = 0;
	/**
	 * Registration fields validated immediately before WooCommerce calls WordPress.
	 *
	 * @var array
	 */
	private $creating_customer = array();
	/**
	 * Whether WooCommerce's checkout API is handling this customer save.
	 *
	 * @var bool
	 */
	private $store_checkout = false;
	/**
	 * Accounts created or whose passwords changed during this request.
	 *
	 * @var array
	 */
	private $changed_passwords = array();
	/**
	 * Saved WooCommerce accounts, indexed by username.
	 *
	 * @var array
	 */
	private $saved_customers = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Run the integration - set the properties needed for other filters
	 *
	 * @param Wprus_Integration $integration Main integration object.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		add_filter( 'woocommerce_new_customer_username', array( $this, 'remember_generated_username' ), PHP_INT_MAX, 2 );

		add_action( 'woocommerce_created_customer', array( $this, 'track_created_customer' ), PHP_INT_MAX );
		add_action( 'woocommerce_new_customer', array( $this, 'track_created_customer' ), PHP_INT_MAX );
		add_action( 'woocommerce_update_customer', array( $this, 'track_saved_customer' ), PHP_INT_MAX );
		add_action( 'woocommerce_save_account_details', array( $this, 'track_saved_customer' ), PHP_INT_MAX );
		add_action( 'wp_update_user', array( $this, 'remember_password_update' ), PHP_INT_MAX, 3 );

		if (
			$this->identity instanceof Wprus_Api_Identity
		) {

			add_action( 'woocommerce_save_account_details_errors', array( $this, 'validate_account_email' ), PHP_INT_MAX, 2 );
			add_action( 'woocommerce_before_customer_object_save', array( $this, 'validate_customer_email' ), PHP_INT_MAX );
			add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( $this, 'validate_store_checkout_customer' ), PHP_INT_MAX );

			add_filter( 'woocommerce_registration_errors', array( $this, 'woocommerce_registration_errors' ), PHP_INT_MAX, 3 );
			add_filter( 'woocommerce_new_customer_data', array( $this, 'validate_final_registration' ), PHP_INT_MAX );
			add_filter( 'woocommerce_update_customer_args', array( $this, 'prepare_customer_update' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_wordpress_customer_save' ), PHP_INT_MAX - 1, 4 );
		}
	}

	/**
	 * Collect a new customer's completed account and its initial password.
	 *
	 * @param int $user_id Created account ID.
	 * @return void
	 */
	public function track_created_customer( $user_id ) {
		$this->changed_passwords[ $user_id ] = true;

		$this->track_completed_user( $user_id );
	}

	/**
	 * Keep unrelated cached passwords out of customer profile updates.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $endpoint Operation being sent.
	 * @param string $url Connected site's URL.
	 * @return array Account fields with only an intentionally changed password.
	 */
	public function attach_saved_password( $data, $endpoint, $url ) {

		if ( 'update' === $endpoint && isset( $data['username'], $this->saved_customers[ $data['username'] ] ) && ! isset( $this->changed_passwords[ $this->saved_customers[ $data['username'] ] ] ) ) {
			unset( $data['user_pass'], $data['user_pass_is_hash'], $data['user_pass_hash_type'] );
		}

		return $this->attach_completed_password( $data, $endpoint, $url );
	}

	/**
	 * Remember accepted password updates before WooCommerce clears its password field.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress user fields.
	 * @param array $raw Fields originally supplied to wp_update_user().
	 * @return void
	 */
	public function remember_password_update( $user_id, $data, $raw ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress passes the saved fields before the original input.

		if ( isset( $raw['user_pass'] ) ) {
			$this->changed_passwords[ $user_id ] = true;
		}
	}

	/**
	 * Collect final customer fields without resending passwords after unrelated edits.
	 *
	 * @param int $user_id Saved account ID.
	 * @return void
	 */
	public function track_saved_customer( $user_id ) {

		$user = get_userdata( $user_id );

		if ( ! $user ) {
			return;
		}

		$this->saved_customers[ $user->user_login ] = $user_id;

		if ( isset( $this->changed_passwords[ $user_id ] ) ) {
			$this->track_completed_user( $user_id );
		} elseif ( $this->update instanceof Wprus_Api_Update ) {
			$this->update->track_updates( $user_id );
		}
	}

	/**
	 * Remember that the customer did not choose this username.
	 *
	 * @param string $username Generated username.
	 * @param string $email Customer email.
	 * @return string Unchanged username.
	 */
	public function remember_generated_username( $username, $email ) {
		$this->generated_usernames[ $username ] = $email;

		return $username;
	}

	/**
	 * Validate My Account and checkout registration, including generated usernames.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Username chosen by WooCommerce.
	 * @param string   $email Email address being registered.
	 * @return WP_Error Registration errors.
	 */
	public function woocommerce_registration_errors( $errors, $username, $email ) {
		$errors = $this->identity->validate_registration( $errors, $username, $email );

		return ( $this->generated_usernames[ $username ] ?? null ) === $email ? $this->use_email_registration_message( $errors ) : $errors;
	}

	/**
	 * Show an error before WooCommerce tries to save a rejected email change.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param stdClass $user Proposed account fields.
	 */
	public function validate_account_email( $errors, $user ) {

		if ( $errors->has_errors() || ! isset( $user->ID, $user->user_email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user->ID, $user->user_email );

		if ( is_wp_error( $result ) ) {
			$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ) );
		} else {
			$this->saving_account_id = (int) $user->ID;
		}
	}

	/**
	 * Stop customer saves that would otherwise ignore WordPress's rejected update.
	 *
	 * @param WC_Customer $customer Customer being saved.
	 * @return void
	 * @throws WC_Data_Exception When the proposed email cannot be used.
	 */
	public function validate_customer_email( $customer ) {

		if ( ! $customer->get_id() || ! array_key_exists( 'email', $customer->get_changes() ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $customer->get_id(), $customer->get_email() );

		if ( is_wp_error( $result ) ) {
			$this->throw_account_error( $result, 'email_change' );
		}
	}

	/**
	 * Validate account fields after WooCommerce extensions have prepared them.
	 *
	 * @param array $data Final registration fields.
	 * @return array Unchanged account fields after validation.
	 */
	public function validate_final_registration( $data ) {
		$result = $this->check_registration_result( new WP_Error(), $data['user_login'], $data['user_email'] );

		if ( ( $this->generated_usernames[ $data['user_login'] ] ?? null ) === $data['user_email'] ) {
			$result = $this->use_email_registration_message( $result );
		}

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			$this->throw_account_error( $result, 'registration' );
		}

		$this->creating_customer = array(
			'user_login' => $data['user_login'],
			'user_email' => $data['user_email'],
		);

		return $data;
	}

	/**
	 * Preserve current email when an old customer object saves unrelated fields.
	 *
	 * @param array       $data Fields the data store will pass to WordPress.
	 * @param WC_Customer $customer Customer being saved.
	 * @return array Fields with any unchanged, previously loaded email omitted.
	 */
	public function prepare_customer_update( $data, $customer ) {

		if (
			! array_key_exists( 'email', $customer->get_changes() ) &&
			isset( $data['user_email'] ) &&
			$data['user_email'] === $customer->get_email()
		) {
			unset( $data['user_email'] );
		}

		$this->saving_customer_id = (int) $data['ID'];

		return $data;
	}

	/**
	 * Check the final WordPress fields before WooCommerce creates or updates an account.
	 *
	 * WooCommerce ignores wp_update_user() errors and otherwise continues saving
	 * passwords and metadata. Throw before WordPress writes any of these fields.
	 *
	 * @param array    $data Prepared WordPress account fields.
	 * @param bool     $update Whether an existing account is being updated.
	 * @param int|null $user_id Account being updated.
	 * @param array    $userdata Original fields supplied to WordPress.
	 * @return array Unchanged fields after validation.
	 */
	public function validate_wordpress_customer_save( $data, $update, $user_id, $userdata ) {

		if ( ! $update ) {
			$original = array(
				'user_login' => $userdata['user_login'] ?? '',
				'user_email' => $userdata['user_email'] ?? '',
			);

			if ( ! $this->creating_customer || $original !== $this->creating_customer ) {
				return $data;
			}

			$this->creating_customer = array();
			$final                   = array(
				'user_login' => $data['user_login'],
				'user_email' => $data['user_email'],
			);

			if ( $final !== $original ) {
				$this->validate_final_registration( $data );

				$this->creating_customer = array();
			}

			return $data;
		}

		if ( (int) $user_id !== $this->saving_customer_id && (int) $user_id !== $this->saving_account_id ) {
			return $data;
		}

		$account_form             = (int) $user_id === $this->saving_account_id;
		$this->saving_customer_id = 0;
		$this->saving_account_id  = 0;
		$result                   = $this->identity->check_email_change( $user_id, $data['user_email'] );

		if ( is_wp_error( $result ) ) {

			if ( $account_form ) {
				wp_die( esc_html( $this->identity->get_public_error_message( $result, 'email_change' ) ), '', array( 'response' => 409 ) );
			}

			$this->throw_account_error( $result, 'email_change' );
		}

		return $data;
	}

	/**
	 * Return checkout API conflicts as account errors with the correct HTTP status.
	 *
	 * @param WC_Customer $customer Customer supplied by the checkout API.
	 * @return void
	 */
	public function validate_store_checkout_customer( $customer ) {
		$this->store_checkout = true;

		$this->validate_customer_email( $customer );
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Stop account writes using the error type expected by WooCommerce's caller.
	 *
	 * @param WP_Error $error Rejected account check.
	 * @param string   $context Registration or email_change.
	 * @return void
	 * @throws WC_Data_Exception When a normal customer save is rejected.
	 * @throws Automattic\WooCommerce\StoreApi\Exceptions\RouteException When checkout API data is rejected.
	 */
	private function throw_account_error( $error, $context ) {
		$message = $this->identity->get_public_error_message( $error, $context );

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce formats messages for its forms and API responses.
		if ( $this->store_checkout ) {
			throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException( $error->get_error_code(), $message, 409 );
		}

		throw new WC_Data_Exception( $error->get_error_code(), $message, 409 );
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}
}
