import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, login, password } from '../../support/account-plugins';

async function configure(page: Page, data = {}) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/user-registration', { headers: control.headers, data });
  expect(response.ok(), await response.text()).toBeTruthy();
  return { control, forms: await response.json() as Record<string, string> };
}

async function register(page: Page, url: string, username: string, email: string) {
  await page.goto(url);
  const form = page.locator('form.register');
  const usernameField = form.locator('[name="user_login"]');
  if (await usernameField.count()) await usernameField.fill(username);
  await form.locator('[name="user_email"]').fill(email);
  await form.locator('[name="user_pass"]').fill(password);
  await form.locator('[name="user_confirm_password"]').fill(password);
  await form.locator('[name="first_name"]').fill('Completed');
  const response = page.waitForResponse(response => response.url().includes('admin-ajax.php') && response.request().postData()?.includes('user_registration_user_form_submit') === true);
  await form.locator('[type="submit"]').click();
  return (await (await response).json()) as { success: boolean; data: { message?: string } };
}

async function state(page: Page, headers: Record<string, string>, username: string) {
  const response = await page.request.post('/wp-json/wprus-tests/v1/user-registration', { headers, data: { username } });
  expect(response.ok(), await response.text()).toBeTruthy();
  return await response.json();
}

for (const emailOnly of [false, true]) {
  for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
    test(`User Registration signup: ${outcome}, generated username ${emailOnly}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page);
      const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_ur_${Date.now()}`;
      const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      try {
        if (outcome === 'unavailable') await control.mode('timeout');
        const result = await register(await context.newPage(), forms[emailOnly ? 'email-only' : 'register'], username, email);
        expect(result.success).toBe(outcome === 'available');
        if (outcome === 'available') {
          const peer = await control.peer();
          expect(peer.users[username]?.user_email).toBe(email);
          expect(peer.requests.filter(request => request.path === '/wprus/create/' && request.data.username === username)).toHaveLength(1);
          expect(peer.requests.filter(request => request.path === '/wprus/update/' && request.data.username === username).at(-1)?.data.first_name).toBe('Completed');
        } else {
          expect(String(result.data.message)).toContain(outcome === 'unavailable' ? 'try again later' : (emailOnly || outcome === 'email' ? 'email address is already in use' : 'username is already in use'));
          expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
        }
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const ajax of [false, true]) {
  for (const outcome of ['available', 'email', 'unavailable'] as const) {
    test(`User Registration profile: ${outcome}, AJAX ${ajax}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page, { ajax });
      const username = `wprus_test_ur_${Date.now()}`;
      const email = `${username}@example.test`;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      try {
        expect((await register(visitor, forms.register, username, email)).success).toBe(true);
        await login(visitor, username);
        await visitor.goto(`${forms.account}edit-profile/?action=edit`);
        const form = visitor.locator('form.edit-profile');
        await form.locator('[name="user_registration_user_email"]').fill(outcome === 'email' ? 'existing@example.test' : `new-${email}`);
        await form.locator('[name="user_registration_first_name"]').fill('Changed');
        if (outcome === 'unavailable') await control.mode('timeout');
        await form.locator('[type="submit"]').click();
        await expect(visitor.locator('body')).toContainText(outcome === 'available' ? 'updated successfully' : outcome === 'unavailable' ? 'try again later' : 'already in use');
        expect(await state(page, control.headers, username)).toMatchObject({ first_name: outcome === 'available' ? 'Changed' : 'Completed', user_email: outcome === 'available' ? `new-${email}` : email });
        expect((await control.peer()).users[username]?.user_email).toBe(outcome === 'available' ? `new-${email}` : email);
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const update of [false, true]) {
  test(`User Registration password with Update ${update}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page, { update });
    const username = `wprus_test_ur_${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      expect((await register(visitor, forms.register, username, `${username}@example.test`)).success).toBe(true);
      await login(visitor, username);
      const before = (await control.peer()).requests.length;
      await visitor.goto(`${forms.account}edit-password/`);
      await visitor.locator('[name="password_current"]').fill(password);
      await visitor.locator('[name="password_1"]').fill('Changed-Account-Password-1843!');
      await visitor.locator('[name="password_2"]').fill('Changed-Account-Password-1843!');
      await visitor.locator('form').filter({ has: visitor.locator('[name="password_current"]') }).locator('[type="submit"]').click();
      await expect.poll(async () => (await control.peer()).requests.slice(before).filter(request => request.data.username === username && (request.path === '/wprus/password/' || request.path === '/wprus/update/')).length).toBeGreaterThan(0);
      const sent = (await control.peer()).requests.slice(before).filter(request => request.data.username === username && request.data.user_pass).at(-1);
      expect(sent?.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
    } finally {
      await context.close();
    }
  });
}

for (const conflict of [false, true]) {
  test(`User Registration confirmed email: conflict ${conflict}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page, { confirmation: true });
    const username = `wprus_test_ur_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      expect((await register(visitor, forms.register, username, email)).success).toBe(true);
      await login(visitor, username);
      await visitor.goto(`${forms.account}edit-profile/?action=edit`);
      const form = visitor.locator('form.edit-profile');
      await form.locator('[name="user_registration_user_email"]').fill(`new-${email}`);
      await form.locator('[type="submit"]').click();
      await expect(visitor.locator('body')).toContainText('confirmation email');
      const pending = await state(page, control.headers, username);
      expect(pending.user_email).toBe(email);
      expect(pending.pending_email).toBe(`new-${email}`);
      if (conflict) {
        const seeded = await page.request.post('/wp-json/wprus-tests/v1/user-registration', { headers: control.headers, data: { username, conflict: true } });
        expect(seeded.ok(), await seeded.text()).toBeTruthy();
      }
      await visitor.goto(pending.confirm_url);
      if (conflict) await expect(visitor.locator('body')).toContainText('already in use');
      expect(await state(page, control.headers, username)).toMatchObject({ user_email: conflict ? email : `new-${email}`, pending_email: conflict ? `new-${email}` : '' });
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['email', 'unavailable'] as const) {
  test(`User Registration imported account profile: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_ur_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      expect((await register(visitor, forms.register, username, email)).success).toBe(true);
      await login(visitor, username);
      const imported = await page.request.post('/wp-json/wprus-tests/v1/user-registration', { headers: control.headers, data: { username, basic: true } });
      expect(imported.ok(), await imported.text()).toBeTruthy();
      await visitor.goto(`${forms.account}edit-profile/?action=edit`);
      const form = visitor.locator('form.edit-profile');
      await form.locator('[name="user_registration_user_email"]').fill(outcome === 'email' ? 'existing@example.test' : `new-${email}`);
      await form.locator('[name="user_registration_first_name"]').fill('Changed');
      if (outcome === 'unavailable') await control.mode('timeout');
      await form.locator('[type="submit"]').click();
      await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : 'already in use');
      expect(await state(page, control.headers, username)).toMatchObject({ first_name: 'Completed', user_email: email, pending_email: '' });
      expect((await control.peer()).users[username]?.user_email).toBe(email);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
