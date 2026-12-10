import { test, expect } from '../../../../../../../.anyape-wp-test-tools/e2e/test';
import fs from 'node:fs/promises';

test('WooCommerce keeps the original email when a connected site already uses the new address', async ({ page }) => {
  const account = '/wprus-test-my-account/?edit-account=1';
  const email = page.locator('#account_email');
  const originalEmail = 'wprus-alice@example.test';
  const credentialsFile = process.env.ANYAPE_WP_TEST_TOOLS_E2E_USERS_FILE;
  if (!credentialsFile) throw new Error('The browser-test secret file is missing.');
  const { token } = JSON.parse(await fs.readFile(credentialsFile, 'utf8')) as { token: string };

  await test.step('Sign in as the disposable subscriber and open My Account', async () => {
    await page.context().clearCookies();
    const login = await page.request.post('/wp-admin/admin-ajax.php', {
      headers: { 'X-WPRUS-Test-Token': token },
      form: { action: 'wprus_tests_login' },
    });
    expect(login.ok()).toBeTruthy();
    await page.goto(account);
    await expect(email).toHaveValue(originalEmail);
  });

  await test.step('Submit an address already in use at the simulated connected site', async () => {
    await page.locator('#account_first_name').fill('Alice');
    await page.locator('#account_last_name').fill('Test');
    await email.fill('existing@example.test');
    await page.locator('button[name="save_account_details"]').click();
    await expect(page.locator('.woocommerce-error')).toContainText('This email address is already in use.');
  });

  await test.step('Open My Account in a fresh request and check the saved address', async () => {
    await page.goto(account);
    await expect(email).toHaveValue(originalEmail);
  });
});
