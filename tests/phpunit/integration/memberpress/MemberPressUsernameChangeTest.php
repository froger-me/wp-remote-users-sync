<?php
/**
 * MemberPress username changes update the existing connected account.
 *
 * @package Wprus
 */

// Load the MemberPress test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';

/** Exercise account renames through the included receiver. */
class MemberPressUsernameChangeTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Renames identify the original account with either creation setting.
	 *
	 * @return iterable Creation permission and availability cases.
	 */
	public static function receivers() {

		foreach ( array( false, true ) as $create ) {

			foreach ( array( 'available', 'username conflict', 'email conflict', 'wrong identity', 'missing account', 'update disabled', 'invalid username' ) as $outcome ) {
				yield ( $create ? 'create enabled: ' : 'create disabled: ' ) . $outcome => array( $create, $outcome );
			}
		}
	}

	/**
	 * A rename keeps the account ID and never creates another account as a substitute.
	 *
	 * @dataProvider receivers
	 * @param bool   $create Whether incoming account creation is enabled.
	 * @param string $outcome Whether the requested username and email are available.
	 */
	public function test_username_change_preserves_account( $create, $outcome ) {

		$id = self::factory()->user->create(
			array(
				'user_login' => 'old-member@example.test',
				'user_email' => 'old-member@example.test',
				'role'       => 'subscriber',
			)
		);

		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['create'] = $create;
		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['update'] = 'update disabled' !== $outcome;

		$this->reload_settings();

		$update = $this->action( 'update' );

		$update->init_role_handler( new Wprus_Api_Role( 'role', $this->settings ) );
		$update->init_password_handler( new Wprus_Api_Password( 'password', $this->settings ) );

		if ( in_array( $outcome, array( 'username conflict', 'email conflict' ), true ) ) {
			self::factory()->user->create(
				array(
					'user_login' => 'username conflict' === $outcome ? 'new-member@example.test' : 'different_member',
					'user_email' => 'email conflict' === $outcome ? 'new-member@example.test' : 'different@example.test',
				)
			);
		}

		$count   = count_users()['total_users'];
		$payload = array(
			'username'          => 'invalid username' === $outcome ? 'invalid/name' : 'new-member@example.test',
			'previous_username' => 'missing account' === $outcome ? 'missing@example.test' : 'old-member@example.test',
			'identity_email'    => 'wrong identity' === $outcome ? 'wrong@example.test' : 'old-member@example.test',
			'user_email'        => 'new-member@example.test',
			'base_url'          => 'https://wprus-peer.test',
		);

		$this->assertSame( 'wrong identity' !== $outcome, Wprus_Api_Identity::verify_incoming_identity( $payload, 'update' ) );

		$result = $update->receive( $payload );
		$saved  = get_userdata( $id );

		$this->assertSame( $count, count_users()['total_users'] );

		if ( 'available' === $outcome ) {
			$this->assertTrue(
				Wprus_Api_Identity::verify_incoming_identity(
					array_merge(
						$payload,
						array(
							'previous_username' => $saved->user_login,
							'identity_email'    => $saved->user_email,
						)
					),
					'update'
				)
			);
			$this->assertTrue( $result );
			$this->assertSame( 'new-member@example.test', $saved->user_login );
			$this->assertSame( 'new-member@example.test', $saved->user_email );
			$this->assertSame( array( 'subscriber' ), $saved->roles );
			$this->assertFalse( username_exists( 'old-member@example.test' ) );
			$this->assertSame( $id, get_user_by( 'login', 'new-member@example.test' )->ID );

			unset( $payload['previous_username'] );

			$payload['identity_email'] = 'new-member@example.test';
			$payload['first_name']     = 'Updated after rename';

			$this->assertTrue( $update->receive( $payload ) );
			$this->assertSame( 'Updated after rename', get_userdata( $id )->first_name );
		} else {
			$errors = array(
				'username conflict' => array( 'existing_user_login', 409 ),
				'email conflict'    => array( 'existing_user_email', 409 ),
				'wrong identity'    => array( 'identity_mismatch', 409 ),
				'missing account'   => array( 'user_not_found', 404 ),
				'update disabled'   => array( 'update_not_allowed', 403 ),
				'invalid username'  => array( 'invalid_update_request', 400 ),
			);

			$this->assertFalse( $result );
			$this->assert_response_error( $update, ...$errors[ $outcome ] );
			$this->assertSame( 'old-member@example.test', $saved->user_login );
			$this->assertSame( 'old-member@example.test', $saved->user_email );
		}
	}
}
