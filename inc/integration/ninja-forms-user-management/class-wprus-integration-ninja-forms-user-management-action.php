<?php
/**
 * Check a Ninja Forms account action before delegating to its original object.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Preserve the original action's settings, timing and processing methods. */
class Wprus_Integration_Ninja_Forms_User_Management_Action {
	/**
	 * Original Ninja Forms action.
	 *
	 * @var object
	 */
	private $action;
	/**
	 * Account checks and completed saves.
	 *
	 * @var Wprus_Integration_Ninja_Forms_User_Management
	 */
	private $integration;

	/**
	 * Keep the native action and its account checks together.
	 *
	 * @param object                                        $action Native action.
	 * @param Wprus_Integration_Ninja_Forms_User_Management $integration Account integration.
	 */
	public function __construct( $action, $integration ) {
		$this->action      = $action;
		$this->integration = $integration;
	}

	/**
	 * Keep native configuration and timing methods available.
	 *
	 * @param string $method Native method name.
	 * @param array  $arguments Native arguments.
	 * @return mixed Native result.
	 */
	public function __call( $method, $arguments ) {
		return $this->action->$method( ...$arguments );
	}

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Validate before saving and collect only completed changes.
	 *
	 * @param array $settings Resolved action settings.
	 * @param int   $form_id Form ID.
	 * @param array $data Submission data and existing errors.
	 * @return array Submission data and form errors.
	 */
	public function process( $settings, $form_id, $data ) {
		return $this->integration->process_action( $this->action, $settings, $form_id, $data );
	}
}
