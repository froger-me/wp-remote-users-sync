import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password, login } from '../../support/account-plugins';

type Form = { url: string; fields: Record<string, number> };

async function configure(page: Page, update = true) {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/ninja-forms', { headers: control.headers, data: { update } });
  expect(response.status(), await response.text()).toBe(200);
  return { control, forms: await response.json() as Record<string, Form> };
}

async function fill(page: Page, form: Form, values: Record<string, string>) {
  for (const [label, value] of Object.entries(values)) {
    await page.locator(`#nf-field-${form.fields[label]}`).fill(value);
  }
}

async function submit(page: Page, form: Form) {
  const response = page.waitForResponse(r => r.url().includes('admin-ajax.php') && r.request().postData()?.includes('nf_ajax_submit') === true);
  await page.locator(`#nf-field-${form.fields.Submit}`).click();
  const result = await response;
  expect(result.status()).toBe(200);
  return await result.json() as { errors?: Record<string, unknown> };
}

for (const outcome of ['available', 'username', 'email', 'unavailable', 'email username']) {
  test(`Ninja Forms User Management registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_nf_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : outcome === 'email username' ? 'wprus_test_email@example.test' : `${username}@example.test`;
    const form = forms[outcome === 'email username' ? 'email-register' : 'register'];
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(form.url);
      await fill(visitor, form, { 'First Name': 'Completed', 'Last Name': 'Account', Email: email, Password: password, 'Password Confirm': password });
      if (outcome !== 'email username') await fill(visitor, form, { Username: username });
      await submit(visitor, form);
      if (outcome === 'available') {
        await expect(visitor.locator('.nf-response-msg')).toContainText('successfully submitted');
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        expect(peer.requests.filter(r => r.path === '/wprus/create/' && r.data.username === username)).toHaveLength(1);
        const updates = peer.requests.filter(r => r.path === '/wprus/update/' && r.data.username === username);
        expect(updates.at(-1)?.data.first_name).toBe('Completed');
      } else {
        await expect(visitor.locator('.nf-error-msg').filter({ hasText: outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use' }).first()).toBeVisible();
        if (outcome !== 'email username') {
          expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
        }
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'email', 'unavailable', 'password only']) {
  test(`Ninja Forms User Management profile: ${outcome}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page);
    const username = `wprus_test_nf_${Date.now()}`;
    const email = `${username}@example.test`;
    const changed = outcome === 'email' ? 'existing@example.test' : `changed_${email}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await visitor.goto(forms.register.url);
      await fill(visitor, forms.register, { Username: username, Email: email, 'First Name': 'Original', 'Last Name': 'Account', Password: password, 'Password Confirm': password });
      await submit(visitor, forms.register);
      await expect(visitor.locator('.nf-response-msg')).toContainText('successfully submitted');
      await login(visitor, username);
      if (outcome === 'password only') await configure(page, false);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms.profile.url);
      const newPassword = outcome === 'password only' ? 'Accepted-Ninja-Password!42' : '';
      await fill(visitor, forms.profile, { Email: outcome === 'password only' ? email : changed, 'First Name': 'Edited', Password: newPassword, 'Password Confirm': newPassword });
      const result = await submit(visitor, forms.profile);
      if (outcome === 'available' || outcome === 'password only') {
        expect(Object.keys(result.errors ?? {})).toHaveLength(0);
        await expect(visitor.locator(`#nf-field-${forms.profile.fields.Submit}`)).toBeHidden();
      } else {
        await expect(visitor.locator('.nf-error-msg').filter({ hasText: outcome === 'unavailable' ? 'try again later' : 'email address is already in use' }).first()).toBeVisible();
      }
      const local = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await local.json()).toMatchObject({ user_email: outcome === 'available' ? changed : email });
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(outcome === 'available' ? changed : email);
      if (outcome === 'password only') {
        expect(peer.requests.filter(r => r.path === '/wprus/password/' && r.data.username === username).at(-1)?.data.user_pass).toBe(newPassword);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
