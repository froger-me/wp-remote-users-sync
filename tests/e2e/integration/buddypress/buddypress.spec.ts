import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, login, password } from '../../support/account-plugins';

type Account = { ID: number; user_email: string; display_name: string; first_name: string; settings: string; profile: string; verification: string | false };

async function bpControls(page: Page) {
  const control = await controls(page);
  const query = async (data: Record<string, unknown>) => page.request.post('/wp-json/wprus-tests/v1/buddypress', { headers: control.headers, data });
  return {
    ...control,
    configure: async (update = true) => {
      const response = await query({ update });
      expect(response.status(), await response.text()).toBe(200);
      return await response.json() as { registration: string; activation: string };
    },
    activation: async (username: string) => {
      const response = await query({ username, signup: true });
      expect(response.status(), await response.text()).toBe(200);
      return (await response.json() as { activation: string }).activation;
    },
    approve: (username: string) => query({ username, approve: true }),
    lookup: (username: string) => query({ username, lookup: true }),
  };
}

async function signup(page: Page, url: string, username: string, email: string) {
  await page.goto(url);
  const form = page.locator('#signup-form, #signup_form');
  await expect(form).toBeVisible();
  await page.evaluate(() => new Promise<void>(resolve => {
    const jquery = (window as unknown as { jQuery: (ready: () => void) => void }).jQuery;
    jquery(resolve);
  }));
  // WordPress focuses its password field after the strength checker finishes loading.
  const generatedPassword = form.locator('#pass1');
  if (await generatedPassword.count()) await expect(generatedPassword).toBeFocused();
  await form.locator('[name="signup_email"]').fill(email);
  await form.locator('[name="signup_password"]').fill(password);
  const confirmation = form.locator('[name="signup_password_confirm"]');
  if (await confirmation.isVisible()) await confirmation.fill(password);
  await form.locator('#field_1').fill('BuddyPress Member');
  await form.locator('[name="signup_username"]').fill(username);
  await expect(form.locator('[name="signup_email"]')).toHaveValue(email);
  await expect(form.locator('[name="signup_username"]')).toHaveValue(username);
  await Promise.all([
    page.waitForResponse(response => response.request().isNavigationRequest() && response.request().method() === 'POST'),
    form.locator('[type="submit"]').click(),
  ]);
  await page.waitForLoadState('domcontentloaded');
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`BuddyPress registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await bpControls(page);
    const forms = await control.configure();
    const username = outcome === 'username' ? 'wprustestbpduplicate' : `wprustestbp${Date.now()}`;
    const email = outcome === 'email' ? 'bpexisting@example.test' : `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await signup(visitor, forms.registration, username, email);
      expect((await control.lookup(username)).status()).toBe(404);
      if (outcome === 'available') {
        expect(await control.activation(username)).toContain('key=');
        expect((await control.peer()).users[username]).toBeUndefined();
      } else {
        await expect(visitor.locator('#buddypress .error, #buddypress .bp-feedback.error').first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
      }
    } finally {
      await context.close();
    }
  });
}

for (const update of [true, false]) {
  test(`BuddyPress activation with account updates ${update ? 'enabled' : 'disabled'}`, async ({ page, browser, baseURL }) => {
    const control = await bpControls(page);
    const forms = await control.configure(update);
    const username = `wprustestbp${Date.now()}`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await signup(visitor, forms.registration, username, `${username}@example.test`);
      await visitor.goto(await control.activation(username));
      const local = await control.lookup(username);
      expect(local.status(), await local.text()).toBe(200);
      const peer = await control.peer();
      expect(peer.users[username]?.user_email).toBe(`${username}@example.test`);
      const final = peer.requests.filter(request => request.data.username === username && request.path === `/wprus/${update ? 'update' : 'password'}/`).at(-1);
      expect(final?.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
      await login(visitor, username);
    } finally {
      await context.close();
    }
  });
}

