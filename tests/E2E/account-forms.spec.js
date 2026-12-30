const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');
const { readFile } = require('node:fs/promises');
const { createActionTimings } = require('./support/action-timing.js');
const { totpCode } = require('./support/totp.cjs');

// The accounts and secrets are disposable CI fixtures. Do not retain traces,
// screenshots or videos containing password fields or recovery codes.
test.use({ trace: 'off', screenshot: 'off', video: 'off' });
test.beforeEach(({ browserName }, testInfo) => {
  testInfo.annotations.push({ type: 'sensitive-diagnostics', description: browserName });
});

const fixtureEmail = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
const fixturePassword = process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456';

function accountEmail(actor, retry) {
  const at = fixtureEmail.lastIndexOf('@');
  return `${fixtureEmail.slice(0, at)}+serial-${actor}-${retry}${fixtureEmail.slice(at)}`;
}

async function enterCredentials(page, email, password) {
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill(email);
  await page.getByLabel('Contraseña', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'Acceder', exact: true }).click();
}

async function login(page, email, password) {
  await enterCredentials(page, email, password);
  await expect(page).toHaveURL(/\/es\/?$/);
}

async function isolatedContext(browser, index, retry) {
  return browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-For': `198.51.100.${130 + index * 3 + retry}` }, acceptDownloads: true });
}

async function downloadPrivateExport(page, email, newPassword) {
  await page.goto('/es/perfil');
  await page.getByRole('link', { name: /Privacidad y datos/ }).click();
  await expect(page).toHaveURL(/\/es\/cuenta\/privacidad$/);
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    page.getByRole('link', { name: /Descargar JSON/ }).click(),
  ]);
  expect(download.suggestedFilename()).toBe('fartura-data.json');
  const file = await download.path();
  const json = await readFile(file, 'utf8');
  const parsed = JSON.parse(json);
  expect(parsed.schema_version).toBe(1);
  expect(parsed.account.email).toBe(email);
  expect(Object.hasOwn(parsed.account, 'password_hash')).toBe(false);
  expect(Object.hasOwn(parsed.account, 'two_factor_secret')).toBe(false);
  expect(Object.hasOwn(parsed.account, 'two_factor_recovery_codes')).toBe(false);
  expect(json.includes(newPassword) || json.includes(fixturePassword)).toBe(false);
}

