# Paid Memberships Pro

PHP tests cover checkout and API account creation, generated usernames, rejected final fields, existing members, and profile errors preserving custom fields. Add `paid-memberships-pro` to WPRUS's `plugin_dependencies` in the WordPress root's `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter PaidMembershipsProIntegrationTest
```

Browser tests submit native free checkout, profile, and password forms against a simulated connected site. They check account conflicts, unavailable sites, completed fields, rejected password changes, and password delivery with Update disabled.

Set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/paid-memberships-pro/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync --grep 'Paid Memberships Pro'
```

The runner restores the database and temporary files afterward.
