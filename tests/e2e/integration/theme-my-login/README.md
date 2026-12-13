# Theme My Login

The tests use the installed Theme My Login registration and password-reset forms. Connected-site responses come from the shared WPRUS test helper.

Browser coverage includes ordinary registration, registration using an email address as the username, username and email conflicts, connection failures, and password reset with account updates enabled or disabled.

PHP coverage includes administrator submissions, validation after other form errors, chosen and generated passwords, and outgoing password permissions. The network tests also exercise WordPress user and site activation with Theme My Login's password and completion hooks. Rejected activation must preserve the pending signup. Activating a site for an existing user must preserve the password and account count, and must not send that site's administrator role to a connected site. Ordinary role changes on the connected site must still synchronize.

Run the focused checks from the WordPress root:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^ThemeMyLoginIdentityTest::'
composer test:multisite -- --filter '^ThemeMyLoginIdentityTest::'
composer test:e2e -- --profile=plugin wp-remote-users-sync wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/theme-my-login/theme-my-login.spec.ts
```

Select `theme-my-login` alongside WPRUS in the local test configuration. Network activation cases run only under the network PHP profile. The browser runner saves and restores the working database and protected files.
