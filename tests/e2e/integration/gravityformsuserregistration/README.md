# Gravity Forms User Registration

The PHP and browser tests use the installed Gravity Forms and User Registration add-on. The browser tests submit their real registration and profile forms and follow activation links. Connected-site responses come from the shared WPRUS test helper.

Coverage includes username and email conflicts, an unavailable connected site, accepted profile changes, activation with outgoing account updates enabled or disabled, and the final saved password. Rejected activation is checked for both visitors and administrators; the same link must work after the connected site recovers, without creating a second account.

The PHP tests also execute Gravity Forms' background worker. They verify that rejected updates preserve profile metadata and that queued jobs check the original form fields even when the saved registration settings change. Separate activation cases check username conflicts, email conflicts, and connection failures before any account is created.

Run only these tests from the WordPress root:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^GravityFormsUserRegistrationIdentityTest::'
composer test:e2e -- --profile=plugin wp-remote-users-sync wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/gravityformsuserregistration/gravityforms-user-registration.spec.ts
```

The focused PHP run requires `gravityforms` and `gravityformsuserregistration` in WPRUS's `plugin_dependencies` in the local test configuration. The browser runner saves and restores the working database and protected files.
