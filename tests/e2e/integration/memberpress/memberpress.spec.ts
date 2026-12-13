import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import type { APIRequestContext, Page } from '@playwright/test';
import fs from 'node:fs/promises';

test.use({ storageState: { cookies: [], origins: [] } });

const password = 'Strong-Test-Password-1843!';
async function secretHeaders() {
  const file = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!file) throw new Error('The browser-test secret file is missing.');
  return { 'X-WPRUS-Test-Token': JSON.parse(await fs.readFile(file, 'utf8')).token as string };
}
async function configureAccount(request: APIRequestContext, requireNames = false) {
  const response = await request.post('/wp-admin/admin-ajax.php', {
    headers: await secretHeaders(), form: { action: 'wprus_tests_mp_configure', require_names: requireNames ? '1' : '0' },
  });
  const result = await response.json();
  expect(result).toMatchObject({ success: true });
}
async function setPeerMode(request: APIRequestContext, mode: string) {
  const response = await request.post('/wp-admin/admin-ajax.php', {
    headers: await secretHeaders(), form: { action: 'wprus_tests_peer_mode', mode },
  });
  expect(await response.json()).toMatchObject({ success: true });
}
async function localUser(request: APIRequestContext, email: string) {
  return request.get(`/wp-json/wprus-tests/v1/memberpress-user/${encodeURIComponent(email)}`, { headers: await secretHeaders() });
}
async function peer(request: APIRequestContext) {
  const response = await request.get('/wp-json/wprus-tests/v1/peer', { headers: await secretHeaders() });
  expect(response.ok()).toBeTruthy();
  return response.json() as Promise<{ users: Record<string, { user_email: string }>; requests: Array<{ path: string; data: Record<string, unknown> }> }>;
}
async function register(page: Page, email: string) {
  await page.goto('/wprus-test-mp-registration/');
  const form = page.locator('#mepr_signup_form');
  await expect(form).toBeVisible();
  await form.locator('[name="user_email"]').fill(email);
  await form.locator('[name="mepr_user_password"]').fill(password);
  await form.locator('[name="mepr_user_password_confirm"]').fill(password);
  await form.locator('[type="submit"]').click();
}

for (const outcome of ['available', 'conflict', 'unavailable']) {
  test(`MemberPress registration: ${outcome}`, async ({ page, request }) => {
    await configureAccount(request);
    const email = outcome === 'conflict' ? 'existing@example.test' : `wprus_test_mp_${Date.now()}@example.test`;
    try {
      if (outcome === 'unavailable') await setPeerMode(request, 'timeout');
      await register(page, email);
      if (outcome === 'available') {
        await expect.poll(async () => (await localUser(request, email)).status()).toBe(200);
        expect(await (await localUser(request, email)).json()).toMatchObject({ user_login: email, user_email: email });
        expect((await peer(request)).users[email]?.user_email).toBe(email);
      } else {
        await expect(page.locator('.mepr_error')).toContainText(outcome === 'conflict'
          ? 'This email address is already in use.'
          : 'We could not complete your registration right now. Please try again later.');
        expect((await localUser(request, email)).status()).toBe(404);
      }
    } finally {
      await setPeerMode(request, 'normal');
    }
  });
}

test(`MemberPress account field errors keep the original username`, async ({ page, request }) => {
  await configureAccount(request);
  const email = `wprus_test_mp_${Date.now()}@example.test`;
  await register(page, email);
  await expect.poll(async () => (await localUser(request, email)).status()).toBe(200);
  const original = await (await localUser(request, email)).json() as { ID: number };
  const changed = `wprus_test_mp_changed_${Date.now()}@example.test`;
  try {
    await configureAccount(request, true);
    await page.goto('/wprus-test-mp-account/');
    const form = page.locator('#mepr_account_form');
    const fields = await form.evaluate(element => Object.fromEntries(new FormData(element as HTMLFormElement))) as Record<string, string>;
    fields.user_email = changed;
    fields.user_first_name = '';
    fields.user_last_name = '';
    const response = await page.request.post('/wprus-test-mp-account/', { form: fields });
    expect(await response.text()).toContain('You must enter both your First and Last name');
    expect(await (await localUser(request, email)).json()).toMatchObject({ ID: original.ID, user_login: email, user_email: email });
    expect((await localUser(request, changed)).status()).toBe(404);
    expect((await peer(request)).users[email]?.user_email).toBe(email);
  } finally {
    await configureAccount(request);
  }
});