for (const outcome of ['available', 'conflict', 'unavailable'] as const) {
  test(`BuddyPress email settings: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await bpControls(page);
    const forms = await control.configure();
    const username = `wprustestbp${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const newEmail = outcome === 'conflict' ? 'bpexisting@example.test' : `changed-${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await signup(visitor, forms.registration, username, originalEmail);
      await visitor.goto(await control.activation(username));
      await login(visitor, username);
      const account = await (await control.lookup(username)).json() as Account;
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(account.settings);
      const form = visitor.locator('#your-profile');
      await form.locator('#pwd').fill(password);
      await form.locator('#email').fill(newEmail);
      await form.locator('[type="submit"]').click();
      if (outcome === 'available') {
        const pending = await (await control.lookup(username)).json() as Account;
        expect(pending.user_email).toBe(originalEmail);
        expect(pending.verification).toBeTruthy();
        await visitor.goto(pending.verification as string);
      } else {
        await expect(visitor.locator('#buddypress .bp-feedback.error, #buddypress #message.error').first()).toContainText(outcome === 'conflict' ? 'email address is already in use' : 'try again later');
      }
      const saved = await (await control.lookup(username)).json() as Account;
      expect(saved.user_email).toBe(outcome === 'available' ? newEmail : originalEmail);
      expect((await control.peer()).users[username]?.user_email).toBe(saved.user_email);
      if (outcome !== 'available') expect(saved.verification).toBe(false);
    } finally {
      await context.close();
    }
  });
}

test('BuddyPress rechecks email availability when a pending change is confirmed', async ({ page, browser, baseURL }) => {
  const control = await bpControls(page);
  const forms = await control.configure();
  const username = `wprustestbp${Date.now()}`;
  const originalEmail = `${username}@example.test`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await signup(visitor, forms.registration, username, originalEmail);
    await visitor.goto(await control.activation(username));
    await login(visitor, username);
    const account = await (await control.lookup(username)).json() as Account;
    await visitor.goto(account.settings);
    const form = visitor.locator('#your-profile');
    await form.locator('#pwd').fill(password);
    await form.locator('#email').fill(`changed-${username}@example.test`);
    await form.locator('[type="submit"]').click();
    const pending = await (await control.lookup(username)).json() as Account;
    expect(pending.verification).toBeTruthy();
    await control.mode('timeout');
    const verification = new URL(pending.verification as string);
    verification.pathname += 'notifications/';
    await visitor.goto(verification.toString());
    await expect(visitor.locator('#buddypress .bp-feedback.error, #buddypress #message.error').first()).toContainText('try again later');
    const saved = await (await control.lookup(username)).json() as Account;
    expect(saved.user_email).toBe(originalEmail);
    expect(saved.verification).toBe(pending.verification);
    await control.mode('normal');
    await visitor.goto(pending.verification as string);
    const confirmed = await (await control.lookup(username)).json() as Account;
    expect(confirmed.user_email).toBe(`changed-${username}@example.test`);
    expect(confirmed.verification).toBe(false);
    expect((await control.peer()).users[username]?.user_email).toBe(confirmed.user_email);
  } finally {
    await context.close();
  }
});

test('BuddyPress settings password is sent with account updates disabled', async ({ page, browser, baseURL }) => {
  const control = await bpControls(page);
  const forms = await control.configure(false);
  const username = `wprustestbp${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  const changedPassword = 'Changed-BuddyPress-Password-1843!';
  try {
    await signup(visitor, forms.registration, username, `${username}@example.test`);
    await visitor.goto(await control.activation(username));
    await login(visitor, username);
    const account = await (await control.lookup(username)).json() as Account;
    await visitor.goto(account.settings);
    const form = visitor.locator('#your-profile');
    await form.locator('#pwd').fill(password);
    await form.getByRole('button', { name: 'Generate Password', exact: true }).click();
    await form.locator('#pass1').fill(changedPassword);
    if (await form.locator('#pass2').isVisible()) await form.locator('#pass2').fill(changedPassword);
    await form.locator('[type="submit"]').click();
    const final = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/password/').at(-1);
    expect(final?.data.user_pass).toBe(changedPassword);
  } finally {
    await context.close();
  }
});

test('BuddyPress profile edits reach the connected site', async ({ page, browser, baseURL }) => {
  const control = await bpControls(page);
  const forms = await control.configure();
  const username = `wprustestbp${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await signup(visitor, forms.registration, username, `${username}@example.test`);
    await visitor.goto(await control.activation(username));
    await login(visitor, username);
    const account = await (await control.lookup(username)).json() as Account;
    await visitor.goto(account.profile);
    const form = visitor.locator('#profile-edit-form');
    await form.locator('#field_1').fill('Updated BuddyPress Member');
    await form.locator('[type="submit"]').click();
    const saved = await (await control.lookup(username)).json() as Account;
    const final = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/update/').at(-1);
    expect(saved.display_name).toBe('Updated BuddyPress Member');
    expect(final?.data.display_name).toBe(saved.display_name);
  } finally {
    await context.close();
  }
});


for (const administrator of [false, true]) {
  test(`BuddyPress rejected activation can be retried by ${administrator ? 'administrator' : 'visitor'}`, async ({ page, browser, baseURL }) => {
    const control = await bpControls(page);
    const forms = await control.configure();
    const username = `wprustestbp${Date.now()}`;
    const email = `${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await signup(visitor, forms.registration, username, email);
      const activation = await control.activation(username);
      await control.mode('timeout');
      if (administrator) {
        const rejected = await control.approve(username);
        expect(rejected.status()).toBe(409);
        expect(await rejected.text()).toContain('try again later');
      } else {
        expect((await visitor.goto(activation))?.status()).toBe(409);
        await expect(visitor.locator('body')).toContainText('try again later');
      }
      expect((await control.lookup(username)).status()).toBe(404);
      expect((await control.peer()).users[username]).toBeUndefined();
      expect(await control.activation(username)).toBe(activation);
      await control.mode('normal');
      if (administrator) {
        const approved = await control.approve(username);
        expect(approved.status(), await approved.text()).toBe(200);
      } else {
        await visitor.goto(activation);
      }
      const local = await control.lookup(username);
      expect(local.status(), await local.text()).toBe(200);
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
