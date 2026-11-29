<?php
/**
 * Display help for the plugin.
 *
 * @package Wprus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

?>
<div id="help" class="wprus-help wprus-togglable">
	<div class="wprus-help-list">
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'How does it work?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'WP Remote Users Sync "listens" to changes related to WordPress users, and fires outgoing "actions" to registered remote sites. The registered remote sites with WP Remote Users Sync installed then catch incoming actions and react accordingly.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'There is no "Master Website": each site is working independently, firing and receiving actions depending on each site\'s configuration.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'List of supported actions by default:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<strong><?php esc_html_e( 'Login', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user logs in. The expected result is a user logged in on all registered remote sites accepting incoming Login actions.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'The page needs to load without interruption and the network between the user and the remote sites be accessible for it to take effect, because this operation relies on browser cookies (the action is fired by a script asynchronously in the footer of the page after login).', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Logout', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user logs out. The expected result is a user logged out on all registered remote sites accepting incoming Logout actions.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'The page needs to load without interruption and the network between the user and the remote sites be accessible for it to take effect, because this operation relies on browser cookies (the action is fired by a script asynchronously in the footer of the page after logout).', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Create', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user is created. The expected result is a synchronised user created on all registered remote sites accepting incoming Create actions (see Password, Roles and Metadata below for caveats).', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Update', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user is updated, either by the user themselves or another user. The expected result is up to date and synchronised user information on all registered remote sites accepting incoming Update actions (see Password, Roles and Metadata below for caveats).', 'wp-remote-users-sync' ); ?><br>
						<?php esc_html_e( 'If the user does not exist on the remote site and the incoming Create action is enabled, a synchronised user is created instead.', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Delete', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user is deleted. The expected result is the user being deleted on all registered remote sites accepting incoming Delete actions.', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Password', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when a user resets their password. The expected result is the password being reset for the user on all registered remote sites accepting incoming Password actions.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'This action also determines whether the passwords are synchronised or should be ignored during Create and Update actions.', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Roles', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Does not fire an action of its own per se ; this action determines whether roles should be synchronised or ignored during Create and Update actions, depending on specified transferred outgoing and accepted incoming roles.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'Unless the "Merge with existing roles" option is selected, the roles of the user are replaced with incoming roles.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'If the incoming roles do not exist on or are not accepted by the remote site, they are ignored.', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Metadata', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - Fired when one or several user metadata are added / created / deleted, depending on specified transferred outgoing and accepted incoming metadata keys.', 'wp-remote-users-sync' ); ?><br/>
						<?php esc_html_e( 'This action is particularly useful to synchronise user data added by plugins (such as address information in WooCommerce).', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'It\'s not working!', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Before opening a new thread in the WordPress Support forum, please check the following:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<?php
						printf(
							// translators: %1$s is the bold English word "exactly"; %2$s is "http"; %3$s is "https"; %4$s is the "home" option key; %5$s is the "wp_options" table name.
							esc_html__( 'The URLs used in settings of WP Remote Users Sync %1$s match the URL in your WordPress settings: the protocol (%2$s vs. %3$s) and the subdomain (www vs. non-www) must be the same across the board. It is also worth checking the %4$s option in the %5$s table of the WordPress databases, because in some cases the content of Settings > General > WordPress Address (URL) gets abusively overwritten by plugins or themes.', 'wp-remote-users-sync' ),
							'<strong>' . esc_html__( 'exactly', 'wp-remote-users-sync' ) . '</strong>',
							'<code>http</code>',
							'<code>https</code>',
							'<code>home</code>',
							'<code>wp_options</code>'
						);
						?>
					</li>
					<li><?php esc_html_e( 'Click Test for each saved site. The result reports every Action setting difference or a connection error.', 'wp-remote-users-sync' ); ?></li>
					<li><?php esc_html_e( 'Visit the permalinks page of each connected site (Settings > Permalinks)', 'wp-remote-users-sync' ); ?></li>
					<li><?php esc_html_e( 'Activate and check the logs on both local and remote sites when testing (WP Remote Users Sync > Activity Logs > Enable Logs) ; try to find any discrepancies and adjust the settings', 'wp-remote-users-sync' ); ?></li>
					<li><?php esc_html_e( 'Read the Resolved threads of the support forum - your issue might have already been addressed there', 'wp-remote-users-sync' ); ?></li>
				</ul>
				<p>
					<?php esc_html_e( 'Only then should you open a support thread, with as much information as possible, including logs (with critical information obfuscated if necessary).', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'In Safari and iOS browsers, why do I see a "Processing..." message on Login, and why are users logged out everywhere on Logout?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Because these browsers prevent cross-domain third-party cookie manipulation by default, explicit redirections to log in users and destroying all the user sessions when logging out are necessary. With this method, only first-party cookies are manipulated. This is akin to logging in Youtube with a Google account.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Please note that the Login User Action takes a significantly longer time to process when using explicit redirections, particularly if many remote sites are connected.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'Login & Logout are not working', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Login and Logout User Actions need to output some code in the browser to have an effect on the remote website because of the cookies used for authentication.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'What this means in practice is that if your theme or a third party plugin allows users to login/logout without page reload, WP Remote Users Sync cannot output its code on the page, and without extra change to your website code base, the synchronisation can only happen after the page where the user logged in or logged out is actually reloaded.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Please also note that unless "Force Login Redirects & Logout Everywhere" is active, or if "Force Disable Login Redirects & Logout Everywhere" options is active in the "Browser Support" section of the "Miscellaneous" tab, Login and Logout User Actions will not work in browsers preventing cross-domain third party cookie manipulation when the connected websites are on different domains.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What happens to existing users after activating WP Remote Users Sync?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Existing users remain untouched, until an enabled incoming action is received from a remote site.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'Users existing on one site and not the other will not be synchronised unless the user is actually updated AND both Create and Update actions are enabled on the site where the user does not exist.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'For existing user databases in need of immediate synchronisation, administrators should use a third-party user import and export tool to transfer users between sites.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What security measures are in place?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'WP Remote Users Sync is designed for mutually trusted WordPress installations. All connected sites share the same encryption and signature credentials, establishing trust across the group rather than identifying individual sites independently.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Per-site action settings control synchronization behavior, not access permissions. All connected sites must therefore be equally trusted.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Multiple layers of security are in place to protect the privacy, integrity and authenticity of communications between connected sites:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<strong><?php esc_html_e( 'OpenSSL encryption', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - All communications are encrypted using the AES-256-CBC algorithm with a randomly generated Initialisation Vector to ensure their confidentiality ; it is recommended to use a strong, randomly generated Action Encryption Key (the same value on all the connected websites).', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'HMAC signature', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - All communications are signed with a hash using the SHA256 algorithm to ensure their integrity ; it is recommended to use a strong, randomly generated Action Signature Key (the same value on all the connected websites).', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'Authentication tokens', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - All communications rely on an authentication token (randomly generated). Asynchronous actions (Login & Logout by default) use a single-use token (true nonce), and synchronous actions use a token valid only for a limited period of time  ; it is recommended to keep the Action Token Validity Duration relatively short (default is 1,800 seconds or 30 minutes, and must be the same duration on all the connected websites). ', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'IP verification', 'wp-remote-users-sync' ); ?></strong><?php esc_html_e( ' - IP addresses are verified using the REMOTE_ADDR server environment variable, which cannot be faked (unless the servers or the network infrastructure are already highly compromised, in which case there are bigger issues to worry about).', 'wp-remote-users-sync' ); ?><br>
						<?php esc_html_e( 'For all synchronous actions, because they are fired server-side, IP verification can be enabled using the IP Whitelist setting with IP addresses to be compared against the remote IP address.', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
				<p>
					<?php esc_html_e( 'It is HIGHLY recommended to use the IP Whitelist setting.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'It is HIGHLY recommended to only connect https-enabled websites.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Despite these strong security measures, administrators use this plugin at their own risk ; the author will not be held liable for any damages resulting from the use of WP Remote Users Sync.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What is the impact on performances?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'WP Remote Users Sync needs to communicate with the remote sites to actually synchronise users.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'This means the impact on performances depends on the response time between the connected websites.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'In the worst case scenario, three requests are made to EACH remote site when doing synchronisation:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<?php esc_html_e( 'A token renewal request that fails (blocking: a response is needed to save the token for later user, with a 1 second timeout by default)', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'A second token renewal request to try again (blocking as well ; token renewal is tried again only once in case the first request failed, with a 5 seconds timeout by default)', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'An action request (non-blocking: a response is not needed)', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
				<p>
					<?php esc_html_e( 'Performance degradations are mitigated by the fact that Action Tokens (blocking request) are saved for a period of time for synchronous actions, and by the fact that actions are fired ONLY when an operation has been performed on users (not on every page load).', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Asynchronous actions (Login & Logout by default) are the most costly: the operations themselves are not blocking, but their Action Tokens have to be renewed beforehand each time: true nonces, single-use tokens, are necessary for security reasons when firing actions from the browser.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Asynchronous actions are also potentially more susceptible to failure in case of network issues, such as if the page load is interrupted or the enqueued script call failed in the browser ; this is a necessary trade-off as these actions require authentication cookie manipulations.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Overall, performances should be marginally impacted.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'The main takeaway is this: ', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<?php esc_html_e( 'The more websites are connected, the bigger the relatively negative impact on performances.', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'The worse the connection between the remote sites is, the bigger the relatively negative impact on performances.', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'How are user roles handled when a user is synchronised?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Roles can be synchronised when the Create and Update actions are fired, with the Role action enabled, and matching transferred and accepted role settings.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'When synchronising, the following role are assigned exclusively to the user and will not be merged: administrator, editor, author, contributor, subscriber. All other roles can be merged upon incoming action if the "Merge with existing roles" box is checked.', 'wp-remote-users-sync' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Consider the following scenario:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<?php esc_html_e( 'Site 1 with outgoing Create, Update and Role actions enabled, with roles "administrator", "shop_manager" and "custom_role1" in the "List of roles to transfer" field', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'Site 2 with incoming Create, Update and Role actions enabled, with role "shop_manager" in the "List of roles to accept" field, and the "Merge with existing roles" box checked', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'A user john_doe56 with the role "administrator", "shop_manager" and "custom_role1" on Site 1, and "author" on Site 2', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'Both Site 1 and Site 2 have WooCommerce enabled, therefore the role "shop_manager" exists on both sites, but "custom_role1" does not exist on Site 2.', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
				<p>
					<?php esc_html_e( 'When the user john_doe56 is updated on Site 1, the following happens on Site 2:', 'wp-remote-users-sync' ); ?>
				</p>
				<ul>
					<li>
						<?php esc_html_e( 'Site 2 receives  "administrator", "shop_manager" and "custom_role1" along with john_doe56\'s data', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( '"administrator" and "custom_role1" are not part of the accepted roles ; was the list of accepted roles left empty to accept all roles, "custom_role1" would not be a valid role on Site 2 and would not be accepted anyway', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( '"shop_manager" is part of the accepted roles, and is a valid role on Site 2', 'wp-remote-users-sync' ); ?>
					</li>
					<li>
						<?php esc_html_e( 'john_doe56\'s new synchronised roles on Site 2 are "author" and "shop_manager"', 'wp-remote-users-sync' ); ?>
					</li>
				</ul>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What about extra user information? (WooCommerce / Ultimate Member / other plugin adding user information)', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Extra user information can be synchronised too out of the box as long as they are stored in the user metadata.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'For example, it means all the address and profile information in WooCommerce can be synchronised, but not the orders status or subscription status.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'To enable extra information synchronisation, the Metadata action is used along with specified metadata keys in the transferred and accepted metadata fields.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What about user passwords?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Passwords are automatically synchronised as long as the Password action is enabled (outgoing and incoming respectively).', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Communications are encrypted, signed, token-validated and IP-validated to make the process as secure as possible.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'Passwords are NEVER communicated or stored in plain text.', 'wp-remote-users-sync' ); ?><br/>
					<?php esc_html_e( 'WP Remote User Sync integrates with any plugin updating passwords provided they do so respecting WordPress standards.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'What if the user to synchronise does not exist on the remote site?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'If the incoming Create action is enabled along with the incoming Update action, the user will be synchronised on the remote website upon user update.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'If other actions for this user are fired before that (Login, Logout, Delete, Password, Metadata), nothing will happen, and an action failure log entry will be recorded if the "Enable Logs" box is checked.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'Can it be tested on localhost first?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'Yes - as long as the websites can reach each other, WP Remote User Sync will work.', 'wp-remote-users-sync' ); ?><br>
					<?php esc_html_e( 'This means that two websites in localhost (behind virtual hosts, for example) can communicate. However, if one of the websites is on localhost and the other is not, token exchange cannot happen and the websites will not be able to communicate.', 'wp-remote-users-sync' ); ?><br/>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'How to export users from this site and import them into a remote site?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php esc_html_e( 'For existing user databases in need of immediate synchronisation, administrators should use a third-party user import and export tool to transfer users between sites.', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
		<div class="wprus-help">
			<h2 class="wprus-help-title"><?php esc_html_e( 'Where to find more help?', 'wp-remote-users-sync' ); ?></h2>
			<div class="wprus-help-inner">
				<p>
					<?php
					printf(
						// translators: %1$s is the WordPress support forum URL, %2$s is the GitHub URL.
						esc_html__( 'More help can be found on %1$s for general inquiries and on %2$s for advanced troubleshooting.', 'wp-remote-users-sync' ),
						'<a href="https://wordpress.org/support/plugin/wp-remote-users-sync/">' . esc_html__( 'the WordPress support forum', 'wp-remote-users-sync' ) . '</a>',
						'<a href="https://github.com/froger-me/wp-remote-users-sync">' . esc_html( 'Github' ) . '</a>'
					);
					?>
					<br>
					<?php esc_html_e( 'Help is provided for general enquiries and bug fixes only: feature requests, extra integration or conflict resolution with third-party themes or plugins, and specific setup troubleshooting requests will not be addressed without a fee (transfer method and amount at the discretion of the plugin author).', 'wp-remote-users-sync' ); ?>
				</p>
			</div>
		</div>
	</div>
</div>
