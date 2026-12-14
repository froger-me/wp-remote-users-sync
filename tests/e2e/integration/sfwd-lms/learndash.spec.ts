import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import { controls, password } from '../../support/account-plugins';

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`LearnDash registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const setup = await page.request.post('/wp-json/wprus-tests/v1/learndash', { headers: control.headers, data: {} });
    expect(setup.ok(), await setup.text()).toBeTruthy();
    const { registration } = await setup.json();
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_ld_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await visitor.goto(registration);
      const form = visitor.locator('#learndash_registerform');
      await form.locator('[name="user_login"]').fill(username);
      await form.locator('[name="user_email"]').fill(email);
      await form.locator('[name="first_name"]').fill('Completed');
      await form.locator('[name="last_name"]').fill('Member');
      await form.locator('[name="password"]').fill(password);
      await form.locator('[name="password"]').press('Tab');
      const confirm = form.locator('[name="confirm_password"]');
      if (await confirm.count()) await confirm.fill(password);
      for (const checkbox of await form.locator('[type="checkbox"]').all()) if (await checkbox.isVisible()) await checkbox.check();
      if (outcome === 'unavailable') await control.mode('timeout');
      await form.locator('[type="submit"]').click();
      if (outcome === 'available') {
        await expect.poll(async () => (await control.peer()).users[username]?.user_email).toBe(email);
        const creates = (await control.peer()).requests.filter(request => request.path === '/wprus/create/' && request.data.username === username);
        expect(creates).toHaveLength(1);
        expect(creates[0].data.first_name).toBe('Completed');
        expect(creates[0].data.user_pass).toBe(password);
      } else {
        await expect(visitor.locator('body')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const gateway of ['stripe', 'paypal', 'razorpay']) {
  for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
    test(`LearnDash ${gateway} payment account: ${outcome}`, async ({ page }) => {
      const control = await controls(page);
      await page.request.post('/wp-json/wprus-tests/v1/learndash', { headers: control.headers, data: {} });
      const email = outcome === 'username' ? 'wprus_test_email@example.test' : outcome === 'email' ? 'existing@example.test' : `wprus_test_ld_${gateway}_${Date.now()}@example.test`;
      try {
        if (outcome === 'unavailable') await control.mode('timeout');
        const response = await page.request.post('/wp-admin/admin-ajax.php', { headers: control.headers, form: { action: 'wprus_tests_learndash_payment', gateway, email } });
        expect(response.status(), await response.text()).toBe(outcome === 'available' ? 200 : outcome === 'unavailable' ? 503 : 409);
        const body = await response.json();
        expect(body.success).toBe(outcome === 'available');
        if (outcome === 'available') {
          expect((await control.peer()).users[email]?.user_email).toBe(email);
        } else {
          expect(body.data[0].message).toContain(outcome === 'unavailable' ? 'try again later' : 'email address is already in use');
          const lookup = await page.request.post('/wp-json/wprus-tests/v1/learndash', { headers: control.headers, data: { lookup: email } });
          expect(await lookup.json()).toMatchObject({ exists: false });
        }
      } finally {
        await control.mode('normal');
      }
    });
  }
}

for (const update of [false, true]) {
  for (const sendPassword of [false, true]) {
    test(`LearnDash imported accounts: Update ${update}, Password ${sendPassword}`, async ({ page }) => {
      const control = await controls(page);
      await page.request.post('/wp-json/wprus-tests/v1/learndash', { headers: control.headers, data: { update, password: sendPassword } });
      const prefix = `wprus_test_ld_${Date.now()}_`;
      const response = await page.request.post('/wp-admin/admin-ajax.php', { headers: control.headers, form: { action: 'wprus_tests_learndash_import', prefix } });
      expect(response.status(), await response.text()).toBe(200);
      expect(await response.json()).toMatchObject({ success: true, data: { passwords_match: [true, true] } });
      const peer = await control.peer();
      for (const suffix of ['first', 'second']) {
        const username = `${prefix}${suffix}`;
        expect(peer.users[username]?.user_email).toBe(`${username}@example.test`);
        const creates = peer.requests.filter(request => request.path === '/wprus/create/' && request.data.username === username);
        expect(creates).toHaveLength(1);
        expect(creates[0].data.first_name).toBe(`Imported ${suffix}`);
        if (sendPassword) expect(creates[0].data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
        else expect(creates[0].data).not.toHaveProperty('user_pass');
      }
    });
  }
}
