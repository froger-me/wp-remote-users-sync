<?php
/**
 * Shared setup for account plugin compatibility tests.
 *
 * @package Wprus
 */

// Load the shared account test helpers.
require_once __DIR__ . '/class-wprus-test-create.php';

require_once WPRUS_PLUGIN_PATH . 'inc/integration/buddypress/class-wprus-integration-buddypress.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/theme-my-login/class-wprus-integration-theme-my-login.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/ultimate-member/class-wprus-integration-ultimate-member.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/gravityformsuserregistration/class-wprus-integration-gravityformsuserregistration.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/wp-user-avatar/class-wprus-integration-wp-user-avatar.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/wp-members/class-wprus-integration-wp-members.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/ninja-forms-user-management/class-wprus-integration-ninja-forms-user-management.php';

require_once WPRUS_PLUGIN_PATH . 'inc/integration/paid-memberships-pro/class-wprus-integration-paid-memberships-pro.php';

require_once WPRUS_PLUGIN_PATH . 'inc/integration/indeed-membership-pro/class-wprus-integration-indeed-membership-pro.php';

require_once WPRUS_PLUGIN_PATH . 'inc/integration/buddyboss-platform/class-wprus-integration-buddyboss-platform.php';

use AnyapeWPTestTools\HttpMock;

/** Keep account plugin checks independent within the shared PHP test process. */
abstract class Wprus_Registration_Plugin_Test_Case extends Wprus_Feature_Test_Case {
	/**
	 * Integration callbacks restored after each test.
	 *
	 * @var array
	 */
	private $callbacks = array();
	/**
	 * Integrations started by the current test.
	 *
	 * @var array
	 */
	private $integrations = array();

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Completed accounts send passwords with Update enabled or disabled.
	 *
	 * @return array Outgoing Update settings.
	 */
	public static function bulk_delivery_cases() {
		return array( array( true ), array( false ) );
	}

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/** Prepare independent integration callbacks and form state. */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update'] = true;

		$this->reload_settings();

		global $wp_filter;

		$this->callbacks    = array();
		$this->integrations = array();

		foreach ( $wp_filter as $hook => $callbacks ) {

			foreach ( $callbacks->callbacks as $priority => $entries ) {

				foreach ( $entries as $entry ) {
					$callback = $entry['function'];

					if ( is_array( $callback ) && $this->is_integration( $callback[0] ) ) {
						$this->callbacks[] = array( $hook, $callback, $priority, $entry['accepted_args'] );

						remove_filter( $hook, $callback, $priority );
					}
				}
			}
		}

