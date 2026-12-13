# MemberPress checks

The PHP tests exercise MemberPress registration, cart account creation, and receiving account renames. Browser tests check email changes and invalid account fields through the actual account forms. They check the included integration. From the WordPress root, load `memberpress` as a dependency for `wp-remote-users-sync` in `.anyape-wp-test-tools.php`, then run:

```sh
composer test:plugin -- wp-remote-users-sync --filter '^MemberPress(Identity|UsernameChange)Test::'
```

For browser checks, temporarily set `e2e_bootstrap` in the same configuration file to `wp-content/plugins/wp-remote-users-sync/tests/e2e/integration/memberpress/isolated-fixtures.php`, then run:

```sh
composer test:e2e -- --profile=plugin wp-remote-users-sync integration/memberpress/memberpress.spec.ts --project=plugin:wp-remote-users-sync
```

This preparation disables unrelated account plugins inside the saved test run. The ordinary shared preparation leaves them active so other integrations can still be tested. Browser checks use real MemberPress registration and account forms, cart account requests, encrypted incoming updates, and a simulated connected site for outgoing requests. Incoming rename checks also run with MemberPress inactive on the receiver. The toolkit restores the working database and protected files afterward.
