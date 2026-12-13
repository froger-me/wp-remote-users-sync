# BuddyBoss Platform

PHP tests cover visitor and administrator signup checks, direct and administrator activation reusing the pending account, final fields changed by WordPress filters, email changes through the settings API and password changes through the members API, password delivery with Update disabled, and account deletion.

Add `buddyboss-platform` to WPRUS's `plugin_dependencies` in the WordPress root's `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter BuddyBossPlatformIntegrationTest
```

Browser tests submit BuddyBoss's own signup and settings forms, activate accounts and confirm changed email addresses. Set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/buddyboss-platform/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync --grep 'BuddyBoss Platform'
```

For network deletion, select WPRUS and BuddyBoss in the toolkit's multisite configuration, then run:

```sh
composer test:multisite -- --filter BuddyBossPlatformIntegrationTest::test_account_deletion
```

The PHP runner uses its separate test database. The browser runner restores the working database and temporary files afterward.
