<?php
/**
 * Exercise native Paid Memberships Pro account preparation and saving.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Native PMPro handlers read the temporary test requests.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- PMPro verifies these request values.
// phpcs:disable WordPress.Security.NonceVerification.Missing -- These tests supply verified requests to the native handlers.

require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Check account conflicts, final fields, saved profiles and password delivery. */
class PaidMembershipsProIntegrationTest extends Wprus_Registration_Plugin_Test_Case {
	/**
	 * WordPress guard installed for this test.
	 *
	 * @var Wprus_Api_Identity|null
	 */
	private $creation_guard;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Checkout covers ordinary and generated usernames and late field changes.
	 *
	 * @return array Checkout cases.
	 */
	public static function checkout_cases() {
		return array( array( 'available' ), array( 'username' ), array( 'email' ), array( 'unavailable' ), array( 'username', true ), array( 'filtered' ) );
	}

	/**
	 * Native and connected-site profile errors must leave all fields unchanged.
	 *
	 * @return array Profile cases.
	 */
	public static function profile_cases() {
		return array( array( 'available' ), array( 'wprus_email_exists' ), array( 'wprus_identity_unavailable' ), array( 'filtered' ), array( 'native error' ) );
	}

	/**
	 * API creation checks normal usernames and email used as the username.
	 *
	 * @return array API cases.
	 */
	public static function api_cases() {
		return array( array( 'available' ), array( 'username' ), array( 'email' ), array( 'unavailable' ), array( 'username', true ) );
	}

