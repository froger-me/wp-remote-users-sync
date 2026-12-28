import { test, expect } from '../../../../../.anyape-wp-test-tools/e2e/test';
import fs from 'node:fs';
import { createHash } from 'node:crypto';
import { encryptMessage } from './support/protocol';

test('a connected-site request logs the user in and out with real WordPress cookies', async ({ browser, baseURL }) => {
  const usersFile = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!baseURL || !usersFile) throw new Error('The browser-test configuration is missing.');
  const secret = JSON.parse(fs.readFileSync(usersFile, 'utf8')).token as string;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  try {
    const page = await context.newPage();
    const account = {
      username: 'wprus_test_alice',
      identity_email: 'wprus-alice@example.test',
      base_url: 'https://wprus-peer.test',
      remember: 0,
      callback_url: baseURL,
    };
    const tokenFor = async (action: string, bundle?: string) => {
      const response = await context.request.post('/wprus/token/', {
        data: { wprusdata: encryptMessage({
          action, base_url: baseURL, method: bundle ? 'get' : 'post',
          bundle_hash: bundle ? createHash('sha256').update(bundle).digest('hex') : undefined,
        }) },
      });
      expect(response.status()).toBe(200);
      return (await response.json() as { nonce: string }).nonce;
    };
    const requestUrl = (action: string, token: string, bundle: string) => {
      const url = new URL('/wprus/' + action + '/', baseURL);
      url.searchParams.set('token', token);
      url.searchParams.set('wprusdata', bundle);
      return url.toString();
    };
    const currentUser = async () => {
      const response = await context.request.post('/wp-admin/admin-ajax.php', {
        headers: { 'X-WPRUS-Test-Token': secret },
        form: { action: 'wprus_tests_identity' },
      });
      expect(response.ok()).toBeTruthy();
      return (await response.json() as { data: { username: string } }).data.username;
    };

    expect(await currentUser()).toBe('');
    const bundle = encryptMessage(account);
    const loginToken = await tokenFor('login', bundle);
    const loginUrl = requestUrl('login', loginToken, bundle);
    const serverToken = await tokenFor('logout');
    const invalidIdentity = encryptMessage({ ...account, identity_email: 'different@example.test' });
    const mismatchToken = await tokenFor('login', invalidIdentity);
    const getStatus = async (url: string) => (await context.request.get(url, { maxRedirects: 0 })).status();

    expect(await getStatus(requestUrl('login', mismatchToken, invalidIdentity))).toBe(409);
    expect(await getStatus(requestUrl('login', serverToken, bundle))).toBe(403);
    expect(await getStatus(requestUrl('logout', loginToken, bundle))).toBe(403);
    expect(await getStatus(requestUrl('login', loginToken, encryptMessage(account)))).toBe(403);
    expect((await context.request.post('/wprus/logout/', {
      data: { token: loginToken, wprusdata: bundle },
    })).status()).toBe(403);
    expect(await currentUser()).toBe('');

    await page.goto(loginUrl);
    expect(await currentUser()).toBe('wprus_test_alice');

    const authCookieName = /^wordpress_(?:sec_|logged_in_)?[a-f0-9]+$/;
    const authCookies = (await context.cookies()).filter(cookie => authCookieName.test(cookie.name));
    expect(authCookies.some(cookie => cookie.name.startsWith('wordpress_logged_in_'))).toBe(true);
    expect(authCookies.some(cookie => !cookie.name.startsWith('wordpress_logged_in_'))).toBe(true);
    for (const cookie of authCookies) {
      expect(cookie.httpOnly).toBe(true);
      expect(cookie.secure).toBe(true);
      expect(cookie.sameSite).toBe('None');
    }
    const visibleCookieNames = await page.evaluate(() =>
      document.cookie.split(';').map(cookie => cookie.trim().split('=')[0])
    );
    expect(visibleCookieNames.filter(name => authCookieName.test(name))).toEqual([]);

    const logoutBundle = encryptMessage(account);
    const logoutToken = await tokenFor('logout', logoutBundle);
    await page.goto(requestUrl('logout', logoutToken, logoutBundle));
    expect(await currentUser()).toBe('');
    expect(await getStatus(loginUrl)).toBe(403);
    expect(await currentUser()).toBe('');

    const raceUrl = requestUrl('login', await tokenFor('login', bundle), bundle);
    const results = await Promise.all([getStatus(raceUrl), getStatus(raceUrl)]);
    expect(results.sort()).toEqual([200, 403]);
    expect(await currentUser()).toBe('wprus_test_alice');

    const serverLogout = await context.request.post('/wprus/logout/', {
      data: { token: serverToken, wprusdata: logoutBundle },
    });
    expect(serverLogout.status()).toBe(200);
    expect(await currentUser()).toBe('');
  } finally {
    await context.close();
  }
});
