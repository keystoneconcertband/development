// @ts-check
const { test, expect } = require('@playwright/test');
const { resetTestDb, loginViaModal } = require('./helpers');

test.describe('Authenticated Member Portal Smoke Tests', () => {
  test.beforeEach(() => {
    resetTestDb();
  });

  test('member area, schedule, and music tables load and initialize DataTables', async ({ page, baseURL }) => {
    const origin = new URL(baseURL).origin;
    const pageErrors = [];
    const failedLocalRequests = [];

    page.on('pageerror', (err) => pageErrors.push(err.message));
    page.on('response', (res) => {
      if (res.url().startsWith(origin) && res.status() >= 400) {
        failedLocalRequests.push(`${res.status()} ${res.url()}`);
      }
    });

    await loginViaModal(page, 'admin@test.example');
    await expect(page.locator('h2')).toContainText('Hey there Webmaster Jordan');

    await page.goto('/members/schedule.php');
    await expect(page.locator('#kcbScheduleTable')).toBeVisible();
    await expect(page.locator('#kcbScheduleTable_wrapper, .dt-container').first()).toBeVisible();
    await expect(page.locator('#kcbScheduleTable')).toContainText('Upcoming Summer Concert');

    await page.goto('/members/music.php');
    await expect(page.locator('#kcbMusicTable')).toBeVisible();
    await expect(page.locator('#kcbMusicTable_wrapper, .dt-container').first()).toBeVisible();
    await expect(page.locator('#kcbMusicTable')).toContainText('Stars and Stripes Test March');

    expect(pageErrors).toEqual([]);
    expect(failedLocalRequests).toEqual([]);
  });
});
