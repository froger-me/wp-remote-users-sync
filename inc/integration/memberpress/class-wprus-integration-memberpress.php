<?php
/**
 * Check MemberPress registrations and email changes before saving accounts.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Return connected-site account check failures through MemberPress form errors. */
class Wprus_Integration_MemberPress {
	/**
	 * Shared account checker.
	 *
	 * @var Wprus_Api_Identity
	 */
	private $identity;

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
	 * Register registration and account checks with MemberPress.
	 *
	 * @param Wprus_Integration $integration Shared plugin objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_action( 'wprus_user_creation_rejected', array( $this, 'handle_cart_creation_result' ), 10, 4 );
			add_action( 'init', array( $this, 'check_email_before_username_change' ), 9 );

			add_filter( 'wprus_validate_user_creation', array( $this, 'validate_cart_creation' ), 10 );
			add_filter( 'mepr_validate_signup', array( $this, 'validate_registration' ), PHP_INT_MAX, 2 );
			add_filter( 'mepr_validate_account', array( $this, 'validate_account_email' ), PHP_INT_MAX, 2 );
			add_filter( 'mepr_validate_account_ajax', array( $this, 'validate_account_email' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Approve new accounts or return errors before MemberPress saves them.
	 *
	 * @param array $errors Existing MemberPress registration errors.
	 * @param array $params Submitted registration fields, still slashed by WordPress.
	 * @return array Registration errors, including any connected-site failure.
	 */
	public function validate_registration( $errors, $params ) {

		if ( ! empty( $errors ) || is_user_logged_in() ) {
			return $errors;
		}

		$options  = MeprOptions::fetch();
		$email    = sanitize_email( wp_unslash( $params['user_email'] ?? '' ) );
		$username = $options->username_is_email ? $email : sanitize_user( wp_unslash( $params['user_login'] ?? '' ) );
		$result   = $this->identity->validate_registration( new WP_Error(), $username, $email );

		foreach ( $result->get_error_codes() as $code ) {
			$errors[ $code ] = $result->get_error_message( $code );
		}

		return $errors;
	}

	/**
	 * Select MemberPress cart feedback after the default creation check fails.
	 *
	 * @param true|WP_Error|false $result Current creation decision.
	 * @return true|WP_Error|false False for a rejected cart account, otherwise unchanged.
	 */
	public function validate_cart_creation( $result ) {

		if ( is_wp_error( $result ) ) {

			foreach ( array( 'mepr_cart_checkout_validate_step', 'mepr_cart_create_payment_intent', 'mepr_cart_place_order' ) as $action ) {

				if ( doing_action( 'wp_ajax_nopriv_' . $action ) || doing_action( 'wp_ajax_' . $action ) ) {
					return false;
				}
			}
		}

		return $result;
	}

	/**
	 * Show WPRUS's account check errors in MemberPress cart checkout.
	 *
	 * @param string        $username Final username.
	 * @param string        $email Final email address.
	 * @param array         $data User fields WordPress was about to save.
	 * @param true|WP_Error $checked_result Connected-site availability result.
	 * @return void
	 */
	public function handle_cart_creation_result( $username, $email, $data, $checked_result ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress passes the checked result as the fourth argument.

		if ( false !== $this->validate_cart_creation( $checked_result ) ) {
			return;
		}

		$code    = $checked_result->get_error_code();
		$message = 'wprus_username_exists' === $code
			? $this->identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) )
			: $this->identity->get_public_error_message( $checked_result );

		wp_send_json_error(
			array(
				'code'    => $code,
				'message' => $message,
			),
			422
		);
	}

	/**
	 * Stop MemberPress from renaming the username before a rejected email save.
	 *
	 * @return void
	 */
	public function check_email_before_username_change() {

		if (
			! is_user_logged_in() ||
			'Y' !== sanitize_text_field( wp_unslash( $_POST['mepr-process-account'] ?? '' ) ) ||
			! isset( $_POST['mepr_account_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mepr_account_nonce'] ) ), 'update_account' )
		) {
			return;
		}

		$user  = wp_get_current_user();
		$email = sanitize_email( wp_unslash( $_POST['user_email'] ?? '' ) );

		if ( ! is_email( $email ) ) {
			return;
		}

		$result = $this->identity->check_email_change( $user->ID, $email );

		if ( is_wp_error( $result ) ) {
			remove_action( 'init', array( MeprCtrlFactory::fetch( 'account' ), 'maybe_update_username' ) );
		}
	}

	/**
	 * Return email errors through both MemberPress account forms before saving.
	 *
	 * @param array    $errors Existing form errors.
	 * @param MeprUser $user Account being edited.
	 * @return array Account form errors.
	 */
	public function validate_account_email( $errors, $user ) {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- MemberPress verifies the account form before running either validation filter.
		if ( ! empty( $errors ) || ! $user || ! isset( $_POST['user_email'] ) ) {
			return $errors;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- MemberPress verifies the account form before running either validation filter.
		$email = sanitize_email( wp_unslash( $_POST['user_email'] ) );

		if ( ! is_email( $email ) ) {
			return $errors;
		}

		$result = $this->identity->check_email_change( $user->ID, $email );

		if ( is_wp_error( $result ) ) {
			$errors[ $result->get_error_code() ] = $this->identity->get_public_error_message( $result, 'email_change' );
		}

		return $errors;
	}
}
