<?php
/**
 * Check Easy Digital Downloads accounts and send completed profile changes.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-registration.php';
require_once dirname( __DIR__ ) . '/inc/trait-wprus-integration-completed-user.php';

/** Connect registration, checkout, automatic accounts and profile editing to WPRUS. */
class Wprus_Integration_Easy_Digital_Downloads extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;
	use Wprus_Integration_Completed_User;

	/**
	 * Native account fields waiting for WordPress insertion.
	 *
	 * @var array
	 */
	private $creating = array();
	/**
	 * Final account identity whose insertion has been rejected.
	 *
	 * @var array
	 */
	private $rejected_identity = array();
	/**
	 * Authenticated profile being saved by EDD.
	 *
	 * @var int
	 */
	private $profile_user_id = 0;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register native validation and successful-save callbacks.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		add_action( 'edd_insert_user', array( $this, 'track_completed_user' ), PHP_INT_MAX );
		add_action( 'edd_user_profile_updated', array( $this, 'track_profile' ), PHP_INT_MAX, 2 );

		if ( ! $this->identity instanceof Wprus_Api_Identity ) {
			return;
		}

		add_action( 'edd_process_register_form', array( $this, 'validate_registration' ), PHP_INT_MAX );
		add_action( 'edd_pre_process_purchase', array( $this, 'register_checkout_checks' ), PHP_INT_MAX );
		add_action( 'edd_pre_update_user_profile', array( $this, 'validate_profile' ), PHP_INT_MAX, 2 );
		add_action( 'wprus_user_creation_rejected', array( $this, 'finish_rejected_creation' ), PHP_INT_MAX, 2 );

		add_filter( 'edd_insert_user_args', array( $this, 'prepare_creation' ), PHP_INT_MAX );
		add_filter( 'edd_auto_register_insert_user_args', array( $this, 'prepare_creation' ), PHP_INT_MAX );
		add_filter( 'edd_can_create_user_for_order', array( $this, 'validate_order_account' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_pre_insert_user_data', array( $this, 'validate_wordpress_save' ), PHP_INT_MAX - 1, 4 );
		add_filter( 'wprus_validate_user_creation', array( $this, 'return_creation_error' ), PHP_INT_MAX, 3 );

		$this->register_checkout_checks();
	}

	/**
	 * Restore our checks after Stripe express checkout removes third-party checkout callbacks.
	 *
	 * @return void
	 */
	public function register_checkout_checks() {
		add_action( 'edd_checkout_error_checks', array( $this, 'validate_checkout' ), PHP_INT_MAX );
		add_action( 'edd_checkout_user_error_checks', array( $this, 'validate_checkout_user' ), PHP_INT_MAX, 2 );
		add_action( 'edds_buy_now_checkout_error_checks', array( $this, 'validate_checkout' ), PHP_INT_MAX );
		add_action( 'edds_buy_now_checkout_user_error_checks', array( $this, 'validate_checkout_user' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Check the standalone form after EDD has checked its token and required fields.
	 *
	 * @return void
	 */
	public function validate_registration() {
		$username = filter_input( INPUT_POST, 'edd_user_login' );
		$email    = filter_input( INPUT_POST, 'edd_user_email' );

		if ( is_string( $email ) && ! edd_get_errors() ) {
			$this->check_account( is_string( $username ) ? sanitize_user( $username ) : sanitize_email( $email ), sanitize_email( $email ) );
		}
	}

	/**
	 * Check explicit registration or automatic registration before checkout creates an order.
	 *
	 * @param array $data EDD's validated checkout fields.
	 * @return void
	 */
	public function validate_checkout( $data ) {

		if ( is_user_logged_in() || edd_get_errors() ) {
			return;
		}

		if ( ! empty( $data['need_new_user'] ) ) {
			$user = $data['new_user_data'];

			$this->check_account( $user['user_login'] ?? '', $user['user_email'] ?? '' );
		} elseif ( 'auto' === edd_get_option( 'logged_in_only' ) ) {
			$email = $data['guest_user_data']['user_email'] ?? sanitize_email( (string) filter_input( INPUT_POST, 'edd_email' ) );

			if ( is_email( $email ) && ! email_exists( $email ) ) {
				$this->check_account( sanitize_user( $email ), $email );
			}
		}
	}

	/**
	 * Cover checkout methods that replace EDD's first checkout validation action.
	 *
	 * @param mixed $user Prepared checkout user.
	 * @param array $data EDD's validated checkout fields.
	 * @return void
	 */
	public function validate_checkout_user( $user, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- EDD supplies the user before the validated fields.
		$this->validate_checkout( $data );
	}

	/**
	 * Check automatic accounts created by orders, imports or administrator operations.
	 *
	 * @param bool             $allowed Earlier creation decision.
	 * @param EDD\Orders\Order $order Native order.
	 * @param string           $username Generated username.
	 * @return bool Whether automatic account creation may proceed.
	 */
	public function validate_order_account( $allowed, $order, $username ) {
		return $allowed && $this->check_account( $username, $order->email );
	}

	/**
	 * Limit the final insertion check to accounts prepared by EDD.
	 *
	 * @param array $data Native user insertion fields.
	 * @return array Unchanged insertion fields.
	 */
	public function prepare_creation( $data ) {
		$this->creating = array( $data['user_login'] ?? '', $data['user_email'] ?? '' );

		return $data;
	}

	/**
	 * Check final WordPress-filtered fields before any account fields are written.
	 *
	 * @param array $data Prepared WordPress fields.
	 * @param bool  $update Whether this updates an account.
	 * @param int   $user_id Account being updated.
	 * @param array $raw Fields originally supplied to WordPress.
	 * @return array Fields, or no fields after a rejected administrator creation or profile edit.
	 */
	public function validate_wordpress_save( $data, $update, $user_id, $raw ) {

		if ( $update ) {

			if ( $this->profile_user_id === (int) $user_id ) {
				$this->profile_user_id = 0;

				if ( ! $this->check_profile_email( $user_id, $data['user_email'] ) ) {
					return array();
				}
			}

			return $data;
		}

		if ( ! $this->creating || array( $raw['user_login'] ?? '', $raw['user_email'] ?? '' ) !== $this->creating ) {
			return $data;
		}

		$this->creating = array();

		if ( ! $this->check_account( $data['user_login'], $data['user_email'] ) ) {

			if ( Wprus_Api_Identity::can_manage_users() ) {
				return array();
			}

			$this->rejected_identity = array( $data['user_login'], $data['user_email'] );
		}

		return $data;
	}

	/**
	 * Let EDD receive WordPress's insertion error instead of an uncaught exception.
	 *
	 * @param true|WP_Error $result Shared creation decision.
	 * @param string        $username Final username.
	 * @param string        $email Final email.
	 * @return bool|WP_Error Unchanged decision or a handled rejection.
	 */
	public function return_creation_error( $result, $username, $email ) {
		return array( $username, $email ) === $this->rejected_identity ? false : $result;
	}

	/**
	 * Clear this rejection and prevent the standalone form from announcing false success.
	 *
	 * @param string $username Rejected username.
	 * @param string $email Rejected email.
	 * @return void
	 */
	public function finish_rejected_creation( $username, $email ) {

		if ( array( $username, $email ) !== $this->rejected_identity ) {
			return;
		}

		$this->rejected_identity = array();

		if ( doing_action( 'edd_user_register' ) ) {
			wp_die( esc_html( implode( ' ', edd_get_errors() ) ), '', array( 'response' => 409 ) );
		}
	}

	/**
	 * Check the authenticated profile before EDD writes WordPress or customer data.
	 *
	 * @param int   $user_id Current account ID.
	 * @param array $data Proposed WordPress fields.
	 * @return void
	 */
	public function validate_profile( $user_id, $data ) {
		$this->profile_user_id = 0;

		if ( get_current_user_id() === (int) $user_id && ! edd_get_errors() && is_email( $data['user_email'] ) && $this->check_profile_email( $user_id, $data['user_email'] ) ) {
			$this->profile_user_id = (int) $user_id;
		}
	}

	/**
	 * Collect the completed profile and only a password actually saved by this edit.
	 *
	 * @param int   $user_id Updated account ID.
	 * @param array $data Saved WordPress fields.
	 * @return void
	 */
	public function track_profile( $user_id, $data ) {
		$this->profile_user_id = 0;

		$this->track_account( $user_id );

		if ( ! empty( $data['user_pass'] ) ) {
			$this->schedule_password( $user_id, $data['user_pass'] );
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Show remote account conflicts using EDD's own messages.
	 *
	 * @param string $username Proposed username.
	 * @param string $email Proposed email address.
	 * @return bool Whether registration may continue.
	 */
	private function check_account( $username, $email ) {
		$result = $this->check_registration_result( new WP_Error(), $username, $email );
		$result = sanitize_user( $email ) === $username ? $this->use_email_registration_message( $result ) : $result;

		if ( is_wp_error( $result ) && $result->has_errors() ) {
			edd_set_error( $result->get_error_code(), $this->identity->get_public_error_message( $result ) );

			return false;
		}

		return true;
	}

	/**
	 * Report remote email conflicts without changing the saved account or customer.
	 *
	 * @param int    $user_id Account being edited.
	 * @param string $email Proposed email address.
	 * @return bool Whether the email may be saved.
	 */
	private function check_profile_email( $user_id, $email ) {
		$result = $this->identity->check_email_change( $user_id, $email );

		if ( is_wp_error( $result ) ) {
			edd_set_error( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ) );

			return false;
		}

		return true;
	}
}
