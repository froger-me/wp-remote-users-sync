<?php
/**
 * Check proposed email addresses before Profile Builder confirmation or approval.
 *
 * @package Wprus
 */

// Load the account helpers and included integration.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/profile-builder/class-wprus-integration-profile-builder.php';

/** Test address availability; HTTP confirmation and approval use browser tests. */
class ProfileBuilderDeferredEmailTest extends Wprus_Feature_Test_Case {
	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Address availability results.
	 *
	 * @return array Proposed address cases.
	 */
	public static function pending_cases() {
		return array( array( 'available' ), array( 'remote conflict' ), array( 'local conflict' ), array( 'unavailable' ) );
	}

	/**
	 * Proposed addresses must be available locally and on connected sites.
	 *
	 * @dataProvider pending_cases
	 * @param string $outcome Address availability.
	 * @return void
	 */
	public function test_pending_email_availability( $outcome ) {

		$user_id = self::factory()->user->create( array( 'user_email' => 'pb-original@example.test' ) );

		if ( 'local conflict' === $outcome ) {
			self::factory()->user->create( array( 'user_email' => 'pb-pending@example.test' ) );
		} else {
			$this->queue_email_change_check( 'remote conflict' === $outcome ? 'wprus_email_exists' : ( 'unavailable' === $outcome ? 'wprus_identity_unavailable' : '' ) );
		}

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update'] = true;

		$this->reload_settings();

		$context           = new Wprus_Integration();
		$context->settings = $this->settings;
		$context->api      = array( 'identity' => new Wprus_Api_Identity( 'identity', $this->settings ) );
		$integration       = new Wprus_Integration_Profile_Builder( false );
		$check             = new ReflectionMethod( $integration, 'check_pending_email' );

		$integration->wprus_integration_run( $context );
		$check->setAccessible( true );

		$result = $check->invoke( $integration, $user_id, 'pb-pending@example.test' );

		if ( 'available' === $outcome ) {
			$this->assertTrue( $result );
		} else {
			$this->assertWPError( $result );
			$this->assertSame( 'unavailable' === $outcome ? 'wprus_identity_unavailable' : 'wprus_email_exists', $result->get_error_code() );
		}

		$this->assertSame( 'pb-original@example.test', get_userdata( $user_id )->user_email );
	}
}
