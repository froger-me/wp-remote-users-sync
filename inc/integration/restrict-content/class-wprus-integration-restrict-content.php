<?php
/**
 * Load the account integration shared by the free and Pro editions.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/restrict-content-pro/class-wprus-integration-restrict-content-pro.php';
