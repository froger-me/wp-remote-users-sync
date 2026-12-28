=== WP Remote Users Sync ===
Contributors: frogerme
Donate link: https://paypal.me/frogerme
Tags: sync, share login, multiple sites
Requires at least: 6.8
Tested up to: 7.2
Stable tag: 2.4.2
Requires PHP: 8.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Synchronise WordPress users across connected sites and check account identities before registration and account changes.

== Description ==

If you run multiple websites and want to keep users separated, but synchronise them automatically and securely for specific user operations, then WP Remote Users Sync is the plugin to use.

All connected sites must use the same version of WP Remote Users Sync.

== Overview ==

This plugin adds the following major features to WordPress:

* **WP Remote Users Sync admin page:** a settings page under "Settings > WP Remote Users Sync" to manage remote sites, security settings, and activity logs.
* **Remote Sites:** manage an unlimited amount of connected sites with configuration for incoming and outgoing User Actions (Login, Logout, Create, Update, Delete, Password, Role and Metadata).
* **Security:** WP Remote Users Sync is the **only** plugin available allowing users to be synchronised with true layers of security in place. All communications are OpenSSL AES-256-CBC encrypted, HMAC SHA256 signed, token-validated and IP-validated.
* **Account identity checks:** before an ordinary visitor can register, every connected site must confirm that the username and email address are unused. This check also runs when another plugin calls WordPress's user creation functions directly. A matching account or an unavailable site prevents registration. After registration, the plugin checks again and does not send a Create action if a conflict or failed check appears. Users with permission to manage other users can create local accounts without these remote checks.
* **Protected incoming actions:** a connected site can change, delete, log in, or log out an existing local account only when its username and identifying email address match that account. A mismatch rejects the entire received action, including any profile, password, role, or metadata changes. Email changes are checked against the sender's previous email address.
* **Activity Logs:** when enabled, all communications between connected sites are logged for admin review and troubleshooting.
* **Synchronise WordPress accounts:** share account details, passwords, roles, and selected WordPress user metadata across connected sites. Included integrations support the account forms listed below. Membership records, payments, social-provider connections, and data in separate plugin tables are not copied automatically.
* **Customizable:** developers can add their own User Actions using action and filter hooks, and more - see the [developers documentation](https://github.com/froger-me/wp-remote-users-sync).
* **Unlimited websites, unlimited features:** there are no restrictions in the number of websites to connect together, and no premium version feature restrictions shenanigans - WP Remote Users Sync is fully-featured right out of the box.

== Troubleshooting ==

Please read the plugin FAQ, there is a lot that may help you there!

WP Remote Users Sync is regularly updated for compatibility, and bug reports are welcome, preferably on [Github](https://github.com/froger-me/wp-remote-users-sync/issues). Pull Requests from developers following the [WordPress Coding Standards](https://github.com/WordPress/WordPress-Coding-Standards) (`WordPress-Extra` ruleset) are highly appreciated and will be credited upon merge.

In case the plugin has not been updated for a while, no panic: it simply means the compatibility flag has not been changed, and it very likely remains compatible with the latest version of WordPress. This is because it was designed with long-term compatibility in mind from the ground up.

Each **bug** report will be addressed in a timely manner if properly documented - previously unanswered general inquiries and issues reported on the WordPress forum may take significantly longer to receive a response (if any).

**Only issues occurring with included plugin features mentioned in "Synchronise all user data", core WordPress and default WordPress themes (incl. WooCommerce Storefront) will be considered.**

**Troubleshooting involving 3rd-party plugins or themes will not be addressed on the WordPress support forum**.

== Integrations ==

Although WP Remote Users Sync works out of the box with most combinations of WordPress plugins and themes, there are some edge cases necessitating integration, with code included in the core files of WP Remote Users Sync executing under certain conditions.

Integrations added to core are limited to popular plugins and themes: any extra code specific to a handful of installations require a separate custom plugin not shared with the community (created and maintained by a third-party developer).

Integrations explicitly included:
- [BuddyBoss Platform](https://www.buddyboss.com/platform/)
- [BuddyPress](https://wordpress.org/plugins/buddypress/)
- [Easy Digital Downloads](https://wordpress.org/plugins/easy-digital-downloads/)
- [Gravity Forms User Registration Add-On](https://www.gravityforms.com/feature/user-registration/)
- [LearnDash](https://www.learndash.com/)
- [MemberPress](https://memberpress.com/)
- [Ninja Forms User Management](https://ninjaforms.com/extensions/user-management/)
- [Paid Memberships Pro](https://www.paidmembershipspro.com/)
- [Profile Builder](https://wordpress.org/plugins/profile-builder/)
- [ProfilePress](https://wordpress.org/plugins/wp-user-avatar/)
- [Restrict Content](https://wordpress.org/plugins/restrict-content/)
- [Restrict Content Pro](https://restrictcontentpro.com/)
- [Simple Membership](https://wordpress.org/plugins/simple-membership/)
- [Theme My Login](https://wordpress.org/plugins/theme-my-login/)
- [Ultimate Member](https://ultimatemember.com/)
- [Ultimate Membership Pro (Indeed)](https://ultimatemembershippro.com/)
- [User Registration & Membership](https://wordpress.org/plugins/user-registration/)
- [WooCommerce](https://wordpress.org/plugins/woocommerce/)
- [WP-Members](https://wordpress.org/plugins/wp-members/)

A typical example necessitating custom integration includes plugins relying on their own custom tables, leveraging a custom error output channels, directly updating the database with SQL queries instead of using WordPress built-in functions, destroying sessions with low-level functions instead of using the built-in WordPress method, etc.

Developers can use the `wprus_registered_integrations` filter to add new integrations.

If such need for specific plugin integration arises, website administrators **MUST** contact a third-party developer. The plugin author currently does not have the bandwidth to take on custom work for WPRUS.

== Upgrade Notice ==

= 2.4.0 =
Update WPRUS on all connected sites. All user Actions now check both **username and email address** to identify users. New user creation is rejected if a connected site already has an account with the same username or email address.
Any plugin that allows multiple account per email address would introduce incompatibilities and must not be used. Plugins that allow user to change their login are also still incompatible.

= 2.3.0 =

Incoming Metadata actions now accept only the keys selected for each connected site. An empty selection no longer accepts all metadata. Only lowercase letters, numbers, underscores, and hyphens are accepted in metadata keys. Before updating, select the keys you need to receive in each connected site's incoming settings on every receiving site.

= 2.2.0 =

The user import and export feature has been removed. Administrators should use a third-party user import and export tool instead.

= 2.1.1 =

All your site must be using WordPress with a version superior or equal to 6.8, **OR** all your sites must be using WordPress with a version inferior or equal to 6.8. If one site is using, for example, WordPress 6.8 and another site is using WordPress 6.7, the password handling will not work properly.

== Installation ==

This section describes how to install the plugin and get it working.

1. Upload the plugin files to the `/wp-content/plugins/wprus` directory, or install the plugin through the WordPress plugins screen directly for all websites to connect together
2. Activate the plugin through the 'Plugins' screen in WordPress on all websites to connect together
3. Edit plugin settings on each site - follow on-screen help if necessary

== Screenshots ==

1. Remote Sites tab upon installation
2. Remote Sites tab with remote sites collapsed
3. Remote Sites tab with a remote site actions settings opened
4. Security tab - token, encryption, signature and IP settings
5. Activity Logs tabs with example of communication activity to and from a remote site
6. Help tab

== Frequently Asked Questions ==

= How does it work? =
WP Remote Users Sync "listens" to changes related to WordPress users, and fires outgoing "actions" to registered remote sites. The registered remote sites with WP Remote Users Sync installed then catch incoming actions and react accordingly.
There is no "Master Website": each site is working independently, firing and receiving actions depending on each site's configuration.

= It's not working! =
Before opening a new issue on <a href="https://github.com/froger-me/wp-remote-users-sync">Github</a> or contacting the author, please check the following:

* The URLs used in settings of WP Remote Users Sync **exactly** match the URL in your WordPress settings: the protocol (`https` vs. `https`) and the subdomain (www vs. non-www) must be the same across the board. It is also worth checking the `home` option in the `wp_options` table of the WordPress databases, because in some cases the content of Settings > General > WordPress Address (URL) gets abusively overwritten by plugins or themes.
* Click **Test** for each saved site. The result reports every Action setting difference or a connection error.
* Visit the permalinks page of each connected site (Settings > Permalinks)
* Activate and check the logs on both local and remote sites when testing (WP Remote Users Sync > Activity Logs > Enable Logs) ; try to find any discrepancies and adjust the settings
* Make sure the feature you have issue with is NOT triggered by a third-party package (plugin or theme). If it is (for instance, data is not synced when updating a user from the front end, but works fine in the admin area), please contact the developer of the third-party package and ask them to follow best practices by triggering the appropriate actions like WordPress core does in the admin area when a user is updated.
* Read the Resolved threads of the support forum - your issue might have already been addressed there

Only then should you open a support thread, with as much information as possible, including logs (with critical information obfuscated if necessary).
Also please note this plugin is provided for free to the community and being maintained during the author's free time: unless there is a prior arrangement with deadlines and financial compensation, the author will work on it at their own discretion. Insisting to contact the author multiple times via multiple channels in a short amount of time will simply result in the response being delayed further or even completely ignored.

= In Safari and iOS browsers, why do I see a "Processing..." message on Login, and why are users logged out everywhere on Logout? =

Because these browsers prevent cross-domain third-party cookie manipulation by default, explicit redirections to log in users and destroying all the user sessions when logging out are necessary. With this method, only first-party cookies are manipulated. This is akin to logging in Youtube with a Google account.

Please note that the Login User Action takes a significantly longer time to process when using explicit redirections, particularly if many remote sites are connected.

= Login & Logout are not working =
Login and Logout User Actions need to output some code in the browser to have an effect on the remote website because of the cookies used for authentication.

What this means in practice is that if your theme or a third-party plugin allows users to login/logout without page reload, WP Remote Users Sync cannot output its code on the page, and without extra change to your website code base, the synchronisation can only happen after the page where the user logged in or logged out is actually reloaded.

Please also note that unless "Force Login Redirects & Logout Everywhere" is active, or if "Force Disable Login Redirects & Logout Everywhere" options is active in the "Browser Support" section of the "Miscellaneous" tab, Login and Logout User Actions will not work in browsers preventing cross-domain third-party cookie manipulation when the connected websites are on different domains.

= What happens to existing users after activating WP Remote Users Sync? =
Existing users remain untouched, until an enabled incoming action is received from a remote site.
Users existing on one site and not the other will not be synchronised unless the user is actually updated AND both Create and Update actions are enabled on the site where the user does not exist.
For existing user databases in need of immediate synchronisation, administrators should use a third-party user import and export tool to transfer users between sites.

= What security measures are in place? =
WP Remote Users Sync is designed for mutually trusted WordPress installations. All connected sites share the same encryption and signature credentials, establishing trust across the group rather than identifying individual sites independently.

Per-site action settings control synchronization behavior, not access permissions. All connected sites must therefore be equally trusted.

Multiple layers of security are in place to protect the privacy, integrity and authenticity of communications between connected sites:

* **OpenSSL encryption** - All communications are encrypted using the AES-256-CBC algorithm with a randomly generated Initialisation Vector to ensure their confidentiality
* **HMAC signature** - All communications are signed with a hash using the SHA256 algorithm to ensure their integrity
* **Authentication tokens** - All communications rely on an authentication token valid only for a limited period of time, and asynchronous actions (Login & Logout by default) use a single-use token (true nonce).
* **IP verification** - IP addresses are verified using the REMOTE_ADDR server environment variable, which cannot be faked (unless the servers or the network infrastructure are already highly compromised, in which case there are bigger issues to worry about).

Despite these strong security measures, administrators use this plugin at their own risk ; the author will not be held liable for any damages resulting from the use of WP Remote Users Sync.

= What is the impact on performances? =
WP Remote Users Sync needs to communicate with the remote sites to actually synchronise users. This means the impact on performances depends on the response time between the connected websites.

Performance degradations are mitigated by the fact that Action Tokens (blocking request) are saved for a period of time, and by the fact that actions are fired ONLY when an operation has been performed on users (not on every page load).
Asynchronous actions (Login & Logout by default) are the most costly: the operations themselves are not blocking, but their Action Tokens have to be renewed beforehand each time: true nonces, single-use tokens, are necessary for security reasons when firing actions from the browser.
Asynchronous actions are also potentially more susceptible to failure in case of network issues, such as if the page load is interrupted or the enqueued script call failed in the browser ; this is a necessary trade-off as these actions require authentication cookie manipulations.
Overall, performances should be marginally impacted.

The main takeaway is this:

* The more websites are connected, the bigger the relatively negative impact on performances.
* The worse the connection between the remote sites is, the bigger the relatively negative impact on performances.

= How are user roles handled when a user is synchronised? =
Roles can be synchronised when the Create and Update actions are fired, with the Role action enabled, and matching transferred and accepted role settings.

= What about extra user information? (WooCommerce / Ultimate Member / other plugin adding user information) =
Extra user information can be synchronised too out of the box as long as they are stored in the user metadata.
For example, it means all the address and profile information in WooCommerce can be synchronised, but not the orders status or subscription status.

= How do I synchronise user metadata? =
On the site sending the data, enable the **Metadata** action under **Outgoing Actions** and select the metadata keys to synchronise in **List of metadata to transfer**.

On the receiving site, enable **Metadata** under **Incoming Actions** and select the same keys in **List of metadata to accept**. You can also click **Get remote Outgoing metadata keys** to automatically retrieve and select the keys configured on the sending site, even if they do not exist locally.

Only metadata for keys selected on both sites are synchronised, and WordPress-specific or sensitive metadata fields are forcefully excluded for security reasons.

= What about user passwords? =
Passwords are automatically synchronised as long as the Password action is enabled (outgoing and incoming respectively).
Communications are encrypted, signed, token-validated and IP-validated to make the process as secure as possible.
Passwords are NEVER communicated or stored in plain text.
WP Remote User Sync integrates with any plugin updating passwords provided they do so respecting WordPress standards.

= What if the user to synchronise does not exist on the remote site? =
If the incoming Create action is enabled along with the incoming Update action, the user will be synchronised on the remote website upon user update.
If other actions for this user are fired before that (Login, Logout, Delete, Password, Metadata), nothing will happen, and an action failure log entry will be recorded if the "Enable Logs" box is checked.

= Can it be tested on localhost first? =
Yes - as long as the websites can reach each other, WP Remote User Sync will work.
This means that two websites in localhost (behind virtual hosts, for example) can communicate. However, if one of the websites is on localhost and the other is not, token exchange cannot happen and the websites will not be able to communicate.

= Where to find more help? =

More help can be found on <a href="https://wordpress.org/support/plugin/wp-remote-users-sync/">the WordPress support forum</a> for general inquiries and on <a href="https://github.com/froger-me/wp-remote-users-sync">Github</a> for advanced troubleshooting.

Help is provided for previously unanswered general enquiries and bug fixes only: feature requests, extra integration or conflict resolution with third-party themes or plugins, and specific setup troubleshooting requests will not be addressed (Website administrators must contact a third-party developer).

== Changelog ==

= 2.4.2 =
* Check the same account throughout each request and limit each browser token to one login or logout message.
* Add `wprus_identity_error_message` to customize registration and email-change error messages shown to users.
* Keep the original email address on the source site when a connected site reports that the new address is already in use. (thanks @Syanin - syanin09@gmail.com for the report)
* Add an explicit BuddyBoss Platform integration.
* Add an explicit BuddyPress integration.
* Add an explicit Easy Digital Downloads integration.
* Add an explicit Gravity Forms User Registration Add-On integration.
* Add an explicit LearnDash integration.
* Add an explicit Ultimate Membership Pro (Indeed) integration.
* Add an explicit MemberPress integration.
* Add an explicit Paid Memberships Pro integration.
* Add an explicit Ninja Forms User Management integration.
* Add an explicit Profile Builder integration.
* Add an explicit ProfilePress integration.
* Add an explicit Restrict Content integration, including its legacy forms.
* Add an explicit Restrict Content Pro integration.
* Add an explicit WP-Members integration.
* Add an explicit Simple Membership integration.
* Add an explicit Theme My Login integration.
* Add an explicit Ultimate Member integration.
* Add an explicit User Registration & Membership integration.
* Add ability to received hashed passwords.
* Prevent passwords from being synchronized to the wrong account when multiple users are changed in one request.
* Synchronize every account updated or scheduled for a password reset within the same request.
* Require WordPress 6.8 or later and remove password hashing support for earlier versions.
* Override WordPress password hashing only when the plugin is configured.
* Improve PHP formatting and code comments throughout the plugin.

= 2.4.1 =
* Improve cookie handling.
* Improve settings sanitization.
* Change plugin translation domain to match the plugin slug.

= 2.4.0 =
* Replace the separate Action test buttons with one test per connected site that reports every Action setting difference or connection error.
* Send requests between connected sites as JSON and return HTTP codes that distinguish successful Actions from invalid requests, denied access, missing users, conflicts, and failed operations. Browser login and logout requests keep their GET format.
* Refactor integration mechanism. Rename the integration list filter to `wprus_registered_integrations`, and add `wprus_did_register_integration` and `wprus_did_register_integrations` so other code can respond when integrations are created.
* Let administrators retrieve outgoing metadata keys from a connected site and select the keys to accept without removing their existing selections, using the `/wprus/admin/` endpoint.
* Add `/wprus/admin/` for administrative requests and complete connection tests.
* Load included administrative handlers by file name, and let other plugins load, create, and register administrative handlers through `wprus_require_admin_handler_files`, `wprus_init_admin_handlers`, and `wprus_admin_handlers`.
* Save the installed plugin version during activation and refresh WordPress's saved request rules when a registered address is missing, the version changes, or settings change.
* Reject ordinary user creation when any connected site already uses the username or email address, or when a connected site cannot be checked. Recheck after creation and suppress the outgoing Create action if a conflict or check failure appears.
* Reject the entire incoming synchronization action for an existing user when the sender's username or identifying email address does not match, protecting profile details, passwords, roles, metadata, sessions, and deletion.
* Check an email change against the sender's previous email address, so a valid change can still synchronize.
* Give WordPress and WooCommerce registration forms clear errors; show a standard WordPress error page for unsupported registration methods.
* Pass the connected-site check result to other registration systems through `wprus_validate_user_creation` so they can show errors in their own forms.

= 2.3.0 =
* Require an explicit incoming metadata selection for each connected site and protect sensitive metadata keys from alternative spellings.
* Add the `wprus_protected_meta_keys` filter for protecting additional metadata keys from incoming changes.

= 2.2.2 =
* Keep WordPress application passwords and session meta separate from incoming Metadata actions.
* Clarify the trust required between connected sites in the settings page and documentation.
* Restore the bottom border of collapsed site boxes and keep the encryption and browser support boxes open.

= 2.2.1 =
* Improve handling of incomplete requests and tokens, invalid metadata exclusion expressions, allowed IP ranges, and plugin data removal.
* Keep WordPress role and permission fields for single-site and multisite installations separate from incoming Metadata actions (reported by Turan Dadashzada).
* Apply the settings page metadata exclusions to incoming Metadata actions and add a filter for adjusting those exclusions.
* Handle incoming metadata results and activity log messages more consistently.
* Apply the relevant user fields in Create and Update actions while following the receiving site's role settings (reported by Md Jahid Bin Sabit).
* Keep the existing login name when applying an incoming user update.
* Add automated checks for user synchronization, plugin settings, and communication with connected sites.
* Check administrator permissions and request verification values for activity log actions, and administrator permissions for connection tests (reported by Aaron of wellknown.info).
* Resolve PHP code checker findings across the user action files, including argument counts, missing values and return descriptions.
* Add descriptions of the plugin's methods and functions, including their parameters and return values.
* Correct a function call used to generate security codes and describe the values supplied to PHP templates for code checkers.

= 2.2.0 =
* Remove the user import and export feature (fixing low severity security issue) (thanks to Muni Nitish Kumar Yaddala)
* Add the `wprus_async_url` filter, allowing the full URL for an asynchronous action to be changed before it is used (thanks to @wittyapps on Github)
* Correct PHP code documentation
* Correct the authentication token expiry check to add `self::TOKEN_EXPIRY_BUFFER` to the current time instead of subtracting it (thanks to @phil24classroom on Github)
* Prevent synchronous actions from being sent when a security token cannot be obtained, and log a clear local warning instead (thanks to @phil24classroom on Github)
* Translation updates

= 2.1.5 =
* Better `get_site` handling

= 2.1.4 =
* Fix Bug: Sync fails for remote sites hosted in subdirectory. #95
* Add "Toggle All Actions" link for convenience in Remote Sites tab

= 2.1.3 =
* Add support for "Logout Everywhere"

= 2.1.2 =
* Add `user_activation_key` to the user data sent during the Update action - thanks to @andreu

= 2.1.1 =
* Force distinction for password handling between WordPress 6.8 and older versions

= 2.1.0 =
* Require PHP 8.0 minimum
* WordPress 6.8 compatibility
* Fix translation loading
* Password API: bypass already hashed or invalid passwords

= 2.0.7 =
* Fix `Uncaught Error`

= 2.0.6 =
* Fix `_load_textdomain_just_in_time was called incorrectly` warnings

= 2.0.5 =
* Fix PHP 8.3 warnings thanks to @cmhello
* Minor improvements making code more explicit for phpcs

= 2.0.4 =
* Fix `uninstall.php`
* Fix possible `mod_security` false positive when dealing with encrypted cookie string
* Update `header_sent` logic
* WordPress tested up to: 6.7

= 2.0.3 =
* Password handling third-party compatibility improvements - leverage per-request cache (non-persistent)

= 2.0.2 =
* Better password handling (update, reset)
* Make explicit which standards are ignored
* Minor cleanup

= 2.0.1 =
* Bugfix - Issue #76 thanks to @intlCEA on Github
* Minor cleanup
* WordPress tested up to: 6.4.1

= 2.0 =
* Removed all `wprus_template_*` hooks ; added `wprus_get_admin_template_name`, `wprus_get_admin_template_args`, `wprus_get_template_name`, `wprus_get_template_args`, `wprus_locate_template`, `wprus_locate_template_paths` and `wprus_locate_admin_template` instead.
* Added Multisite support
* Code cleanup
* Remote site URL check does not check the protocol anymore for convenience
* Attempt at solving `‘); document.close();` issue on Safari browser - use of backticks, better error handling in browser console
* Minor fixes - cron
* Documentation update
