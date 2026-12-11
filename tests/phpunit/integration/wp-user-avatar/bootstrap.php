<?php
/**
 * Prepare ProfilePress's schema in the separate PHP test database.
 *
 * @package Wprus
 */

// A fresh disposable site has no old ProfilePress tables to upgrade before activation.
tests_add_filter(
	'pre_option_ppress_db_ver',
	static function ( $value ) {

		if ( ! did_action( 'wp_loaded' ) && class_exists( \ProfilePress\Core\DBUpdates::class ) ) {
			return \ProfilePress\Core\DBUpdates::DB_VER;
		}

		return $value;
	}
);

// WordPress rebuilds its own tables; reset ProfilePress's separate tables before activation too.
tests_add_filter(
	'muplugins_loaded',
	static function () {
		global $wpdb;

		if ( 'anyape_wp_test_tools' !== DB_NAME || ! str_starts_with( $wpdb->prefix, 'anyape_wptt_' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Only the disposable PHP test database is permitted above.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ppress_' ) . '%' ) );

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Names come from the disposable database's own table list.
			$wpdb->query( "DROP TABLE `{$table}`" );
		}
	}
);

// The network test administrator cannot run ProfilePress's permission-gated installer.
tests_add_filter(
	'activated_plugin',
	static function ( $plugin, $network_wide ) {

		if ( 'wp-user-avatar/wp-user-avatar.php' === $plugin && $network_wide ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			\ProfilePress\Core\RegisterActivation\CreateDBTables::make();
		}
	},
	10,
	2
);
