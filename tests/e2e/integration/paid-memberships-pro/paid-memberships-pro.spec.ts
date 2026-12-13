import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password } from '../../support/account-plugins';

async function configure(page: Page, update = true) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/paid-memberships-pro', { headers: control.headers, data: { update } });
  expect(response.status(), await response.text()).toBe(200);
  return { control, forms: await response.json() as Record<string, string> };
}

async function checkout(page: Page, url: string, username: string, email: string) {
  await page.goto(url);
  await page.locator('#username').fill(username);
  await page.locator('#password').fill(password);
  await page.locator('#password2').fill(password);
  await page.locator('#bemail').fill(email);
  if (await page.locator('#bconfirmemail').isVisible()) await page.locator('#bconfirmemail').fill(email);
  for (const [field, value] of [['bfirstname', 'Completed'], ['blastname', 'Member'], ['test_note', 'Original field']]) {
    if (await page.locator(`#${field}`).isVisible()) await page.locator(`#${field}`).fill(value);
  }
  await page.locator('#pmpro_btn-submit').click();
  await page.waitForLoadState('load');
}

for (const outcome of ['available', 'username', 'email', 'unavailable']) {
  test(`Paid Memberships Pro checkout: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_pm_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await checkout(visitor, forms.checkout, username, email);
      if (outcome === 'available') {
        await expect.poll(() => new URL(visitor.url()).pathname).toBe(new URL(forms.confirmation).pathname);
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        expect(peer.requests.filter(r => r.path === '/wprus/create/' && r.data.username === username)).toHaveLength(1);
        expect(peer.requests.filter(r => r.path === '/wprus/update/' && r.data.username === username).at(-1)?.data.username).toBe(username);
      } else {
        await expect(visitor.locator('.pmpro_error').first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'email', 'unavailable']) {
  test(`Paid Memberships Pro profile: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_pm_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await checkout(visitor, forms.checkout, username, email);
      await visitor.goto(forms.member_profile_edit);
      if (outcome === 'unavailable') await control.mode('timeout');
      const changed = outcome === 'email' ? 'existing@example.test' : `changed_${email}`;
      await visitor.locator('#user_email').fill(changed);
      await visitor.locator('#first_name').fill('Edited');
      await visitor.locator('#display_name').fill('Edited Member');
      await visitor.locator('#test_note').fill('Accepted field');
      await visitor.locator('#member-profile-edit [type=submit]').click();
      await expect(visitor.locator('.pmpro_message').first()).toContainText(outcome === 'available' ? 'Your profile has been updated' : outcome === 'email' ? 'email address is already in use' : 'try again later');
      const response = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await response.json()).toMatchObject({ user_email: outcome === 'available' ? changed : email, test_note: outcome === 'available' ? 'Accepted field' : 'Original field' });
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(outcome === 'available' ? changed : email);
      if (outcome === 'available') {
        const update = peer.requests.filter(r => r.path === '/wprus/update/' && r.data.username === username).at(-1)?.data;
        expect(update?.first_name).toBe('Edited');
        expect(update?.user_pass).toBeFalsy();
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const update of [true, false]) {
  test(`Paid Memberships Pro password change with Update ${update ? 'enabled' : 'disabled'}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_pm_${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    const accepted = 'Accepted-Member-Password!42';
    try {
      await checkout(visitor, forms.checkout, username, `${username}@example.test`);
      await configure(page, update);
      await visitor.goto(`${forms.member_profile_edit}${forms.member_profile_edit.includes('?') ? '&' : '?'}view=change-password`);
      await visitor.locator('#password_current').fill('Wrong password');
      await visitor.waitForFunction(() => typeof (window as unknown as { zxcvbn?: unknown }).zxcvbn === 'function');
      await visitor.locator('#pass1').pressSequentially(accepted);
      await visitor.locator('#pass2').fill(accepted);
      await visitor.locator('#change-password [type=submit]').click();
      await expect(visitor.locator('.pmpro_error').first()).toContainText('current password is incorrect');
      let peer = await control.peer();
      expect(peer.requests.filter(r => r.path === '/wprus/password/' && r.data.username === username && r.data.user_pass === accepted)).toHaveLength(0);
      await visitor.locator('#password_current').fill(password);
      await visitor.waitForFunction(() => typeof (window as unknown as { zxcvbn?: unknown }).zxcvbn === 'function');
      await visitor.locator('#pass1').pressSequentially(accepted);
      await visitor.locator('#pass2').fill(accepted);
      await visitor.locator('#change-password [type=submit]').click();
      await expect(visitor.locator('.pmpro_success').first()).toContainText('Your password has been updated');
      peer = await control.peer();
      expect(peer.requests.filter(r => r.path === '/wprus/password/' && r.data.username === username).at(-1)?.data.user_pass).toBe(accepted);
    } finally {
      await context.close();
    }
  });
}
