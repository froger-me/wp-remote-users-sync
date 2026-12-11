<?php
/**
 * Keep optional WP-Members fields optional in the shared disposable PHP site.
 *
 * @package Wprus
 */

tests_add_filter(
	'wp_loaded',
	static function () {

		if ( ! function_exists( 'wpmem_fields' ) ) {
			return;
		}

		$fields = get_option( 'wpmembers_fields', array() );

		foreach ( $fields as &$field ) {
			$field[5] = 'n';
		}

		unset( $field );

		update_option( 'wpmembers_fields', $fields );
		wpmem_fields();
	}
);
