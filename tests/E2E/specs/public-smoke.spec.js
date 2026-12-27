// @ts-check
const { test, expect } = require('@playwright/test');

const PUBLIC_PAGES = [
  '/index.php',
  '/concerts.php',
  '/conductors.php',
  '/donate.php',
  '/roster.php',
  '/music.php',
  '/privacy.php',
  '/book.php',
  '/join.php',
];

test.describe('Public Pages & Asset Integrity Smoke Tests', () => {
  test('all public pages load with zero page errors and valid local SRI assets', async ({ page, baseURL }) => {
    const origin = new URL(baseURL).origin;

    for (const path of PUBLIC_PAGES) {
      const pageErrors = [];
      const failedLocalRequests = [];

      const onPageError = (err) => pageErrors.push(err.message);
      const onResponse = (res) => {
        if (res.url().startsWith(origin) && res.status() >= 400) {
          failedLocalRequests.push(`${res.status()} ${res.url()}`);
        }
      };

      page.on('pageerror', onPageError);
      page.on('response', onResponse);

      const response = await page.goto(path, { waitUntil: 'domcontentloaded' });
      expect(response && response.status(), `Expected 200 on ${path}`).toBe(200);

      // Verify local /assets/ scripts include SHA-384 SRI and stylesheets/scripts include ?v= cache-busting
      const assetIssues = await page.evaluate(() => {
        const issues = [];
        document.querySelectorAll('link[rel="stylesheet"][href^="/assets/"]').forEach((el) => {
          const href = el.getAttribute('href') || '';
          if (!/\?v=\d+/.test(href)) {
            issues.push(`missing ?v= on stylesheet ${href}`);
          }
        });
        document.querySelectorAll('script[src^="/assets/"]').forEach((el) => {
          const src = el.getAttribute('src') || '';
          const integrity = el.getAttribute('integrity') || '';
          if (!/\?v=\d+/.test(src)) {
            issues.push(`missing ?v= on script ${src}`);
          }
          if (!integrity.startsWith('sha384-')) {
            issues.push(`missing sha384 SRI on script ${src}`);
          }
        });
        return issues;
      });

      expect(assetIssues, `Asset cache-busting / SRI issues on ${path}`).toEqual([]);
      expect(pageErrors, `Uncaught JS errors on ${path}`).toEqual([]);
      expect(failedLocalRequests, `Failed local requests on ${path}`).toEqual([]);

      page.off('pageerror', onPageError);
      page.off('response', onResponse);
    }
  });

  test('public homepage and concerts page display seeded content', async ({ page }) => {
    await page.goto('/index.php');
    await expect(page.locator('body')).toContainText('Rehearsal Reminder');

    await page.goto('/concerts.php');
    await expect(page.locator('body')).toContainText('Upcoming Summer Concert');
  });
});
