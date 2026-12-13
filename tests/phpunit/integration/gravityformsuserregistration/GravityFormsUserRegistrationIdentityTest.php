<?php
/**
 * Check account forms and synchronization for the installed registration plugin.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-registration-plugin-test-case.php';

/** Exercise the plugin's real account functions and form errors. */
class GravityFormsUserRegistrationIdentityTest extends Wprus_Registration_Plugin_Test_Case {

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Gravity Forms feed validation covers registration and user updates.
	 *
	 * @return array Feed cases.
	 */
	public static function gravity_forms_cases() {
		return array(
			'create available'         => array( false, 'available' ),
			'create username conflict' => array( false, 'username' ),
			'create email conflict'    => array( false, 'email' ),
			'create unavailable'       => array( false, 'unavailable' ),
			'update available'         => array( true, 'available' ),
			'update email conflict'    => array( true, 'email' ),
			'update unavailable'       => array( true, 'unavailable' ),
		);
	}

	/**
	 * Form validation includes feeds using the email field as the username.
	 *
	 * @return array Form cases.
	 */
	public static function gravity_form_registration_cases() {
		$cases   = self::gravity_forms_cases();
		$cases[] = array( false, 'username', true );

		return $cases;
	}

	/**
	 * Saved hashes cover activation, delayed registration and delayed updates.
	 *
	 * @return array Password cases.
	 */
	public static function gravity_password_cases() {
		return array(
			'create with updates'       => array( false, true, true ),
			'create without updates'    => array( false, false, true ),
			'update with updates'       => array( true, true, true ),
			'update without updates'    => array( true, false, true ),
			'password sending disabled' => array( false, true, false ),
		);
	}

	/**
	 * Activation checks apply to both public links and administrator approval.
	 *
	 * @return array Activation cases.
	 */
	public static function activation_cases() {
		$cases = array();

		foreach ( array( false, true ) as $admin ) {

			foreach ( array( 'available', 'username', 'email', 'unavailable' ) as $outcome ) {
				$cases[ ( $admin ? 'administrator ' : 'visitor ' ) . $outcome ] = array( $admin, $outcome );
			}
		}

		return $cases;
	}

	/**
	 * Delayed feeds cannot save metadata or accounts when availability changes.
	 *
	 * @dataProvider gravity_forms_cases
	 * @param bool   $update Whether the feed updates an existing user.
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_gravity_forms_checks_delayed_feeds( $update, $outcome ) {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( $update );

		$this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );
		$this->queue_registration( $outcome );

		try {
			$feeds = apply_filters( 'gform_gravityformsuserregistration_pre_process_feeds', array( $feed ), $entry, $form );

			$this->assertSame( 'available', $outcome );
			$this->assertSame( array( $feed ), $feeds );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertNotEmpty( $error->getMessage() );
		}

		$this->assertFalse( email_exists( 'gf-changed@example.test' ) );

		if ( $update ) {
			$this->assertSame( 'Original', get_user_meta( $entry['created_by'], 'first_name', true ) );
		}
	}

	/**
	 * The background worker must check availability without running feed selection.
	 *
	 * @dataProvider gravity_forms_cases
	 * @param bool   $updating Whether the feed updates an existing user.
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_background_worker_checks_before_writing( $updating, $outcome ) {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( $updating );

		$this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );
		$this->queue_registration( $outcome );

		// The queued job retains its original mappings when an administrator edits the feed.
		$current_meta          = $feed['meta'];
		$current_meta['email'] = '';

		gf_user_registration()->update_feed_meta( $feed['id'], $current_meta );

		$worker = gf_feed_processor( gf_user_registration() );
		$task   = new ReflectionMethod( $worker, 'task' );

		$task->setAccessible( true );
		$task->invoke(
			$worker,
			array(
				'addon'    => get_class( gf_user_registration() ),
				'feed'     => $feed,
				'entry_id' => $entry['id'],
				'form_id'  => $form['id'],
				'attempts' => 1,
			)
		);

		$user = $updating ? get_userdata( $entry['created_by'] ) : get_user_by( 'login', $entry['1'] );

		if ( 'available' === $outcome ) {
			$this->assertInstanceOf( WP_User::class, $user );
			$this->assertSame( $entry['2'], $user->user_email );
			$this->assertSame( 'Completed', get_user_meta( $user->ID, 'first_name', true ) );
		} elseif ( $updating ) {
			$this->assertSame( 'gf-original@example.test', $user->user_email );
			$this->assertSame( 'Original', get_user_meta( $user->ID, 'first_name', true ) );
		} else {
			$this->assertFalse( $user );
		}
	}

	/**
	 * Rejected activation keeps the signup and never reaches account creation.
	 *
	 * @dataProvider activation_cases
	 * @param bool   $admin Whether an administrator activates the account.
	 * @param string $outcome Connected-site availability.
	 * @return void
	 */
	public function test_activation_preserves_rejected_signup( $admin, $outcome ) {
		$this->require_plugin( 'gf_user_registration' );

		global $wpdb;

		list( $form, $feed, $entry ) = $this->gravity_form( false );
		$hash                        = wp_hash_password( 'Saved activation password!' );

		gform_update_meta( $entry['id'], 'userregistration_password', $hash, $form['id'] );
		gf_user_registration()->handle_user_activation( $entry, $form, $feed );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Inspect the signup created in the isolated test database.
		$key = $wpdb->get_var( $wpdb->prepare( "SELECT activation_key FROM {$wpdb->signups} WHERE user_login = %s AND active = 0", $entry['1'] ) );

		$this->assertNotEmpty( $key );

		if ( $admin ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		}

		$this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );
		$this->queue_registration( $outcome );

