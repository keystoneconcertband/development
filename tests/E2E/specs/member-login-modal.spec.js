// @ts-check
const { test, expect } = require('@playwright/test');
const { resetTestDb, getOtpForEmail } = require('./helpers');

test.describe('Member Login Modal Flow', () => {
  test.beforeEach(() => {
    resetTestDb();
  });

  test('validates email, handles step 2 OTP cooldown, reset, and full sign-in', async ({ page }) => {
    await page.goto('/roster.php');

    await page.locator('button[data-bs-target="#loginModal"]').click();
    await expect(page.locator('#loginModal')).toBeVisible();

    // Empty email validation
    await page.locator('#memberLogin').click();
    await expect(page.locator('#loginAlert')).toContainText('Please enter your email address to continue.');

    // Step 1 -> Step 2 transition for musician
    await page.locator('#email').fill('musician@test.example');
    await page.locator('#memberLogin').click();

    await expect(page.locator('#div_auth')).toBeVisible();
    await expect(page.locator('#email')).toHaveAttribute('readonly', '');
    await expect(page.locator('#btnChangeEmail')).toBeVisible();
    await expect(page.locator('#memberLoginText')).toHaveText('Log In');
    await expect(page.locator('#btnResendCode')).toBeDisabled();
    await expect(page.locator('#btnResendCode')).toContainText('Resend code (');

    // Change Email resets back to Step 1
    await page.locator('#btnChangeEmail').click();
    await expect(page.locator('#div_auth')).toBeHidden();
    await expect(page.locator('#btnChangeEmail')).toBeHidden();
    await expect(page.locator('#memberLoginText')).toHaveText('Continue');
    await expect(page.locator('#email')).not.toHaveAttribute('readonly', '');

    // Complete login as admin using generated OTP
    await page.locator('#email').fill('admin@test.example');
    await page.locator('#memberLogin').click();
    await expect(page.locator('#div_auth')).toBeVisible();

    const otp = getOtpForEmail('admin@test.example');
    expect(otp).toMatch(/^\d{6}$/);

    await page.locator('#auth_cd').fill(otp);
    await page.locator('#memberLogin').click();

    await page.waitForURL(/\/members\/index\.php/);
    await expect(page.locator('h2')).toContainText('Hey there Webmaster Jordan');
  });
});
