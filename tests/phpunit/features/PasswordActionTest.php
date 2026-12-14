<?php
/**
 * Password changes received from connected sites.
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
class PasswordActionTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Create, Update and Password can receive explicitly marked password hashes.
	 *
	 * @return array Operation and password format cases.
	 */
	public static function hash_cases() {
		$cases = array();

		foreach ( array( 'wordpress-bcrypt', 'bcrypt', 'phpass', 'argon2id' ) as $type ) {

			foreach ( array( 'create', 'update', 'password', 'update-new' ) as $operation ) {
				$cases[ $operation . ' ' . $type ] = array( $operation, $type );
			}
		}

		return $cases;
	}

	/**
	 * Unsupported or ambiguous declarations must not change an account.
	 *
	 * @return array Invalid password declarations for each operation.
	 */
	public static function invalid_hash_cases() {
		$cases        = array();
		$declarations = array(
			'missing type'    => array( 'user_pass_is_hash' => true ),
			'unknown type'    => array(
				'user_pass_is_hash'   => true,
				'user_pass_hash_type' => 'unknown',
			),
			'missing flag'    => array( 'user_pass_hash_type' => 'wordpress-bcrypt' ),
			'false flag'      => array(
				'user_pass_is_hash'   => false,
				'user_pass_hash_type' => 'wordpress-bcrypt',
			),
			'invalid flag'    => array(
				'user_pass_is_hash'   => 'true',
				'user_pass_hash_type' => 'wordpress-bcrypt',
			),
			'null flag'       => array( 'user_pass_is_hash' => null ),
			'mismatched type' => array(
				'user_pass_is_hash'   => true,
				'user_pass_hash_type' => 'bcrypt',
			),
		);

		foreach ( array( 'create', 'update', 'password' ) as $operation ) {

			foreach ( $declarations as $name => $declaration ) {
				$cases[ $operation . ' ' . $name ] = array( $operation, $declaration );
			}
		}

		return $cases;
	}

	/**
	 * Password permission applies to both original passwords and saved hashes.
	 *
	 * @return array Operations with password permission disabled.
	 */
	public static function password_disabled_cases() {
		return array( array( 'create' ), array( 'update' ), array( 'password' ), array( 'update-new' ) );
	}

	/**
	 * Supported WordPress password writes must keep account passwords separate.
	 *
	 * @return array Account save methods.
	 */
	public static function password_write_methods() {
		return array( array( 'wp_insert_user' ), array( 'wp_update_user' ), array( 'wp_set_password' ) );
	}

	/**
	 * Changing A's password cannot attach it to B's profile-only update.
	 *
	 * @dataProvider password_write_methods
	 * @param string $method WordPress save method.
	 * @return void
	 */
	public function test_passwords_are_not_shared_between_accounts( $method ) {
		$first  = self::factory()->user->create( array( 'user_pass' => 'Original first password!' ) );
		$second = self::factory()->user->create( array( 'user_pass' => 'Original second password!' ) );
		$api    = $this->action( 'password' );
		$site   = array( 'outgoing_actions' => array( 'password' => true ) );

		wp_cache_delete( 'wprus_api_password_pwds', 'wprus' );
		add_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10, 2 );

		try {
			$hash = wp_hash_password( 'Changed first password!' );

			// A plugin may hash another password before saving the first account.
			wp_hash_password( 'Unrelated password!' );

			if ( 'wp_insert_user' === $method ) {
				$this->assertSame(
					$first,
					wp_insert_user(
						array(
							'ID'         => $first,
							'user_login' => get_userdata( $first )->user_login,
							'user_email' => get_userdata( $first )->user_email,
							'user_pass'  => $hash,
						)
					)
				);
			} elseif ( 'wp_update_user' === $method ) {
				$this->assertSame(
					$first,
					wp_update_user(
						array(
							'ID'        => $first,
							'user_pass' => 'Changed first password!',
						)
					)
				);
			} else {
				wp_set_password( 'Changed first password!', $first );
			}

			$this->assertSame(
				$second,
				wp_update_user(
					array(
						'ID'         => $second,
						'first_name' => 'Accepted profile edit',
					)
				)
			);

			$user = get_userdata( $first );
			$data = $api->handle_notify_remote_data( array( 'username' => $user->user_login ), $site, $user );

			$this->assertSame( 'Changed first password!', $data['user_pass'] );

			$user = get_userdata( $second );
			$data = $api->handle_notify_remote_data(
				array(
					'username'   => $user->user_login,
					'first_name' => $user->first_name,
				),
				$site,
				$user
			);

			$this->assertArrayNotHasKey( 'user_pass', $data );
			$this->assertTrue( $this->action( 'update' )->receive( $data + array( 'base_url' => 'https://wprus-peer.test' ) ) );
			$this->assertTrue( wp_check_password( 'Original second password!', get_userdata( $second )->user_pass ) );
		} finally {
			remove_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10 );
		}
	}

	/**
	 * Create sends the saved account's password even if another password was hashed last.
	 *
	 * @return void
	 */
	public function test_creation_uses_its_own_password() {
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['create']   = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$password = $this->action( 'password' );
		$create   = $this->action( 'create' );
		$sent     = array();
		$hash     = static function ( $data ) {
			wp_hash_password( 'Unrelated password!' );

			return $data;
		};
		$capture  = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_password', array( $password, 'handle_password_creation' ), 10, 2 );
		add_action( 'user_register', array( $create, 'notify_remote' ), PHP_INT_MAX - 100 );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		add_filter( 'wp_pre_insert_user_data', $hash, 20 );

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'password-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue( 'https://wprus-peer.test/wprus/create/', HttpMock::response( '{"success":true}' ) );

		try {
			$id = wp_create_user( 'password_owner', 'Chosen creation password!', 'password-owner@example.test' );

			$this->assertIsInt( $id );
			$this->assertCount( 1, $sent );
			$this->assertSame( 'Chosen creation password!', $sent[0]['user_pass'] );
			$this->assertTrue( wp_check_password( $sent[0]['user_pass'], get_userdata( $id )->user_pass ) );
		} finally {
			remove_action( 'wprus_password', array( $password, 'handle_password_creation' ), 10 );
			remove_action( 'user_register', array( $create, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
			remove_filter( 'wp_pre_insert_user_data', $hash, 20 );
		}
	}

	/**
	 * A scheduled reset cannot pick up a second account's later password change.
	 *
	 * @return void
	 */
	public function test_scheduled_reset_uses_its_own_password() {
		$first  = self::factory()->user->create( array( 'user_pass' => 'Original first password!' ) );
		$second = self::factory()->user->create( array( 'user_pass' => 'Original second password!' ) );

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$api     = $this->action( 'password' );
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		add_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10, 2 );
		add_action( 'password_reset', array( $api, 'schedule_shutdown' ), PHP_INT_MAX - 100, 2 );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'password-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue( 'https://wprus-peer.test/wprus/password/', HttpMock::response( '{"success":true}' ) );

		try {
			reset_password( get_userdata( $first ), 'Changed first password!' );
			wp_set_password( 'Changed second password!', $second );
			$api->notify_remote();

			$this->assertCount( 1, $sent );
			$this->assertSame( get_userdata( $first )->user_login, $sent[0]['username'] );
			$this->assertSame( 'Changed first password!', $sent[0]['user_pass'] );
		} finally {
			remove_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10 );
			remove_action( 'password_reset', array( $api, 'schedule_shutdown' ), PHP_INT_MAX - 100 );
			remove_action( 'shutdown', array( $api, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
			wp_cache_delete( 'wprus_api_password_users', 'wprus' );
		}
	}

	/**
	 * Send every scheduled reset, using the final password for repeated accounts.
	 *
	 * @return void
	 */
	public function test_multiple_scheduled_password_resets_are_sent() {
		$deleted                                  = self::factory()->user->create();
		$missing                                  = self::factory()->user->create();
		$first                                    = self::factory()->user->create();
		$second                                   = self::factory()->user->create();
		$site                                     = $GLOBALS['wprus_test_settings']['sites'][0];
		$site['outgoing_actions']['password']     = true;
		$other                                    = $site;
		$other['url']                             = 'https://wprus-second-peer.test';
		$disabled                                 = $site;
		$disabled['url']                          = 'https://wprus-disabled-peer.test';
		$disabled['outgoing_actions']['password'] = false;
		$GLOBALS['wprus_test_settings']['sites']  = array( $site, $other, $disabled );

		$this->reload_settings();

		$api     = $this->action( 'password' );
		$sent    = array();
		$capture = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[ $url ][ $data['username'] ][] = $data;
		};

		wp_cache_delete( 'wprus_api_password_pwds', 'wprus' );
		add_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10, 2 );
		add_action( 'password_reset', array( $api, 'schedule_shutdown' ), PHP_INT_MAX - 100, 2 );

		try {
			reset_password( get_userdata( $deleted ), 'Deleted account password!' );

			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';

				wpmu_delete_user( $deleted );
			} else {
				wp_delete_user( $deleted );
			}

			$api->schedule_shutdown( get_userdata( $missing ), 'Unsaved password!' );
			reset_password( get_userdata( $first ), 'Earlier first password!' );
			reset_password( get_userdata( $second ), 'Final second password!' );
			reset_password( get_userdata( $first ), 'Final first password!' );

			$token = HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'bulk-token',
						'expiry' => time() + 600,
					)
				)
			);

			foreach ( array( $site, $other ) as $index => $receiver ) {
				HttpMock::queue( $receiver['url'] . '/wprus/token/', $token, $token );
				HttpMock::queue( $receiver['url'] . '/wprus/password/', 0 === $index ? HttpMock::timeout() : HttpMock::response( '{"success":true}' ), HttpMock::response( '{"success":true}' ) );
			}

			add_action( 'wprus_after_firing_action', $capture, 10, 3 );
			$api->notify_remote();
			$this->assertCount( 2, $sent );

			foreach ( array( $site, $other ) as $receiver ) {
				$this->assertCount( 2, $sent[ $receiver['url'] ] );

				foreach ( array(
					$first  => 'Final first password!',
					$second => 'Final second password!',
				) as $id => $expected ) {
					$user     = get_userdata( $id );
					$requests = $sent[ $receiver['url'] ][ $user->user_login ];

					$this->assertCount( 1, $requests );
					$this->assertSame( $expected, $requests[0]['user_pass'] );
					$this->assertTrue( wp_check_password( $requests[0]['user_pass'], $user->user_pass ) );
				}
			}
		} finally {
			remove_action( 'wprus_password', array( $api, 'handle_password_creation' ), 10 );
			remove_action( 'password_reset', array( $api, 'schedule_shutdown' ), PHP_INT_MAX - 100 );
			remove_action( 'shutdown', array( $api, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
			wp_cache_delete( 'wprus_api_password_users', 'wprus' );
		}
	}

	/** A permitted password change creates a usable password. */
	public function test_changes_password_for_existing_user() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'alice',
				'user_pass'  => 'old-password',
			)
		);

		$this->assertTrue( $this->action( 'password' )->receive( $this->payload( 'alice' ) + array( 'user_pass' => 'New password !' ) ) );
		$this->assertTrue( wp_check_password( 'New password !', get_userdata( $id )->user_pass, $id ) );
		$this->assertFalse( wp_check_password( 'old-password', get_userdata( $id )->user_pass, $id ) );
	}

	/** A disabled password action keeps the original password. */
	public function test_disabled_password_keeps_existing_password() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'alice',
				'user_pass'  => 'old-password',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['password'] = false;

		$this->reload_settings();

		$api = $this->action( 'password' );

		$this->assertFalse( $api->receive( $this->payload( 'alice' ) + array( 'user_pass' => 'new-password' ) ) );
		$this->assert_response_error( $api, 'password_not_allowed', 403 );
		$this->assertTrue( wp_check_password( 'old-password', get_userdata( $id )->user_pass, $id ) );
	}

	/** Profile updates respect the separate incoming password setting. */
	public function test_update_does_not_change_password_when_password_action_is_disabled() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'alice',
				'user_pass'  => 'old-password',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['password'] = false;

		$this->reload_settings();
		$this->assertTrue(
			$this->action( 'update' )->receive(
				$this->payload( 'alice' ) + array(
					'user_pass'    => 'new-password',
					'display_name' => 'Changed',
				)
			)
		);
		$this->assertTrue( wp_check_password( 'old-password', get_userdata( $id )->user_pass, $id ) );
		$this->assertSame( 'Changed', get_userdata( $id )->display_name );
	}

	/**
	 * A receiving site accepts a saved hash without Profile Builder or its integration.
	 *
	 * @dataProvider hash_cases
	 * @param string $operation Incoming operation and whether its account is new.
	 * @param string $type Explicitly declared hash format.
	 * @return void
	 */
	public function test_receives_saved_hash( $operation, $type ) {

		if ( 'argon2id' === $type && ! in_array( 'argon2id', password_algos(), true ) ) {
			$this->markTestSkipped( 'This PHP installation does not support Argon2id.' );
		}

		$password = 'Confirmed password!';
		$hash     = wp_hash_password( $password );

		if ( 'bcrypt' === $type ) {
			$hash = password_hash( $password, PASSWORD_BCRYPT );
		} elseif ( 'phpass' === $type ) {
			require_once ABSPATH . WPINC . '/class-phpass.php';

			$hash = ( new PasswordHash( 8, true ) )->HashPassword( $password );
		} elseif ( 'argon2id' === $type ) {
			$hash = password_hash( $password, PASSWORD_ARGON2ID );
		}

		if ( in_array( $operation, array( 'update', 'password' ), true ) ) {
			self::factory()->user->create(
				array(
					'user_login'          => 'hash_receiver',
					'user_email'          => 'hash@example.test',
					'user_pass'           => 'Original password!',
					'user_activation_key' => 'pending-reset-key',
				)
			);
		}

		$before          = get_user_by( 'login', 'hash_receiver' );
		$original_fields = $before ? get_object_vars( $before->data ) : array();
		$original_meta   = $before ? get_user_meta( $before->ID ) : array();

		if ( 'password' === $operation ) {
			$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['update'] = false;

			$this->reload_settings();
		}

		$endpoint = 'update-new' === $operation ? 'update' : $operation;
		$request  = $this->payload( 'hash_receiver' ) + array(
			'user_email'          => 'hash@example.test',
			'user_pass'           => $hash,
			'user_pass_is_hash'   => true,
			'user_pass_hash_type' => $type,
			'display_name'        => 'Changed profile name',
		);

		$this->assertTrue( $this->action( $endpoint )->receive( $request ) );

		$user = get_user_by( 'login', 'hash_receiver' );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $hash, $user->user_pass );
		$this->assertTrue( wp_check_password( $password, $user->user_pass ) );
		$this->assertFalse( metadata_exists( 'user', $user->ID, 'user_pass_is_hash' ) );

		if ( 'password' === $operation ) {
			$actual_fields = get_object_vars( $user->data );

			unset( $original_fields['user_pass'], $original_fields['user_activation_key'], $actual_fields['user_pass'], $actual_fields['user_activation_key'] );

			$this->assertSame( $original_fields, $actual_fields );
			$this->assertSame( $original_meta, get_user_meta( $user->ID ) );
			$this->assertSame( '', $user->user_activation_key );
		}
	}

	/**
	 * Invalid password declarations are rejected before any account is written.
	 *
	 * @dataProvider invalid_hash_cases
	 * @param string $operation Incoming operation.
	 * @param array  $declaration Invalid password format fields.
	 * @return void
	 */
	public function test_rejects_invalid_password_declarations( $operation, $declaration ) {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'hash_receiver',
				'user_pass'  => 'Original password!',
			)
		);
		$api     = $this->action( $operation );
		$request = $this->payload( 'hash_receiver' ) + array( 'user_pass' => wp_hash_password( 'Other password!' ) ) + $declaration;

		$this->assertFalse( $api->receive( $request ) );
		$this->assert_response_error( $api, 'invalid_' . $operation . '_request', 400 );
		$this->assertTrue( wp_check_password( 'Original password!', get_userdata( $user_id )->user_pass ) );
	}

	/**
	 * Disabled password permission ignores saved hashes during account saves.
	 *
	 * @dataProvider password_disabled_cases
	 * @param string $operation Incoming operation.
	 * @return void
	 */
	public function test_saved_hash_respects_password_permission( $operation ) {

		if ( in_array( $operation, array( 'update', 'password' ), true ) ) {
			self::factory()->user->create(
				array(
					'user_login' => 'hash_receiver',
					'user_email' => 'hash@example.test',
					'user_pass'  => 'Original password!',
				)
			);
		}

		$GLOBALS['wprus_test_settings']['sites'][0]['incoming_actions']['password'] = false;

		$this->reload_settings();

		$endpoint = 'update-new' === $operation ? 'update' : $operation;
		$api      = $this->action( $endpoint );
		$request  = $this->payload( 'hash_receiver' ) + array(
			'user_email'          => 'hash@example.test',
			'user_pass'           => wp_hash_password( 'Other password!' ),
			'user_pass_is_hash'   => true,
			'user_pass_hash_type' => 'wordpress-bcrypt',
		);

		$this->assertSame( 'password' !== $endpoint, $api->receive( $request ) );
			$this->assertFalse( wp_check_password( 'Other password!', get_user_by( 'login', 'hash_receiver' )->user_pass ) );

		if ( 'password' === $endpoint ) {
			$this->assert_response_error( $api, 'password_not_allowed', 403 );
		}
	}

	/** A rejected database write leaves the original password intact and returns an error. */
	public function test_password_hash_write_failure_is_reported() {
		global $wpdb;

		$id                    = self::factory()->user->create(
			array(
				'user_login' => 'hash_receiver',
				'user_pass'  => 'Original password!',
			)
		);
		$reject_write          = static function ( $query ) use ( $wpdb ) {

			if ( str_starts_with( $query, 'UPDATE `' . $wpdb->users . '`' ) ) {
				return '';
			}

			return $query;
		};
		$api                   = $this->action( 'password' );
		$hash                  = wp_hash_password( 'Other password!' );
		$previous_log_settings = Wprus_Logger::$log_settings;

		Wprus_Logger::$log_settings['enable'] = true;

		add_filter( 'query', $reject_write );

		try {
			$this->assertFalse(
				$api->receive(
					$this->payload( 'hash_receiver' ) + array(
						'user_pass'           => $hash,
						'user_pass_is_hash'   => true,
						'user_pass_hash_type' => 'wordpress-bcrypt',
					)
				)
			);
			$this->assert_response_error( $api, 'password_update_failed', 500 );

			$logs = html_entity_decode( Wprus_Logger::get_logs(), ENT_QUOTES, 'UTF-8' );

			$this->assertStringContainsString( 'Password action failed - could not save the password for user "hash_receiver" from https://wprus-peer.test.', $logs );
			$this->assertStringNotContainsString( $hash, $logs );
			$this->assertStringNotContainsString( 'Other password!', $logs );
		} finally {
			Wprus_Logger::$log_settings = $previous_log_settings;

			remove_filter( 'query', $reject_write );
		}

		$this->assertTrue( wp_check_password( 'Original password!', get_userdata( $id )->user_pass ) );
	}

	/** A saved hash cannot reset an account identified by a different email. */
	public function test_hash_requires_matching_account_identity() {
		$id = self::factory()->user->create(
			array(
				'user_login' => 'hash_receiver',
				'user_email' => 'hash@example.test',
				'user_pass'  => 'Original password!',
			)
		);

		$this->action( 'password' )->receive_checked(
			$this->payload( 'hash_receiver' ) + array(
				'identity_email'      => 'different@example.test',
				'user_pass'           => wp_hash_password( 'Other password!' ),
				'user_pass_is_hash'   => true,
				'user_pass_hash_type' => 'wordpress-bcrypt',
			)
		);

		$this->assertTrue( wp_check_password( 'Original password!', get_userdata( $id )->user_pass ) );
	}
}