		try {
			$result = GFUserSignups::activate_signup( $key );

			$this->assertSame( 'available', $outcome );
			$this->assertIsArray( $result );
			$this->assertSame( $hash, get_userdata( $result['user_id'] )->user_pass );
		} catch ( Wprus_Identity_Creation_Exception $error ) {
			$this->assertNotSame( 'available', $outcome );
			$this->assertNotEmpty( $error->getMessage() );
			$this->assertFalse( username_exists( $entry['1'] ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Verify the pending record was preserved after rejection.
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT active FROM {$wpdb->signups} WHERE activation_key = %s", $key ) );

		$this->assertSame( 'available' === $outcome ? '1' : '0', $active );
	}

	/**
	 * Native GF validation shows connected-site errors on the mapped email field.
	 *
	 * @dataProvider gravity_form_registration_cases
	 * @param bool   $update Whether this form updates a user.
	 * @param string $outcome Remote availability result.
	 * @param bool   $email_only Whether the username is mapped to the email field.
	 * @return void
	 */
	public function test_gravity_forms_validates_account_forms( $update, $outcome, $email_only = false ) {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( $update );

		if ( $email_only ) {
			$feed['meta']['username'] = $feed['meta']['email'];
		}

		$this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );
		$this->queue_registration( $outcome );

		// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- Simulate the globals Gravity Forms itself reads in its native validation.
		$_POST['gform_submit']                              = $form['id'];
		$_POST[ 'gform_source_page_number_' . $form['id'] ] = 1;

		// phpcs:enable AnyapeCodingStandard.Security.RequestInput.DirectAccess

		GFFormsModel::set_current_lead( $entry );

		$result = gf_user_registration()->do_validate(
			array(
				'is_valid' => true,
				'form'     => $form,
			),
			$feed,
			$form,
			$entry
		);

		$this->assertSame( 'available' === $outcome, $result['is_valid'] );

		if ( 'available' !== $outcome ) {
			$email = GFFormsModel::get_field( $result['form'], 2 );

			$this->assertTrue( $email->failed_validation );
			$this->assertNotEmpty( $email->validation_message );

			if ( $email_only ) {
				$identity = new Wprus_Api_Identity( 'identity', $this->settings );

				$this->assertSame( $identity->get_public_error_message( new WP_Error( 'wprus_email_exists' ) ), $email->validation_message );
			}
		}
	}

	/**
	 * GF's real create and update methods restore hashes after WordPress saves.
	 *
	 * @dataProvider gravity_password_cases
	 * @param bool $updating Whether to update an existing user.
	 * @param bool $updates Whether outgoing account updates are enabled.
	 * @param bool $passwords Whether outgoing passwords are enabled.
	 * @return void
	 */
	public function test_gravity_forms_sends_final_saved_password( $updating, $updates, $passwords ) {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( $updating );
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = $passwords;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class, $update );
		$hash        = wp_hash_password( 'Saved activation password!' );
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = $data;
		};

		gform_update_meta( $entry['id'], 'userregistration_password', $hash, $form['id'] );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		$this->queue_registration( 'available' );

