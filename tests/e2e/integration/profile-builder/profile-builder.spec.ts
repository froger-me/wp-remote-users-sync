import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { APIRequestContext, Page } from '@playwright/test';
import fs from 'node:fs/promises';
import { encryptMessage } from '../../support/protocol';

const password = 'Profile-Builder-Strong-Password-1843!';
type PeerRequest = { path: string; data: Record<string, unknown> };
type Peer = { users: Record<string, { user_email: string }>; requests: PeerRequest[] };

async function controls(page: Page) {
  const file = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!file) throw new Error('The browser-test secret file is missing.');
  const { token } = JSON.parse(await fs.readFile(file, 'utf8')) as { token: string };
  const nonce = (await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
  const headers = { 'X-WPRUS-Test-Token': token, 'X-WP-Nonce': nonce };
  return {
    headers,
    configure: async (confirmation: boolean, update: boolean) => {
      const response = await page.request.post('/wp-json/wprus-tests/v1/profile-builder', {
        headers, data: { confirmation, update },
      });
      expect(response.status(), await response.text()).toBe(200);
    },
    peer: async () => {
      const response = await page.request.get('/wp-json/wprus-tests/v1/peer', { headers });
      expect(response.ok()).toBeTruthy();
      return await response.json() as Peer;
    },
    mode: async (mode: string) => {
      const response = await page.request.post('/wp-admin/admin-ajax.php', {
        headers, form: { action: 'wprus_tests_peer_mode', mode },
      });
      expect(await response.json()).toMatchObject({ success: true });
    },
  };
}

async function register(page: Page, username: string, email: string) {
  await page.goto('/wprus-test-pb-registration/');
  const form = page.locator('#wppb-register-user');
  await expect(form).toBeVisible();
  await form.locator('#username').fill(username);
  await form.locator('#email').fill(email);
  await form.locator('#first_name').fill('Profile');
  await form.locator('#last_name').fill('Builder');
  await form.locator('#nickname').fill(username);
  await form.locator('#passw1').fill(password);
  await form.locator('#passw2').fill(password);
  await form.locator('[type="submit"]').click();
}

async function login(page: Page, username: string, chosenPassword: string) {
  await page.goto('/wp-login.php');
  const usernameField = page.locator('#user_login');
  await expect(await usernameField.inputValue() ? page.locator('#user_pass') : usernameField).toBeFocused();
  await page.locator('#user_login').fill(username);
  await page.locator('#user_pass').fill(chosenPassword);
  const response = page.waitForResponse(result => result.request().isNavigationRequest() && result.request().method() === 'POST');
  await page.locator('#wp-submit').click();
  await (await response).finished();
  const state = await page.context().storageState();
  return state.cookies.some(cookie => cookie.name.startsWith('wordpress_logged_in'));
}

async function receive(request: APIRequestContext, outgoing: PeerRequest) {
  const action = outgoing.path.split('/')[2];
  const base_url = 'https://wprus-peer.test';
  const response = await request.post('/wprus/token/', {
    data: { wprusdata: encryptMessage({ method: 'post', action, base_url }) },
  });
  expect(response.status(), await response.text()).toBe(200);
  const { nonce } = await response.json() as { nonce: string };
  const result = await request.post(outgoing.path, {
    data: { wprusdata: encryptMessage({ ...outgoing.data, base_url }), token: nonce },
  });
  expect(result.status(), await result.text()).toBe(200);
}

