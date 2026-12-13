import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import { controls, register, login, password } from '../../support/account-plugins';

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`Ultimate Member registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(false);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_um_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, forms, 'um', username, email);
      if (outcome === 'available') {
        const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
        expect(user.status(), await user.text()).toBe(200);
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        const requests = peer.requests.filter(request => request.data.username === username);
        expect(requests.find(request => request.path === '/wprus/create/')?.data.user_pass).toBe(password);
        await login(visitor, username);
      } else {
        const errors = visitor.locator('.um-field-error');
        await expect(errors.first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'conflict', 'unavailable'] as const) {
  test(`Ultimate Member email update: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(true);
    const username = `wprus_test_um_${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const newEmail = outcome === 'conflict' ? 'existing@example.test' : `changed_${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, 'um', username, originalEmail);
      await login(visitor, username);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms['um-account']);
      const form = visitor.locator('.um-account form');
      await form.locator('[name="user_email"]').fill(newEmail);

      await form.locator('[type="submit"]').first().click();
      if (outcome === 'available') {
        await expect(visitor.locator('.um-notice')).toBeVisible();
      } else {
        await expect(visitor.locator('.um-field-error').first()).toContainText(outcome === 'conflict' ? 'email address is already in use' : 'try again later');
      }
      const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await user.json()).toMatchObject({ user_email: outcome === 'available' ? newEmail : originalEmail });
      expect((await control.peer()).users[username]?.user_email).toBe(outcome === 'available' ? newEmail : originalEmail);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'conflict', 'unavailable'] as const) {
  test(`Ultimate Member profile email update: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(true);
    const username = `wprus_test_um_${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const newEmail = outcome === 'conflict' ? 'existing@example.test' : `changed_${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, 'um', username, originalEmail);
      await login(visitor, username);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms['um-profile'] + '?um_action=edit');
      const form = visitor.locator('.um-profile form');
      await form.locator('[name^="user_email-"]').fill(newEmail);

      await form.locator('[type="submit"]').first().click();
      if (outcome === 'available') {
        await expect(visitor.locator('.um-profile')).toBeVisible();
      } else {
        await expect(visitor.locator('.um-field-error').first()).toContainText(outcome === 'conflict' ? 'email address is already in use' : 'try again later');
      }
      const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await user.json()).toMatchObject({ user_email: outcome === 'available' ? newEmail : originalEmail });
      expect((await control.peer()).users[username]?.user_email).toBe(outcome === 'available' ? newEmail : originalEmail);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

test('Ultimate Member account password change is sent with account updates disabled', async ({ page, browser, baseURL }) => {
  const control = await controls(page);
  const forms = await control.configure(false);
  const username = `wprus_test_um_${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  const changedPassword = 'Changed-Account-Password-1843!';
  try {
    await register(visitor, forms, 'um', username, `${username}@example.test`);
    await login(visitor, username);
    await visitor.goto(forms['um-account']);
    await visitor.locator('.um-account-link[data-tab="password"]').click();
    const form = visitor.locator('.um-account form');
    await form.locator('[name="current_user_password"]').fill(password);
    await form.locator('[name="user_password"]').fill(changedPassword);
    await form.locator('[name="confirm_user_password"]').fill(changedPassword);
    await form.getByRole('button', { name: 'Update Password', exact: true }).click();
    await expect(visitor.locator('.um-notice')).toBeVisible();
    const final = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/').at(-1);
    expect(final?.data.user_pass).toBe(changedPassword);
  } finally {
    await context.close();
  }
});
