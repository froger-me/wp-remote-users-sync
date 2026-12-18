import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password, login } from '../../support/account-plugins';

async function configure(page: Page, update = false, resetFor = '') {
  const control = await controls(page);
  const response = await page.request.post('/wp-json/wprus-tests/v1/restrict-content-legacy', { headers: control.headers, data: { update, reset_for: resetFor } });
  expect(response.ok(), await response.text()).toBeTruthy();
  return { control, forms: await response.json() as Record<string, string> };
}

async function fillRegistration(page: Page, url: string, username: string, email: string) {
  await page.goto(url);
  const form = page.locator('#rc_registration_form');
  await form.locator('[name="rc_user_login"]').fill(username);
  await form.locator('[name="rc_user_email"]').fill(email);
  await form.locator('[name="rc_user_first"]').fill('Completed');
  await form.locator('[name="rc_user_last"]').fill('Member');
  await form.locator('[name="rc_user_pass"]').fill(password);
  await form.locator('[name="rc_user_pass_confirm"]').fill(password);
  return form;
}

for (const ajax of [false, true]) {
  for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
    test(`Restrict Content legacy ${ajax ? 'AJAX' : 'regular'} registration: ${outcome}`, async ({ page, browser, baseURL }) => {
      const { control, forms } = await configure(page);
      const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_rc_${Date.now()}`;
      const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
      const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
      const visitor = await context.newPage();
      try {
        const form = await fillRegistration(visitor, forms.register, username, email);
        if (outcome === 'unavailable') await control.mode('timeout');
        if (ajax) {
          const fields = await form.evaluate(node => Object.fromEntries(new FormData(node as HTMLFormElement))) as Record<string, string>;
          const response = await visitor.request.post('/wp-admin/admin-ajax.php', { form: { ...fields, action: 'rc_process_registration_form', rc_ajax_registration: 'true' } });
          const body = await response.json();
          expect(body.success).toBe(outcome === 'available');
          if (outcome !== 'available') expect(body.data.errors).toContain(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        } else {
          await form.locator('[type="submit"]').click();
          if (outcome === 'available') await expect(visitor).toHaveURL(forms.success);
          else await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        }
        if (outcome === 'available') {
          await expect.poll(async () => (await control.peer()).users[username]?.user_email).toBe(email);
          const creates = (await control.peer()).requests.filter(r => r.path === '/wprus/create/' && r.data.username === username);
          expect(creates).toHaveLength(1);
          expect(creates[0].data).toMatchObject({ first_name: 'Completed', last_name: 'Member', user_pass: password });
        } else {
          expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
        }
      } finally {
        await control.mode('normal');
        await context.close();
      }
    });
  }
}

for (const update of [false, true]) {
  test(`Restrict Content legacy password reset with Update ${update}`, async ({ page, browser, baseURL }) => {
    const { control, forms } = await configure(page, update);
    const username = `wprus_test_rc_${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      const registration = await fillRegistration(visitor, forms.register, username, `${username}@example.test`);
      await registration.locator('[type="submit"]').click();
      await expect(visitor).toHaveURL(forms.success);
      const { forms: reset } = await configure(page, update, username);
      await context.clearCookies();
      await visitor.goto(reset.reset);
      await visitor.locator('[name="rc_user_pass"]').fill('Accepted-Legacy-Password!42');
      await visitor.locator('[name="rc_user_pass_confirm"]').fill('Mismatch');
      await visitor.locator('#rc_password_submit').click();
      await expect(visitor.locator('body')).toContainText('Passwords do not match');
      expect((await control.peer()).requests.filter(r => r.path === '/wprus/password/' && r.data.username === username)).toHaveLength(0);
      // The older form reads its reset key from the link when it renders again.
      await visitor.goto(reset.reset);
      await visitor.locator('[name="rc_user_pass"]').fill('Accepted-Legacy-Password!42');
      await visitor.locator('[name="rc_user_pass_confirm"]').fill('Accepted-Legacy-Password!42');
      await visitor.locator('#rc_password_submit').click();
      await expect(visitor).toHaveURL(/password-reset=true/);
      await expect.poll(async () => (await control.peer()).requests.some(r => r.path === '/wprus/password/' && r.data.username === username && r.data.user_pass === 'Accepted-Legacy-Password!42')).toBe(true);
    } finally {
      await context.close();
    }
  });
}

test('Restrict Content legacy registration requires its nonce', async ({ page, browser, baseURL }) => {
  const { control, forms } = await configure(page);
  const username = `wprus_test_rc_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    const form = await fillRegistration(visitor, forms.register, username, `${username}@example.test`);
    const fields = await form.evaluate(node => Object.fromEntries(new FormData(node as HTMLFormElement))) as Record<string, string>;
    await visitor.request.post(forms.register, { form: { ...fields, rc_register_nonce: 'invalid' } });
    expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
    expect((await control.peer()).requests.some(r => r.path === '/wprus/identity/' && r.data.username === username)).toBe(false);
  } finally {
    await context.close();
  }
});

test('Restrict Content legacy password reset requires a valid key', async ({ page, browser, baseURL }) => {
  const { control, forms } = await configure(page);
  const username = `wprus_test_rc_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    const registration = await fillRegistration(visitor, forms.register, username, `${username}@example.test`);
    await registration.locator('[type="submit"]').click();
    await expect(visitor).toHaveURL(forms.success);
    const { forms: reset } = await configure(page, false, username);
    const url = new URL(reset.reset);
    url.searchParams.set('key', 'invalid-key');
    await context.clearCookies();
    await visitor.goto(url.toString());
    await visitor.locator('[name="rc_user_pass"]').fill('Rejected-Legacy-Password!42');
    await visitor.locator('[name="rc_user_pass_confirm"]').fill('Rejected-Legacy-Password!42');
    await visitor.locator('#rc_password_submit').click();
    await expect(visitor).not.toHaveURL(/password-reset=true/);
    expect((await control.peer()).requests.filter(r => r.path === '/wprus/password/' && r.data.username === username)).toHaveLength(0);
    await login(visitor, username);
  } finally {
    await context.close();
  }
});
