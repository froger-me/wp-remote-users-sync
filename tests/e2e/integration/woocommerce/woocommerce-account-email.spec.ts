import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { Page } from '@playwright/test';
import { controls, password } from '../../support/account-plugins';

type Forms = { account: string; account_edit: string; checkout: string; product: number };
type Outcome = 'available' | 'username' | 'email' | 'unavailable';

async function wooControls(page: Page) {
  const control = await controls(page);
  const query = (data: Record<string, unknown>) => page.request.post('/wp-json/wprus-tests/v1/woocommerce', { headers: control.headers, data });
  return {
    ...control,
    configure: async (update = true, generated = false) => {
      const response = await query({ update, generated });
      expect(response.status(), await response.text()).toBe(200);
      return await response.json() as Forms;
    },
    lookup: (username: string) => query({ username }),
  };
}

function accountValues(outcome: Outcome) {
  const username = outcome === 'username' ? 'wprus_test_wcduplicate' : `wprus_test_wc${Date.now()}`;
  return { username, email: outcome === 'email' ? 'wc-existing@example.test' : `${username}@example.test` };
}

async function register(page: Page, forms: Forms, username: string, email: string, generated = false) {
  await page.goto(forms.account);
  await page.evaluate(() => new Promise<void>(resolve => {
    (window as unknown as { jQuery: (ready: () => void) => void }).jQuery(resolve);
  }));
  const form = page.locator('form.register');
  if (!generated) await form.locator('[name="username"]').fill(username);
  await form.locator('[name="email"]').fill(email);
  await form.locator('[name="password"]').pressSequentially(password);
  await expect(form.locator('[name="register"]')).toBeEnabled();
  await Promise.all([
    page.waitForResponse(response => response.request().isNavigationRequest() && response.request().method() === 'POST'),
    form.locator('[name="register"]').click(),
  ]);
  await page.waitForLoadState('domcontentloaded');
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`WooCommerce My Account registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await wooControls(page);
    const forms = await control.configure(false);
    const { username, email } = accountValues(outcome);
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      if (outcome === 'unavailable') await control.mode('timeout');
      await register(visitor, forms, username, email);
      if (outcome === 'available') {
        expect((await control.lookup(username)).status()).toBe(200);
        const peer = await control.peer();
        expect(peer.users[username]?.user_email).toBe(email);
        const final = peer.requests.filter(request => request.data.username === username && request.path === '/wprus/password/').at(-1);
        expect(final?.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
      } else {
        await expect(visitor.locator('.woocommerce-error')).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await control.lookup(username)).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

test('WooCommerce My Account registration uses its generated username', async ({ page, browser, baseURL }) => {
  const control = await wooControls(page);
  const forms = await control.configure(true, true);
  const username = `wprus_test_wc${Date.now()}`;
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
  const visitor = await context.newPage();
  try {
    await register(visitor, forms, username, `${username}@example.test`, true);
    expect((await control.lookup(username)).status()).toBe(200);
    expect((await control.peer()).users[username]?.user_email).toBe(`${username}@example.test`);
  } finally {
    await context.close();
  }
});

for (const outcome of ['available', 'email', 'unavailable'] as const) {
  test(`WooCommerce account details: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await wooControls(page);
    const forms = await control.configure();
    const username = `wprus_test_wc${Date.now()}`;
    const originalEmail = `${username}@example.test`;
    const newEmail = outcome === 'email' ? 'wc-existing@example.test' : `changed-${username}@example.test`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, username, originalEmail);
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.goto(forms.account_edit);
      await visitor.locator('#account_first_name').fill('Updated');
      await visitor.locator('#account_last_name').fill('Customer');
      await visitor.locator('#account_email').fill(newEmail);
      await visitor.locator('[name="save_account_details"]').click();
      if (outcome !== 'available') await expect(visitor.locator('.woocommerce-error')).toContainText(outcome === 'email' ? 'email address is already in use' : 'try again later');
      const saved = await (await control.lookup(username)).json();
      expect(saved.user_email).toBe(outcome === 'available' ? newEmail : originalEmail);
      expect(saved.first_name).toBe(outcome === 'available' ? 'Updated' : '');
      expect((await control.peer()).users[username]?.user_email).toBe(saved.user_email);
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const update of [true, false]) {
  test(`WooCommerce account password with updates ${update ? 'enabled' : 'disabled'}`, async ({ page, browser, baseURL }) => {
    const control = await wooControls(page);
    const forms = await control.configure(update);
    const username = `wprus_test_wc${Date.now()}`;
    const changedPassword = 'Changed-WooCommerce-Password-1843!';
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await register(visitor, forms, username, `${username}@example.test`);
      await visitor.goto(forms.account_edit);
      await visitor.locator('#account_first_name').fill('Updated');
      await visitor.locator('#account_last_name').fill('Customer');
      await visitor.locator('#password_current').fill(password);
      await visitor.locator('#password_1').pressSequentially(changedPassword);
      await visitor.locator('#password_2').fill(changedPassword);
      await visitor.locator('[name="save_account_details"]').click();
      await expect(visitor.locator('.woocommerce-message').first()).toContainText('Account details changed successfully');
      const peer = await control.peer();
      const final = peer.requests.filter(request => request.data.username === username && request.path === `/wprus/${update ? 'update' : 'password'}/`).at(-1);
      expect(final?.data).toMatchObject({ user_pass_is_hash: true, user_pass_hash_type: 'wordpress-bcrypt' });
      const local = await visitor.request.post('/wp-admin/admin-ajax.php', { headers: control.headers, form: { action: 'wprus_tests_password', username, password: changedPassword } });
      expect(await local.json()).toMatchObject({ success: true, data: { matches: true } });
    } finally {
      await context.close();
    }
  });
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`WooCommerce classic checkout registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await wooControls(page);
    const forms = await control.configure();
    const { username, email } = accountValues(outcome);
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await visitor.goto(`/?add-to-cart=${forms.product}`);
      await visitor.goto(forms.checkout);
      await visitor.locator('#billing_first_name').fill('Checkout');
      await visitor.locator('#billing_last_name').fill('Customer');
      await visitor.locator('#billing_country').selectOption('US', { force: true });
      await visitor.locator('#billing_address_1').fill('123 Test Street');
      await visitor.locator('#billing_city').fill('Los Angeles');
      await visitor.locator('#billing_state').selectOption('CA', { force: true });
      await visitor.locator('#billing_postcode').fill('90001');
      await visitor.locator('#billing_phone').fill('2025550100');
      await visitor.locator('#billing_email').fill(email);
      await visitor.locator('#account_username').fill(username);
      await visitor.locator('#account_password').pressSequentially(password);
      await expect(visitor.locator('#place_order')).toBeEnabled();
      if (outcome === 'unavailable') await control.mode('timeout');
      await visitor.locator('#place_order').click();
      if (outcome === 'available') {
        await expect(visitor).toHaveURL(/order-received/);
        const local = await (await control.lookup(username)).json();
        expect(local).toMatchObject({ user_email: email, first_name: 'Checkout', last_name: 'Customer' });
        const final = (await control.peer()).requests.filter(request => request.data.username === username && request.path === '/wprus/update/').at(-1);
        expect(final?.data).toMatchObject({ first_name: 'Checkout', last_name: 'Customer' });
      } else {
        await expect(visitor.locator('.woocommerce-error').first()).toContainText(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await control.lookup(username)).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}

for (const outcome of ['available', 'username', 'email', 'unavailable'] as const) {
  test(`WooCommerce checkout Store API registration: ${outcome}`, async ({ page, browser, baseURL }) => {
    const control = await wooControls(page);
    const forms = await control.configure(true, true);
    const { username, email } = accountValues(outcome);
    const savedUsername = `${username}.member`;
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true, storageState: { cookies: [], origins: [] } });
    const visitor = await context.newPage();
    try {
      await visitor.goto(`/?add-to-cart=${forms.product}`);
      const cart = await visitor.request.get('/wp-json/wc/store/v1/cart');
      expect(cart.status(), await cart.text()).toBe(200);
      expect((await cart.json()).items).toHaveLength(1);
      if (outcome === 'unavailable') await control.mode('timeout');
      const response = await visitor.request.post('/wp-json/wc/store/v1/checkout', {
        headers: { Nonce: cart.headers()['nonce'] },
        data: {
          billing_address: { first_name: username, last_name: 'Member', email, address_1: '123 Test Street', city: 'Los Angeles', state: 'CA', postcode: '90001', country: 'US', phone: '2025550100' },
          create_account: true,
          customer_password: password,
          payment_method: '',
          payment_data: [],
        },
      });
      if (outcome === 'available') {
        expect(response.status(), await response.text()).toBe(200);
        expect((await control.lookup(savedUsername)).status()).toBe(200);
        expect((await control.peer()).users[savedUsername]?.user_email).toBe(email);
      } else {
        expect(response.status(), await response.text()).toBe(400);
        expect((await response.json()).message).toContain(outcome === 'unavailable' ? 'try again later' : outcome === 'username' ? 'username is already in use' : 'email address is already in use');
        expect((await control.lookup(savedUsername)).status()).toBe(404);
      }
    } finally {
      await control.mode('normal');
      await context.close();
    }
  });
}
