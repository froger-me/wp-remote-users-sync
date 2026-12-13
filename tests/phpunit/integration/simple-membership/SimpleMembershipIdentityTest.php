<?php
/**
 * Simple WP Membership checks accounts before saving member records.
 *
 * @package Wprus
 */

// phpcs:disable AnyapeCodingStandard.Security.RequestInput.DirectAccess -- These tests construct and restore requests for the third-party plugin handlers.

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
