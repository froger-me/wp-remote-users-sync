# MemberPress checks

Temporary-plugin checks run when the local file in `dev/` is present; that folder stays ignored by Git.

The PHP tests exercise MemberPress registration, cart account creation, email changes, and receiving account renames. They check both the included integration and the temporary plugin. From the WordPress root, load `memberpress` as a dependency for `wp-remote-users-sync` in `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^MemberPress(Identity|TemporaryIdentity|UsernameChange)Test::'
```

For browser checks, temporarily set `e2e_bootstrap` in the same configuration file to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/memberpress/isolated-fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/memberpress/memberpress.spec.ts --project=plugin:wp-remote-users-sync
```

This preparation disables unrelated account plugins inside the saved test run. The ordinary shared preparation leaves them active so other integrations can still be tested. Browser checks use real MemberPress registration and account forms, cart account requests, encrypted incoming updates, and a simulated connected site for outgoing requests. Incoming rename checks also run with MemberPress inactive on the receiver. The toolkit restores the working database and protected files afterward.

## Temporary plugin with WPRUS 2.4.1

Extract the original WPRUS 2.4.1 release into a separate test folder from the WordPress root:

```sh
mkdir -p wp-content/plugins/wprus-memberpress-v241-tests
git -C wp-content/plugins/wp-remote-users-sync archive 2000446 | tar -x -C wp-content/plugins/wprus-memberpress-v241-tests
```

Temporarily select `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/memberpress/v241-fixtures.php` as `e2e_bootstrap`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/memberpress/memberpress.spec.ts --project=plugin:wp-remote-users-sync --grep 'MemberPress temporary'
```

The preparation selects the extracted version for web requests without replacing the current plugin's files. The temporary integration is loaded from its current source. After the runner restores the site, restore your original test configuration and remove the extracted test copy.