	/**
	 * Native checkout returns public errors before orders or duplicate accounts exist.
	 *
	 * @dataProvider checkout_cases
	 * @param string $outcome Connected-site availability.
	 * @param bool   $generated Whether PMPro generates the username.
	 * @return void
	 */
	public function test_checkout( $outcome, $generated = false ) {
		$this->start_pmpro();

		$level                   = $this->membership_level();
		$before                  = count_users()['total_users'];
		$request                 = $_REQUEST;
		$_REQUEST                = array(
			'pmpro_level'          => $level->id,
			'submit-checkout'      => 1,
			'pmpro_checkout_nonce' => wp_create_nonce( 'pmpro_checkout_nonce' ),
			'username'             => 'wprus_test_pmpro',
			'password'             => 'Accepted-Member-Password!42',
			'password2'            => 'Accepted-Member-Password!42',
			'bemail'               => 'pmpro@example.test',
			'bconfirmemail'        => 'pmpro@example.test',
			'bfirstname'           => 'Completed',
			'blastname'            => 'Member',
		);
		$GLOBALS['pmpro_msg']    = '';
		$GLOBALS['pmpro_msgt']   = '';
		$GLOBALS['pmpro_review'] = false;

		$this->queue_registration( 'filtered' === $outcome ? array( 'available', 'email' ) : $outcome );

		$change_email = static function ( $data, $update ) {

			if ( ! $update ) {
				$data['user_email'] = 'filtered@example.test';
			}

			return $data;
		};

		// Stop after the account step; full checkout completion runs in browser tests.
		add_filter( 'pmpro_checkout_order_creation_checks', '__return_false' );

		if ( $generated ) {
			add_filter( 'pmpro_skip_account_fields', '__return_true' );
		}

		if ( 'filtered' === $outcome ) {
			add_filter( 'wp_pre_insert_user_data', $change_email, 100, 2 );
		}

		try {
			include PMPRO_DIR . '/preheaders/checkout.php';

			$this->assertSame( $before + ( 'available' === $outcome ? 1 : 0 ), count_users()['total_users'] );

			if ( 'available' === $outcome ) {
				$user = get_user_by( 'login', 'wprus_test_pmpro' );

				$this->assertInstanceOf( WP_User::class, $user );
				$this->assertSame( 'Completed', $user->first_name );
				$this->assertTrue( wp_check_password( 'Accepted-Member-Password!42', $user->user_pass, $user->ID ) );
			} else {
				$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : ( 'username' === $outcome && ! $generated ? 'username is already in use' : 'email address is already in use' ), $GLOBALS['pmpro_msg'] );
				$this->assertSame( 'pmpro_error', $GLOBALS['pmpro_msgt'] );
			}
		} finally {
			$_REQUEST = $request;

			remove_filter( 'pmpro_checkout_order_creation_checks', '__return_false' );
			remove_filter( 'pmpro_skip_account_fields', '__return_true' );
			remove_filter( 'wp_pre_insert_user_data', $change_email, 100 );
			remove_filter( 'pmpro_is_checkout', '__return_true' );
		}
	}

	/**
	 * Native API creation checks administrators and returns the actual conflict.
	 *
	 * @dataProvider api_cases
	 * @param string $outcome Connected-site availability.
	 * @param bool   $email_username Whether the API uses email as username.
	 * @return void
	 */
	public function test_api_creation( $outcome, $email_username = false ) {
		$this->require_plugin( 'pmpro_changeMembershipLevel' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $admin );

		$this->start_pmpro( false );
		$this->queue_registration( 'filtered' === $outcome ? 'email' : $outcome );

		$level   = $this->membership_level();
		$request = new WP_REST_Request( 'POST', '/pmpro/v1/change_membership_level' );
		$before  = count_users()['total_users'];

		$request->set_body_params(
			array(
				'level_id'    => $level->id,
				'email'       => 'api-pmpro@example.test',
				'user_login'  => $email_username ? 'api-pmpro@example.test' : 'wprus_test_api_pmpro',
				'create_user' => true,
			)
		);

		$response = apply_filters( 'rest_post_dispatch', ( new PMPro_REST_API_Routes() )->pmpro_rest_api_change_membership_level( $request ), rest_get_server(), $request );

		$this->assertSame( 'available' === $outcome ? 200 : 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $before + ( 'available' === $outcome ? 1 : 0 ), count_users()['total_users'] );

		if ( 'available' !== $outcome ) {
			$this->assertStringContainsString( 'unavailable' === $outcome ? 'try again later' : ( 'username' === $outcome && ! $email_username ? 'username is already in use' : 'email address is already in use' ), $response->get_data() );
		}
	}

	/**
	 * Profile errors preserve custom fields as well as standard WordPress fields.
	 *
	 * @dataProvider profile_cases
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_profile( $outcome ) {
		$this->require_plugin( 'pmpro_member_profile_edit_form' );

		$user_id = self::factory()->user->create(
			array(
				'user_email' => 'original@example.test',
				'first_name' => 'Original',
			)
		);

		wp_set_current_user( $user_id );
		update_user_meta( $user_id, 'test_note', 'Original field' );

		$this->start_pmpro( false );
		$this->queue_registration( 'filtered' === $outcome ? array( 'available', 'email' ) : ( 'available' === $outcome ? 'available' : ( 'wprus_email_exists' === $outcome ? 'email' : 'unavailable' ) ) );

		$groups   = $GLOBALS['pmpro_field_groups'] ?? array();
		$post     = $_POST;
		$request  = $_REQUEST;
		$_POST    = array(
			'action'            => 'update-profile',
			'user_id'           => $user_id,
			'update_user_nonce' => wp_create_nonce( 'update-user_' . $user_id ),
			'user_email'        => 'changed@example.test',
			'first_name'        => 'Edited',
			'last_name'         => 'Member',
			'display_name'      => 'native error' === $outcome ? '' : 'Edited Member',
			'test_note'         => 'Accepted field',
		);
		$_REQUEST = $_POST;
		$group    = PMPro_Field_Group::add( 'wprus_test', 'Test fields' );

		$group->add_field( new PMPro_Field( 'test_note', 'text', array( 'profile' => true ) ) );

		$change_email = static function ( $email ) {
			return 'changed@example.test' === $email ? 'filtered@example.test' : $email;
		};

		if ( 'filtered' === $outcome ) {
			add_filter( 'pre_user_email', $change_email, 100 );
		}

		ob_start();

		try {

			try {
				pmpro_member_profile_edit_form();

				$this->assertNotSame( 'filtered', $outcome );
			} catch ( WPDieException $error ) {
				$this->assertSame( 'filtered', $outcome );
			}

			$output = ob_get_contents();
			$user   = get_userdata( $user_id );

			$this->assertSame( 'available' === $outcome ? 'changed@example.test' : 'original@example.test', $user->user_email );
			$this->assertSame( 'available' === $outcome ? 'Edited' : 'Original', $user->first_name );
			$this->assertSame( 'available' === $outcome ? 'Accepted field' : 'Original field', get_user_meta( $user_id, 'test_note', true ) );

			if ( 'filtered' !== $outcome ) {
				$this->assertStringContainsString( 'available' === $outcome ? 'Your profile has been updated' : ( 'native error' === $outcome ? 'Please enter a display name' : ( 'wprus_email_exists' === $outcome ? 'email address is already in use' : 'try again later' ) ), $output );
			}
		} finally {
			ob_end_clean();
			remove_filter( 'pre_user_email', $change_email, 100 );

			$_POST                         = $post;
			$_REQUEST                      = $request;
			$GLOBALS['pmpro_field_groups'] = $groups;
		}
	}

	/**
	 * Membership renewals collect ordinary profile data without resending a saved hash.
	 *
	 * @return void
	 */
	public function test_returning_member() {
		$this->require_plugin( 'pmpro_changeMembershipLevel' );

		$user_id = self::factory()->user->create();
		$user    = get_userdata( $user_id );
		$update  = $this->action( 'update' );

		$this->start_pmpro( false, $update );

		$before  = count_users()['total_users'];
		$level   = $this->membership_level();
		$request = new WP_REST_Request( 'POST', '/pmpro/v1/change_membership_level' );

		$request->set_body_params(
			array(
				'level_id'    => $level->id,
				'email'       => $user->user_email,
				'create_user' => true,
			)
		);

		$response = ( new PMPro_REST_API_Routes() )->pmpro_rest_api_change_membership_level( $request );

		$this->assertSame( 200, $response->get_status() );
		do_action( 'pmpro_after_checkout', $user_id, null );

		$data = apply_filters( 'wprus_action_data', array( 'username' => $user->user_login ), 'update', 'https://wprus-peer.test' );

		$this->assertArrayNotHasKey( 'user_pass', $data );
		$this->assertSame( $before, count_users()['total_users'] );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Remove this test's WordPress guard before restoring the installed callbacks. */
	protected function tearDown(): void {

		if ( $this->creation_guard ) {
			remove_filter( 'wp_pre_insert_user_data', array( $this->creation_guard, 'require_validated_creation' ), PHP_INT_MAX );
		}

		parent::tearDown();
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Start native hooks with WordPress's real creation guard enabled.
	 *
	 * @param bool                  $guest Whether to submit as a visitor.
	 * @param Wprus_Api_Update|null $update Optional update sender.
	 * @return void
	 */
	private function start_pmpro( $guest = true, $update = null ) {
		$this->require_plugin( 'pmpro_changeMembershipLevel' );

		if ( $guest ) {
			wp_set_current_user( 0 );
		}

		$this->start_integration( Wprus_Integration_Paid_Memberships_Pro::class, $update );

		$this->creation_guard = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $this->creation_guard, 'require_validated_creation' ), PHP_INT_MAX, 4 );
		update_option( 'pmpro_gateway', '' );
	}

	/**
	 * Save a real free membership for native checkout and REST handlers.
	 *
	 * @return PMPro_Membership_Level Saved level.
	 */
	private function membership_level() {
		$level                = new PMPro_Membership_Level();
		$level->name          = 'WPRUS Test Membership';
		$level->allow_signups = 1;

		$level->save();

		return $level;
	}
}
