const { test, expect } = require('@playwright/test');
const { PNG } = require('pngjs');
const jsQR = require('jsqr');
const { totpCode } = require('./support/totp.cjs');
const { captureSurface } = require('./support/surface-capture.js');

// The setup symbol and its underlying secret must never enter diagnostic artifacts,
// even though these accounts are isolated disposable CI fixtures.
test.use({ trace: 'off', screenshot: 'off', video: 'off' });
test.beforeEach(({ browserName }, testInfo) => {
  testInfo.annotations.push({ type: 'sensitive-diagnostics', description: browserName });
});

function fixtureEmail(base, actor, retry) {
  const at = base.lastIndexOf('@');
  return base.slice(0, at) + '+serial-' + actor + '-' + retry + base.slice(at);
}

const actors = [
  {
    key: 'qr-account',
    email: process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test',
    password: process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456',
    setup: '/es/cuenta/seguridad/2fa/configurar',
  },
  {
    key: 'qr-admin',
    email: process.env.E2E_ADMIN_EMAIL || 'e2e-admin@example.test',
    password: process.env.E2E_ADMIN_PASSWORD || 'E2eAdmin!123456',
    setup: '/admin/2fa/setup',
  },
];

async function assertScansExactUri(page, expectedUri) {
  const qr = page.locator('#two-factor-qr');
  await expect(qr).toBeVisible();
  const png = PNG.sync.read(await qr.screenshot({ animations: 'disabled' }));
  const decoded = jsQR(Uint8ClampedArray.from(png.data), png.width, png.height);
  // Only booleans are asserted: assertion output cannot reveal the QR payload.
  expect(decoded?.data === expectedUri, 'QR payload must match the manual provisioning URI').toBe(true);
}

function assertPrivateSetup(response) {
  expect(response.headers()['cache-control']).toContain('no-store');
  expect(response.headers()['referrer-policy']).toBe('no-referrer');
  expect(response.headers()['content-security-policy']).toContain("default-src 'self'");
  expect(response.headers()['content-security-policy']).not.toContain('data:');
}

for (const [index, actor] of actors.entries()) {
  test(actor.key + ' QR scans locally and activates the same secret', async ({ browser }, testInfo) => {
    test.setTimeout(60_000);
    const context = await browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (160 + index * 3 + testInfo.retry) } });
    try {
      const page = await context.newPage();
      await page.goto('/es/acceder');
      await page.getByLabel('Correo electrónico').fill(fixtureEmail(actor.email, actor.key, testInfo.retry));
      await page.getByLabel('Contraseña', { exact: true }).fill(actor.password);
      await page.getByRole('button', { name: 'Acceder', exact: true }).click();
      if (actor.key === 'qr-admin') await expect(page).toHaveURL(/\/admin\/2fa\/setup$/);
      else await expect(page).toHaveURL(/\/es\/?$/);
      const response = await page.goto(actor.setup);
      expect(response.status()).toBe(200);
      assertPrivateSetup(response);
      const expectedUri = (await page.locator('#provisioning-uri').textContent()).trim();
      const secret = new URL(expectedUri).searchParams.get('secret');
      expect(Boolean(secret) && secret === (await page.locator('#two-factor-secret').textContent()).trim(), 'QR and manual secret must identify the same setup').toBe(true);
      for (const viewport of [{ width: 320, height: 740 }, { width: 375, height: 812 }, { width: 768, height: 1024 }, { width: 1280, height: 800 }, { width: 1440, height: 900 }]) {
        const key = actor.key === 'qr-account' ? 'account-two-factor-setup' : 'admin-two-factor-setup';
        await captureSurface(page, testInfo, { key, path: actor.setup }, viewport);
        await assertScansExactUri(page, expectedUri);
      }
      if (actor.key === 'qr-account') {
        await captureSurface(page, testInfo, { key: 'gl-account-two-factor-setup', path: '/gl/conta/seguridade/2fa/configurar' }, { width: 320, height: 740 });
        await expect(page.getByRole('heading', { level: 1 })).toContainText('autenticación de dous factores');
        await assertScansExactUri(page, expectedUri);
        await page.goto(actor.setup);
      }

      await page.getByLabel('Contraseña actual').fill('incorrecta');
      await page.getByLabel('Código de 6 dígitos').fill(totpCode(secret));
      const [bad] = await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === actor.setup),
        page.getByRole('button', { name: 'Activar 2FA', exact: true }).click(),
      ]);
      expect(bad.status()).toBe(422);
      assertPrivateSetup(bad);
      await expect(page.getByRole('alert')).toContainText('Comprueba tu contraseña actual');
      await expect(page.locator('#current-password')).toHaveAttribute('aria-invalid', 'true');
      await expect(page.locator('#code')).not.toHaveAttribute('aria-invalid', 'true');
      await assertScansExactUri(page, expectedUri);

      const now = Math.floor(Date.now() / 1000);
      const validWindow = new Set([-90, -60, -30, 0, 30, 60, 90].map((offset) => totpCode(secret, now + offset)));
      const invalidCode = ['000000', '111111', '222222', '333333', '444444', '555555', '666666', '777777'].find((code) => !validWindow.has(code));
      await page.getByLabel('Contraseña actual').fill(actor.password);
      await page.getByLabel('Código de 6 dígitos').fill(invalidCode);
      const [invalid] = await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === actor.setup),
        page.getByRole('button', { name: 'Activar 2FA', exact: true }).click(),
      ]);
      expect(invalid.status()).toBe(422);
      assertPrivateSetup(invalid);
      await expect(page.getByRole('alert')).toContainText('El código no es válido');
      await expect(page.locator('#code')).toHaveAttribute('aria-invalid', 'true');
      await expect(page.locator('#current-password')).not.toHaveAttribute('aria-invalid', 'true');
      await assertScansExactUri(page, expectedUri);

      await page.getByLabel('Contraseña actual').fill(actor.password);
      await page.getByLabel('Código de 6 dígitos').fill(totpCode(secret));
      const [success] = await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === actor.setup),
        page.getByRole('button', { name: 'Activar 2FA', exact: true }).click(),
      ]);
      expect(success.status()).toBe(200);
      assertPrivateSetup(success);
      await expect(page.getByRole('heading', { name: 'Códigos de recuperación' })).toBeVisible();
      await expect(page.locator('.auth-code-list code')).toHaveCount(10);
      await expect(page.locator('#two-factor-qr')).toHaveCount(0);
    } finally {
      await context.close();
    }
  });
}
