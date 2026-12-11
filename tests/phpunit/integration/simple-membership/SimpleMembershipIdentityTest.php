<?php
/**
 * Simple WP Membership checks accounts before saving member records.
 *
 * @package Wprus
 */

// Load the shared test helpers and registration integration.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/simple-membership/class-wprus-integration-simple-membership.php';

use AnyapeWPTestTools\HttpMock;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- SWPM exposes its authenticated member as userData.

/** Check approval and rejection before either registration record is saved. */
class SimpleMembershipIdentityTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Replies covering approval, both conflicts, and a failed remote check.
	 *
	 * @return iterable Remote reply cases and registration order.
	 */
	public static function registration_results() {
		$results = array(
			'available'          => array( false, false, true ),
			'username exists'    => array( true, false, true ),
			'email exists'       => array( false, true, true ),
			'remote unavailable' => array( false, false, false ),
		);

		foreach ( $results as $name => $result ) {

			foreach ( array( 'swpm_registration_submit', 'swpm-fb-submit' ) as $submit_field ) {
				yield $name . ' WordPress first ' . $submit_field => array_merge( $result, array( false, $submit_field ) );
				yield $name . ' member first ' . $submit_field => array_merge( $result, array( true, $submit_field ) );
			}
		}
	}

	/**
	 * Email errors must stop both records from being changed.
	 *
	 * @return array Rejected email cases.
	 */
	public static function rejected_email_changes() {
		return array(
			'conflict'    => array( 'wprus_email_exists' ),
			'unavailable' => array( 'wprus_identity_unavailable' ),
		);
	}

	/**
	 * Only an available, conflict-free reply approves account creation.
	 *
	 * @dataProvider registration_results
	 * @param bool   $username_exists Whether the remote username exists.
	 * @param bool   $email_exists Whether the remote email exists.
	 * @param bool   $available Whether the remote site replies successfully.
	 * @param bool   $member_first Whether SWPM filters member data before creating the WordPress account.
	 * @param string $submit_field Standard or Form Builder submission field.
	 */
	public function test_registration_checks_before_saving( $username_exists, $email_exists, $available, $member_first, $submit_field ) {

		if ( ! class_exists( 'SwpmUtils' ) ) {
			$this->markTestSkipped( 'Simple WP Membership must be loaded for registration tests.' );
		}

		wp_set_current_user( 0 );

		$identity     = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration  = new Wprus_Integration_Simple_Membership( false );
		$context      = new Wprus_Integration();
		$context->api = array( 'identity' => $identity );
		$member       = array(
			'user_name' => 'swpm_member',
			'email'     => 'swpm@example.test',
		);
		$data         = array(
			'user_login' => $member['user_name'],
			'user_email' => $member['email'],
			'password'   => 'Strong-Test-Password-1843!',
			'first_name' => 'Member',
			'last_name'  => 'Test',
		);
		$allowed      = $available && ! $username_exists && ! $email_exists;

		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'identity-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue(
			'https://wprus-peer.test/wprus/identity/',
			HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => $username_exists,
							'email_exists'    => $email_exists,
						),
					)
				),
				$available ? 200 : 503
			)
		);
		$integration->wprus_integration_run( $context );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Save and restore the registration submission.
		$previous_post = $_POST;

		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Submit only SWPM's form indicator; account fields can have arbitrary add-on names.
			$_POST = array( $submit_field => 'Register' );

			if ( $member_first ) {
				$this->assertSame( $member, apply_filters( 'swpm_registration_data_before_save', $member ) );
			}

			// SWPM supplies the account fields independently of submitted field names.
			$user_id = SwpmUtils::create_wp_user( $data );

			$this->assertTrue( $allowed, 'A conflicting or unavailable site must stop registration before saving.' );
			$this->assertSame( $member['email'], get_userdata( $user_id )->user_email );
		} catch ( WPDieException $exception ) {
			$this->assertFalse( $allowed );
			$this->assertNotEmpty( $exception->getMessage() );
			$this->assertFalse( username_exists( $member['user_name'] ) );
		} finally {
			remove_filter( 'swpm_registration_data_before_save', array( $integration, 'validate_registration_before_member_save' ), PHP_INT_MAX );
			remove_filter( 'wp_pre_insert_user_data', array( $integration, 'validate_registration_before_wordpress_save' ), PHP_INT_MAX - 1 );

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the registration submission.
			$_POST = $previous_post;
		}
	}

	/**
	 * A failed check ends the actual SWPM profile handler before either record changes.
	 *
	 * @dataProvider rejected_email_changes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_profile_email_change_keeps_both_records( $outcome ) {

		if ( ! class_exists( 'SwpmAuth' ) ) {
			$this->markTestSkipped( 'Simple WP Membership must be loaded for profile tests.' );
		}

		global $wpdb;

		$id = self::factory()->user->create(
			array(
				'user_login' => 'swpm_email',
				'user_email' => 'old-member@example.test',
				'role'       => 'subscriber',
			)
		);

		wp_set_current_user( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Create a disposable SWPM member record for the real profile handler.
		$wpdb->insert(
			$wpdb->prefix . 'swpm_members_tbl',
			array(
				'user_name'        => 'swpm_email',
				'email'            => 'old-member@example.test',
				'password'         => wp_hash_password( 'temporary-password' ),
				'account_state'    => 'active',
				'membership_level' => 1,
			)
		);

		$member_id     = $wpdb->insert_id;
		$auth          = SwpmAuth::get_instance();
		$previous_data = $auth->userData;
		$logged_in     = new ReflectionProperty( SwpmAuth::class, 'isLoggedIn' );

		$logged_in->setAccessible( true );

		$previous_login = $logged_in->getValue( $auth );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Save and restore the submitted profile form.
		$previous_post = $_POST;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		$identity       = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration    = new Wprus_Integration_Simple_Membership( false );
		$context        = new Wprus_Integration();
		$context->api   = array( 'identity' => $identity );
		$auth->userData = (object) array(
			'member_id' => $member_id,
			'user_name' => 'swpm_email',
			'email'     => 'old-member@example.test',
		);

		$logged_in->setValue( $auth, true );
		$integration->wprus_integration_run( $context );

		try {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Submit and restore a valid profile form.
			$_POST = array(
				'email'                       => 'new-member@example.test',
				'swpm_profile_edit_nonce_val' => wp_create_nonce( 'swpm_profile_edit_nonce_action' ),
			);
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

			try {
				( new SwpmFrontRegistration() )->edit_profile_front_end();
				$this->fail( 'The profile handler must stop before saving either record.' );
			} catch ( WPDieException $exception ) {
				$this->assertStringContainsString( $identity->get_public_error_message( new WP_Error( $outcome ), 'email_change' ), $exception->getMessage() );
			}

			$this->assertSame( 'old-member@example.test', get_userdata( $id )->user_email );
			$this->assertSame( 'old-member@example.test', SwpmMemberUtils::get_user_by_user_name( 'swpm_email' )->email );
		} finally {
			remove_action( 'swpm_front_end_edit_profile_form_submitted', array( $integration, 'validate_profile_email' ), PHP_INT_MAX );
			remove_filter( 'swpm_registration_data_before_save', array( $integration, 'validate_registration_before_member_save' ), PHP_INT_MAX );
			remove_filter( 'wp_pre_insert_user_data', array( $integration, 'validate_registration_before_wordpress_save' ), PHP_INT_MAX - 1 );
			$logged_in->setValue( $auth, $previous_login );

			$auth->userData = $previous_data;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the profile form submission.
			$_POST = $previous_post;
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Remove the startup integration before registering the test's checker. */
	protected function setUp(): void {
		parent::setUp();

		global $wp_filter;

		foreach ( array( 'swpm_registration_data_before_save', 'swpm_front_end_edit_profile_form_submitted', 'wp_pre_insert_user_data' ) as $hook ) {

			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {

				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];

					if ( is_array( $function ) && $function[0] instanceof Wprus_Integration_Simple_Membership ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}
}
