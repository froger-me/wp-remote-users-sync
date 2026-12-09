<?php
/**
 * Password changes received from connected sites.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__ ) . '/support/class-wprus-test-create.php';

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
