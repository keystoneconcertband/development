// @ts-check
const { test, expect } = require('@playwright/test');
const { resetTestDb } = require('./helpers');

test.describe('Public Booking & Join Forms', () => {
  test.beforeEach(() => {
    resetTestDb();
  });

  test('booking form enforces validation and submits successfully', async ({ page }) => {
    await page.goto('/book.php');
    await expect(page.locator('#jsCheck')).toHaveValue('enabled');

    // Empty submit is blocked by HTML5 constraint validation before AJAX fires
    await page.locator('#frmBook button[type="submit"]').click();
    expect(await page.locator('#frmBook').evaluate((form) => form.checkValidity())).toBe(false);
    await expect(page.locator('#txtName:invalid')).toBeVisible();

    // Satisfy 3-second anti-bot elapsed check without waiting 3s in CI
    await page.evaluate(() => {
      const ts = document.getElementById('formCreatedAt');
      if (ts) ts.value = String(Math.floor(Date.now() / 1000) - 10);
    });

    await page.locator('#txtName').fill('Civic Concert Committee');
    await page.locator('#txtPhone').fill('7175550188');
    await page.locator('#txtEmail').fill('committee@test.example');
    await page.locator('#txtComments').fill('Requesting availability for summer park concert.');

    await page.locator('#frmBook button[type="submit"]').click();
    await expect(page.locator('#formAlert')).toContainText('Thanks for submitting your information. We will reply shortly.');
  });

  test('join form enforces validation and submits successfully', async ({ page }) => {
    await page.goto('/join.php');
    await expect(page.locator('#jsCheck')).toHaveValue('enabled');

    // Empty submit is blocked by HTML5 constraint validation before AJAX fires
    await page.locator('#frmJoin button[type="submit"]').click();
    expect(await page.locator('#frmJoin').evaluate((form) => form.checkValidity())).toBe(false);
    await expect(page.locator('#txtName:invalid')).toBeVisible();

    await page.evaluate(() => {
      const ts = document.getElementById('formCreatedAt');
      if (ts) ts.value = String(Math.floor(Date.now() / 1000) - 10);
    });

    await page.locator('#txtName').fill('Jamie Percussionist');
    await page.locator('#txtPhone').fill('7175550177');
    await page.locator('#txtEmail').fill('jamie.perc@test.example');
    await page.locator('#txtPlayLength').fill('8 years');
    await page.locator('#clarinet').check();
    await page.locator('#txtComments').fill('Excited to audition!');

    await page.locator('#frmJoin button[type="submit"]').click();
    await expect(page.locator('#formAlert')).toContainText('Thanks for submitting your information. We will reply back shortly.');
  });
});
