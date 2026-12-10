<?php
/**
 * WooCommerce registration uses the shared remote identity check.
 *
 * @package Wprus
 */

// Load the shared action helpers.
require_once dirname( __DIR__, 2 ) . '/support/class-wprus-test-create.php';

use AnyapeWPTestTools\HttpMock;

/** Exercise WooCommerce's registration error filter. */
class WooCommerceIdentityTest extends Wprus_Feature_Test_Case {
	/** A generated username is checked after WooCommerce has chosen it. */
	public function test_generated_username_and_email_are_validated() {
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
							'username_exists' => false,
							'email_exists'    => false,
						),
					)
				)
			)
		);

		$integration = $this->start_woocommerce_integration( $identity );
		$errors      = $integration->woocommerce_registration_errors( new WP_Error(), 'generated.customer', 'customer@example.test' );

		$this->assertFalse( $errors->has_errors() );
		$this->assertSame(
			array(
				'user_login' => 'generated.customer',
				'user_email' => 'customer@example.test',
			),
			$identity->require_validated_creation(
				array(
					'user_login' => 'generated.customer',
					'user_email' => 'customer@example.test',
				),
				false,
				null,
				array()
			)
		);
		remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ), 10 );
	}

	/** A remote conflict uses WooCommerce's existing error object. */
	public function test_remote_conflict_is_returned_as_registration_error() {
		wp_set_current_user( 0 );

		$identity = new Wprus_Api_Identity( 'identity', $this->settings );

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
							'username_exists' => false,
							'email_exists'    => true,
						),
					)
				)
			)
		);

		$integration = $this->start_woocommerce_integration( $identity );
		$errors      = $integration->woocommerce_registration_errors( new WP_Error(), 'customer', 'used@example.test' );

		$this->assertSame( 'wprus_email_exists', $errors->get_error_code() );
		remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ), 10 );
	}

	/**
	 * Account form errors prevent the original address from being replaced.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_account_form_email_change( $outcome ) {
		$id = self::factory()->user->create(
			array(
				'user_email' => 'old-customer@example.test',
				'role'       => 'subscriber',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration = $this->start_woocommerce_integration( $identity );
		$user        = (object) array(
			'ID'         => $id,
			'user_email' => 'new-customer@example.test',
		);
		$errors      = new WP_Error();

		try {
			do_action( 'woocommerce_save_account_details_errors', $errors, $user );
			$this->assertSame( 'available' !== $outcome, $errors->has_errors() );

			if ( ! $errors->has_errors() ) {
				$this->assertSame( $id, wp_update_user( (array) $user ) );
			} else {
				$this->assertSame( $outcome, $errors->get_error_code() );
			}

			$this->assertSame( 'available' === $outcome ? $user->user_email : 'old-customer@example.test', get_userdata( $id )->user_email );
		} finally {
			remove_action( 'woocommerce_save_account_details_errors', array( $integration, 'validate_account_email' ) );
			remove_action( 'woocommerce_before_customer_object_save', array( $integration, 'validate_customer_email' ) );
			remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ) );
		}
	}

	/**
	 * Customer saves cannot ignore a rejected email and save related fields anyway.
	 *
	 * @dataProvider email_change_outcomes
	 * @param string $outcome Connected-site reply.
	 */
	public function test_customer_email_change_stops_before_related_fields( $outcome ) {

		if ( ! class_exists( 'WC_Customer' ) ) {
			$this->markTestSkipped( 'WooCommerce must be loaded for customer save tests.' );
		}

		$id = self::factory()->user->create(
			array(
				'user_email' => 'old-customer@example.test',
				'first_name' => 'Original',
				'role'       => 'subscriber',
			)
		);
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;

		$this->reload_settings();
		$this->queue_email_change_check( $outcome );

		$identity    = new Wprus_Api_Identity( 'identity', $this->settings );
		$integration = $this->start_woocommerce_integration( $identity );
		$customer    = new WC_Customer( $id );
		$unchanged   = new WC_Customer( $id );

		$customer->set_email( 'new-customer@example.test' );
		$customer->set_first_name( 'Changed' );

		try {

			try {
				$customer->save();
				$this->assertSame( 'available', $outcome );
			} catch ( WC_Data_Exception $exception ) {
				$this->assertSame( $outcome, $exception->getErrorCode() );
				$this->assertSame( $identity->get_public_error_message( new WP_Error( $outcome ), 'email_change' ), $exception->getMessage() );
			}

			// WooCommerce also saves previously loaded customers at shutdown, without an email edit.
			$unchanged->save();

			$saved = new WC_Customer( $id );

			$this->assertSame( 'available' === $outcome ? 'new-customer@example.test' : 'old-customer@example.test', $saved->get_email() );
			$this->assertSame( 'available' === $outcome ? 'Changed' : 'Original', $saved->get_first_name() );
		} finally {
			remove_action( 'woocommerce_save_account_details_errors', array( $integration, 'validate_account_email' ) );
			remove_action( 'woocommerce_before_customer_object_save', array( $integration, 'validate_customer_email' ) );
			remove_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ) );
		}
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Remove the integration registered at startup before installing each test's checker. */
	protected function setUp(): void {
		parent::setUp();
		remove_filter( 'wp_pre_insert_user_data', array( $GLOBALS['wprus_test_ready'][1]['identity'], 'require_safe_email_change' ), PHP_INT_MAX );

		global $wp_filter;

		foreach ( array( 'woocommerce_registration_errors', 'woocommerce_save_account_details_errors', 'woocommerce_before_customer_object_save' ) as $hook ) {

			if ( ! isset( $wp_filter[ $hook ] ) ) {
				continue;
			}

			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {

				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];

					if ( is_array( $function ) && $function[0] instanceof Wprus_Integration_WooCommerce ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}
	}

	/*******************************************************************
	 * Private methods
	 *******************************************************************/

	/**
	 * Start WooCommerce through the same registration path used by the plugin.
	 *
	 * @param Wprus_Api_Identity $identity Account identity checker.
	 * @return Wprus_Integration_WooCommerce Started integration.
	 */
	private function start_woocommerce_integration( $identity ) {
		add_filter( 'wp_pre_insert_user_data', array( $identity, 'require_safe_email_change' ), PHP_INT_MAX, 3 );

		$integration    = null;
		$active_plugins = static function ( $plugins ) {
			$plugins[] = 'woocommerce/woocommerce.php';

			return $plugins;
		};
		$capture        = static function ( $registered, $slug ) use ( &$integration ) {

			if ( 'woocommerce' === $slug ) {
				$integration = $registered;
			}
		};

		add_filter( 'option_active_plugins', $active_plugins );

		add_action( 'wprus_did_register_integration', $capture, 10, 2 );

		try {
			Wprus_Integration::init();
		} finally {
			remove_action( 'wprus_did_register_integration', $capture, 10 );
			remove_filter( 'option_active_plugins', $active_plugins );
		}

		$this->assertInstanceOf( Wprus_Integration_WooCommerce::class, $integration );
		$this->assertSame( 10, has_action( 'wprus_integration_run', array( $integration, 'wprus_integration_run' ) ) );

		$contexts        = array();
		$capture_context = static function ( $context ) use ( &$contexts ) {

			if ( $context instanceof Wprus_Integration && get_class( $context ) === Wprus_Integration::class ) {
				$contexts[] = $context;
			}
		};

		add_action( 'wprus_integration_run', $capture_context );

		$previous_ready = $GLOBALS['wprus_test_ready'];

		try {
			do_action( 'wprus_ready', null, array( 'identity' => $identity ), $this->settings, null );
		} finally {
			remove_action( 'wprus_integration_run', $capture_context );

			$GLOBALS['wprus_test_ready'] = $previous_ready;
		}

		$this->assertNotEmpty( $contexts );
		$this->assertSame( 10, has_filter( 'woocommerce_registration_errors', array( $integration, 'woocommerce_registration_errors' ) ) );

		foreach ( $contexts as $context ) {
			$this->assertSame( $identity, $context->api['identity'] );
			remove_action( 'wprus_ready', array( $context, 'run' ), 10 );
		}

		remove_action( 'wprus_integration_run', array( $integration, 'wprus_integration_run' ), 10 );

		return $integration;
	}
}
