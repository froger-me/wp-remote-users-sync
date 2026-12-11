<?php
/**
 * The temporary MemberPress plugin provides the same form checks as the included integration.
 *
 * @package Wprus
 */

// Load the MemberPress test helpers.
require_once __DIR__ . '/MemberPressIdentityTest.php';

/** Run MemberPress's real account and cart methods with the temporary integration. */
class MemberPressTemporaryIdentityTest extends MemberPressIdentityTest {
	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Skip the local-only snippet checks when the ignored development file is absent. */
	protected function setUp(): void {
		parent::setUp();

		if ( ! class_exists( 'Wprus_MP_Temp_Integration' ) ) {
			$this->markTestSkipped( 'The local temporary MemberPress plugin is not present.' );
		}
	}

	/**
	 * Exercise the temporary plugin instead of the included form handlers.
	 *
	 * @return Wprus_MP_Temp_Integration Temporary integration under test.
	 */
	protected function integration() {
		return new Wprus_MP_Temp_Integration( false );
	}
}
