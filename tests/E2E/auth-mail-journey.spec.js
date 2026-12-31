const { test, expect } = require('@playwright/test');
const { createHash, randomUUID } = require('node:crypto');
const { readFileSync, unlinkSync } = require('node:fs');
const { join } = require('node:path');
const { totpCode } = require('./support/totp.cjs');

test.use({ trace: 'off', screenshot: 'off', video: 'off' });
test.beforeEach(({ browserName }, testInfo) => {
  testInfo.annotations.push({ type: 'sensitive-diagnostics', description: browserName });
});

const locales = [
  { key: 'es', register: '/es/registro', create: 'Crear cuenta', check: 'Comprueba tu correo', kicker: 'Un paso más', verify: '/verificar-email', resetRequest: '/recuperar-contrasena', send: 'Enviar enlace', reset: 'Nueva contraseña', change: 'Cambiar contraseña', mismatch: 'Las contraseñas no coinciden', success: 'Tu contraseña se ha actualizado', access: '/es/acceder', expired: 'Este enlace ya no es válido o ha caducado', login: 'Acceder' },
  { key: 'gl', register: '/gl/rexistro', create: 'Crear conta', check: 'Comproba o teu correo', kicker: 'Un paso máis', verify: '/gl/verificar-correo', resetRequest: '/gl/recuperar-contrasinal', send: 'Enviar ligazón', reset: 'Novo contrasinal', change: 'Cambiar o contrasinal', mismatch: 'Os contrasinais non coinciden', success: 'O teu contrasinal actualizouse', access: '/gl/entrar', expired: 'Esta ligazón xa non é válida ou caducou', login: 'Entrar' },
];

function takeLink(mailbox, recipient, path, origin) {
  const message = JSON.parse(readFileSync(mailbox, 'utf8'));
  unlinkSync(mailbox);
  expect(message.recipient === recipient, 'Mailbox recipient corresponds to the fixture').toBe(true);
  const links = message.body.match(/https?:\/\/[^\s]+/g) || [];
  const url = links.map(link => new URL(link)).find(candidate => candidate.origin === origin && candidate.pathname.startsWith(path + '/'));
  expect(Boolean(url && /^[a-f0-9]{64}$/.test(url.pathname.slice(path.length + 1))), 'Expected one-use link for this locale and origin').toBe(true);
  return url.href;
}

function assertPrivate(response) {
  expect(response.headers()['cache-control']).toContain('no-store');
  expect(response.headers()['referrer-policy']).toBe('no-referrer');
}

async function submit(page, button) {
  const [response] = await Promise.all([
    page.waitForResponse(item => item.request().method() === 'POST' && item.request().isNavigationRequest()),
    page.getByRole('button', { name: button, exact: true }).click(),
  ]);
  return response;
}

async function recoverWithSecondFactor(browser, page, mailbox, recipient, password, origin, privateValues) {
  await page.goto('/es/cuenta/seguridad/2fa/configurar');
  const secret = (await page.locator('#two-factor-secret').textContent()).trim();
  privateValues.push(secret);
  const code = totpCode(secret);
  privateValues.push(code);
  await page.locator('#current-password').fill(password);
  await page.locator('#code').fill(code);
  const enabled = await submit(page, 'Activar 2FA');
  expect(enabled.status()).toBe(200);
  assertPrivate(enabled);
  const codes = await page.locator('.auth-code-list code').allTextContents();
  expect(codes.length).toBe(10);
  privateValues.push(...codes);
  const newPassword = 'Synthetic-recovery-password-789';
  privateValues.push(newPassword);

  const recovery = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
  try {
    const other = await recovery.newPage();
    await other.goto('/recuperar-contrasena');
    await other.locator('#password-reset-email').fill(recipient);
    expect((await submit(other, 'Enviar enlace')).status()).toBe(200);
    const link = takeLink(mailbox, recipient, '/recuperar-contrasena', origin);
    assertPrivate(await other.goto(link));
    await expect(other.locator('#second-factor')).toBeVisible();
    await other.locator('#new-password').fill(newPassword);
    await other.locator('#password-confirmation').fill(newPassword);
    const denied = await submit(other, 'Cambiar contraseña');
    expect(denied.status()).toBe(422);
    assertPrivate(denied);
    await expect(other.locator('#second-factor')).toHaveAttribute('aria-invalid', 'true');
    await other.locator('#second-factor').fill(codes[0]);
    await other.locator('#new-password').fill(newPassword);
    await other.locator('#password-confirmation').fill(newPassword);
    expect((await submit(other, 'Cambiar contraseña')).status()).toBe(303);
    await expect(other).toHaveURL(/\/es\/acceder$/);
    expect((await other.goto(link)).status()).toBe(410);
    await page.goto('/es/perfil');
    await expect(page).toHaveURL(/\/es\/acceder$/);

    await other.goto('/es/acceder');
    await other.locator('[name="_username"]').fill(recipient);
    await other.locator('[name="_password"]').fill(newPassword);
    await other.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(other).toHaveURL(/\/es\/cuenta\/seguridad\/2fa\/verificar$/);
    await other.locator('#code').fill(codes[0]);
    expect((await submit(other, 'Verificar')).status()).toBe(422);
    await other.locator('#code').fill(codes[1]);
    await other.getByRole('button', { name: 'Verificar', exact: true }).click();
    await expect(other).toHaveURL(/\/es$/);
  } finally {
    await recovery.close();
  }
}

