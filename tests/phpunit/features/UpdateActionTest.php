<?php
/**
 * Update users from connected-site requests.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__ ) . '/support/class-wprus-test-create.php';

use AnyapeWPTestTools\HttpMock;

/**
 * Check plugin features.
 *
 * @group wprus
 * @group wprus-actions
 */
class UpdateActionTest extends Wprus_Feature_Test_Case {
	/**
	 * Update collection covers disabled sites and a failed first send.
	 *
	 * @return array Receiving-site and failure settings.
	 */
	public static function multiple_account_cases() {
		return array( array( true, false ), array( true, true ), array( false, false ), array( false, true ) );
	}

	/**
	 * Recollecting A must preserve B and respect each receiving site's permissions.
	 *
	 * @dataProvider multiple_account_cases
	 * @param bool $second_enabled Whether the second site accepts outgoing updates.
	 * @param bool $fail_first Whether the first outgoing request fails.
	 * @return void
	 */
	public function test_multiple_accounts_keep_their_latest_updates( $second_enabled, $fail_first ) {
		$first                                   = self::factory()->user->create(
			array(
				'user_pass' => 'First password!',
				'role'      => 'subscriber',
			)
		);
		$second                                  = self::factory()->user->create(
			array(
				'user_pass' => 'Second password!',
				'role'      => 'subscriber',
			)
		);
		$site                                    = $GLOBALS['wprus_test_settings']['sites'][0];
		$site['outgoing_actions']['update']      = true;
		$site['outgoing_actions']['password']    = true;
		$site['outgoing_actions']['role']        = true;
		$site['outgoing_roles']                  = array( 'subscriber' );
		$other                                   = $site;
		$other['url']                            = 'https://wprus-second-peer.test';
		$other['outgoing_actions']['update']     = $second_enabled;
		$other['outgoing_actions']['password']   = false;
		$other['outgoing_actions']['role']       = false;
		$GLOBALS['wprus_test_settings']['sites'] = array( $site, $other );

		$this->reload_settings();

		$update   = $this->action( 'update' );
		$password = $this->action( 'password' );
		$sent     = array();
		$capture  = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[ $url ][ $data['username'] ][] = $data;
		};

		$password->handle_password_set( 'First password!', $first );
		$password->handle_password_set( 'Second password!', $second );

		foreach ( array( array( $first, 'Earlier first' ), array( $second, 'Second member' ), array( $first, 'Latest first' ) ) as $edit ) {
			wp_update_user(
				array(
					'ID'         => $edit[0],
					'first_name' => $edit[1],
				)
			);
			$update->track_updates( $edit[0] );
		}

		$token = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'bulk-token',
					'expiry' => time() + 600,
				)
			)
		);

		foreach ( array( $site, $other ) as $index => $receiver ) {

			if ( ! $receiver['outgoing_actions']['update'] ) {
				continue;
			}

			HttpMock::queue( $receiver['url'] . '/wprus/token/', $token, $token );
			HttpMock::queue( $receiver['url'] . '/wprus/update/', 0 === $index && $fail_first ? HttpMock::timeout() : HttpMock::response( '{"success":true}' ), HttpMock::response( '{"success":true}' ) );
		}

		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$update->notify_remote();
			$this->assertCount( $second_enabled ? 2 : 1, $sent );

			foreach ( array( $site, $other ) as $receiver ) {

				if ( ! $receiver['outgoing_actions']['update'] ) {
					$this->assertArrayNotHasKey( $receiver['url'], $sent );

					continue;
				}

				$this->assertCount( 2, $sent[ $receiver['url'] ] );

				foreach ( array(
					$first  => 'Latest first',
					$second => 'Second member',
				) as $id => $name ) {
					$user     = get_userdata( $id );
					$requests = $sent[ $receiver['url'] ][ $user->user_login ];

					$this->assertCount( 1, $requests );
					$this->assertSame( $name, $requests[0]['first_name'] );

					if ( $receiver['outgoing_actions']['password'] ) {
						$this->assertTrue( wp_check_password( $requests[0]['user_pass'], $user->user_pass ) );
						$this->assertSame( 'subscriber', $requests[0]['roles']['set'] );
					} else {
						$this->assertArrayNotHasKey( 'user_pass', $requests[0] );
						$this->assertArrayNotHasKey( 'roles', $requests[0] );
					}
				}
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/** Update the named user while ignoring an ID, login, role and custom metadata. */
	public function test_updates_named_user_without_accepting_unrelated_fields() {
		$alice   = self::factory()->user->create(
			array(
				'user_login' => 'alice',
				'user_email' => 'alice@example.test',
				'role'       => 'subscriber',
			)
		);
		$bob     = self::factory()->user->create(
			array(
				'user_login' => 'bob',
				'user_email' => 'bob@example.test',
			)
		);
		$request = $this->payload( 'alice' ) + array(
			'ID'         => $bob,
			'user_login' => 'bob',
			'user_email' => 'changed@example.test',
			'role'       => 'administrator',
			'meta_input' => array( 'private_note' => 'changed' ),
		);

		$this->assertTrue( $this->action( 'update' )->receive( $request ) );
		$this->assertSame( 'alice', get_userdata( $alice )->user_login );
		$this->assertSame( 'changed@example.test', get_userdata( $alice )->user_email );
		$this->assertSame( array( 'subscriber' ), get_userdata( $alice )->roles );
		$this->assertFalse( metadata_exists( 'user', $alice, 'private_note' ) );
		$this->assertSame( 'bob@example.test', get_userdata( $bob )->user_email );
	}

	/** Existing users can update without a login field in the request. */
	public function test_updates_existing_user_without_a_separate_login_field() {
		$id = self::factory()->user->create( array( 'user_login' => 'alice' ) );

		$this->assertTrue( $this->action( 'update' )->receive( $this->payload( 'alice' ) + array( 'display_name' => 'Changed' ) ) );
		$this->assertSame( 'alice', get_userdata( $id )->user_login );
		$this->assertSame( 'Changed', get_userdata( $id )->display_name );
	}

	/** Update creates a missing user only when Create is also enabled. */
	public function test_missing_user_requires_create_permission() {
		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['create'] = false;

		$this->reload_settings();

		$api = $this->action( 'update' );

		$this->assertFalse( (bool) $api->receive( $this->payload( 'missing' ) + array( 'user_email' => 'missing@example.test' ) ) );
		$this->assert_response_error( $api, 'user_not_found', 404 );
		$this->assertFalse( get_user_by( 'login', 'missing' ) );

		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['create'] = true;

		$this->reload_settings();
		$this->assertTrue( $this->action( 'update' )->receive( $this->payload( 'missing' ) + array( 'user_email' => 'missing@example.test' ) ) );
		$this->assertNotFalse( get_user_by( 'login', 'missing' ) );
	}

	/** Other WordPress update failures use the general update code. */
	public function test_other_update_failure_is_reported() {
		self::factory()->user->create( array( 'user_login' => 'alice' ) );

		$empty_login = static function () {
			return '';
		};

		add_filter( 'pre_user_login', $empty_login, PHP_INT_MAX );

		try {
			$api = $this->action( 'update' );

			$this->assertFalse( $api->receive( $this->payload( 'alice' ) ) );
			$this->assert_response_error( $api, 'user_update_failed', 422 );
		} finally {
			remove_filter( 'pre_user_login', $empty_login, PHP_INT_MAX );
		}
	}
}
