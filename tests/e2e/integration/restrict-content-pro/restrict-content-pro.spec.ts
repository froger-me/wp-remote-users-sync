import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password } from '../../support/account-plugins';

async function configure(page: Page, update = true) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/restrict-content-pro', { headers: control.headers, data: { update } });
  expect(response.status(), await response.text()).toBe(200);
  return { control, forms: await response.json() as Record<string, string> };
}

async function register(page: Page, forms: Record<string, string>, username: string, email: string) {
  await page.goto(forms.register);
  const form = page.locator('#rcp_registration_form');
  await form.locator('[name="rcp_user_login"]').fill(username);
  await form.locator('[name="rcp_user_email"]').fill(email);
  await form.locator('[name="rcp_user_first"]').fill('Completed');
  await form.locator('[name="rcp_user_last"]').fill('Member');
  await form.locator('[name="rcp_user_pass"]').fill(password);
  await form.locator('[name="rcp_user_pass_confirm"]').fill(password);
  await form.locator('#rcp_submit').click();
}

for (const outcome of ['available', 'username', 'email', 'unavailable']) {
  test(`Restrict Content Pro registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page, false);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_rcp_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, forms, username, email);
      if (outcome === 'available') {
        await expect(visitor).toHaveURL(forms.success);
        const peer = await control.peer();
        const creations = peer.requests.filter(request => request.path === '/wprus/create/' && request.data.username === username);
        expect(creations).toHaveLength(1);
        expect(creations[0].data).toMatchObject({ user_pass: password, first_name: 'Completed', last_name: 'Member', user_email: email });
        expect(peer.users[username]?.user_email).toBe(email);
      } else {
        await expect(visitor.locator('.rcp_error').first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'conflict', 'unavailable']) {
  test(`Restrict Content Pro profile email: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_rcp_${Date.now()}`;
    const email = `${username}@example.test`;
    const changed = outcome === 'conflict' ? 'existing@example.test' : `changed_${email}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, username, email);
      await expect(visitor).toHaveURL(forms.success);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms.profile);
      await visitor.locator('#rcp_email').fill(changed);
      await visitor.locator('#rcp_first_name').fill('Edited');
      await visitor.locator('#rcp_profile_editor_submit').click();
      if (outcome === 'available') {
        await expect(visitor).toHaveURL(/rcp-message=profile-updated/);
      } else {
        await expect(visitor.locator('.rcp_error').first()).toContainText(outcome === 'conflict' ? 'email address is already in use' : 'try again later');
      }
      const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await user.json()).toMatchObject({ user_email: outcome === 'available' ? changed : email });
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(outcome === 'available' ? changed : email);
      if (outcome === 'available') {
        expect(peer.requests.filter(request => request.path === '/wprus/update/' && request.data.username === username).at(-1)?.data.first_name).toBe('Edited');
      }
      expect(peer.requests.filter(request => request.path === '/wprus/create/' && request.data.username === username)).toHaveLength(1);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const source of ['profile', 'password']) {
  test(`Restrict Content Pro ${source === 'profile' ? 'profile password' : 'password reset'} with account updates disabled`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page, false);
    const username = `wprus_test_rcp_${Date.now()}`;
    const changed = 'Changed-Account-Password-1843!';
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, username, `${username}@example.test`);
      await expect(visitor).toHaveURL(forms.success);
      await visitor.goto(forms[source]);
      if (source === 'profile') {
        await visitor.locator('#rcp_new_user_pass1').fill(changed);
        await visitor.locator('#rcp_new_user_pass2').fill(changed);
        await visitor.locator('#rcp_profile_editor_submit').click();
        await expect(visitor).toHaveURL(/rcp-message=profile-updated/);
      } else {
        await visitor.locator('[name="rcp_user_pass"]').fill(changed);
        await visitor.locator('[name="rcp_user_pass_confirm"]').fill(changed);
        await visitor.locator('#rcp_password_submit').click();
        await expect(visitor).toHaveURL(/password-reset=true/);
      }
      const sent = (await control.peer()).requests.filter(request => request.path === '/wprus/password/' && request.data.username === username);
      expect(sent.at(-1)?.data.user_pass).toBe(changed);
    } finally {
      await context.close();
    }
  });
}
