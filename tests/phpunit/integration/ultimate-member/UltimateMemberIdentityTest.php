<?php
/**
 * Check account forms and synchronization for the installed registration plugin.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise the plugin's real account functions and form errors. */
class UltimateMemberIdentityTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Final Ultimate Member usernames and availability results.
	 *
	 * @return array Registration cases.
	 */
	public static function ultimate_member_registration_cases() {
		return array(
			'username conflict'      => array( array( 'user_login' => 'um_candidate' ), 'username' ),
			'email conflict'         => array( array( 'user_login' => 'um_candidate' ), 'email' ),
			'email as username'      => array( array( 'username' => 'candidate@example.test' ), 'username' ),
			'generated from name'    => array(
				array(
					'first_name' => 'First',
					'last_name'  => 'Last',
				),
				'username',
			),
			'generated from email'   => array( array(), 'username' ),
			'generated unique name'  => array( array( 'user_login' => str_repeat( 'x', 61 ) ), 'username' ),
			'unavailable connection' => array( array( 'user_login' => 'um_candidate' ), 'unavailable' ),
		);
	}

	/**
	 * Account and profile email checks share the same outcomes.
	 *
	 * @return array Email form cases.
	 */
	public static function account_form_cases() {
		$cases = array();

		foreach ( array( 'account', 'profile' ) as $form ) {

			foreach ( array( 'available', 'wprus_email_exists', 'wprus_identity_unavailable' ) as $outcome ) {
				$cases[ $form . ' ' . $outcome ] = array( $form, $outcome );
			}
		}

		return $cases;
	}

	/**
	 * UM displays rejected insertions without creating a partial account.
	 *
	 * @dataProvider ultimate_member_registration_cases
	 * @param array  $fields Submitted account fields.
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_ultimate_member_registration_uses_final_account_values( $fields, $outcome ) {
		$this->require_plugin( 'UM' );
		$this->start_integration( Wprus_Integration_Ultimate_Member::class );
		$this->queue_registration( $outcome );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );
		$args     = array_merge(
			array(
				'user_email'    => 'candidate@example.test',
				'user_password' => 'Chosen password!',
				'submitted'     => array(),
			),
			$fields
		);
		$before   = count_users()['total_users'];

		wp_set_current_user( 0 );
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX, 4 );

		try {
			do_action(
				'um_submit_form_register',
				$args,
				array(
					'mode'    => 'register',
					'form_id' => 0,
				)
			);

			$this->assertNotEmpty( UM()->form()->errors['user_email'] );
			$this->assertSame( $before, count_users()['total_users'] );
			$this->assertFalse( email_exists( 'candidate@example.test' ) );
		} finally {
			remove_filter( 'wp_pre_insert_user_data', array( $identity, 'require_validated_creation' ), PHP_INT_MAX );
		}
	}

	/**
	 * UM rejects conflicting addresses before its account or profile save begins.
	 *
	 * @dataProvider account_form_cases
	 * @param string $form Account or profile form.
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_ultimate_member_email_forms( $form, $outcome ) {
		$this->require_plugin( 'UM' );

		$user_id = self::factory()->user->create( array( 'user_email' => 'original@example.test' ) );
		$args    = array(
			'user_id'       => $user_id,
			'user_email'    => 'changed@example.test',
			'profile_nonce' => wp_create_nonce( 'um-profile-nonce' . $user_id ),
		);

		wp_set_current_user( $user_id );

		$args['profile_nonce'] = wp_create_nonce( 'um-profile-nonce' . $user_id );

		$this->start_integration( Wprus_Integration_Ultimate_Member::class );
		$this->queue_email_change_check( $outcome );
		do_action( 'account' === $form ? 'um_submit_account_errors_hook' : 'um_submit_form_errors_hook__profile', $args );

		$this->assertSame( 'available' !== $outcome, ! empty( UM()->form()->errors['user_email'] ) );
		$this->assertSame( 'original@example.test', get_userdata( $user_id )->user_email );

		if ( 'available' === $outcome ) {
			UM()->user()->set( $user_id );
			UM()->user()->update_profile(
				array(
					'user_email' => $args['user_email'],
					'first_name' => 'Changed',
				),
				'account'
			);

			$this->assertSame( $args['user_email'], get_userdata( $user_id )->user_email );
			$this->assertSame( 'Changed', get_user_meta( $user_id, 'first_name', true ) );
		}
	}

	/**
	 * Direct UM updates stop before metadata is written for a rejected address.
	 *
	 * @return void
	 */
	public function test_ultimate_member_direct_update_preserves_all_fields_on_conflict() {
		$this->require_plugin( 'UM' );

		$user_id = self::factory()->user->create( array( 'first_name' => 'Original' ) );

		$this->start_integration( Wprus_Integration_Ultimate_Member::class );
		$this->queue_email_change_check( 'wprus_email_exists' );
		UM()->user()->set( $user_id );

		try {
			UM()->user()->update_profile(
				array(
					'user_email' => 'taken@example.test',
					'first_name' => 'Rejected',
				),
				'account'
			);
			$this->fail( 'A rejected address must stop the profile save.' );
		} catch ( WPDieException $error ) {
			$this->assertSame( 'Original', get_user_meta( $user_id, 'first_name', true ) );
			$this->assertNotSame( 'taken@example.test', get_userdata( $user_id )->user_email );
		}
	}

	/**
	 * Profile changes made only to WordPress user metadata still send completed account fields.
	 *
	 * @return void
	 */
	public function test_ultimate_member_profile_metadata_is_synchronized() {
		$this->require_plugin( 'UM' );

		$user_id = self::factory()->user->create( array( 'first_name' => 'Original' ) );
		$update  = $this->action( 'update' );
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		$this->start_integration( Wprus_Integration_Ultimate_Member::class, $update );
		$this->queue_send( 'update' );
		UM()->user()->set( $user_id );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			UM()->user()->update_profile( array( 'first_name' => 'Completed' ), 'account' );
			do_action( 'um_user_after_updating_profile', array( 'first_name' => 'Completed' ), $user_id, array() );
			$update->notify_remote();

			$this->assertCount( 1, $sent );
			$this->assertSame( 'Completed', $sent[0]['first_name'] );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}
}
