import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password, login } from '../../support/account-plugins';

async function configure(page: Page, data: Record<string, unknown> = {}) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/easy-digital-downloads', { headers: control.headers, data });
  expect(response.ok(), await response.text()).toBeTruthy();
  return { control, forms: await response.json() as Record<string, string> };
}

for (const formType of ['register', 'block_register', 'email_register']) {
  for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
    test(`EDD ${formType}: ${outcome}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page);
      const emailOnly = formType === 'email_register';
      const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_edd_${Date.now()}`;
      const email = outcome === 'email' ? 'existing@example.test' : outcome === 'username' && emailOnly ? 'wprus_test_email@example.test' : `${username}@example.test`;
      const account = emailOnly ? email : username;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      try {
        await visitor.goto(forms[formType]);
        const form = visitor.locator('form').filter({ has: visitor.locator('[name="edd_user_email"]') });
        const usernameField = form.locator('[name="edd_user_login"]');
        if (await usernameField.isVisible()) await usernameField.fill(username);
        await form.locator('[name="edd_user_email"]').fill(email);
        const passwordField = form.locator('[name="edd_user_pass"]');
        if (formType !== 'register') {
          await visitor.waitForFunction(() => typeof (window as unknown as { zxcvbn?: unknown }).zxcvbn === 'function');
          await expect(form.locator('.wp-generate-pw')).toBeVisible();
          await passwordField.fill('');
          await passwordField.pressSequentially(password);
          await passwordField.press('Tab');
        } else {
          await passwordField.fill(password);
        }
        const confirmation = form.locator('[name="edd_user_pass2"]');
        if (await confirmation.isVisible()) await confirmation.fill(password);
        if (outcome === 'unavailable') await control.mode('timeout');
        await form.locator('[type="submit"]').click();
        if (outcome === 'available') {
          await expect.poll(async () => (await control.peer()).users[account]?.user_email).toBe(email);
          expect((await control.peer()).requests.filter(r => r.path === '/wprus/create/' && r.data.username === account)).toHaveLength(1);
        } else {
          await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' && !emailOnly ? 'username is already in use' : 'email address is already in use');
          const lookup = await page.request.post('/wp-json/wprus-tests/v1/easy-digital-downloads', { headers: control.headers, data: { lookup: account } });
          expect(await lookup.json()).toMatchObject({ exists: false });
        }
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const mode of ['explicit', 'auto']) {
  for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
    test(`EDD ${mode} checkout account: ${outcome}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page, { mode });
      const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_edd_${Date.now()}`;
      const email = outcome === 'email' ? 'existing@example.test' : outcome === 'username' && mode === 'auto' ? 'wprus_test_email@example.test' : `${username}@example.test`;
      const account = mode === 'auto' ? email : username;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      try {
        await visitor.goto(`${forms.checkout}${forms.checkout.includes('?') ? '&' : '?'}edd_action=add_to_cart&download_id=${forms.download}`);
        const form = visitor.locator('#edd_purchase_form');
        await form.locator('[name="edd_email"]').fill(email);
        await form.locator('[name="edd_first"]').fill('Completed');
        await form.locator('[name="edd_last"]').fill('Member');
        if (mode === 'explicit') {
          await form.locator('[name="edd_user_login"]').fill(username);
          await form.locator('[name="edd_user_pass"]').fill(password);
          const confirm = form.locator('[name="edd_user_pass_confirm"], [name="edd_user_pass2"]');
          await confirm.fill(password);
        }
        if (outcome === 'unavailable') await control.mode('timeout');
        await form.locator('#edd-purchase-button').click();
        if (outcome === 'available') {
          await expect.poll(async () => (await control.peer()).users[account]?.user_email).toBe(email);
          const creates = (await control.peer()).requests.filter(r => r.path === '/wprus/create/' && r.data.username === account);
          expect(creates).toHaveLength(1);
          expect(creates[0].data.first_name).toBe('Completed');
        } else {
          await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' && mode === 'explicit' ? 'username is already in use' : 'email address is already in use');
          const lookup = await page.request.post('/wp-json/wprus-tests/v1/easy-digital-downloads', { headers: control.headers, data: { lookup: account } });
          expect(await lookup.json()).toMatchObject({ exists: false });
        }
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const outcome of ['available', 'email', 'unavailable']) {
  test(`EDD profile: ${outcome}`, async ({ page, browser, baseURL }) => {
    const username = `wprus_test_edd_${Date.now()}`;
    const email = `${username}@example.test`;
    const { control, forms } = await configure(page, { create: username });
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await login(visitor, username);
      await visitor.goto(forms.profile);
      const changed = outcome === 'email' ? 'existing@example.test' : `changed_${email}`;
      await visitor.locator('[name="edd_email"]').fill(changed);
      await visitor.locator('[name="edd_first_name"]').fill('Edited');
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.locator('[name="edd_profile_editor_submit"]').click();
      await expect(visitor.locator('body')).toContainText(outcome === 'available' ? 'Your profile has been edited successfully' : outcome === 'email' ? 'email address is already in use' : 'try again later');
      const lookup = await page.request.post('/wp-json/wprus-tests/v1/easy-digital-downloads', { headers: control.headers, data: { lookup: username } });
      expect(await lookup.json()).toMatchObject({ user_email: outcome === 'available' ? changed : email, first_name: outcome === 'available' ? 'Edited' : 'Original' });
      await expect.poll(async () => (await control.peer()).users[username]?.user_email).toBe(outcome === 'available' ? changed : email);
      if (outcome === 'available') expect((await control.peer()).requests.filter(r => r.path === '/wprus/update/' && r.data.username === username).at(-1)?.data.user_pass).toBeFalsy();
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const disableUpdate of [false, true]) {
  test(`EDD password change with Update ${!disableUpdate}`, async ({ page, browser, baseURL }) => {
    const username = `wprus_test_edd_${Date.now()}`;
    const { control, forms } = await configure(page, { create: username, disable_update: disableUpdate });
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await login(visitor, username);
      await visitor.goto(forms.profile);
      await visitor.locator('[name="edd_new_user_pass1"]').fill('Accepted-Edd-Password!42');
      await visitor.locator('[name="edd_new_user_pass2"]').fill('Mismatch');
      await visitor.locator('[name="edd_profile_editor_submit"]').click();
      await expect(visitor.locator('body')).toContainText('passwords you entered do not match');
      expect((await control.peer()).requests.filter(r => r.path === '/wprus/password/' && r.data.username === username)).toHaveLength(0);
      await visitor.locator('[name="edd_new_user_pass1"]').fill('Accepted-Edd-Password!42');
      await visitor.locator('[name="edd_new_user_pass2"]').fill('Accepted-Edd-Password!42');
      await visitor.locator('[name="edd_profile_editor_submit"]').click();
      await expect(visitor.locator('body')).toContainText('Your profile has been edited successfully');
      await expect.poll(async () => (await control.peer()).requests.some(r => r.path === '/wprus/password/' && r.data.username === username && r.data.user_pass === 'Accepted-Edd-Password!42')).toBe(true);
      const lookup = await page.request.post('/wp-json/wprus-tests/v1/easy-digital-downloads', { headers: control.headers, data: { lookup: username } });
      expect(await lookup.json()).toMatchObject({ password_matches: true });
    } finally {
      await context.close();
    }
  });
}
