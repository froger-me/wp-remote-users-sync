<?php
/**
 * Enable EDD's own test mode so it installs tables in the disposable test database.
 *
 * @package Wprus
 */

if ( ! defined( 'EDD_DOING_TESTS' ) ) {
	define( 'EDD_DOING_TESTS', true );
}
