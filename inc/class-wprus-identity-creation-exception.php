<?php
/**
 * Exception raised when WPRUS cannot safely handle user creation.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Represent a rejected creation with a message suitable for registration forms. */
class Wprus_Identity_Creation_Exception extends RuntimeException {}
