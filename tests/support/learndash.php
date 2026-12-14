<?php
/**
 * Exercise LearnDash's native account creation and import code in isolated tests.
 *
 * @package Wprus
 */

/**
 * Execute the real payment account lookup and creation without contacting a payment service.
 *
 * @param string $gateway_class Native payment class.
 * @param string $email Customer email.
 * @return WP_User|null Found or created account.
 */
function wprus_test_learndash_payment_user( $gateway_class, $email ) {
	$gateway = ( new ReflectionClass( $gateway_class ) )->newInstanceWithoutConstructor();
	$ignore  = new ReflectionMethod( Learndash_Payment_Gateway::class, 'maybe_ignore_event' );
	$create  = new ReflectionMethod( Learndash_Payment_Gateway::class, 'find_or_create_user' );

	$ignore->setAccessible( true );
	$create->setAccessible( true );
	$ignore->invoke( $gateway, array() );

	try {
		return $create->invoke( $gateway, 0, $email, '' );
	} finally {
		do_action( 'learndash_payment_gateway_event_processed', array(), true, $gateway_class::get_name() );
	}
}

/**
 * Import exported account rows through LearnDash's own file reader and importer.
 *
 * @param array         $records Exported account records.
 * @param callable|null $before_finish Optional check after native saves and before completion.
 * @return void
 */
function wprus_test_learndash_import( $records, $before_finish = null ) {
	global $wpdb;

	$directory = wp_tempnam( 'wprus-learndash' );

	wp_delete_file( $directory );
	wp_mkdir_p( $directory );

	$file = $directory . '/user.ld';

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- This disposable native import file is removed below.
	file_put_contents( $file, implode( "\n", array_map( 'wp_json_encode', $records ) ) . "\n" );

	$handler = new Learndash_Admin_Import_File_Handler();

	$handler->set_working_directory( $directory );

	$importer = new Learndash_Admin_Import_Users( $wpdb->prefix, false, home_url(), $handler, new Learndash_Import_Export_Logger( 'importing' ) );

	try {
		$importer->import_data();

		if ( $before_finish ) {
			$before_finish();
		}

		do_action( 'learndash_import_importer_processed', $importer );
	} finally {
		remove_filter( 'wp_die_handler', array( $handler, 'handle_import_export_error' ) );
		wp_delete_file( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the empty disposable test directory.
		rmdir( $directory );
	}
}
