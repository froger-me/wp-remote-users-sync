# User Registration & Membership

Set WPRUS's `plugin_dependencies` in the WordPress root's `.anyape-wp-test-tools.php` to `array( 'user-registration' )`. Run these tests separately from other registration plugins.

```sh
composer test:plugin -- wp-remote-users-sync --filter UserRegistrationIntegrationTest
```

The PHP tests cover native registration, generated usernames, existing form errors, final WordPress fields, profile conflicts, confirmed email changes, and password delivery with Update disabled.

For browser tests, set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/user-registration/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/user-registration/ --workers=1
```

These tests submit native registration, profile and password forms against a simulated connected site. They also follow real email confirmation links. The runner restores the database and temporary files afterward. Restore the original test configuration when finished.
