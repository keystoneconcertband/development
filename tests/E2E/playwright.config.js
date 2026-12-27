// @ts-check
const { defineConfig, devices } = require('@playwright/test');
const path = require('path');

const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8099';
const parsed = new URL(baseURL);
const hostPort = `${parsed.hostname}:${parsed.port || (parsed.protocol === 'https:' ? '443' : '80')}`;

module.exports = defineConfig({
  testDir: path.join(__dirname, 'specs'),
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 1 : 0,
  timeout: 30_000,
  expect: {
    timeout: 7_500,
  },
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
  webServer: process.env.E2E_SKIP_WEBSERVER === '1'
    ? undefined
    : {
        command: `php ${path.join(__dirname, 'helpers', 'server.php')} ${hostPort}`,
        url: `${baseURL}/api/health.php`,
        reuseExistingServer: false,
        timeout: 20_000,
      },
});
