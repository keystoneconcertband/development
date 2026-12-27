// @ts-check
const { execFileSync } = require('child_process');
const path = require('path');

const DB_HELPER = path.join(__dirname, '..', 'helpers', 'db.php');

function resetTestDb() {
  execFileSync('php', [DB_HELPER, 'reset'], { encoding: 'utf8' });
}

function getOtpForEmail(email) {
  return execFileSync('php', [DB_HELPER, 'get-otp', email], { encoding: 'utf8' }).trim();
}

async function loginViaModal(page, email) {
  await page.goto('/roster.php');
  await page.locator('button[data-bs-target="#loginModal"]').click();
  await page.locator('#loginModal').waitFor({ state: 'visible' });

  await page.locator('#email').fill(email);
  await page.locator('#memberLogin').click();
  await page.locator('#div_auth').waitFor({ state: 'visible' });

  const otp = getOtpForEmail(email);
  await page.locator('#auth_cd').fill(otp);
  await page.locator('#memberLogin').click();
  await page.waitForURL(/\/members\/index\.php/);
}

module.exports = {
  resetTestDb,
  getOtpForEmail,
  loginViaModal,
};
