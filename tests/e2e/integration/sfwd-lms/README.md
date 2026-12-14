# LearnDash

Set WPRUS's `plugin_dependencies` in the WordPress root's `.anyape-wp-test-tools.php` to `array( 'sfwd-lms' )`.

```sh
composer test:plugin -- wp-remote-users-sync --filter LearnDashIntegrationTest
```

PHP tests cover registration messages, account creation through all three built-in payment classes, unrelated account operations, and multi-account imports. Import cases check final passwords, changed passwords from other callbacks, skipped existing accounts, and outgoing action settings.

For browser tests, set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/sfwd-lms/fixtures.php`.

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/sfwd-lms/ --workers=1
```

Browser tests submit the real registration form, exercise the payment classes' account creation methods, and run LearnDash's file importer against a simulated receiving site. The runner restores the database and protected files afterward.

To check another WPRUS integration alongside LearnDash, select both plugins as dependencies and run that integration's PHP suite. The shared test setup retains LearnDash's callbacks. Test each registration plugin separately; include its LearnDash add-on when installed. For browser combinations, keep LearnDash and the add-on active after the other integration's fixture prepares its forms.
