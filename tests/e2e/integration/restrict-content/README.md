# Restrict Content

Run each edition or mode separately. In the WordPress root's `.anyape-wp-test-tools.php`, select the dependency and preparation files below.

| Case | WPRUS `plugin_dependencies` | PHP `bootstrap` | Browser `e2e_bootstrap` |
| --- | --- | --- | --- |
| Pro | `restrict-content-pro` | `tests/phpunit/integration/restrict-content-pro/bootstrap.php` | `tests/e2e/integration/restrict-content-pro/fixtures.php` |
| Free membership forms | `restrict-content` | `tests/phpunit/integration/restrict-content-pro/bootstrap.php` | `tests/e2e/integration/restrict-content/fixtures.php` |
| Free legacy forms | `restrict-content` | `tests/phpunit/integration/restrict-content/legacy-bootstrap.php` | `tests/e2e/integration/restrict-content/legacy-fixtures.php` |

Prefix each preparation-file path with `wp-content/plugins/wp-remote-users-sync/`. Restore PHP `bootstrap` to `null` before browser tests.

Pro and the free membership forms share the same PHP and browser cases:

```sh
composer test:plugin -- wp-remote-users-sync --filter RestrictContentProIntegrationTest
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/restrict-content-pro/ --workers=1
```

For legacy forms:

```sh
composer test:plugin -- wp-remote-users-sync --filter RestrictContentLegacyIntegrationTest
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/restrict-content/ --workers=1
```

Legacy browser cases cover ordinary and AJAX registration, account conflicts, unavailable connected sites, nonce checks, and accepted or rejected password resets with Update enabled or disabled. The browser runner restores the working database and protected files afterward.
