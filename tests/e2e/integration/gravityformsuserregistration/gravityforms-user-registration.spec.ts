import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import { controls, register, login } from '../../support/account-plugins';

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`Gravity Forms User Registration registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(false);
    const username = outcome === 'username' ? 'wprus_test_dup' : `wprus_test_gf_${Date.now()}`;
    const email = outcome === 'email' ? 'existing@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, forms, 'gf', username, email);
      if (outcome === 'available') {
        const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
        expect(user.status(), await user.text()).toBe(200);
        await expect.poll(async () => (await control.peer()).requests.some(request => request.path === '/wprus/password/' && request.data.username === username)).toBe(true);
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        const requests = peer.requests.filter(request => request.data.username === username);
        expect(requests.some(request => request.path === '/wprus/create/')).toBe(true);
        const final = requests.filter(request => request.path === '/wprus/password/').at(-1);
        expect(final).toBeTruthy();
        expect(final!.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
        await login(visitor, username);
      } else {
        const errors = visitor.locator('.gfield_validation_message');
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
  test(`Gravity Forms User Registration email update: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(true);
    const username = `wprus_test_gf_${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const newEmail = outcome === 'conflict' ? 'existing@example.test' : `changed_${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, 'gf', username, originalEmail);
      await login(visitor, username);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms['gf-update']);
      const form = visitor.locator('.gform_wrapper form');
      await form.locator('[name="input_2"]').fill(newEmail);
      await form.locator('[name="input_3"]').fill('Updated');
      await form.locator('[type="submit"]').first().click();
      if (outcome === 'available') {
        await expect(visitor.locator('.gform_confirmation_message')).toBeVisible();
      } else {
        await expect(visitor.locator('.gfield_validation_message').first()).toContainText(outcome === 'conflict' ? 'email address is already in use' : 'try again later');
      }
      const user = await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers });
      expect(await user.json()).toMatchObject({ user_email: outcome === 'available' ? newEmail : originalEmail });
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(outcome === 'available' ? newEmail : originalEmail);
      if (outcome === 'available') {
        const update = peer.requests.filter(request => request.data.username === username && request.path === '/wprus/update/').at(-1);
        expect(update?.data.first_name).toBe('Updated');
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const update of [true, false]) {
test(`Gravity Forms User Registration activation with account updates ${update ? 'enabled' : 'disabled'}`, async ({ page, browser, baseURL }) => {
  const control = await controls(page);
  const forms = await control.configure(update, true);
  const username = `wprus_test_gf_${Date.now()}`;
  const email = `${username}@example.test`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await register(visitor, forms, 'gf', username, email);
    await expect(visitor.locator('.gform_confirmation_message')).toBeVisible();
    expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
    expect((await control.peer()).users[username]).toBeUndefined();
    const signup = await page.request.post('/wp-json/wprus-tests/v1/account-plugins', { headers: control.headers, data: { signup: username } });
    expect(signup.status(), await signup.text()).toBe(200);
    const { activation } = await signup.json() as { activation: string };
    await visitor.goto(activation);
    expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(200);
    const peer = await control.peer();
    const final = peer.requests.filter(request => request.data.username === username && request.path === `/wprus/${update ? 'update' : 'password'}/`).at(-1);
    expect(final).toBeTruthy();
    expect(final!.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
    await login(visitor, username);
  } finally {
    await context.close();
  }
});
}

for (const administrator of [false, true]) {
  test(`Gravity Forms User Registration rejected activation can be retried by ${administrator ? 'administrator' : 'visitor'}`, async ({ page, browser, baseURL }) => {
    const control = await controls(page);
    const forms = await control.configure(true, true);
    const username = `wprus_test_gf_${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, 'gf', username, email);
      await expect(visitor.locator('.gform_confirmation_message')).toBeVisible();
      const signup = await page.request.post('/wp-json/wprus-tests/v1/account-plugins', { headers: control.headers, data: { signup: username } });
      expect(signup.status(), await signup.text()).toBe(200);
      const { activation } = await signup.json() as { activation: string };
      await control.mode('timeout');
      const activatingPage = administrator ? page : visitor;
      const response = await activatingPage.goto(activation);
      expect(response?.status()).toBe(409);
      await expect(activatingPage.locator('body')).toContainText('try again later');
      expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(404);
      expect((await control.peer()).users[username]).toBeUndefined();
      const pending = await page.request.post('/wp-json/wprus-tests/v1/account-plugins', { headers: control.headers, data: { signup: username } });
      expect(pending.status(), await pending.text()).toBe(200);
      expect((await pending.json()).activation).toBe(activation);
      await control.mode('normal');
      await activatingPage.goto(activation);
      expect((await page.request.get(`/wp-json/wprus-tests/v1/user/${username}`, { headers: control.headers })).status()).toBe(200);
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(email);
      expect(peer.requests.filter(request => request.data.username === username && request.path === '/wprus/create/')).toHaveLength(1);
      await login(visitor, username);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
