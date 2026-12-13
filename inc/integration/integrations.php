<?php
/**
 * Included integrations, indexed by plugin folder.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'buddyboss-platform'           => array(
		'plugin'     => 'buddyboss-platform/bp-loader.php',
		'class_name' => 'Wprus_Integration_BuddyBoss_Platform',
	),
	'buddypress'                   => array(
		'plugin'     => 'buddypress/bp-loader.php',
		'class_name' => 'Wprus_Integration_BuddyPress',
	),
	'gravityformsuserregistration' => array(
		'plugin'     => 'gravityformsuserregistration/userregistration.php',
		'class_name' => 'Wprus_Integration_GravityFormsUserRegistration',
	),
	'indeed-membership-pro'        => array(
		'plugin'     => 'indeed-membership-pro/indeed-membership-pro.php',
		'class_name' => 'Wprus_Integration_Indeed_Membership_Pro',
	),
	'theme-my-login'               => array(
		'plugin'     => 'theme-my-login/theme-my-login.php',
		'class_name' => 'Wprus_Integration_Theme_My_Login',
	),
	'ultimate-member'              => array(
		'plugin'     => 'ultimate-member/ultimate-member.php',
		'class_name' => 'Wprus_Integration_Ultimate_Member',
	),
	'memberpress'                  => array(
		'plugin'     => 'memberpress/memberpress.php',
		'class_name' => 'Wprus_Integration_MemberPress',
	),
	'ninja-forms-user-management'  => array(
		'plugin'     => 'ninja-forms-user-management/ninja-forms-user-management.php',
		'class_name' => 'Wprus_Integration_Ninja_Forms_User_Management',
	),
	'paid-memberships-pro'         => array(
		'plugin'     => 'paid-memberships-pro/paid-memberships-pro.php',
		'class_name' => 'Wprus_Integration_Paid_Memberships_Pro',
	),
	'profile-builder'              => array(
		'plugin'     => 'profile-builder/index.php',
		'class_name' => 'Wprus_Integration_Profile_Builder',
	),
	'restrict-content-pro'         => array(
		'plugin'     => 'restrict-content-pro/restrict-content-pro.php',
		'class_name' => 'Wprus_Integration_Restrict_Content_Pro',
	),
	'simple-membership'            => array(
		'plugin'     => 'simple-membership/simple-wp-membership.php',
		'class_name' => 'Wprus_Integration_Simple_Membership',
	),
	'wp-user-avatar'               => array(
		'plugin'     => 'wp-user-avatar/wp-user-avatar.php',
		'class_name' => 'Wprus_Integration_Wp_User_Avatar',
	),
	'wp-members'                   => array(
		'plugin'     => 'wp-members/wp-members.php',
		'class_name' => 'Wprus_Integration_Wp_Members',
	),
	'woocommerce'                  => array(
		'plugin'     => 'woocommerce/woocommerce.php',
		'class_name' => 'Wprus_Integration_WooCommerce',
	),
);
