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

		$feeds = apply_filters( 'gform_gravityformsuserregistration_pre_process_feeds', array( $feed ), $entry, $form );

		$this->assertCount( 'available' === $outcome ? 1 : 0, $feeds );
		$this->assertFalse( email_exists( 'gf-changed@example.test' ) );

		if ( $update ) {
			$this->assertSame( 'Original', get_user_meta( $entry['created_by'], 'first_name', true ) );
		}
	}

	/**
	 * Native GF validation shows connected-site errors on the mapped email field.
	 *
	 * @dataProvider gravity_forms_cases
	 * @param bool   $update Whether this form updates a user.
	 * @param string $outcome Remote availability result.
	 * @return void
	 */
	public function test_gravity_forms_validates_account_forms( $update, $outcome ) {
		$this->require_plugin( 'gf_user_registration' );

		list( $form, $feed, $entry ) = $this->gravity_form( $update );

		$this->start_integration( Wprus_Integration_GravityFormsUserRegistration::class );
		$this->queue_registration( $outcome );

		$_POST['gform_submit']                              = $form['id'];
		$_POST[ 'gform_source_page_number_' . $form['id'] ] = 1;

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
}
