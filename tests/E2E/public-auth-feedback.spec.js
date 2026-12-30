const { test, expect } = require('@playwright/test');
const { createActionTimings } = require('./support/action-timing.js');

// Invalid synthetic forms test the real UI with JavaScript enabled, without sending mail.
async function postForm(page, button, path) {
  const [response] = await Promise.all([
    page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === path),
    page.getByRole('button', { name: button, exact: true }).click(),
  ]);
  return response;
}

test('registration reports only the invalid field and keeps nonsensitive values in ES and GL', async ({ browser }, testInfo) => {
  const timing = createActionTimings(testInfo, 'registration-errors', 'visitor');
  const context = await browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (194 + testInfo.retry) } });
  try {
    const page = await context.newPage();
    const attempts = [
      { path: '/es/registro', button: 'Crear cuenta', email: 'correo-invalido', password: 'synthetic-long-password', invalid: '#email', message: 'correo electrónico válida' },
      { path: '/gl/rexistro', button: 'Crear conta', email: 'synthetic@example.test', password: 'short', invalid: '#password', message: '12 caracteres' },
      { path: '/gl/rexistro', button: 'Crear conta', email: '', password: 'synthetic-long-password', invalid: '#email', message: 'correo electrónico válido' },
      { path: '/es/registro', button: 'Crear cuenta', email: 'synthetic@example.test', password: 'short', invalid: '#password', message: '12 caracteres' },
      { path: '/es/registro', button: 'Crear cuenta', email: 'correo-invalido', password: 'synthetic-long-password', invalid: '#email', message: 'correo electrónico válida' },
    ];
    for (const [index, attempt] of attempts.entries()) {
      await page.goto(attempt.path);
      await expect(page.locator('#public-name')).toHaveAttribute('maxlength', '80');
      await page.locator('#public-name').fill('Nome de proba');
      await page.locator('#email').fill(attempt.email);
      await page.locator('#password').fill(attempt.password);
      const invalid = timing.start('registration-invalid-' + (index + 1), page);
      const response = await postForm(page, attempt.button, attempt.path);
      expect(response.status()).toBe(422);
      await expect(page.getByRole('alert')).toContainText(attempt.message);
      invalid();
      await expect(page.locator('form.auth-form [aria-invalid="true"]')).toHaveCount(1);
      await expect(page.locator(attempt.invalid)).toHaveAttribute('aria-describedby', 'registration-error');
      await expect(page.locator(attempt.invalid)).toHaveAttribute('aria-invalid', 'true');
      await expect(page.locator('#public-name')).toHaveValue('Nome de proba');
      await expect(page.locator('#email')).toHaveValue(attempt.email);
      await expect(page.locator('#password')).toHaveValue('');
    }
    await page.goto('/es/registro');
    await page.locator('#public-name').fill('Nome de proba');
    await page.locator('#email').fill('correo-invalido');
    await page.locator('#password').fill('synthetic-long-password');
    const rateLimited = timing.start('registration-rate-limited', page);
    const limited = await postForm(page, 'Crear cuenta', '/es/registro');
    expect(limited.status()).toBe(429);
    expect(Number(limited.headers()['retry-after'])).toBeGreaterThan(0);
    await expect(page.getByRole('alert')).toContainText('espera');
    rateLimited();
    await expect(page.locator('form.auth-form [aria-invalid="true"]')).toHaveCount(0);
    await expect(page.locator('#public-name')).toHaveValue('Nome de proba');
    await expect(page.locator('#email')).toHaveValue('correo-invalido');
    await expect(page.locator('#password')).toHaveValue('');
    await timing.attach();
  } finally {
    await context.close();
  }
});

test('malformed recovery and verification emails are actionable, while valid unknown emails remain generic', async ({ browser }, testInfo) => {
  const timing = createActionTimings(testInfo, 'recovery-errors', 'visitor');
  const context = await browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (197 + testInfo.retry) } });
  try {
    const page = await context.newPage();
    for (const [key, path, field, generic] of [
      ['recovery', '/recuperar-contrasena', '#password-reset-email', 'Si existe una cuenta con ese correo'],
      ['verification', '/verificar-email', '#verification-email', 'Si existe una cuenta pendiente de verificación'],
    ]) {
      for (const email of ['', 'correo-malformado']) {
        await page.goto(path);
        await page.locator(field).fill(email);
        const invalid = timing.start(key + '-invalid', page);
        const response = await postForm(page, 'Enviar enlace', path);
        expect(response.status()).toBe(422);
        await expect(page.getByRole('alert')).toContainText('Introduce una dirección de correo electrónico válida.');
        invalid();
        await expect(page.locator(field)).toHaveAttribute('aria-invalid', 'true');
        await expect(page.locator(field)).toHaveValue(email);
      }
      await page.goto(path);
      await page.locator(field).fill('unknown-browser-feedback@example.test');
      const accepted = timing.start(key + '-generic-success', page);
      const response = await postForm(page, 'Enviar enlace', path);
      expect(response.status()).toBe(200);
      await expect(page.getByRole('status')).toContainText(generic);
      accepted();
      await expect(page.locator(field)).not.toHaveAttribute('aria-invalid', 'true');
      await expect(page.getByRole('link', { name: 'Volver al acceso' })).toBeVisible();
    }
    await timing.attach();
  } finally {
    await context.close();
  }
});
