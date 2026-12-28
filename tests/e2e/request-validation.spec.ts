import { test, expect } from '../../../../../.anyape-wp-test-tools/e2e/test';
import { request as playwrightRequest } from '@playwright/test';
import fs from 'node:fs';
import { encryptMessage } from './support/protocol';

test('invalid tokens and form requests cannot change a user through any action', async ({ baseURL }) => {
  if (!baseURL || !process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE) throw new Error('Browser-test configuration is missing.');
  const secret = JSON.parse(fs.readFileSync(process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE, 'utf8')).token as string;
  const client = await playwrightRequest.newContext({ baseURL, storageState: { cookies: [], origins: [] }, ignoreHTTPSErrors: true });
  try {
    const readUser = async () => {
      const response = await client.get('/wp-json/wprus-tests/v1/user/wprus_test_alice', {
        headers: { 'X-WPRUS-Test-Token': secret },
      });
      expect(response.ok()).toBeTruthy();
      return response.json();
    };
    const before = await readUser();
    const data = encryptMessage({
      username: 'wprus_test_alice',
      identity_email: 'wprus-alice@example.test',
      base_url: 'https://wprus-peer.test',
      user_email: 'changed-without-token@example.test',
      user_pass: 'unexpected-password',
      role: 'administrator',
      remember: 0,
    });
    for (const action of ['create', 'update', 'delete', 'password', 'role', 'meta']) {
      const response = await client.post(`/wprus/${action}/`, { data: { token: 'invalid-token', wprusdata: data } });
      expect(response.status(), action).toBe(403);
      expect(await readUser(), action).toEqual(before);
    }
    const tokenData = encryptMessage({ action: 'update', method: 'post', base_url: baseURL });
    for (const action of ['token', 'identity', 'admin', 'create', 'update', 'delete', 'role', 'password', 'meta']) {
      const denied = await client.get('/wprus/' + action + '/');
      expect(denied.status(), action).toBe(405);
      expect(denied.headers().allow).toBe('POST');
    }
    const postLogin = await client.post('/wprus/login/', { data: {} });
    expect(postLogin.status()).toBe(405);
    expect(postLogin.headers().allow).toBe('GET');
    expect((await client.put('/wprus/logout/')).status()).toBe(405);
    const unbound = await client.post('/wprus/token/', {
      data: { wprusdata: encryptMessage({ action: 'login', method: 'get', base_url: baseURL }) },
    });
    expect(unbound.status()).toBe(400);
    for (const action of ['token', 'login', 'logout', 'update']) {
      const mixed = await client.post('/wprus/' + action + '/', {
        params: { wprusdata: 'unexpected' }, data: { wprusdata: tokenData },
      });
      expect(mixed.status(), action).toBe(400);
      expect((await mixed.json()).data.code).toBe('mixed_request_data');
    }
    const mixedGet = await client.get('/wprus/login/', {
      params: { wprusdata: 'unexpected' }, data: { wprusdata: 'unexpected' },
    });
    expect(mixedGet.status()).toBe(400);
    expect(await readUser()).toEqual(before);
    const formTokenResponse = await client.post('/wprus/token/', { form: { wprusdata: tokenData } });
    expect(formTokenResponse.status()).toBe(400);
    const tokenResponse = await client.post('/wprus/token/', { data: { wprusdata: tokenData } });
    expect(tokenResponse.status()).toBe(200);
    const { nonce } = await tokenResponse.json() as { nonce: string };
    const formActionResponse = await client.post('/wprus/update/', { form: { token: nonce, wprusdata: data } });
    expect(formActionResponse.status()).toBe(403);
    expect(await readUser()).toEqual(before);
    for (const action of ['login', 'logout']) {
      await client.get(`/wprus/${action}/`, { params: { token: 'invalid-token', wprusdata: data } });
      expect(await readUser(), action).toEqual(before);
    }
  } finally {
    await client.dispose();
  }
});

test('an administrator cannot clear logs using an invalid request value', async ({ request }) => {
  const response = await request.post('/wp-admin/admin-ajax.php', {
    form: { action: 'wprus_clear_logs', nonce: 'invalid' },
  });
  expect(response.status()).toBe(403);
  expect((await response.json() as { success: boolean }).success).toBe(false);
});
