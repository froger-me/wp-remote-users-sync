<?php
/**
 * Select the free plugin's older forms before WordPress loads its plugins.
 *
 * @package Wprus
 */

// Keep mode selection in the disposable test site.
tests_add_filter( 'pre_option_restrict_content_chosen_version', static fn() => 'legacy' );
