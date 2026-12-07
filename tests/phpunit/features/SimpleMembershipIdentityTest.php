<?php
/**
 * Simple WP Membership checks accounts before saving member records.
 *
 * @package Wprus
 */

// Load the shared test helpers and registration integration.
require_once dirname( __DIR__ ) . '/support/class-wprus-test-create.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/simple-membership/class-wprus-integration-simple-membership.php';

use AnyapeWPTestTools\HttpMock;

/** Check approval and rejection through the member data filter. */
class SimpleMembershipIdentityTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Replies covering approval, both conflicts, and a failed remote check.
	 *
	 * @return array Remote reply cases.
	 */
	public static function registration_results() {
		return array(
			'available'          => array( false, false, true ),
			'username exists'    => array( true, false, true ),
			'email exists'       => array( false, true, true ),
			'remote unavailable' => array( false, false, false ),
		);
	}

	/**
	 * Only an available, conflict-free reply approves account creation.
	 *
	 * @dataProvider registration_results
	 * @param bool $username_exists Whether the remote username exists.
	 * @param bool $email_exists Whether the remote email exists.
	 * @param bool $available Whether the remote site replies successfully.
	 */
	public function test_registration_checks_before_saving( $username_exists, $email_exists, $available ) {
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

		try {
			$this->assertSame( $member, apply_filters( 'swpm_registration_data_before_save', $member ) );
			$this->assertTrue( $allowed, 'A conflicting or unavailable site must stop registration before saving.' );
			$this->assertSame( $data, $identity->require_validated_creation( $data, false, null, array() ) );
		} catch ( WPDieException $exception ) {
			$this->assertFalse( $allowed );
			$this->assertNotEmpty( $exception->getMessage() );
		} finally {
			remove_filter( 'swpm_registration_data_before_save', array( $integration, 'validate_registration' ), PHP_INT_MAX );
		}

		$this->expectException( Wprus_Identity_Creation_Exception::class );
		$identity->require_validated_creation( $data, false, null, array() );
	}
}