test('password change revokes all old sessions; privacy export and account closure work from the UI', async ({ browser }, testInfo) => {
  test.setTimeout(90_000);
  const timing = createActionTimings(testInfo, 'account-security', 'reader');
  const email = accountEmail('security', testInfo.retry);
  const newPassword = 'Fixture!' + randomUUID();
  const primary = await isolatedContext(browser, 0, testInfo.retry);
  const secondary = await isolatedContext(browser, 1, testInfo.retry);
  try {
    const page = await primary.newPage();
    const other = await secondary.newPage();
    await login(page, email, fixturePassword);
    await login(other, email, fixturePassword);
    await page.goto('/es/cuenta/seguridad');
    await expect(page.locator('.session-item')).toHaveCount(2);

    const form = page.locator('section[aria-labelledby="password-title"] form');
    await form.getByLabel('Contraseña actual').fill('incorrecta');
    await form.getByLabel('Nueva contraseña', { exact: true }).fill(newPassword);
    await form.getByLabel('Repite la nueva contraseña').fill(newPassword);
    await form.getByRole('button', { name: 'Cambiar contraseña' }).click();
    await expect(page.getByRole('alert')).toContainText('Comprueba tu contraseña actual');
    await other.goto('/es/perfil');
    await expect(other).toHaveURL(/\/es\/perfil$/);

    await form.getByLabel('Contraseña actual').fill(fixturePassword);
    await form.getByLabel('Nueva contraseña', { exact: true }).fill(newPassword);
    await form.getByLabel('Repite la nueva contraseña').fill(newPassword);
    const passwordChanged = timing.start('password-change', page);
    await form.getByRole('button', { name: 'Cambiar contraseña' }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    passwordChanged();
    await other.goto('/es/cuenta/seguridad');
    await expect(other).toHaveURL(/\/es\/acceder(?:\?.*)?$/);
    await enterCredentials(page, email, fixturePassword);
    await expect(page.getByRole('alert')).toBeVisible();
    await login(page, email, newPassword);
    await downloadPrivateExport(page, email, newPassword);

    const closure = page.locator('form[action$="/privacidad/eliminar"]');
    await closure.getByLabel('Contraseña actual').fill('incorrecta');
    await closure.getByRole('button', { name: 'Cerrar y anonimizar mi cuenta' }).click();
    await expect(page.getByRole('alert')).toContainText('No se pudo confirmar el cierre');
    await expect(closure).toBeVisible();
    await closure.getByLabel('Contraseña actual').fill(newPassword);
    const accountClosed = timing.start('account-close', page);
    await closure.getByRole('button', { name: 'Cerrar y anonimizar mi cuenta' }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    accountClosed();
    await enterCredentials(page, email, newPassword);
    await expect(page.getByRole('alert')).toBeVisible();
    await page.goto('/es/cuenta/privacidad');
    await expect(page).toHaveURL(/\/es\/acceder(?:\?.*)?$/);
    await timing.attach();
  } finally {
    await primary.close();
    await secondary.close();
  }
});

test('two-factor setup, challenge and disabling use the real account forms', async ({ browser }, testInfo) => {
  test.setTimeout(75_000);
  const timing = createActionTimings(testInfo, 'account-second-factor', 'reader');
  const email = accountEmail('two-factor', testInfo.retry);
  const setupContext = await isolatedContext(browser, 2, testInfo.retry);
  const challengeContext = await isolatedContext(browser, 3, testInfo.retry);
  try {
    const page = await setupContext.newPage();
    await login(page, email, fixturePassword);
    await page.goto('/es/cuenta/seguridad');
    await page.getByRole('link', { name: /Activar 2FA/ }).click();
    await expect(page).toHaveURL(/\/2fa\/configurar$/);
    const secret = (await page.locator('#two-factor-secret').textContent()).trim();
    await page.getByLabel('Contraseña actual').fill('incorrecta');
    await page.getByLabel('Código de 6 dígitos').fill(totpCode(secret));
    await page.getByRole('button', { name: 'Activar 2FA', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('Comprueba tu contraseña actual');
    await page.getByLabel('Contraseña actual').fill(fixturePassword);
    await page.getByLabel('Código de 6 dígitos').fill(totpCode(secret));
    const activation = timing.start('second-factor-enable', page);
    await page.getByRole('button', { name: 'Activar 2FA', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Códigos de recuperación' })).toBeVisible();
    activation();
    const codes = await page.locator('.auth-code-list code').allTextContents();
    expect(codes.length).toBe(10);
    await page.getByRole('link', { name: 'Continuar', exact: true }).click();
    await expect(page.getByText('La autenticación de dos factores está activada', { exact: false })).toBeVisible();

    const challenged = await challengeContext.newPage();
    await enterCredentials(challenged, email, fixturePassword);
    await expect(challenged).toHaveURL(/\/es\/cuenta\/seguridad\/2fa\/verificar$/);
    await challenged.getByLabel('Código', { exact: true }).fill('INVALIDO');
    await challenged.getByRole('button', { name: 'Verificar', exact: true }).click();
    await expect(challenged.getByRole('alert')).toContainText('El código no es válido');
    await challenged.getByLabel('Código', { exact: true }).fill(codes[0].trim());
    const verified = timing.start('second-factor-verify', challenged);
    await challenged.getByRole('button', { name: 'Verificar', exact: true }).click();
    await expect(challenged).toHaveURL(/\/es\/?$/);
    verified();
    await challenged.goto('/es/cuenta/seguridad');
    const disable = challenged.locator('form[action$="/2fa/desactivar"]');
    await disable.getByLabel('Contraseña actual', { exact: true }).fill(fixturePassword);
    await disable.getByLabel('Código TOTP o de recuperación').fill(codes[1].trim());
    const disabled = timing.start('second-factor-disable', challenged);
    await disable.getByRole('button', { name: 'Desactivar 2FA', exact: true }).click();
    await expect(challenged.getByRole('link', { name: /Activar 2FA/ })).toBeVisible();
    disabled();
    await expect(disable).toHaveCount(0);
    await challenged.reload();
    await expect(challenged.getByRole('link', { name: /Activar 2FA/ })).toBeVisible();
    await timing.attach();
  } finally {
    await setupContext.close();
    await challengeContext.close();
  }
});

test('email change rejects the current address, then requires verification and revokes sessions', async ({ browser }, testInfo) => {
  test.setTimeout(60_000);
  const timing = createActionTimings(testInfo, 'account-email', 'reader');
  const email = accountEmail('email-change', testInfo.retry);
  const newEmail = `changed-${randomUUID()}@example.test`;
  const primary = await isolatedContext(browser, 4, testInfo.retry);
  const secondary = await isolatedContext(browser, 5, testInfo.retry);
  try {
    const page = await primary.newPage();
    const other = await secondary.newPage();
    await login(page, email, fixturePassword);
    await login(other, email, fixturePassword);
    await page.goto('/es/cuenta/seguridad');
    const form = page.locator('section[aria-labelledby="email-title"] form');
    await form.getByLabel('Nuevo correo electrónico').fill(email);
    await form.getByLabel('Contraseña actual').fill(fixturePassword);
    await form.getByRole('button', { name: 'Cambiar correo', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('El nuevo correo debe ser distinto');
    await other.goto('/es/perfil');
    await expect(other).toHaveURL(/\/es\/perfil$/);

    await form.getByLabel('Nuevo correo electrónico').fill(newEmail);
    await form.getByLabel('Contraseña actual').fill(fixturePassword);
    const changed = timing.start('email-change', page);
    await form.getByRole('button', { name: 'Cambiar correo', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    changed();
    await other.goto('/es/perfil');
    await expect(other).toHaveURL(/\/es\/acceder(?:\?.*)?$/);
    await enterCredentials(page, email, fixturePassword);
    await expect(page.getByRole('alert')).toContainText('El correo o la contraseña no son correctos');
    await enterCredentials(page, newEmail, 'contraseña-incorrecta');
    await expect(page.getByRole('alert')).toContainText('El correo o la contraseña no son correctos');
    await enterCredentials(page, newEmail, fixturePassword);
    await expect(page.getByRole('alert')).toContainText('Verifica tu correo electrónico');
    await timing.attach();
  } finally {
    await primary.close();
    await secondary.close();
  }
});

test('session management can revoke another device, the current device and all devices independently', async ({ browser }, testInfo) => {
  test.setTimeout(75_000);
  const timing = createActionTimings(testInfo, 'account-sessions', 'reader');
  const email = accountEmail('sessions', testInfo.retry);
  const primary = await isolatedContext(browser, 6, testInfo.retry);
  const secondary = await isolatedContext(browser, 7, testInfo.retry);
  try {
    const page = await primary.newPage();
    const other = await secondary.newPage();
    await login(page, email, fixturePassword);
    await login(other, email, fixturePassword);
    await page.goto('/es/cuenta/seguridad');
    await expect(page.locator('.session-item')).toHaveCount(2);
    const otherRevoked = timing.start('session-revoke-other', page);
    await page.getByRole('button', { name: 'Revocar sesión', exact: true }).click();
    await expect(page.locator('.flash-success[role="status"]')).toContainText('Sesión revocada.');
    await expect(page.locator('.session-item')).toHaveCount(1);
    otherRevoked();
    await other.goto('/es/perfil');
    await expect(other).toHaveURL(/\/es\/acceder(?:\?.*)?$/);

    const currentClosed = timing.start('session-close-current', page);
    await page.getByRole('button', { name: 'Cerrar esta sesión', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    currentClosed();
    await page.goto('/es/cuenta/seguridad');
    await expect(page).toHaveURL(/\/es\/acceder(?:\?.*)?$/);

    await enterCredentials(page, email, fixturePassword);
    await expect(page).toHaveURL(/\/es\/cuenta\/seguridad$/);
    await enterCredentials(other, email, fixturePassword);
    await expect(other).toHaveURL(/\/es\/perfil$/);
    await page.reload();
    await expect(page.locator('.session-item')).toHaveCount(2);
    const allClosed = timing.start('session-close-all', page);
    await page.getByRole('button', { name: 'Cerrar todas las sesiones', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    allClosed();
    await other.goto('/es/perfil');
    await expect(other).toHaveURL(/\/es\/acceder(?:\?.*)?$/);
    await timing.attach();
  } finally {
    await primary.close();
    await secondary.close();
  }
});
