<?php
/**
 * Check MemberPress registrations and email changes before saving accounts.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/inc/class-wprus-integration-base.php';

/** Return connected-site account check failures through MemberPress form errors. */
class Wprus_Integration_MemberPress extends Wprus_Integration_Base {
	/**
	 * Account details captured before MemberPress changes the username.
	 *
	 * @var array
	 */
	private $original_accounts = array();
	/**
	 * Username availability results for email changes within this request.
	 *
	 * @var array
	 */
	private $username_checks = array();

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
		$this->init_api( $integration );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_action( 'wprus_user_creation_rejected', array( $this, 'handle_cart_creation_result' ), 10, 4 );
			add_action( 'init', array( $this, 'check_email_before_username_change' ), 9 );
			add_action( 'wprus_user_email_change_rejected', array( $this, 'restore_rejected_account' ) );

			add_filter( 'wprus_validate_user_creation', array( $this, 'validate_cart_creation' ), 10 );
			add_filter( 'wprus_action_data', array( $this, 'attach_previous_username' ), PHP_INT_MAX - 1, 2 );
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
			$errors[ $code ] = $options->username_is_email && 'wprus_username_exists' === $code
				? $this->identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) )
				: $result->get_error_message( $code );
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
		$process = sanitize_text_field( (string) filter_input( INPUT_POST, 'mepr-process-account', FILTER_UNSAFE_RAW ) );
		$nonce   = sanitize_text_field( (string) filter_input( INPUT_POST, 'mepr_account_nonce', FILTER_UNSAFE_RAW ) );

		if (
			! is_user_logged_in() ||
			'Y' !== $process ||
			! wp_verify_nonce( $nonce, 'update_account' )
		) {
			return;
		}

		$user  = wp_get_current_user();
		$email = sanitize_email( (string) filter_input( INPUT_POST, 'user_email', FILTER_UNSAFE_RAW ) );

		if ( ! is_email( $email ) ) {
			return;
		}

		// MemberPress must also accept the ordinary account fields before renaming.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,AnyapeCodingStandard.Security.RequestInput.DirectAccess -- MemberPress must validate the exact WordPress-prepared form it will save; the nonce was verified above.
		$errors = MeprUser::validate_account( $_POST, MeprUsersCtrl::validate_extra_profile_fields( null, null, new MeprUser( $user->ID ) ) );

		if ( $errors ) {
			remove_action( 'init', array( MeprCtrlFactory::fetch( 'account' ), 'maybe_update_username' ) );

			return;
		}

		$this->remember_account( $user );

		$result = $this->check_email_change( $user, $email );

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
		if ( ! empty( $errors ) || ! $user ) {
			return $errors;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- MemberPress verifies the account form before running either validation filter.
		$email = sanitize_email( (string) filter_input( INPUT_POST, 'user_email', FILTER_UNSAFE_RAW ) );

		if ( ! is_email( $email ) ) {
			return $errors;
		}

		$this->remember_account( $user );

		$result = $this->check_email_change( $user, $email );

		if ( is_wp_error( $result ) ) {
			$errors[] = $this->identity->get_public_error_message( $result, 'email_change' );
		}

		return $errors;
	}

	/**
	 * Undo MemberPress's early rename after the final email check rejects the save.
	 *
	 * @param int $user_id Account being updated.
	 * @return void
	 */
	public function restore_rejected_account( $user_id ) {

		if ( ! isset( $this->original_accounts[ $user_id ] ) ) {
			return;
		}

		global $wpdb;

		$old  = $this->original_accounts[ $user_id ];
		$user = get_userdata( $user_id );

		if ( $user && $user->user_login !== $old['username'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress cannot restore user_login through wp_update_user().
			$wpdb->update(
				$wpdb->users,
				array(
					'user_login'   => $old['username'],
					'display_name' => $old['display_name'],
				),
				array( 'ID' => $user_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			clean_user_cache( $user );

			if ( get_current_user_id() === (int) $user_id ) {
				wp_set_current_user( 0 );
				wp_set_current_user( $user_id );
				wp_set_auth_cookie( $user_id, true );
			}
		}
	}

	/**
	 * Identify the existing remote account when MemberPress renamed the local one.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $endpoint Operation being sent.
	 * @return array Account fields including the previous username for a rename.
	 */
	public function attach_previous_username( $data, $endpoint ) {

		if ( 'update' !== $endpoint || ! is_array( $data ) || ! isset( $data['username'] ) ) {
			return $data;
		}

		$user = get_user_by( 'login', $data['username'] );
		$old  = $user ? ( $this->original_accounts[ $user->ID ] ?? null ) : null;

		if ( $old && $old['username'] !== $user->user_login ) {
			$data['previous_username'] = $old['username'];
			$data['identity_email']    = $old['email'];
		}

		return $data;
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Keep the first account details from before MemberPress's direct username write.
	 *
	 * @param WP_User|MeprUser $user Account being edited.
	 * @return void
	 */
	private function remember_account( $user ) {

		if ( ! isset( $this->original_accounts[ $user->ID ] ) ) {
			$this->original_accounts[ $user->ID ] = array(
				'username'     => $user->user_login,
				'email'        => $user->user_email,
				'display_name' => $user->display_name,
			);
		}
	}

	/**
	 * Check both the new email and any email-based username before MemberPress writes.
	 *
	 * @param WP_User|MeprUser $user Account being edited.
	 * @param string           $email Proposed email address.
	 * @return true|WP_Error Whether the account changes are available on connected sites.
	 */
	private function check_email_change( $user, $email ) {
		$result = $this->identity->check_email_change( $user->ID, $email );
		$old    = $this->original_accounts[ $user->ID ];

		if (
			is_wp_error( $result ) ||
			! MeprOptions::fetch()->username_is_email ||
			$old['username'] !== $old['email'] ||
			$old['email'] === $email ||
			username_exists( $email )
		) {
			return $result;
		}

		$key = $user->ID . ':' . $email;

		if ( ! isset( $this->username_checks[ $key ] ) ) {
			$this->username_checks[ $key ] = true;

			foreach ( $this->settings->get_sites() as $site ) {

				if ( ! array_filter( $site['outgoing_actions'] ) ) {
					continue;
				}

				$checked = $this->identity->check_remote_site( $site, $email, $email );

				if ( is_wp_error( $checked ) || $checked['username_exists'] ) {
					$this->username_checks[ $key ] = is_wp_error( $checked ) ? $checked : new WP_Error( 'wprus_email_exists' );

					break;
				}
			}
		}

		return $this->username_checks[ $key ];
	}
}
