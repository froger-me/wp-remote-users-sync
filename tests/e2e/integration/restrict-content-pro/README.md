# Restrict Content Pro account checks

The integration connects WordPress account registration, profile email changes, and password changes to WPRUS. RCP memberships, payments, subscriptions, and access rules remain local to each site.

The PHP tests exercise the included integration. In the WordPress root's `.anyape-wp-test-tools.php`, select `restrict-content-pro` as the dependency of `wp-remote-users-sync` and set `bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/phpunit/integration/restrict-content-pro/bootstrap.php`. This prepares RCP's current membership-level table before its legacy activation upgrade runs in the separate test database. Run:

```sh
composer test:plugin -- wp-remote-users-sync --filter RestrictContentProIntegrationTest
```

For browser checks, set `e2e_bootstrap` to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/restrict-content-pro/fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync --grep 'Restrict Content Pro'
```

These checks use real RCP forms and a simulated connected site. They verify registration errors, completed names and chosen passwords, accepted and rejected email changes, and password delivery with account updates disabled. The preparation leaves only RCP and WPRUS active for web requests. The toolkit saves and restores the working database, active plugins, uploads, and temporary helpers.