		try {
			$result = $updating ? gf_user_registration()->update_user( $entry, $form, $feed ) : gf_user_registration()->create_user( $entry, $form, $feed, '', $hash );

			$this->assertIsArray( $result );
			$this->assertSame( $hash, get_userdata( $result['user_id'] )->user_pass );
			$this->assertSame( 'Completed', get_user_meta( $result['user_id'], 'first_name', true ) );

			$this->queue_send( $updates ? 'update' : 'password' );
			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( 1, $sent );

			if ( $updates ) {
				$this->assertSame( 'Completed', $sent[0]['first_name'] );
			}

			if ( $passwords ) {
				$this->assertSame( $hash, $sent[0]['user_pass'] );
				$this->assertTrue( $sent[0]['user_pass_is_hash'] );
				$this->assertSame( 'wordpress-bcrypt', $sent[0]['user_pass_hash_type'] );
			} else {
				$this->assertArrayNotHasKey( 'user_pass', $sent[0] );
			}
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/**
	 * Profile edits must not send a password, regardless of the Update switch.
	 *
	 * @return void
	 */
	public function test_profile_only_update_does_not_send_password() {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( true );
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();

		$update      = $this->action( 'update' );
		$integration = $this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class, $update );
		$password    = get_userdata( $entry['created_by'] )->user_pass;
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {
			$sent[] = array( $endpoint, $data );
		};

		$this->queue_registration( 'available' );
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );

		try {
			$this->assertIsArray( gf_user_registration()->update_user( $entry, $form, $feed ) );
			$this->assertSame( $password, get_userdata( $entry['created_by'] )->user_pass );
			$this->queue_send( 'update' );
			$update->notify_remote();
			$integration->send_saved_passwords();
			$this->assertCount( 1, $sent );
			$this->assertSame( 'update', $sent[0][0] );
			$this->assertArrayNotHasKey( 'user_pass', $sent[0][1] );

			$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update'] = false;

			$this->reload_settings();

			$integration = $this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );

			$this->assertIsArray( gf_user_registration()->update_user( $entry, $form, $feed ) );
			$integration->send_saved_passwords();
			$this->assertCount( 1, $sent );
		} finally {
			remove_action( 'wprus_after_firing_action', $capture );
		}
	}

	/**
	 * A rejected final email restores mapped metadata, including deleted and multiple values.
	 *
	 * @return void
	 */
	public function test_final_email_rejection_restores_metadata() {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( true );
		$id                          = $entry['created_by'];
		$feed['meta']['userMeta']    = array(
			array(
				'key'   => 'department',
				'value' => '3',
			),
			array(
				'key'   => 'new_field',
				'value' => '3',
			),
			array(
				'key'   => 'removed_field',
				'value' => '4',
			),
		);

		add_user_meta( $id, 'department', 'One' );
		add_user_meta( $id, 'department', "Two's" );
		add_user_meta( $id, 'removed_field', 'Keep' );

		$before      = get_user_meta( $id );
		$update      = $this->action( 'update' );
		$integration = $this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class, $update );
		$filter      = static fn( $email ) => 'gf-changed@example.test' === $email ? 'gf-rejected@example.test' : $email;
		$before_user = get_userdata( $id );

		$guard = new Wprus_Api_Identity( 'identity', $this->settings );

		add_filter( 'wp_pre_insert_user_data', array( $guard, 'require_safe_email_change' ), PHP_INT_MAX, 3 );
		$this->queue_registration( 'email' );
		add_filter( 'pre_user_email', $filter, 100 );

		try {
			$this->assertWPError( gf_user_registration()->update_user( $entry, $form, $feed ) );
			$this->assertSame( 'gf-original@example.test', get_userdata( $id )->user_email );
			$this->assertEquals( $before, get_user_meta( $id ) );
			$this->assertSame( $before_user->user_url, get_userdata( $id )->user_url );
			$this->assertSame( $before_user->user_nicename, get_userdata( $id )->user_nicename );

			$data = apply_filters(
				'wprus_action_data',
				array(
					'username' => get_userdata( $id )->user_login,
					'update'   => array(
						'first_name' => array(
							array(
								'meta_value' => 'Completed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Simulated outgoing data.
								'prev_value' => '',
							),
						),
					),
				),
				'meta',
				'https://wprus-peer.test'
			);

			$this->assertArrayNotHasKey( 'first_name', $data['update'] );
			$this->assertFalse( apply_filters( 'wprus_allow_outgoing_action', true, 'meta', 'https://wprus-peer.test', $data ) );

			$data['update']['unrelated'] = array(
				array(
					'meta_value' => 'Accepted', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Simulated outgoing data.
					'prev_value' => '',
				),
			);

			$this->assertTrue( apply_filters( 'wprus_allow_outgoing_action', true, 'meta', 'https://wprus-peer.test', $data ) );
		} finally {
			remove_filter( 'pre_user_email', $filter, 100 );
			remove_filter( 'wp_pre_insert_user_data', array( $guard, 'require_safe_email_change' ), PHP_INT_MAX );
		}
	}
}
