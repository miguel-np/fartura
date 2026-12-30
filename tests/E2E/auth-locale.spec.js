const { test, expect } = require('@playwright/test');

async function switchLanguage(page, language, path, locale) {
  await page.locator('.nav-language summary').click();
  await page.locator('.nav-language__options').getByRole('link', { name: language, exact: true }).click();
  await expect(page).toHaveURL(new RegExp(path + '$'));
  await expect(page.locator('html')).toHaveAttribute('lang', locale);
}

test('authentication navigation keeps language and the equivalent public form', async ({ page }) => {
  await page.goto('/gl/entrar');
  await expect(page.locator('html')).toHaveAttribute('lang', 'gl');
  await page.getByRole('link', { name: /Esqueciches o contrasinal/ }).click();
  await expect(page).toHaveURL(/\/gl\/recuperar-contrasinal$/);
  await expect(page.locator('html')).toHaveAttribute('lang', 'gl');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Recuperar o contrasinal');
  await page.getByRole('link', { name: 'Volver ao acceso' }).click();
  await expect(page).toHaveURL(/\/gl\/entrar$/);
  await page.getByRole('link', { name: /verificar o teu correo/i }).click();
  await expect(page).toHaveURL(/\/gl\/verificar-correo$/);
  await expect(page.locator('html')).toHaveAttribute('lang', 'gl');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Verificar o correo electrónico');
  await switchLanguage(page, 'Español', '/verificar-email', 'es');
  await switchLanguage(page, 'Galego', '/gl/verificar-correo', 'gl');
  await page.getByRole('link', { name: 'Volver ao acceso' }).click();
  await expect(page).toHaveURL(/\/gl\/entrar$/);
  await switchLanguage(page, 'Español', '/es/acceder', 'es');
  await switchLanguage(page, 'Galego', '/gl/entrar', 'gl');
  await page.getByRole('link', { name: /Rexístrate/ }).click();
  await expect(page).toHaveURL(/\/gl\/rexistro$/);
  await switchLanguage(page, 'Español', '/es/registro', 'es');
  await switchLanguage(page, 'Galego', '/gl/rexistro', 'gl');
});
