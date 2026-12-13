# Ninja Forms User Management

The integration checks registration and profile email changes before submission actions run. Errors appear on the mapped field, or on the form when a value has no field mapping. Completed account fields and accepted passwords follow the connected sites' action settings.

PHP tests exercise both versions of User Management's account actions, conflicts, failed final saves, restored metadata, existing form errors, and Password delivery with Update disabled. Load `ninja-forms` and `ninja-forms-user-management` as WPRUS test dependencies, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter NinjaFormsUserManagementIntegrationTest
```

For browser tests, set `e2e_bootstrap` in the WordPress root's `.anyape-wp-test-tools.php` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/ninja-forms-user-management/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync --grep 'Ninja Forms User Management'
```

These tests import User Management's own form templates and use a simulated connected site. The runner restores the database and temporary files afterward.
