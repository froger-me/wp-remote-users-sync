# Build an account integration

[Back to the developer guide](../../README.md#third-party-plugins-integration)

WPRUS checks account identity and sends WordPress account changes between connected sites. An integration makes those checks happen before another plugin saves data, puts errors in its forms, and collects changes after its final save.

## 1. Find every place the plugin saves accounts

Read the plugin's code before choosing hooks. For each operation, record the validation hook, first database write, final save, and error response.

| Operation | Look for |
| --- | --- |
| Registration | Ordinary forms, background form submissions, checkout, generated usernames, custom form fields |
| Existing-account checkout | Reuse of the signed-in account; no new registration check |
| Profile changes | Email changes, username changes, writes made before `wp_update_user()` |
| Approval or activation | Pending accounts, email confirmation, administrator approval, later background jobs |
| Password changes | Reset forms, account forms, temporary passwords replaced after activation |
| Multisite | Existing network accounts joining another site, site-specific roles, network deletion |

Use the final values supplied by the plugin's hooks. Add-ons may change submitted field names or generate a username after submission.

Prefer the hook's prepared values. When you must read request fields, use `filter_input()`:

```php
$email    = sanitize_email( (string) filter_input( INPUT_POST, 'account_email', FILTER_UNSAFE_RAW ) );
$password = (string) filter_input( INPUT_POST, 'account_password', FILTER_UNSAFE_RAW );
```

Replace these field names with the plugin's actual names. Preserve passwords exactly; keep the plugin's action switches checks, request verification, and form errors.

## 2. Register and load the integration

Keep your integration in a separate plugin so WPRUS updates cannot overwrite it.

Register these hooks when your plugin's main file loads, before `plugins_loaded`. Replace the example names and paths:

```php
/**
 * Register Example Accounts without replacing existing support.
 *
 * @param array $integrations Registered integrations.
 * @return array
 */
function example_wprus_register( $integrations ) {

	if ( ! isset( $integrations['example-accounts'] ) ) {
		$integrations['example-accounts'] = array(
			'plugin'     => 'example-accounts/example-accounts.php',
			'class_name' => 'Example_Wprus_Integration',
		);
	}

	return $integrations;
}
add_filter( 'wprus_registered_integrations', 'example_wprus_register' );

/**
 * Load the class after WPRUS has loaded its own files.
 *
 * @param string $slug Registered integration name.
 * @param string $class_name Expected class name.
 * @return void
 */
function example_wprus_load( $slug, $class_name ) {

	if ( 'example-accounts' === $slug && 'Example_Wprus_Integration' === $class_name ) {
		require_once __DIR__ . '/class-example-wprus-integration.php';
	}
}
add_action( 'wprus_require_integration_file', 'example_wprus_load', 10, 2 );
```

`plugin` identifies the supported plugin's main file relative to `wp-content/plugins/`. WPRUS creates your class only while that plugin is active.

Put the following in `class-example-wprus-integration.php`, with the usual `<?php` opening and direct-access guard. The example uses an **imaginary** filter that receives `WP_Error`, final username, and final email **before any save**. Replace it with the real plugin's hook and arguments.

```php
require_once WPRUS_PLUGIN_PATH . 'inc/integration/inc/class-wprus-integration-base.php';
require_once WPRUS_PLUGIN_PATH . 'inc/integration/inc/trait-wprus-integration-registration.php';

/** Connect Example Accounts registration to WPRUS. */
class Example_Wprus_Integration extends Wprus_Integration_Base {
	use Wprus_Integration_Registration;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Receive WPRUS services and register the form check.
	 *
	 * @param Wprus_Integration $integration Shared WPRUS objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_api( $integration );

		if ( $this->identity instanceof Wprus_Api_Identity ) {
			add_filter( 'example_accounts_registration_errors', array( $this, 'registration_errors' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Preserve existing errors and add connected-site errors.
	 *
	 * @param WP_Error $errors Existing form errors.
	 * @param string $username Final username.
	 * @param string $email Final email address.
	 * @return WP_Error
	 */
	public function registration_errors( $errors, $username, $email ) {
		return $this->check_registration( $errors, $username, $email );
	}
}
```

The base class supplies startup and shared account services. The registration trait adds reusable methods to your class without another parent class. The form must display the returned errors and stop saving when `$errors->has_errors()` is true.

## 3. Reject registration before the first write

Run the check after the plugin has prepared the final username and email and validated the form, but **before it saves any account, signup, membership, or payment record**. A rejected registration must not leave those records behind; WPRUS cannot undo the plugin’s earlier saves.

| Method | Use when | Result |
| --- | --- | --- |
| `$this->check_registration($errors, $username, $email)` | The integration uses the registration trait, including forms that must check administrators | The same `WP_Error`, with any added errors |
| `$this->identity->validate_registration($errors, $username, $email)` | The normal WPRUS administrator exemption is appropriate | `WP_Error`; existing errors and users allowed to manage accounts skip the remote check |
| `$this->identity->check_remote_identity($username, $email)` | An explicit check is needed without the administrator exemption | `true` or `WP_Error` |

Inside the registration callback, return the collected errors to the plugin:

```php
$errors = $this->check_registration( $errors, $username, $email );

if ( $errors->has_errors() ) {
	return $errors; // The plugin must display these and stop saving.
}

return $errors;
```

An empty `WP_Error` means success. For a direct check without the administrator exemption:

```php
$result = $this->identity->check_remote_identity( $username, $email );

if ( is_wp_error( $result ) ) {
	$errors->add( $result->get_error_code(), $this->identity->get_public_error_message( $result ) );
}
```

The trait's `check_registration_result()` returns `true` or `WP_Error`, possibly empty. Check both `is_wp_error($result)` and `$result->has_errors()` before treating that result as a failure.

WPRUS reuses an earlier registration result for the same username and email during that request. A later approval request needs another check.

### If the plugin has no suitable validation hook

WPRUS checks creation on `wp_pre_insert_user_data` at `PHP_INT_MAX`. A callback at `PHP_INT_MAX - 1` can run before it, but only after anything the plugin already saved.

For a background form submission, the following example sends a JSON error from the [creation hooks](../hooks/filters.md#wprus_validate_user_creation). Replace `example_accounts_register` with the plugin's actual WordPress AJAX action; match its expected response format.

```php
add_filter(
	'wprus_validate_user_creation',
	static function ( $result ) {

		if ( doing_action( 'wp_ajax_nopriv_example_accounts_register' ) && is_wp_error( $result ) ) {
			return false; // Select the rejection handler below.
		}

		return $result;
	}
);

add_action(
	'wprus_user_creation_rejected',
	function ( $username, $email, $data, $result ) {

		if ( doing_action( 'wp_ajax_nopriv_example_accounts_register' ) ) {
			wp_send_json_error(
				array( 'message' => $this->identity->get_public_error_message( $result ) ),
				409
			);
		}
	},
	10,
	4
);
```

Register these inside your integration's startup method. Other operations retain their original result. For a non-JSON form, use its own error handling; if the rejection action returns, WordPress returns an `empty_data` error that the plugin must handle.

Never return `true` to bypass a conflict, retry insertion to create another account, or rely on WPRUS's post-creation check to undo saved records. That check does not roll back account creation.

## 4. Check email changes, including later approvals

After the plugin's own validation, but before any write, call:

```php
$result = $this->identity->check_email_change( $user_id, $new_email );

if ( is_wp_error( $result ) ) {
	$errors->add(
		$result->get_error_code(),
		$this->identity->get_public_error_message( $result, 'email_change' )
	);
}
```

Verify the target account and active action switches to edit it first. An unchanged address needs no remote check. Display errors through the plugin's form and stop the save.

For email confirmation or administrator approval:

1. Check when the change is submitted.
2. Check again when it is accepted, **before the plugin removes pending data or changes the account**.
3. On failure, leave the current email unchanged. Keep a retry possible after a temporary connection failure.
4. Allow the plugin's normal cancellation or permanent rejection to clear the request, so the user can submit another address.

WPRUS's final WordPress check cannot protect earlier writes to the plugin's own records. Where a late check must end the request, the base class's `require_safe_email_change()` stops with HTTP 409; use form errors for ordinary validation feedback.

## 5. Preserve identity when a username changes

Some plugins derive the username from the email and rename it directly. Check **before that rename**, including other form errors that should prevent the save.

Before the plugin saves the change, retain the original values:

```php
$user         = get_userdata( $user_id );
$old_username = $user->user_login;
$old_email    = $user->user_email;
```

After a successful rename, attach those values to that account's outgoing Update. If validation and saving use separate callbacks, retain the original values on your integration object between them.

```php
$saved_user   = get_userdata( $user_id );
$new_username = $saved_user->user_login;

add_filter(
	'wprus_action_data',
	static function ( $data, $operation ) use ( $old_username, $old_email, $new_username ) {

		if ( 'update' === $operation && $new_username === ( $data['username'] ?? null ) ) {
			$data['previous_username'] = $old_username;
			$data['identity_email']    = $old_email;
		}

		return $data;
	},
	PHP_INT_MAX,
	2
);

$this->track_account( $user_id );
```

The receiving site must update the existing account and preserve its user ID. Never create a replacement account after a failed lookup.

## 6. Collect the final saved fields and password

**Profile fields saved late.** Suppose the plugin calls `wp_update_user()`, then saves `first_name` with `update_user_meta()`. WPRUS's Update action has already collected the earlier name. Collect it again after the plugin finishes:

```php
// Inside wprus_integration_run(); imaginary hook supplies the saved user ID.
add_action( 'example_accounts_profile_saved', array( $this, 'track_account' ), PHP_INT_MAX );
```

This refreshes the fields sent by Update. It does not collect or send the separate Metadata action, and is unnecessary when WPRUS already sees the final profile values.

**Original password available.** WPRUS normally sends the original password captured during a password save. If the plugin saves it without triggering WPRUS's normal Password notification, register its successful-save hook:

```php
// Imaginary hook supplies the user ID and the original password that was saved.
add_action( 'example_accounts_password_saved', array( $this, 'schedule_password' ), PHP_INT_MAX, 2 );
```

`schedule_password()` verifies that the supplied password matches the saved account before scheduling delivery.

**Only a password hash available.** For example, an activation callback may expose only the account ID after replacing a temporary password. WPRUS accepts explicitly identified hashes, but its core sending code does not fetch stored hashes for synchronization. Supplying the final hash is the integration's responsibility.

The shared completed-user trait implements that behavior for integrations. Load it alongside the base class:

```php
require_once WPRUS_PLUGIN_PATH . 'inc/integration/inc/trait-wprus-integration-completed-user.php';
```

This alternative class uses the trait and the plugin's final-save hook. Keep your registration checks from section 2 when combining them:

```php
/** Collect the account after its final activation save. */
class Example_Wprus_Integration extends Wprus_Integration_Base {
	use Wprus_Integration_Completed_User;

	/*******************************************************************
	 * Public methods
	 *******************************************************************/

	/**
	 * Register the plugin's completion hook.
	 *
	 * @param Wprus_Integration $integration Shared WPRUS objects.
	 * @return void
	 */
	public function wprus_integration_run( $integration ) {
		$this->init_user_completion( $integration );

		// Imaginary hook: supplies the user ID after the final password is saved.
		add_action( 'example_accounts_activation_completed', array( $this, 'track_completed_user' ), PHP_INT_MAX );
	}
}
```

For the completed account, the trait adds these outgoing fields:

| Field | Value supplied by the trait |
| --- | --- |
| `user_pass` | Final hash stored on the account |
| `user_pass_is_hash` | `true` |
| `user_pass_hash_type` | The detected format, such as `wordpress-bcrypt` or `phpass` |

The receiver saves the hash without hashing it again. The trait respects Password settings and sends a Password action when Update is disabled. Call its completion method only after registration, activation, or an accepted password change; ordinary profile edits must not resend a password. Never send rejected values or a temporary password that activation has replaced.

**A field in the plugin's own table, on both sites.** This example assumes the plugin has a table named `$wpdb->prefix . 'example_profiles'`, with one existing row per account: `user_id` identifies the local account and `department` holds its department. Both sites run the integration below.

On the sending site, add the department to an outgoing Update using [`wprus_action_data`](../hooks/filters.md#wprus_action_data):

```php
add_filter(
	'wprus_action_data',
	static function ( $data, $operation ) {
		global $wpdb;

		if ( 'update' !== $operation ) {
			return $data;
		}

		$user = get_user_by( 'login', $data['username'] );

		if ( $user ) {
			$department = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT department FROM {$wpdb->prefix}example_profiles WHERE user_id = %d",
					$user->ID
				)
			);

			if ( null !== $department ) {
				$data['example_department'] = $department;
			}
		}

		return $data;
	},
	10,
	2
);
```

On the receiving site, use [`wprus_after_handle_action_notification`](../hooks/actions.md#wprus_after_handle_action_notification) to save that field **after WPRUS accepts the Update**:

```php
add_action(
	'wprus_after_handle_action_notification',
	static function ( $operation, $data, $result ) {
		global $wpdb;

		if (
			'update' !== $operation ||
			true !== $result ||
			! isset( $data['example_department'] ) ||
			! is_string( $data['example_department'] )
		) {
			return;
		}

		$user = get_user_by( 'login', $data['username'] );

		if ( ! $user ) {
			return;
		}

		$saved = $wpdb->update(
			$wpdb->prefix . 'example_profiles',
			array( 'department' => sanitize_text_field( $data['example_department'] ) ),
			array( 'user_id' => $user->ID ),
			array( '%s' ),
			array( '%d' )
		);

		if ( false === $saved ) {
			Wprus_Logger::log( 'Could not save the received example department.', 'alert', 'db_log' );
		}
	},
	10,
	3
);
```

The receiver resolves its own user ID from the accepted username; IDs can differ between sites. The department goes straight into the plugin's table, where its existing code reads it. No WordPress user metadata is created.

If changing the department does not trigger a WordPress account update, collect an Update after the plugin saves its row. Inside your integration's startup method:

```php
// Imaginary hook: runs after the plugin saves its profile row; supplies the user ID.
add_action( 'example_accounts_profile_saved', array( $this, 'track_account' ), PHP_INT_MAX );
```

Enable outgoing Update on site A and incoming Update on site B. Enable the reverse direction for B-to-A changes. These extra fields follow Update settings, not Metadata settings. The receiver writes directly to the table so applying the change does not trigger another outgoing Update. Its callback runs after the account save; a table-write failure is logged and does not undo that save.

Keep scripts, styles, and templates in your own plugin. For example, enqueue a separate script from your main plugin file:

```php
add_action(
	'wp_enqueue_scripts',
	static function () {

		if ( ! is_page( 'account' ) ) {
			return;
		}

		$file = 'js/account.js';

		wp_enqueue_script( 'example-wprus-account', plugins_url( $file, __FILE__ ), array(), filemtime( __DIR__ . '/' . $file ), true );
	}
);
```

## 7. Check Multisite behavior

Capture the originating site before the plugin switches sites:

```php
$origin_blog_id = get_current_blog_id();
```

After a successful save, collect the account from that site so its roles are used:

```php
switch_to_blog( $origin_blog_id );

try {
	$this->track_account( $user_id );
} finally {
	restore_current_blog();
}
```

- Limit any changes to WPRUS's role callbacks to the activation operation being handled.
- Reuse existing network accounts when joining another site; do not recreate them or reset their passwords.
- Handle `wpmu_delete_user` separately from `delete_user`; notify once before account data disappears.

## 8. Verify the complete account operation

Test through the plugin's real forms and approval actions, as well as PHP tests. Assert saved data, user-visible errors, and changes on connected sites.

| Test | Required result |
| --- | --- |
| Available username and email | One account per site, final fields and password synchronized |
| Remote username conflict, email conflict, or unreachable site | Clear error; no new account or partial plugin records |
| Custom form fields, generated username, background submission | Checks use the values actually saved |
| Checkout with an existing account | Existing account reused; no second account |
| Accepted and rejected email changes | Accepted address synchronized; rejected address leaves saved data unchanged |
| Later confirmation or approval | Availability checked again; rejection and retry remain usable |
| Accepted rename, with Create enabled and disabled | Same remote user ID retained; subsequent updates still find it |
| Password changed, rejected, or replaced on activation | Only the final accepted password synchronized |
| Password enabled with Update disabled, then the reverse | Each operation follows its own settings |
| Profile edit without a password change | No unrelated password sent |
| Multisite activation, site membership, roles, deletion | Correct account and originating site's role; no duplicate notification |

Use [public error messages](../hooks/filters.md#wprus_identity_error_message) for users rather than internal remote error details.