		if ( function_exists( 'UM' ) ) {
			UM()->form()->errors = null;
		}
	}

	/** Remove this test's callbacks and restore the installed integrations. */
	protected function tearDown(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook => $callbacks ) {

			foreach ( $callbacks->callbacks as $priority => $entries ) {

				foreach ( $entries as $entry ) {
					$callback = $entry['function'];

					if ( is_array( $callback ) && ( in_array( $callback[0], $this->integrations, true ) || $callback[0] instanceof Wprus_Api_Password ) && 'shutdown' === $hook ) {
						remove_filter( $hook, $callback, $priority );
					} elseif ( is_array( $callback ) && $this->is_integration( $callback[0] ) ) {
						remove_filter( $hook, $callback, $priority );
					}
				}
			}
		}

		foreach ( $this->callbacks as $callback ) {
			add_filter( ...$callback );
		}

		wp_cache_delete( 'wprus_api_password_users', 'wprus' );
		wp_cache_delete( 'wprus_api_password_pwds', 'wprus' );

		if ( function_exists( 'UM' ) ) {
			UM()->form()->errors = null;
		}

		parent::tearDown();
	}

	/**
	 * Skip tests when their optional third-party plugin is absent.
	 *
	 * @param string $entry_function Plugin entry function.
	 * @return void
	 */
	protected function require_plugin( $entry_function ) {

		if ( ! function_exists( $entry_function ) ) {
			$this->markTestSkipped( 'The account plugin must be loaded for its compatibility tests.' );
		}
	}

	/**
	 * Whether a callback belongs to one of these integrations.
	 *
	 * @param mixed $owner Callback owner.
	 * @return bool Whether it belongs to these integrations.
	 */
	protected function is_integration( $owner ) {
		// Keep LearnDash loaded alongside other integration tests when it is selected.
		return (
			$owner instanceof Wprus_Integration_Easy_Digital_Downloads ||
			$owner instanceof Wprus_Integration_Indeed_Membership_Pro ||
			$owner instanceof Wprus_Integration_Paid_Memberships_Pro ||
			$owner instanceof Wprus_Integration_Wp_User_Avatar ||
			$owner instanceof Wprus_Integration_Wp_Members ||
			$owner instanceof Wprus_Integration_User_Registration ||
			(
				$owner instanceof Wprus_Integration_Sfwd_Lms &&
				$this instanceof LearnDashIntegrationTest
			) ||
			$owner instanceof Wprus_Integration_BuddyPress ||
			$owner instanceof Wprus_Integration_BuddyBoss_Platform ||
			$owner instanceof Wprus_Integration_Theme_My_Login ||
			$owner instanceof Wprus_Integration_Ultimate_Member ||
			$owner instanceof Wprus_Integration_GravityFormsUserRegistration ||
			$owner instanceof Wprus_Integration_WooCommerce ||
			$owner instanceof Wprus_Integration_Ninja_Forms_User_Management
		);
	}

	/**
	 * Start an integration with this test's connection settings.
	 *
	 * @param string                $class_name Integration class name.
	 * @param Wprus_Api_Update|null $update Optional update sender.
	 * @param Wprus_Api_Create|null $create Optional create sender.
	 * @param Wprus_Api_Meta|null   $meta Optional metadata sender.
	 * @return object Started integration.
	 */
	protected function start_integration( $class_name, $update = null, $create = null, $meta = null ) {
		$integration       = new $class_name( false );
		$context           = new Wprus_Integration();
		$context->settings = $this->settings;
		$context->api      = array(
			'create'   => $create,
			'meta'     => $meta,
			'identity' => new Wprus_Api_Identity( 'identity', $this->settings ),
			'update'   => $update,
			'password' => $this->action( 'password' ),
		);

		$integration->wprus_integration_run( $context );

		$this->integrations[] = $integration;

		return $integration;
	}

	/**
	 * Queue connected-site registration availability.
	 *
	 * @param string|string[] $outcome Availability result or ordered results for repeated checks.
	 * @return void
	 */
	protected function queue_registration( $outcome ) {
		$token   = HttpMock::response(
			wp_json_encode(
				array(
					'nonce'  => 'registration-token',
					'expiry' => time() + 600,
				)
			)
		);
		$replies = array();

		foreach ( (array) $outcome as $reply_outcome ) {
			$replies[] = 'unavailable' === $reply_outcome ? HttpMock::timeout() : HttpMock::response(
				wp_json_encode(
					array(
						'success' => true,
						'data'    => array(
							'username_exists' => 'username' === $reply_outcome,
							'email_exists'    => 'email' === $reply_outcome,
						),
					)
				)
			);

		}

		HttpMock::queue( 'https://wprus-peer.test/wprus/token/', ...array_fill( 0, count( $replies ), $token ) );
		HttpMock::queue( 'https://wprus-peer.test/wprus/identity/', ...$replies );
	}

	/**
	 * Queue one successful outgoing action.
	 *
	 * @param string $endpoint Operation being sent.
	 * @return void
	 */
	protected function queue_send( $endpoint ) {
		HttpMock::queue(
			'https://wprus-peer.test/wprus/token/',
			HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'send-token',
						'expiry' => time() + 600,
					)
				)
			)
		);
		HttpMock::queue( 'https://wprus-peer.test/wprus/' . $endpoint . '/', HttpMock::response( '{"success":true,"data":true}' ) );
	}

	/**
	 * Activate two signups, then replay their captured requests as a receiving site.
	 *
	 * @param string $class_name Integration class to exercise.
	 * @param bool   $updates Whether outgoing Update is enabled.
	 * @return void
	 */
	protected function assert_bulk_activation_delivery( $class_name, $updates ) {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['create']   = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['password'] = true;
		$GLOBALS['wprus_test_settings']['sites'][0]['outgoing_actions']['update']   = $updates;

		$this->reload_settings();

		$create      = $this->action( 'create' );
		$update      = $this->action( 'update' );
		$integration = $this->start_integration( $class_name, $update, $create );
		$members     = array(
			'wprustestbulkfirst'  => array(
				'password' => 'Chosen first password!',
				'name'     => 'First Completed Member',
			),
			'wprustestbulksecond' => array(
				'password' => 'Chosen second password!',
				'name'     => 'Second Completed Member',
			),
		);
		$signup_ids  = array();
		$source_ids  = array();
		$sent        = array();
		$capture     = static function ( $endpoint, $url, $data ) use ( &$sent ) {

			if ( in_array( $endpoint, array( 'create', 'update', 'password' ), true ) ) {
				$sent[] = array(
					'endpoint' => $endpoint,
					'data'     => $data,
				);
			}
		};

		$create->init_notification_hooks();
		add_action( 'wprus_after_firing_action', $capture, 10, 3 );
		$this->queue_registration( array_fill( 0, 4, 'available' ) );
		wp_set_current_user( 0 );

		try {

			foreach ( $members as $username => $member ) {
				$email  = $username . '@example.test';
				$result = bp_core_validate_user_signup( $username, $email );

				$this->assertFalse( $result['errors']->has_errors() );

				$field_id = bp_xprofile_fullname_field_id();

				bp_core_signup_user(
					$username,
					$member['password'],
					$email,
					array(
						'password'           => wp_hash_password( $member['password'] ),
						'profile_field_ids'  => (string) $field_id,
						'field_' . $field_id => $member['name'],
					)
				);

				$signups = BP_Signup::get( array( 'user_login' => $username ) );

				$this->assertCount( 1, $signups['signups'] );

				$signup_ids[] = $signups['signups'][0]->signup_id;
			}

			$this->assertSame( array(), $sent );

			$token = HttpMock::response(
				wp_json_encode(
					array(
						'nonce'  => 'bulk-token',
						'expiry' => time() + 600,
					)
				)
			);
			$reply = HttpMock::response( '{"success":true,"data":true}' );

			HttpMock::queue( 'https://wprus-peer.test/wprus/token/', ...array_fill( 0, 8, $token ) );
			HttpMock::queue( 'https://wprus-peer.test/wprus/create/', $reply, $reply );
			HttpMock::queue( 'https://wprus-peer.test/wprus/' . ( $updates ? 'update' : 'password' ) . '/', $reply, $reply );

			wp_set_current_user( $admin );

			$result = BP_Signup::activate( $signup_ids );

			$this->assertCount( 2, $result['activated'] );

			if ( $integration instanceof Wprus_Integration_BuddyBoss_Platform ) {
				$integration->send_activated_accounts();
			}

			$update->notify_remote();
			$integration->send_saved_passwords();

			$this->assertCount( 4, $sent );

			foreach ( $members as $username => $member ) {
				$user  = get_user_by( 'login', $username );
				$final = array_values( array_filter( $sent, static fn( $request ) => $username === $request['data']['username'] && ( $updates ? 'update' : 'password' ) === $request['endpoint'] ) );

				$this->assertCount( 1, $final );
				$this->assertSame( $user->user_pass, $final[0]['data']['user_pass'] );
				$this->assertTrue( $final[0]['data']['user_pass_is_hash'] );
				$this->assertTrue( wp_check_password( $member['password'], $final[0]['data']['user_pass'] ) );
				$this->assertSame( $member['name'], xprofile_get_field_data( bp_xprofile_fullname_field_id(), $user->ID ) );

				if ( $updates ) {
					$this->assertSame( $user->display_name, $final[0]['data']['display_name'] );
				}

				$source_ids[] = $user->ID;
				$profiles     = array_values( array_filter( $sent, static fn( $request ) => $username === $request['data']['username'] && isset( $request['data']['display_name'] ) ) );

				$members[ $username ]['display_name'] = end( $profiles )['data']['display_name'];
			}
		} finally {
			remove_action( 'user_register', array( $create, 'notify_remote' ), PHP_INT_MAX - 100 );
			remove_action( 'wprus_after_firing_action', $capture );
			remove_action( 'shutdown', array( $integration, 'send_saved_passwords' ), PHP_INT_MAX - 100 );
			remove_action( 'shutdown', array( $integration, 'send_activated_accounts' ), PHP_INT_MAX - 101 );
		}

		foreach ( $source_ids as $id ) {

			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/ms.php';

				wpmu_delete_user( $id );
			} else {
				wp_delete_user( $id );
			}
		}

		foreach ( $sent as $request ) {
			$data             = $request['data'];
			$data['base_url'] = 'https://wprus-peer.test';

			$this->assertTrue( Wprus_Api_Identity::verify_incoming_identity( $data, $request['endpoint'] ) );
			$this->assertNotFalse( $this->action( $request['endpoint'] )->receive( $data ) );
		}

		foreach ( $members as $username => $member ) {
			$user = get_user_by( 'login', $username );

			$this->assertInstanceOf( WP_User::class, $user );
			$this->assertTrue( wp_check_password( $member['password'], $user->user_pass ) );
			$this->assertSame( $member['display_name'], $user->display_name );
			$this->assertCount( 1, get_users( array( 'login__in' => array( $username ) ) ) );
		}
	}

	/**
	 * Save a real Gravity Form, feed and entry with mapped account fields.
	 *
	 * @param bool $update Whether to create an update feed.
	 * @return array Form, feed and saved entry.
	 */
	protected function gravity_form( $update ) {
		$user_id = $update ? self::factory()->user->create(
			array(
				'first_name' => 'Original',
				'user_email' => 'gf-original@example.test',
			)
		) : 0;
		$form_id = GFAPI::add_form(
			array(
				'title'  => 'Account compatibility',
				'fields' => array(
					array(
						'id'    => 1,
						'type'  => 'text',
						'label' => 'Username',
					),
					array(
						'id'    => 2,
						'type'  => 'email',
						'label' => 'Email',
					),
					array(
						'id'    => 3,
						'type'  => 'text',
						'label' => 'First name',
					),
				),
			)
		);
		$meta    = array(
			'feedType'    => $update ? 'update' : 'create',
			'username'    => '1',
			'email'       => '2',
			'password'    => '',
			'role'        => 'subscriber',
			'first_name'  => '3',
			'displayname' => 'username',
			'userMeta'    => array(),
			'sendEmail'   => false,
		);
		$feed_id = GFAPI::add_feed( $form_id, $meta, 'gravityformsuserregistration' );
		$entry   = array(
			'form_id'    => $form_id,
			'created_by' => $user_id,
			'1'          => 'gf_candidate',
			'2'          => 'gf-changed@example.test',
			'3'          => 'Completed',
		);
		$id      = GFAPI::add_entry( $entry );

		$this->assertIsInt( $form_id );
		$this->assertIsInt( $feed_id );
		$this->assertIsInt( $id );

		$entry['id'] = $id;

		if ( $update ) {
			wp_set_current_user( $user_id );
		} else {
			wp_set_current_user( 0 );
		}

		return array( GFAPI::get_form( $form_id ), gf_user_registration()->get_feed( $feed_id ), $entry );
	}
}
