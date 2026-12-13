# Ultimate Membership Pro (Indeed)

PHP tests use the plugin's native normal and short registration handlers, profile updates and password changes. They also check final fields changed by WordPress filters and valid password-reset links.

Add `indeed-membership-pro` to WPRUS's `plugin_dependencies` in the WordPress root's `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter IndeedMembershipProIntegrationTest
```

For browser tests, set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/indeed-membership-pro/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync --grep 'Indeed Membership Pro'
```

The tests submit native registration, profile and password forms against a simulated connected site. The runner restores the database and temporary files afterward.
