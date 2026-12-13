import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password, login } from '../../support/account-plugins';

type Forms = { registration: string; first: number; last: number; nickname: number };
type Account = { ID: number; email: string; activation: string; settings: string; verification: string };

async function configure(page: Page, update = true) {
  const control = await controls(page);
  const query = async (data: Record<string, unknown>) => {
    const response = await page.request.post('/wp-json/wprus-tests/v1/buddyboss', { headers: control.headers, data });
    expect(response.status(), await response.text()).toBe(200);
    return await response.json();
  };
  return { control, forms: await query({ update }) as Forms, lookup: async (username: string) => await query({ username }) as Account };
}

async function signup(page: Page, forms: Forms, username: string, email: string) {
  await page.goto(forms.registration);
  const form = page.locator('#signup-form, #signup_form');
  await expect(form).toBeVisible();
  await form.locator('[name=signup_email]').fill(email);
  const confirmEmail = form.locator('[name=signup_email_confirm]');
  if (await confirmEmail.isVisible()) await confirmEmail.fill(email);
  await form.locator('[name=signup_password]').fill(password);
  const confirmPassword = form.locator('[name=signup_password_confirm]');
  if (await confirmPassword.isVisible()) await confirmPassword.fill(password);
  await form.locator(`#field_${forms.first}`).fill('Completed');
  if (await form.locator(`#field_${forms.last}`).isVisible()) await form.locator(`#field_${forms.last}`).fill('Member');
  await form.locator(`#field_${forms.nickname}`).fill(username);
  await Promise.all([
    page.waitForResponse(response => response.request().isNavigationRequest() && response.request().method() === 'POST'),
    form.locator('[type=submit]').click(),
  ]);
  await page.waitForLoadState('domcontentloaded');
}

for (const outcome of ['available', 'username', 'email', 'unavailable']) {
  test(`BuddyBoss Platform signup: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms, lookup } = await configure(page);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprustestbb${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await signup(visitor, forms, username, email);
      if (outcome === 'available') {
        const account = await lookup(username);
        expect(account.ID).toBeGreaterThan(0);
        expect(account.activation).toContain('key=');
        expect((await control.peer()).requests.filter(r => r.path === '/wprus/create/' && r.data.username === username)).toHaveLength(0);
      } else {
        await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'email', 'unavailable', 'password']) {
  test(`BuddyBoss Platform account changes: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms, lookup } = await configure(page);
    const username = `wprustestbb${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await signup(visitor, forms, username, email);
      const pending = await lookup(username);
      await visitor.goto(pending.activation);
      expect((await lookup(username)).ID).toBe(pending.ID);
      await login(visitor, username);
      if (outcome === 'password') await configure(page, false);
      const account = await lookup(username);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(account.settings);
      const form = visitor.locator('#settings-form');
      await form.locator('#pwd').fill(password);
      await form.locator('#email').fill(outcome === 'email' ? 'existing@example.test' : outcome === 'password' ? email : `changed-${email}`);
      if (outcome === 'password') {
        await form.locator('#pass1').fill('Accepted-BuddyBoss-Password!42');
        await form.locator('#pass2').fill('Accepted-BuddyBoss-Password!42');
      }
      await Promise.all([
        visitor.waitForResponse(response => response.request().isNavigationRequest() && response.request().method() === 'POST'),
        form.locator('[type=submit]').click(),
      ]);
      await visitor.waitForLoadState('domcontentloaded');
      const saved = await lookup(username);
      expect(saved.email).toBe(email);
      if (outcome === 'available') {
        expect(saved.verification).not.toBe('');
        await visitor.goto(saved.verification);
        expect((await lookup(username)).email).toBe(`changed-${email}`);
        expect((await control.peer()).users[username]?.user_email).toBe(`changed-${email}`);
      } else if (outcome === 'password') {
        const peer = await control.peer();
        expect(peer.requests.filter(r => r.path === '/wprus/password/' && r.data.username === username).at(-1)?.data.user_pass).toBe('Accepted-BuddyBoss-Password!42');
      } else {
        expect(saved.verification).toBe('');
        await expect(visitor.locator('body')).toContainText(outcome === 'email' ? 'email address is already in use' : 'try again later');
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
