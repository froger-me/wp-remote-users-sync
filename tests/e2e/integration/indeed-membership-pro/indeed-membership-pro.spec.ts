import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password, login } from '../../support/account-plugins';

async function configure(page: Page, update = true) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/indeed-membership-pro', { headers: control.headers, data: { update } });
  expect(response.status(), await response.text()).toBe(200);
  return { control, forms: await response.json() as Record<string, string> };
}

async function register(page: Page, url: string, username: string, email: string, short = false) {
  await page.goto(url);
  const form = page.locator('form').filter({ has: page.locator('[name=ihc_user_add_edit_nonce]') });
  await form.locator('[name=user_email]').fill(email);
  if (!short) {
    await form.locator('[name=user_login]').fill(username);
    await form.locator('[name=pass1]').fill(password);
    await form.locator('[name=pass2]').fill(password);
    if (await form.locator('[name=first_name]').isVisible()) await form.locator('[name=first_name]').fill('Completed');
  }
  await form.locator('[type=submit]').click();
  await page.waitForLoadState('load');
}

for (const short of [false, true]) {
  for (const outcome of ['available', 'username', 'email', 'unavailable']) {
    test(`Indeed Membership Pro ${short ? 'short' : 'normal'} registration: ${outcome}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page);
      const username = outcome === 'username' && !short ? 'wprus_test_dup' : `wprus_test_ih_${Date.now()}`;
      const email = outcome === 'email' ? 'existing@example.test' : outcome === 'username' && short ? 'wprus_test_email@example.test' : `${username}@example.test`;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      try {
        if (outcome === 'unavailable') await control.mode('timeout');
        await register(visitor, forms[short ? 'short' : 'register'], username, email, short);
        if (outcome === 'available') {
          await expect.poll(() => new URL(visitor.url()).pathname).toBe(new URL(forms.success).pathname);
          const peer = await control.peer();
          const savedUsername = short ? email : username;
          expect(peer.users[savedUsername]?.user_email).toBe(email);
          expect(peer.requests.filter(r => r.path === '/wprus/create/' && r.data.username === savedUsername)).toHaveLength(1);
        } else {
          await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' && !short ? 'username is already in use' : 'email address is already in use');
        }
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const outcome of ['available', 'email', 'unavailable', 'password']) {
  test(`Indeed Membership Pro member changes: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_ih_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms.register, username, email);
      await expect.poll(() => new URL(visitor.url()).pathname).toBe(new URL(forms.success).pathname);
      await login(visitor, username);
      if (outcome === 'password') {
        await configure(page, false);
        await visitor.goto(forms.password);
        await visitor.locator('[name=current_pass]').fill(password);
        await visitor.locator('[name=new_pass1]').fill('Accepted-Member-Password!42');
        await visitor.locator('[name=new_pass2]').fill('Accepted-Member-Password!42');
        await visitor.locator('#ihc_submit_change_pass_bttn').click();
        await expect(visitor.locator('body')).toContainText('Your password has been successfully changed');
        const peer = await control.peer();
        expect(peer.requests.filter(r => r.path === '/wprus/password/' && r.data.username === username).at(-1)?.data.user_pass).toBe('Accepted-Member-Password!42');
      } else {
        await visitor.goto(forms.profile);
        if (outcome === 'unavailable') await control.mode('timeout');
        const changed = outcome === 'email' ? 'existing@example.test' : `changed_${email}`;
        await visitor.locator('#edituser [name=user_email]').fill(changed);
        await visitor.locator('#edituser [name=first_name]').fill('Edited');
        const saved = visitor.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === new URL(forms.profile).pathname);
        await visitor.locator('#edituser [type=submit]').click();
        await saved;
        if (outcome !== 'available') await expect(visitor.locator('body')).toContainText(outcome === 'email' ? 'email address is already in use' : 'try again later');
        const response = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
        expect(await response.json()).toMatchObject({ user_email: outcome === 'available' ? changed : email });
        expect((await control.peer()).users[username]?.user_email).toBe(outcome === 'available' ? changed : email);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
