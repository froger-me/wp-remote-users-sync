import { test, expect } from '../../../../../.anyape-wp-test-tools/e2e/test';
import fs from 'node:fs/promises';

// An administrator session would bypass the account checks that caused the failure.
test.use({ storageState: { cookies: [], origins: [] } });

test('Simple WP Membership frontend registration creates and synchronizes the WordPress account', async ({ page, request }) => {
  const usersFile = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!usersFile) throw new Error('The browser-test secret file is missing.');
  const secret = JSON.parse(await fs.readFile(usersFile, 'utf8')).token as string;
  const headers = { 'X-WPRUS-Test-Token': secret };
  const username = `wprus_test_swpm_${Date.now()}`;
  const email = `${username}@example.test`;
  const localUser = () => request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers });

  expect((await localUser()).status()).toBe(404);
  const identity = await request.post('/wp-admin/admin-ajax.php', {
    headers,
    form: { action: 'wprus_tests_identity' },
  });
  expect(await identity.json()).toMatchObject({ success: true, data: { username: '' } });

  await page.goto('/wprus-test-swpm-registration/');
  const form = page.locator('#swpm-registration-form');
  await expect(form).toBeVisible();
  await form.locator('#user_name').fill(username);
  await form.locator('#email').fill(email);
  await form.locator('#password').fill('Strong-Test-Password-1843!');
  await form.locator('#password_re').fill('Strong-Test-Password-1843!');
  await form.locator('#first_name').fill('Frontend');
  await form.locator('#last_name').fill('Member');

  const [submitted] = await Promise.all([
    page.waitForResponse(response =>
      response.request().isNavigationRequest() && response.request().method() === 'POST'),
    form.getByRole('button', { name: 'Register', exact: true }).click(),
  ]);
  expect(submitted.status()).toBe(200);
  await expect(page.locator('.swpm-registration-success-msg')).toContainText('Registration Successful');

  const local = await localUser();
  expect(local.ok()).toBeTruthy();
  expect(await local.json()).toMatchObject({ user_login: username, user_email: email, roles: ['subscriber'] });

  const remote = await request.get('/wp-json/wprus-tests/v1/peer', { headers });
  expect(remote.ok()).toBeTruthy();
  const peer = await remote.json() as {
    users: Record<string, { user_email: string }>;
    requests: Array<{ path: string; data: { username?: string } }>;
  };
  expect(peer.users[username]?.user_email).toBe(email);
  expect(peer.requests).toEqual(expect.arrayContaining([
    expect.objectContaining({ path: '/wprus/identity/', data: expect.objectContaining({ username }) }),
    expect.objectContaining({ path: '/wprus/create/', data: expect.objectContaining({ username }) }),
  ]));
});
