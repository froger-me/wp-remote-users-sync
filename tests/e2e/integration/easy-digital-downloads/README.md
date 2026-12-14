# Easy Digital Downloads

In the WordPress root's `.anyape-wp-test-tools.php`, set WPRUS's `plugin_dependencies` to `array( 'easy-digital-downloads' )`.

For PHP tests, set `bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/phpunit/integration/easy-digital-downloads/bootstrap.php`. This enables EDD's own test mode so it installs its tables in the disposable test database.

```sh
composer test:plugin -- wp-remote-users-sync --filter EasyDigitalDownloadsIntegrationTest
```

PHP tests cover registration, checkout checks, automatic accounts during order imports, administrator-created accounts, rejected profile changes, and final fields changed by other callbacks.

For browser tests, restore `bootstrap` to `null` and set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/easy-digital-downloads/fixtures.php`.

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/easy-digital-downloads/ --workers=1
```

The browser tests submit EDD's registration shortcode and block, free checkout, and profile forms. They check account conflicts, service failures, accepted fields, rejected passwords, and password delivery with Update enabled or disabled. The runner restores the working database and protected files afterward.
