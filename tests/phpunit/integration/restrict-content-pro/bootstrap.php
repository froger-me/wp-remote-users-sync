<?php
/**
 * Prepare RCP's current membership-level table before its legacy activation upgrade.
 *
 * @package Wprus
 */

// Select the shared membership implementation when testing the free edition.
tests_add_filter( 'pre_option_restrict_content_chosen_version', static fn() => '3.0' );

tests_add_filter(
	'wp_loaded',
	static function () {

		if ( class_exists( '\RCP\Database\Tables\Membership_Levels' ) ) {
			$table = new \RCP\Database\Tables\Membership_Levels();

			if ( ! $table->exists() ) {
				$table->install();
			}
		}
	},
	PHP_INT_MAX
);
