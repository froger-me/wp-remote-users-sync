import { expect } from '../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import fs from 'node:fs/promises';

export const password = 'Chosen-Account-Password-1843!';
export type Plugin = 'tml' | 'um' | 'gf';
export type Forms = Record<string, string>;
export type Peer = { users: Record<string, { user_email: string }>; requests: Array<{ path: string; data: Record<string, unknown> }> };

export async function controls(page: Page) {
  const file = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!file) throw new Error('The browser-test secret file is missing.');
  const { token } = JSON.parse(await fs.readFile(file, 'utf8')) as { token: string };
  const nonce = (await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
  const headers = { 'X-WPRUS-Test-Token': token, 'X-WP-Nonce': nonce };
  return {
    headers,
    configure: async (update = true, activation = false, emailRegistration = false) => {
      const response = await page.request.post('/wp-json/wprus-tests/v1/account-plugins', { headers, data: { update, activation, emailRegistration } });
      expect(response.status(), await response.text()).toBe(200);
      return await response.json() as Forms;
    },
    peer: async () => {
      const response = await page.request.get('/wp-json/wprus-tests/v1/peer', { headers });
      expect(response.ok()).toBeTruthy();
      return await response.json() as Peer;
    },
    mode: async (mode: string) => {
      const response = await page.request.post('/wp-admin/admin-ajax.php', { headers, form: { action: 'wprus_tests_peer_mode', mode } });
      expect(await response.json()).toMatchObject({ success: true });
    },
  };
}

export async function register(page: Page, forms: Forms, plugin: Plugin, username: string, email: string) {
  await page.goto(forms[plugin === 'gf' ? 'gf-create' : `${plugin}-register`]);
  if (plugin === 'gf') {
    const form = page.locator('.gform_wrapper form');
    await form.locator('[name="input_1"]').fill(username);
    await form.locator('[name="input_2"]').fill(email);
    await form.locator('[name="input_3"]').fill('Completed');
    await form.locator('[name="input_4"]').fill(password);
    await form.locator('[name="input_4_2"]').fill(password);
    await form.locator('[type="submit"]').click();
  } else if (plugin === 'um') {
    const form = page.locator('.um-register form');
    await form.locator('[name^="user_login-"]').fill(username);
    await form.locator('[name^="user_email-"]').fill(email);
    await form.locator('[name^="user_password-"]').fill(password);
    await form.locator('[name^="confirm_user_password-"]').fill(password);
    await form.locator('[type="submit"]').click();
  } else {
    const form = page.locator('.tml-register form');
    const usernameField = form.locator('[name="user_login"]');
    if (await usernameField.isVisible()) await usernameField.fill(username);
    await form.locator('[name="user_email"]').fill(email);
    await form.locator('[name="user_pass1"]').fill(password);
    await form.locator('[type="submit"]').click();
  }
}

export async function login(page: Page, username: string) {
  await page.goto('/wp-login.php');
  const usernameField = page.locator('#user_login');
  await expect(await usernameField.inputValue() ? page.locator('#user_pass') : usernameField).toBeFocused();
  await page.locator('#user_login').fill(username);
  await page.locator('#user_pass').fill(password);
  await page.locator('#wp-submit').click();
  await expect.poll(async () => (await page.context().cookies()).some(cookie => cookie.name.startsWith('wordpress_logged_in'))).toBe(true);
}