for (const [index, locale] of locales.entries()) {
  test(locale.key + ': complete verification and password recovery via isolated mailbox', async ({ browser }, testInfo) => {
    test.setTimeout(90000);
    const directory = process.env.E2E_MAILBOX_DIR;
    expect(Boolean(directory), 'Private test mailbox must be configured').toBe(true);
    const recipient = 'mail-journey-' + randomUUID() + '@example.test';
    const mailbox = join(directory, createHash('sha256').update(recipient).digest('hex') + '.json');
    const before = 'Synthetic-old-password-123';
    const after = 'Synthetic-new-password-456';
    const privateValues = [before, after];
    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (232 + index * 3 + testInfo.retry) } });
    try {
      const page = await context.newPage();
      await page.goto(locale.register);
      const origin = new URL(page.url()).origin;
      await page.locator('#email').fill(recipient);
      await page.locator('#password').fill(before);
      expect((await submit(page, locale.create)).status()).toBe(200);
      await expect(page.getByRole('heading', { name: locale.check, exact: true })).toBeVisible();
      await expect(page.locator('.section-kicker')).toHaveText(locale.kicker);
      const initialVerification = takeLink(mailbox, recipient, locale.verify, origin);
      await page.goto(locale.verify);
      await page.locator('#verification-email').fill(recipient);
      expect((await submit(page, locale.send)).status()).toBe(200);
      const verification = takeLink(mailbox, recipient, locale.verify, origin);
      expect(verification !== initialVerification, 'Resending creates a fresh link').toBe(true);
      const superseded = await page.goto(initialVerification);
      expect(superseded.status()).toBe(410);
      assertPrivate(superseded);
      const accepted = await page.goto(verification);
      expect(accepted.status()).toBe(200);
      assertPrivate(accepted);
      await expect(page.locator('html')).toHaveAttribute('lang', locale.key);
      await expect(page.getByRole('heading', { name: 'Correo verificado', exact: true })).toBeVisible();
      await expect(page.locator('.nav-language__options')).toHaveCount(0);
      const reused = await page.goto(verification);
      expect(reused.status()).toBe(410);
      assertPrivate(reused);
      await expect(page.getByRole('heading', { name: locale.expired, exact: true })).toBeVisible();
      await page.goto(locale.resetRequest);
      await page.locator('#password-reset-email').fill(recipient);
      expect((await submit(page, locale.send)).status()).toBe(200);
      const reset = takeLink(mailbox, recipient, locale.resetRequest, origin);
      const resetPage = await page.goto(reset);
      expect(resetPage.status()).toBe(200);
      assertPrivate(resetPage);
      await expect(page.getByRole('heading', { name: locale.reset, exact: true })).toBeVisible();
      await expect(page.locator('html')).toHaveAttribute('lang', locale.key);
      await page.locator('#new-password').fill(after);
      await page.locator('#password-confirmation').fill(before);
      const mismatch = await submit(page, locale.change);
      expect(mismatch.status()).toBe(422);
      assertPrivate(mismatch);
      await expect(page.getByRole('alert')).toContainText(locale.mismatch);
      await expect(page.locator('#password-confirmation')).toHaveAccessibleDescription(new RegExp(locale.mismatch));
      await expect(page.locator('#new-password')).toHaveValue('');
      await expect(page.locator('#password-confirmation')).toHaveValue('');
      await page.locator('#new-password').fill(after);
      await page.locator('#password-confirmation').fill(after);
      const changed = await submit(page, locale.change);
      expect(changed.status()).toBe(303);
      await expect(page).toHaveURL(new RegExp(locale.access + '$'));
      await expect(page.locator('.flash-success')).toContainText(locale.success);
      expect((await page.goto(reset)).status()).toBe(410);
      await page.goto(locale.access);
      await page.locator('[name="_username"]').fill(recipient);
      await page.locator('[name="_password"]').fill(before);
      await page.getByRole('button', { name: locale.login, exact: true }).click();
      await expect(page).toHaveURL(new RegExp(locale.access + '$'));
      await expect(page.getByRole('alert')).toBeVisible();
      await page.locator('[name="_username"]').fill(recipient);
      await page.locator('[name="_password"]').fill(after);
      await page.getByRole('button', { name: locale.login, exact: true }).click();
      await expect(page).toHaveURL(new RegExp('/' + locale.key + '$'));
      if (locale.key === 'es') {
        await recoverWithSecondFactor(browser, page, mailbox, recipient, after, origin, privateValues);
      }
    } catch (error) {
      // A failure in a token navigation may include its URL; do not emit secrets in reports.
      let message = String(error.message).replace(/[a-f0-9]{64}/g, '[redacted]');
      for (const value of privateValues) {
        if (value) message = message.replaceAll(value, '[redacted]');
      }
      // eslint-disable-next-line preserve-caught-error -- Raw cause can contain a one-use credential.
      throw new Error(message);
    } finally {
      try { unlinkSync(mailbox); } catch { /* Already consumed or never written. */ }
      await context.close();
    }
  });
}
