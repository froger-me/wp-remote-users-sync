# WooCommerce

The tests use the installed WooCommerce account forms, classic checkout, customer REST API, and checkout Store API. Connected-site responses come from the shared WPRUS test helper.

PHP coverage includes explicit and generated usernames, administrator creation, registration fields changed by WooCommerce or WordPress filters, rejected email changes, and completed customer saves. Rejected changes must preserve names and passwords. Saving an older customer object must preserve the current email address. Outgoing updates must contain the final names and a changed or newly created password when permitted. Unrelated edits must not resend an unchanged password.

Browser coverage includes My Account registration, account email and password changes, classic checkout registration, and checkout Store API requests. Each registration path checks username conflicts, email conflicts, and connection failures before an account is created.

Run only these checks from the WordPress root:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^WooCommerceIdentityTest::'
composer test:multisite -- --filter '^WooCommerceIdentityTest::'
composer test:e2e -- --profile=plugin wp-remote-users-sync wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/woocommerce/woocommerce-account-email.spec.ts
```

Select `woocommerce` alongside WPRUS in the local test configuration. The browser runner saves and restores the working database and protected files.
