# BuddyPress

The tests use the installed BuddyPress registration, activation, account settings, profile editing, and deletion functions. Connected-site responses come from the shared WPRUS test helper.

PHP coverage includes visitor and administrator signups, activation through the API, bulk approval, username and email conflicts, connection failures, saved activation passwords, WordPress profile fields, and account deletion. The deletion check runs on both ordinary WordPress sites and WordPress networks and requires exactly one outgoing Delete request.

Browser coverage includes the real forms and activation links, password synchronization with account updates disabled, pending email confirmation on another settings page, and successful retries after rejected activation or email confirmation. Rejection must preserve the pending account or email change.

Run the focused checks from the WordPress root:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^BuddyPressIdentityTest::'
composer test:multisite -- --filter '^BuddyPressIdentityTest::'
composer test:e2e -- --profile=plugin wp-remote-users-sync wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/buddypress/buddypress.spec.ts
```

The local test configuration must select BuddyPress with WPRUS: use `plugin_dependencies` for the focused plugin command and `include_plugins` for the network command. The browser runner saves and restores the working database and protected files.
