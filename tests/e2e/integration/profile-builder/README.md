# Profile Builder checks

The PHP tests cover registration, account activation, and availability of proposed email addresses. Confirmation links and administrator approval are checked through real HTTP requests in the browser tests. They exercise the included integration.

From the WordPress root, temporarily list `profile-builder` and `profile-builder-pro` as dependencies of `wp-remote-users-sync` in `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^ProfileBuilder(Identity|DeferredEmail)Test::'
```

The browser tests submit real forms, follow confirmation links, approve proposed addresses, and check saved accounts and outgoing requests. They cover conflicts, an unavailable connected site, and trying the same change again after the problem is resolved. Both readable and minified approval scripts are checked. A member can cancel an email confirmation request. An administrator can leave the email approval switch off and finish the review to discard that proposed address. The tests verify that either action allows another address to be proposed.

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/profile-builder/profile-builder.spec.ts --workers=1
```

The browser runner saves and restores the working database and protected files. Run these checks separately from other tests.
