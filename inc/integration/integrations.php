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
	'buddypress'                   => array(
		'plugin'     => 'buddypress/bp-loader.php',
		'class_name' => 'Wprus_Integration_BuddyPress',
	),
	'gravityformsuserregistration' => array(
		'plugin'     => 'gravityformsuserregistration/userregistration.php',
		'class_name' => 'Wprus_Integration_GravityFormsUserRegistration',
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
	'profile-builder'              => array(
		'plugin'     => 'profile-builder/index.php',
		'class_name' => 'Wprus_Integration_Profile_Builder',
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