for (const scenario of [
  { name: 'without email confirmation', confirmation: false, update: true },
  { name: 'with email confirmation and Update enabled', confirmation: true, update: true },
  { name: 'with email confirmation and Update disabled', confirmation: true, update: false },
]) {
  test(`Profile Builder registration ${scenario.name} keeps the chosen password usable`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const username = `wprus_test_pb_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    let userId: number | undefined;
    const user = () => page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
    try {
      await control.configure(scenario.confirmation, scenario.update);
      await register(visitor, username, email);
      if (scenario.confirmation) {
        await expect(visitor.locator('.wppb-success')).toContainText('email');
        expect((await user()).status()).toBe(404);
        expect((await control.peer()).users[username]).toBeUndefined();
        expect(await login(visitor, username, password)).toBe(false);
        const mail = await page.request.get(`/wp-json/wprus-tests/v1/profile-builder-mail/${username}`, { headers: control.headers });
        expect(mail.ok()).toBeTruthy();
        const messages = await mail.json() as string[];
        const links = messages.join('\n').match(/https?:[^\s<>"']+/g) ?? [];
        const confirmation = links.find(link => link.includes('activation_key='));
        expect(confirmation, 'Profile Builder must send an email containing a confirmation link.').toBeTruthy();
        const url = new URL(confirmation!.replace(/&amp;/g, '&'));
        expect(url.hostname).toBe(new URL(baseURL!).hostname);
        await visitor.goto(url.pathname + url.search);
        await expect(visitor.locator('.wppb-success')).toContainText('Your email was successfully confirmed.');
      } else {
        await expect(visitor.locator('.wppb-success')).toBeVisible();
      }
      const local = await user();
      expect(local.ok()).toBeTruthy();
      const account = await local.json() as { ID: number };
      userId = account.ID;
      expect(await login(visitor, username, password)).toBe(true);
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(email);
      const requests = peer.requests.filter(entry => entry.data.username === username);
      const creation = requests.find(entry => entry.path === '/wprus/create/');
      expect(creation).toBeTruthy();
      const final = requests.filter(entry => entry.path === `/wprus/${scenario.update ? 'update' : 'password'}/`).at(-1);
      if (scenario.confirmation) {
        expect(final).toBeTruthy();
        expect(final!.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
        expect(final!.data.user_pass).not.toBe(password);
      } else {
        expect(creation!.data.user_pass).toBe(password);
        expect(creation!.data.user_pass_is_hash).toBeUndefined();
      }

      // Give the real receiving API an empty account list for this user. Replay the
      // actual outgoing fields, then log in: the simulated peer cannot prove that.
      const administrator = await page.request.get('/wp-json/wp/v2/users/me', { headers: control.headers });
      const { id } = await administrator.json() as { id: number };
      const deleted = await page.request.delete(`/wp-json/wp/v2/users/${userId}?force=true&reassign=${id}`, { headers: control.headers });
      expect(deleted.ok()).toBeTruthy();
      userId = undefined;
      await context.close();
      const receiver = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      try {
        await receive(receiver.request, creation!);
        if (scenario.confirmation) {
          // Profile Builder initially created the account using a temporary password.
          const before = await receiver.newPage();
          expect(await login(before, username, password)).toBe(false);
          await receive(receiver.request, final!);
        }
        const received = await user();
        expect(received.ok()).toBeTruthy();
        userId = (await received.json() as { ID: number }).ID;
        const receivedLogin = await receiver.newPage();
        expect(await login(receivedLogin, username, password)).toBe(true);
      } finally {
        await receiver.close();
      }
    } finally {
      await context.close();
      await control.configure(false, false);
      if (userId) {
        const me = await page.request.get('/wp-json/wp/v2/users/me', { headers: control.headers });
        const { id } = await me.json() as { id: number };
        await page.request.delete(`/wp-json/wp/v2/users/${userId}?force=true&reassign=${id}`, { headers: control.headers });
      }
    }
  });
}

for (const outcome of ['username conflict', 'email conflict', 'unavailable'] as const) {
  test(`Profile Builder registration rejects a connected site ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const username = outcome === 'username conflict' ? 'wprus_test_dup' : `wprus_test_pb_${Date.now()}`;
    const email = outcome === 'email conflict' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    try {
      await control.configure(true, true);
      if (outcome === 'unavailable') await control.mode('timeout');
      const visitor = await context.newPage();
      await register(visitor, username, email);
      await expect(visitor.locator('.wppb-field-error')).toContainText(outcome === 'username conflict'
        ? 'This username is already in use.' : outcome === 'email conflict'
          ? 'This email address is already in use.' : 'We could not complete your registration right now. Please try again later.');
      expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      const peer = await control.peer();
      expect(peer.requests.filter(entry => entry.path === '/wprus/create/' && entry.data.username === username)).toHaveLength(0);
      if (username.startsWith('wprus_test_pb_')) {
        const mail = await page.request.get(`/wp-json/wprus-tests/v1/profile-builder-mail/${username}`, { headers: control.headers });
        expect(await mail.json()).toEqual([]);
      }
    } finally {
      await control.mode('normal');
      await control.configure(false, false);
      await context.close();
    }
  });
}

for (const outcome of ['available', 'conflict', 'unavailable'] as const) {
  test(`Profile Builder profile email change: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const username = `wprus_test_pb_${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const changedEmail = outcome === 'conflict' ? 'existing@example.test' : `changed_${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await control.configure(false, true);
      await register(visitor, username, originalEmail);
      await expect(visitor.locator('.wppb-success')).toBeVisible();
      expect(await login(visitor, username, password)).toBe(true);
      await visitor.goto('/wprus-test-pb-profile/');
      const form = visitor.locator('#wppb-edit-user');
      await expect(form.locator('#email')).toHaveValue(originalEmail);
      if (outcome === 'unavailable') await control.mode('timeout');
      await form.locator('#email').fill(changedEmail);
      await form.locator('#first_name').fill('Changed');
      await form.locator('[type="submit"]').click();
      if (outcome === 'available') {
        await expect(visitor.locator('.wppb-success')).toBeVisible();
      } else {
        await expect(visitor.locator('.wppb-field-error')).toContainText(outcome === 'conflict'
          ? 'This email address is already in use.' : 'We could not verify your new email address. Please try again later.');
      }
      const expectedEmail = outcome === 'available' ? changedEmail : originalEmail;
      const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await user.json()).toMatchObject({ user_email: expectedEmail });
      await visitor.goto('/wprus-test-pb-profile/');
      await expect(form.locator('#email')).toHaveValue(expectedEmail);
      await expect(form.locator('#first_name')).toHaveValue(outcome === 'available' ? 'Changed' : 'Profile');
      expect((await control.peer()).users[username]?.user_email).toBe(expectedEmail);
    } finally {
      await control.mode('normal');
      await control.configure(false, false);
      await context.close();
    }
  });
}
