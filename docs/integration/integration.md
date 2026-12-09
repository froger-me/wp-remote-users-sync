# Creating an integration plugin

[Back to the developer guide](../../README.md#third-party-plugins-integration)

## When to add registration handling

WPRUS checks the username and email before WordPress saves a new account. This also covers plugins that call `wp_insert_user()` or `wp_create_user()` directly. Registration succeeds only if every connected site confirms that both values are available.

Add registration handling when the check needs to happen before the other plugin saves its own data, or when errors need to appear inside that plugin's form. First check whether WPRUS already [includes an integration for that plugin](../../README.md#third-party-plugins-integration).

The example below uses an imaginary plugin called **Example Accounts**, which has its own registration form and error filter. Our integration runs the availability check through that filter so the form can display any errors before saving.

Replace the example file path and `example_accounts_*` hooks with those used by your plugin; these hooks are not part of WPRUS.

## Register your integration

Keep the integration in a separate plugin so WPRUS updates do not overwrite your code. Register it with `wprus_registered_integrations`; WPRUS will load it when the plugin you want to support is active.

Save this file as `wp-content/plugins/example-accounts-wprus/example-accounts-wprus.php`. Activate it alongside WPRUS and the plugin you want to support. On Multisite, activate it on the sites that need it.

In this example, Example Accounts calls `example_accounts_registration_errors` before saving a new account. It passes a `WP_Error` containing any form errors, then the username and email it will save. Our integration adds any WPRUS errors to that same object so the form can display them.

```php
<?php
/**
 * Plugin Name: Example Accounts integration for WPRUS
 * Description: Checks account registration against sites connected through WPRUS.
 * Version: 1.0.0
 *
 * @package ExampleAccountsWprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Add support without replacing an integration that is already registered.
 *
 * @param array $integrations Registered integrations.
 * @return array Registered integrations including Example Accounts.
 */
function example_accounts_wprus_register( $integrations ) {

	if ( ! isset( $integrations['example-accounts'] ) ) {
		$integrations['example-accounts'] = array(
			'plugin'     => 'example-accounts/example-accounts.php',
			'class_name' => 'Example_Accounts_Wprus_Integration',
		);
	}

	return $integrations;
}
add_filter( 'wprus_registered_integrations', 'example_accounts_wprus_register' );

/** Connect the registration form to WPRUS's account checks. */
class Example_Accounts_Wprus_Integration {
	/**
	 * Shared account checker provided by WPRUS.
	 *
	 * @var Wprus_Api_Identity
	 */
	private $identity;

	/**
	 * Wait for WPRUS to finish loading.
	 *
	 * @param bool $init_hooks Whether to register WordPress hooks.
	 */
	public function __construct( $init_hooks ) {

		if ( $init_hooks ) {
			add_action( 'wprus_integration_run', array( $this, 'connect' ) );
		}
	}

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the form check once WPRUS is configured.
	 *
	 * @param Wprus_Integration $integration Shared WPRUS objects.
	 * @return void
	 */
	public function connect( $integration ) {

		if ( isset( $integration->api['identity'] ) && $integration->api['identity'] instanceof Wprus_Api_Identity ) {
			$this->identity = $integration->api['identity'];

			add_filter( 'example_accounts_registration_errors', array( $this, 'validate_registration' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Return any registration errors to the form.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $username Final username being registered.
	 * @param string   $email Final email address being registered.
	 * @return WP_Error Registration errors.
	 */
	public function validate_registration( $errors, $username, $email ) {
		return $this->identity->validate_registration( $errors, $username, $email );
	}
}
```

Each entry in `wprus_registered_integrations` has two fields:

- `plugin` is the other plugin's main file, relative to `wp-content/plugins/`.
- `class_name` is the class WPRUS should create when that plugin is active.

Register the filter as your plugin file loads. WPRUS reads the list during `plugins_loaded`, before WordPress calls `init`.

WPRUS creates your class with `true` as the constructor argument. Once WPRUS has valid settings, `wprus_integration_run` calls the example's `connect()` method. That method receives WPRUS's account checker as `$integration->api['identity']` and connects it to the registration form. Your class does not need to extend a WPRUS class.

You can read WPRUS's settings through `$integration->settings` and write to its activity log through `$integration->wprus_logger`. See the [action reference](../hooks/actions.md) and [filter reference](../hooks/filters.md) for other ways to change or extend WPRUS's behavior.

## Check registration before saving

Use the other plugin's last validation step before it saves anything. Pass the username and email that WordPress will actually save. If the plugin generates usernames or uses email addresses as usernames, account for that when choosing where to run the check.

Check every way the plugin creates accounts, including checkout and forms that submit in the background. They may use different functions and filters.

If you maintain the registration form yourself, call its error filter like this. Here, `$errors` contains the form's existing errors, and the form has already checked the submitted username, email, password, and permission to register:

```php
$errors = apply_filters( 'example_accounts_registration_errors', $errors, $username, $email );

if ( $errors->has_errors() ) {
	return $errors;
}

return wp_insert_user(
	array(
		'user_login' => $username,
		'user_email' => $email,
		'user_pass'  => $password,
	)
);
```

The form must display the returned errors and stop saving. If the plugin collects errors in an array, copy WPRUS's error messages into that array instead. Run the check before saving the plugin's own records as well as the WordPress account.

WPRUS's `validate_registration()` method checks every connected site and keeps the result for that username and email during the current request. Repeating the check with the same values reuses the result, including any error. It skips these checks if the form already has errors or the current user has permission to manage other users.

When WordPress tries to save the account, WPRUS uses the earlier result and discards it. A different username or email needs its own check. If there was no earlier check, WPRUS checks availability at that point. The separate check after account creation always contacts the connected sites again.

## Load the class from a separate file

You can keep the whole integration in one file, as above. To split it, move the class into `class-example-accounts-wprus-integration.php` beside your main plugin file. Keep `example_accounts_wprus_register()` in the main file and add this function there:

```php
/**
 * Load the class only when WPRUS requests this integration.
 *
 * @param string $slug Registered integration name.
 * @param string $class_name Expected class name.
 * @return void
 */
function example_accounts_wprus_load( $slug, $class_name ) {

	if ( 'example-accounts' === $slug && 'Example_Accounts_Wprus_Integration' === $class_name ) {
		require_once __DIR__ . '/class-example-accounts-wprus-integration.php';
	}
}
add_action( 'wprus_require_integration_file', 'example_accounts_wprus_load', 10, 2 );
```

WPRUS calls `wprus_require_integration_file` when it needs a registered class that has not been loaded. Use it to load the class from your plugin's folder. WPRUS's automatic file search only looks inside its own `inc/integration/` directory.

## Handle registration when there is no form filter

If the plugin has no suitable registration filter but needs its own error response, use `wprus_validate_user_creation`. WPRUS calls it just before WordPress saves an account that has not passed the earlier checks. It passes the username, email, user fields, and the availability result. WPRUS performs this check whether or not a function is registered for the action.

The result is `true` when the account can be created. Otherwise, it is a `WP_Error` with one of these codes:

| Error code | Meaning |
| --- | --- |
| `wprus_username_exists` | A connected site already uses the username. |
| `wprus_email_exists` | A connected site already uses the email address. |
| `wprus_identity_unavailable` | A connected site could not be checked. |

Use this action to show the error response your form expects and end the request. If your function returns without handling an error, WPRUS still logs the failure and stops account creation. You can return immediately for requests from other forms and leave their errors to WPRUS.

This separate plugin example shows how to choose your own error messages and display a WordPress error page:

```php
<?php
/**
 * Plugin Name: Example WPRUS registration error handling
 * Description: Stops account creation when connected-site availability checks fail.
 * Version: 1.0.0
 *
 * @package ExampleWprusRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Show an error when WPRUS cannot allow the account to be created.
 *
 * @param string        $username Final username being saved.
 * @param string        $email Final email address being saved.
 * @param array         $data User fields WordPress is about to save.
 * @param true|WP_Error $result Whether the username and email are available.
 * @return void
 */
function example_wprus_require_available_account( $username, $email, $data, $result ) {

	if ( true === $result ) {
		return;
	}

	$code = is_wp_error( $result ) ? $result->get_error_code() : 'wprus_identity_unavailable';

	switch ( $code ) {
		case 'wprus_username_exists':
			$message = __( 'This username is already in use. Please choose another.', 'example-wprus-registration' );

			break;
		case 'wprus_email_exists':
			$message = __( 'This email address is already in use.', 'example-wprus-registration' );

			break;
		default:
			$message = __( 'We could not check account availability. Please try again later.', 'example-wprus-registration' );
	}

	wp_die( esc_html( $message ), '', array( 'response' => 422 ) );
}
add_action( 'wprus_validate_user_creation', 'example_wprus_require_available_account', 10, 4 );
```

WPRUS has already contacted the connected sites, so use the result it supplies. Calling `wp_insert_user()` from this function would start another account creation.

If the form expects a response for its JavaScript, send that response and end the request in place of `wp_die()`. Any records the plugin saved before this point will remain. Use an earlier form check when one is available.

## Check email changes

To show an email-change error in another plugin's account form, call `check_email_change()` before that form changes any records. WPRUS keeps the result for that account and new address until WordPress attempts the update, then discards it. This lets the form check early without repeating the request to connected sites during the same save.

Add this line to the first example's `connect()` method. The example filter passes the form's existing errors, the WordPress user ID, and the new email:

```php
add_filter( 'example_accounts_profile_errors', array( $this, 'validate_email_change' ), PHP_INT_MAX, 3 );
```

Then add this method to the same class:

```php
/**
 * Check the proposed email before the account form saves any records.
 *
 * @param WP_Error $errors Existing form errors.
 * @param int      $user_id WordPress user ID.
 * @param string   $email Proposed email address.
 * @return WP_Error Account update errors.
 */
public function validate_email_change( $errors, $user_id, $email ) {

	if ( $errors->has_errors() ) {
		return $errors;
	}

	$result = $this->identity->check_email_change( $user_id, $email );

	if ( is_wp_error( $result ) ) {
		$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result, 'email_change' ) );
	}

	return $errors;
}
```

The form must display any returned errors and stop saving, just as it does for registration.

To change WPRUS's default error text, use the [`wprus_identity_error_message` filter](../hooks/filters.md#wprus_identity_error_message).

## Synchronize extra fields

Save extra account fields with WordPress's `update_user_meta()` function. WPRUS can transfer these values through its Metadata action once you select the field names to send and accept in its settings.

If the other plugin keeps data in its own tables, your integration must read that data and decide which account fields to save with WordPress. To transfer data through a different operation, you can [add a User Action](../../README.md#adding-user-actions).

## Test your integration

Test every way the plugin creates an account with:

- A username and email that are available on every connected site.
- A username already used on a connected site.
- An email already used on a connected site.
- A connected site that does not respond.

A failed registration should show a clear error and leave no new account or other plugin records. Also check generated usernames and forms that check availability first and save later.

Check that signing in or buying with an existing account does not try to create another one. For email changes, confirm that a rejected address leaves the old address in place. If you use Multisite, test with the plugins activated on the same sites as your users will have them.