for (const formKind of ['classic', 'ajax']) {
  for (const outcome of ['available', 'email conflict', 'username conflict', 'unavailable']) {
    test(`MemberPress ${formKind} email change: ${outcome}`, async ({ page, request }) => {
      await configureAccount(request);
      const email = `wprus_test_mp_${Date.now()}@example.test`;
      await register(page, email);
      await expect.poll(async () => (await localUser(request, email)).status()).toBe(200);
      const original = await (await localUser(request, email)).json() as { ID: number };
      const changed = outcome === 'email conflict' ? 'existing@example.test'
        : outcome === 'username conflict' ? 'wprus_test_email@example.test'
        : `wprus_test_mp_changed_${Date.now()}@example.test`;
      try {
        if (outcome === 'unavailable') await setPeerMode(request, 'timeout');
        await page.goto(formKind === 'classic' ? '/wprus-test-mp-account/' : '/wprus-test-mp-account-ajax/');
        if (formKind === 'ajax') await page.locator('[data-name="user_email"]').click();
        const form = formKind === 'classic' ? page.locator('#mepr_account_form') : page.locator('form').filter({ has: page.locator('input[name="user_email"]:visible') });
        await form.locator('[name="user_email"]').fill(changed);
        await form.locator('[type="submit"]').click();
        if (outcome === 'available') {
          await expect.poll(async () => (await localUser(request, changed)).status()).toBe(200);
          expect(await (await localUser(request, changed)).json()).toMatchObject({ ID: original.ID, user_login: changed, user_email: changed });
          expect((await localUser(request, email)).status()).toBe(404);
          const remote = await peer(request);
          expect(remote.users[changed]?.user_email).toBe(changed);
          expect(remote.users[email]).toBeUndefined();
          expect(remote.requests).toEqual(expect.arrayContaining([
            expect.objectContaining({ path: '/wprus/update/', data: expect.objectContaining({ username: changed, previous_username: email, identity_email: email }) }),
          ]));
          // Reloading confirms that the renamed account keeps its browser session.
          await page.reload();
          if (formKind === 'ajax') await page.locator('[data-name="user_email"]').click();
          await expect(page.locator('input[name="user_email"]:visible')).toHaveValue(changed);
        } else {
          await expect(page.locator('body')).toContainText(outcome === 'unavailable'
            ? 'We could not verify your new email address. Please try again later.'
            : 'This email address is already in use.');
          expect(await (await localUser(request, email)).json()).toMatchObject({ ID: original.ID, user_login: email, user_email: email });
          expect((await peer(request)).users[email]?.user_email).toBe(email);
        }
      } finally {
        await setPeerMode(request, 'normal');
      }
    });
  }
}

for (const { create, withoutMemberPress } of [
  { create: false, withoutMemberPress: false }, { create: true, withoutMemberPress: false },
  { create: false, withoutMemberPress: true }, { create: true, withoutMemberPress: true },
]) {
  test(`MemberPress incoming rename with creation ${create ? 'enabled' : 'disabled'}${withoutMemberPress ? ' without MemberPress' : ''}`, async ({ page, request }) => {
    await configureAccount(request);
    const previous = `wprus_test_mp_receiver_${Date.now()}@example.test`;
    const next = `wprus_test_mp_received_${Date.now()}@example.test`;
    await register(page, previous);
    await expect.poll(async () => (await localUser(request, previous)).status()).toBe(200);
    const original = await (await localUser(request, previous)).json() as { ID: number };
    const prepared = await request.post('/wp-json/wprus-tests/v1/memberpress-rename-message', {
      headers: await secretHeaders(), data: { previous_username: previous, username: next, create, without_memberpress: withoutMemberPress },
    });
    expect(prepared.ok()).toBeTruthy();
    const response = await request.post('/wprus/update/', { data: await prepared.json() });
    expect(response.status()).toBe(200);
    expect(await response.json()).toMatchObject({ success: true, data: true });
    expect(await (await localUser(request, next)).json()).toMatchObject({ ID: original.ID, user_login: next, user_email: next });
    expect((await localUser(request, previous)).status()).toBe(404);
  });
}
for (const outcome of ['available', 'conflict', 'unavailable']) {
  test(`MemberPress cart account step: ${outcome}`, async ({ page, request }) => {
    await configureAccount(request);
    const email = outcome === 'conflict' ? 'existing@example.test' : `wprus_test_mp_cart_${Date.now()}@example.test`;
    await page.goto('/wprus-test-mp-registration/');
    try {
      if (outcome === 'unavailable') await setPeerMode(request, 'timeout');
      const result = await page.evaluate(async ({ email, password }) => {
        const nonceResponse = await fetch('/wp-admin/admin-ajax.php', {
          method: 'POST', body: new URLSearchParams({ action: 'mepr_cart_checkout_refresh_nonce' }),
        });
        const { data } = await nonceResponse.json();
        const response = await fetch('/wp-admin/admin-ajax.php', {
          method: 'POST', body: new URLSearchParams({ action: 'mepr_cart_checkout_validate_step', nonce: data.nonce, step: 'account',
            'account[email]': email, 'account[password]': password, 'account[password_confirm]': password }),
        });
        return { status: response.status, body: await response.json() };
      }, { email, password });
      if (outcome === 'available') {
        expect(result.status).toBe(200);
        expect(result.body.success).toBe(true);
        expect(await (await localUser(request, email)).json()).toMatchObject({ ID: result.body.data.user_id, user_login: email, user_email: email });
        expect((await peer(request)).users[email]?.user_email).toBe(email);
      } else {
        expect(result.status).toBe(422);
        expect(result.body).toMatchObject({ success: false, data: { code: outcome === 'conflict' ? 'wprus_email_exists' : 'wprus_identity_unavailable' } });
        expect((await localUser(request, email)).status()).toBe(404);
      }
    } finally {
      await setPeerMode(request, 'normal');
    }
  });
}
