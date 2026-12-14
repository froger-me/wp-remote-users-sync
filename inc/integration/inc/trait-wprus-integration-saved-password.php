<?php
/**
 * Prepare a saved password hash for integrations that cannot supply its original value.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Identify saved password formats and respect each receiving site's permissions.
 *
 * @property Wprus_Settings $settings Connected-site settings supplied by the integration base.
 */
trait Wprus_Integration_Saved_Password {

	/*******************************************************************
	 * Protected methods
	 *******************************************************************/

	/**
	 * Attach the account's saved password only when Password is enabled.
	 *
	 * @param array  $data Outgoing account fields.
	 * @param string $url Receiving site's configured URL.
	 * @param int    $user_id Saved account ID.
	 * @return array Account fields with an explicitly identified password hash.
	 */
	protected function with_saved_password( $data, $url, $user_id ) {
		unset( $data['user_pass'] );

		$site = $this->settings->get_site( $url );
		$user = get_userdata( $user_id );

		if ( $user && ! empty( $site['outgoing_actions']['password'] ) ) {
			$type = password_get_info( $user->user_pass )['algoName'];

			if ( str_starts_with( $user->user_pass, '$wp' ) ) {
				$type = 'wordpress-bcrypt';
			} elseif ( str_starts_with( $user->user_pass, '$P$' ) ) {
				$type = 'phpass';
			}

			if ( 'unknown' !== $type ) {
				$data['user_pass']           = $user->user_pass;
				$data['user_pass_is_hash']   = true;
				$data['user_pass_hash_type'] = $type;
			}
		}

		return $data;
	}
}
