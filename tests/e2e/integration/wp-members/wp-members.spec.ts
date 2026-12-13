import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, login, password } from '../../support/account-plugins';

async function register(page: Page, username: string, email: string) {
  await page.goto('/wprus-test-wpm-register/');
  const form = page.locator('form').filter({ has: page.locator('[name="username"]') });
  await form.locator('[name="username"]').fill(username);
  await form.locator('[name="user_email"]').fill(email);
  await form.locator('[name="first_name"]').fill('Completed');
  await form.locator('[name="password"]').fill(password);
  await form.locator('[name="confirm_password"]').fill(password);
  await form.locator('[type="submit"]').click();
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`WP-Members registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const setup = await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { update: true, emailOnly: false } });
    expect(setup.status(), await setup.text()).toBe(200);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_wpm_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, username, email);
      if (outcome === 'available') {
        await expect(visitor.locator('.wpmem_msg')).toContainText('successful');
        expect((await control.peer()).users[username]?.user_email).toBe(email);
        const requests = (await control.peer()).requests.filter(request => request.data.username === username);
        expect(requests.filter(request => request.path === '/wprus/create/')).toHaveLength(1);
        expect(requests.filter(request => request.path === '/wprus/update/').at(-1)?.data.first_name).toBe('Completed');
      } else {
        await expect(visitor.locator('.wpmem_msg')).toContainText(outcome === 'unavailable' ? 'try again later' : 'already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'email', 'unavailable'] as const) {
  test(`WP-Members profile email: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { update: true, emailOnly: false } });
    const username = `wprus_test_wpm_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, username, email);
      await login(visitor, username);
      await visitor.goto('/wprus-test-wpm-profile/?a=edit');
      if (outcome === 'unavailable') await control.mode('timeout');
      const form = visitor.locator('form').filter({ has: visitor.locator('[name="user_email"]') });
      await form.locator('[name="user_email"]').fill(outcome === 'email' ? 'existing@example.test' : `new-${email}`);
      await form.locator('[name="first_name"]').fill('Changed');
      await form.locator('[type="submit"]').click();
      if (outcome !== 'available') await expect(visitor.locator('.wpmem_msg')).toContainText(outcome === 'unavailable' ? 'try again later' : 'already in use');
      const state = await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { username, update: true } });
      expect(await state.json()).toMatchObject({ first_name: outcome === 'available' ? 'Changed' : 'Completed', user_email: outcome === 'available' ? `new-${email}` : email });
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(outcome === 'available' ? `new-${email}` : email);
      expect(peer.requests.filter(request => request.path === '/wprus/create/' && request.data.username === username)).toHaveLength(1);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const settings of [{ update: false, password: true }, { update: true, password: true }, { update: true, password: false }]) {
  test(`WP-Members profile password: Update ${settings.update}, Password ${settings.password}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { ...settings, emailOnly: false } });
    const username = `wprus_test_wpm_${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, username, `${username}@example.test`);
      await login(visitor, username);
      const before = (await control.peer()).requests.length;
      await visitor.goto('/wprus-test-wpm-profile/?a=pwdchange');
      const form = visitor.locator('form').filter({ has: visitor.locator('[name="pass1"]') });
      await form.locator('[name="pass1"]').fill('Changed-Members-Password!42');
      await form.locator('[name="pass2"]').fill('Changed-Members-Password!42');
      await form.locator('[type="submit"]').click();
      const requests = (await control.peer()).requests.slice(before).filter(request => request.data.username === username);
      const passwords = requests.filter(request => request.path === '/wprus/password/');
      expect(passwords).toHaveLength(settings.password ? 1 : 0);
      if (settings.password) expect(passwords[0].data.user_pass).toBe('Changed-Members-Password!42');
      else expect(requests.every(request => request.data.user_pass === undefined)).toBe(true);
    } finally {
      await context.close();
    }
  });
}


test('WP-Members reset link sends Password while Update is disabled', async ({ page, browser, baseURL }) => {
  const control = await controls(page);
  await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { update: false, emailOnly: false } });
  const username = `wprus_test_wpm_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await register(visitor, username, `${username}@example.test`);
    const link = await page.request.post('/wp-json/wprus-tests/v1/wp-members', { headers: control.headers, data: { username, reset: true, update: false } });
    expect(link.status(), await link.text()).toBe(200);
    const { url } = await link.json() as { url: string };
    await visitor.goto(url);
    const form = visitor.locator('form').filter({ has: visitor.locator('[name="pass1"]') });
    await form.locator('[name="pass1"]').fill('Reset-Integration-Password!42');
    await form.locator('[name="pass2"]').fill('Reset-Integration-Password!42');
    await form.locator('[type="submit"]').click();
    const sent = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/');
    expect(sent).toHaveLength(1);
    expect(sent[0].data.user_pass).toBe('Reset-Integration-Password!42');
  } finally {
    await context.close();
  }
});
