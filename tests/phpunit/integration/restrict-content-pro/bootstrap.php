<?php
/**
 * Prepare RCP's current membership-level table before its legacy activation upgrade.
 *
 * @package Wprus
 */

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
