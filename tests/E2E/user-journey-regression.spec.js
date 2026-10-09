const { test, expect } = require('@playwright/test');

test('anonymous discovery returns to the same search context', async ({ page }) => {
  await page.goto('/es');
  const firstRecipe = page.locator('.recipe-card__title a').first();
  if (await firstRecipe.count() === 0) {
    test.skip(true, 'The test environment has no published recipe fixture.');
  }

  const title = (await firstRecipe.innerText()).trim();
  const homeSearch = page.locator('#home-search-q');
  await homeSearch.fill(title);
  await homeSearch.press('Enter');
  await expect(page).toHaveURL(/\/es\/buscar\?q=/);
  await expect(page.locator('#search-q')).toHaveValue(title);
  const result = page.getByRole('link', { name: title, exact: true }).first();
  await expect(result).toBeVisible();
  await result.click();
  await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();

  await page.goBack();
  await expect(page).toHaveURL(/\/es\/buscar\?q=/);
  await expect(page.locator('#search-q')).toHaveValue(title);
  await expect(page.getByRole('link', { name: title, exact: true }).first()).toBeVisible();
});

test('invalid sign-in explains the error without revealing account existence', async ({ page }, testInfo) => {
  await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${30 + testInfo.retry}` });
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill('journey-invalid@example.test');
  await page.getByLabel('Contraseña').fill('InvalidPassword!123');
  await page.getByRole('button', { name: 'Acceder' }).click();

  const error = page.getByRole('alert');
  await expect(error).toContainText('El correo o la contraseña no son correctos.');
  await expect(error).not.toContainText('journey-invalid@example.test');
  await expect(page.getByLabel('Correo electrónico')).toBeVisible();
  await expect(page.getByLabel('Contraseña')).toBeVisible();
  await expect(page.getByRole('link', { name: /Olvidaste|He esquecido|recuperar contraseña/i })).toBeVisible();
});
