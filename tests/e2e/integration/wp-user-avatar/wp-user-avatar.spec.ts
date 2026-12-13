import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, login, password } from '../../support/account-plugins';

async function register(page: Page, username: string, email: string) {
  await page.goto('/wprus-test-pp-registration/');
  const form = page.locator('form[data-pp-form-submit="signup"]');
  await form.locator('[name="reg_username"]').fill(username);
  await form.locator('[name="reg_email"]').fill(email);
  await form.locator('[name="reg_first_name"]').fill('Completed');
  await form.locator('[name="reg_password"]').fill(password);
  await form.locator('[type="submit"]').click();
  await expect(page.locator('.profilepress-reg-status')).toBeVisible();
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`ProfilePress registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const setup = await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { update: true, emailOnly: false } });
    expect(setup.status(), await setup.text()).toBe(200);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_pp_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, username, email);
      if (outcome === 'available') {
        await expect(visitor.locator('.profilepress-reg-status')).toContainText('successful');
        expect((await control.peer()).users[username]?.user_email).toBe(email);
        const requests = (await control.peer()).requests.filter(request => request.data.username === username);
        expect(requests.filter(request => request.path === '/wprus/create/')).toHaveLength(1);
        expect(requests.filter(request => request.path === '/wprus/update/').at(-1)?.data.first_name).toBe('Completed');
      } else {
        await expect(visitor.locator('.profilepress-reg-status')).toContainText(outcome === 'unavailable' ? 'try again later' : 'already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'email', 'unavailable'] as const) {
  test(`ProfilePress profile email: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { update: true, emailOnly: false } });
    const username = `wprus_test_pp_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, username, email);
      await login(visitor, username);
      await visitor.goto('/wprus-test-pp-edit-profile/');
      if (outcome === 'unavailable') await control.mode('timeout');
      const form = visitor.locator('form').filter({ has: visitor.locator('[name="eup_email"]') });
      await form.locator('[name="eup_email"]').fill(outcome === 'email' ? 'existing@example.test' : `new-${email}`);
      await form.locator('[name="eup_first_name"]').fill('Changed');
      await form.locator('[type="submit"]').click();
      await expect(visitor.locator('.profilepress-edit-profile-status')).toContainText(outcome === 'available' ? 'successfully' : outcome === 'unavailable' ? 'try again later' : 'already in use');
      const state = await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { username, update: true } });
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
  test(`ProfilePress profile password: Update ${settings.update}, Password ${settings.password}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { ...settings, emailOnly: false } });
    const username = `wprus_test_pp_${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, username, `${username}@example.test`);
      await login(visitor, username);
      const before = (await control.peer()).requests.length;
      await visitor.goto('/wprus-test-pp-edit-profile/');
      const form = visitor.locator('form').filter({ has: visitor.locator('[name="eup_email"]') });
      await form.locator('[name="eup_password"]').fill('Changed-Profile-Password!42');
      await form.locator('[name="eup_password2"]').fill('Changed-Profile-Password!42');
      await form.locator('[type="submit"]').click();
      await expect(visitor.locator('.profilepress-edit-profile-status')).toContainText('successfully');
      const requests = (await control.peer()).requests.slice(before).filter(request => request.data.username === username);
      const passwords = requests.filter(request => request.path === '/wprus/password/');
      expect(passwords).toHaveLength(settings.password ? 1 : 0);
      if (settings.password) expect(passwords[0].data.user_pass).toBe('Changed-Profile-Password!42');
      else expect(requests.every(request => request.data.user_pass === undefined)).toBe(true);
    } finally {
      await context.close();
    }
  });
}


test('ProfilePress reset link sends Password while Update is disabled', async ({ page, browser, baseURL }) => {
  const control = await controls(page);
  await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { update: false, emailOnly: false } });
  const username = `wprus_test_pp_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await register(visitor, username, `${username}@example.test`);
    const link = await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { username, reset: true, update: false } });
    expect(link.status(), await link.text()).toBe(200);
    const { url } = await link.json() as { url: string };
    await visitor.goto(url);
    const form = visitor.locator('form').filter({ has: visitor.locator('[name="password1"]') });
    await form.locator('[name="password1"]').fill('Reset-Integration-Password!42');
    await form.locator('[name="password2"]').fill('Reset-Integration-Password!42');
    await form.locator('[type="submit"]').click();
    await expect.poll(async () => (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/').length).toBe(1);
    const sent = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/');
    expect(sent).toHaveLength(1);
    expect(sent[0].data.user_pass).toBe('Reset-Integration-Password!42');
  } finally {
    await context.close();
  }
});


test('ProfilePress account password sends Password while Update is disabled', async ({ page, browser, baseURL }) => {
  const control = await controls(page);
  await page.request.post('/wp-json/wprus-tests/v1/profilepress', { headers: control.headers, data: { update: false, emailOnly: false } });
  const username = `wprus_test_pp_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await register(visitor, username, `${username}@example.test`);
    await login(visitor, username);
    await visitor.goto('/wprus-test-pp-account/?change-password=1');
    const form = visitor.locator('#ppmyac-form-changePassword');
    await form.locator('[name="password_current"]').fill(password);
    await form.locator('[name="password_new"]').fill('Changed-Account-Password!42');
    await form.locator('[name="password_confirm_new"]').fill('Changed-Account-Password!42');
    await form.locator('[type="submit"]').click();
    await expect.poll(async () => (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/').length).toBe(1);
    const sent = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/');
    expect(sent).toHaveLength(1);
    expect(sent[0].data.user_pass).toBe('Changed-Account-Password!42');
  } finally {
    await context.close();
  }
});
