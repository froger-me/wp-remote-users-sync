<?php
/**
 * Run the shared membership-form browser cases against the free edition.
 *
 * @package Wprus
 */

update_option( 'restrict_content_chosen_version', '3.0' );
update_option( 'wprus_tests_rc_edition', 'free', false );

// Reuse the same forms and controls as Pro.
require_once dirname( __DIR__ ) . '/restrict-content-pro/fixtures.php';
