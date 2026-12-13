import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import { controls, register, login, password } from '../../support/account-plugins';

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`Theme My Login registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(false);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_tml_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, forms, 'tml', username, email);
      if (outcome === 'available') {
        const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
        expect(user.status(), await user.text()).toBe(200);
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        const requests = peer.requests.filter(request => request.data.username === username);
        expect(requests.some(request => request.path === '/wprus/create/')).toBe(true);
        const final = requests.filter(request => request.path === '/wprus/password/').at(-1);
        expect(final).toBeTruthy();
        expect(final!.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
        await login(visitor, username);
      } else {
        const errors = visitor.locator('.tml-errors');
        await expect(errors.first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`Theme My Login email-only registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(false, false, true);
    const email = outcome === 'username' ? 'wprus_test_email@example.test' : outcome === 'email' ? 'existing@example.test' : `wprus_test_tml_${Date.now()}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      const before = (await control.peer()).requests.length;
      await register(visitor, forms, 'tml', '', email);
      if (outcome !== 'unavailable') {
        const checks = (await control.peer()).requests.slice(before).filter(request => request.path === '/wprus/identity/');
        expect(checks).toHaveLength(outcome === 'available' ? 2 : 1);
        expect(checks.every(request => request.data.username === email)).toBe(true);
      }
      if (outcome === 'available') {
        expect((await control.peer()).users[email]?.user_email).toBe(email);
        const final = (await control.peer()).requests.filter(request => request.data.username === email && request.path === '/wprus/password/').at(-1);
        expect(final?.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
        await login(visitor, email);
      } else {
        await expect(visitor.locator('.tml-errors')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        const creates = (await control.peer()).requests.filter(request => request.path === '/wprus/create/' && request.data.username === email);
        expect(creates).toHaveLength(0);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}


for (const update of [true, false]) {
  test(`Theme My Login password reset with account updates ${update ? 'enabled' : 'disabled'}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(update);
    const username = `wprus_test_tml_${Date.now()}`;
    const changedPassword = 'Changed-Theme-My-Login-Password-1843!';
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, 'tml', username, `${username}@example.test`);
      const reset = await page.request.post('/wp-json/wprus-tests/v1/theme-my-login', { headers: control.headers, data: { username } });
      expect(reset.status(), await reset.text()).toBe(200);
      await visitor.goto((await reset.json()).reset);
      const form = visitor.locator('.tml-resetpass form');
      await form.locator('[name="pass1"]').fill(changedPassword);
      const confirmation = form.locator('[name="pass2"]');
      if (await confirmation.isVisible()) await confirmation.fill(changedPassword);
      await form.locator('[type="submit"]').click();
      const final = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/').at(-1);
      expect(final?.data.user_pass).toBe(changedPassword);
      await visitor.goto('/wp-login.php');
      await visitor.locator('#user_login').fill(username);
      await visitor.locator('#user_pass').fill(changedPassword);
      await visitor.locator('#wp-submit').click();
      await expect.poll(async () => (await visitor.context().cookies()).some(cookie => cookie.name.startsWith('wordpress_logged_in'))).toBe(true);
    } finally {
      await context.close();
    }
  });
}
