<?php
/**
 * Prepare optional Indeed Membership Pro tables before its update checks run.
 *
 * @package Wprus
 */

tests_add_filter(
	'plugins_loaded',
	static function () {

		if ( class_exists( 'Ihc_Db' ) ) {
			Ihc_Db::create_tables();
		}
	},
	PHP_INT_MAX
);
