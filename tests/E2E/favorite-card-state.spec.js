const { test, expect } = require('@playwright/test');

const communityEmail = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
const communityPassword = process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456';

test('favorite state stays consistent across home and search cards', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.setExtraHTTPHeaders({ 'X-Forwarded-For': '198.51.100.29' });
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill(communityEmail);
  await page.getByLabel('Contraseña').fill(communityPassword);
  await page.getByRole('button', { name: 'Acceder' }).click();
  await expect(page).toHaveURL(/\/es$/);

  await page.goto('/es');
  const homeCard = page.locator('.recipe-card').filter({
    has: page.locator('form[action*="/favorito"] button'),
  }).first();
  await expect(homeCard).toBeVisible();

  const recipeLink = homeCard.locator('.recipe-card__title a');
  const title = (await recipeLink.innerText()).trim();
  const favoriteButton = homeCard.locator('form[action*="/favorito"] button').first();
  const initialLabel = (await favoriteButton.innerText()).trim();
  const initiallySaved = initialLabel.includes('Guardado en favoritos');

  await favoriteButton.click();
  const toggledHomeButton = page.locator('.recipe-card').filter({
    has: page.getByRole('link', { name: title, exact: true }),
  }).locator('form[action*="/favorito"] button').first();
  await expect(toggledHomeButton).toContainText(initiallySaved ? 'Guardar en favoritos' : 'Guardado en favoritos');
  await page.reload();
  const persistedHomeButton = page.locator('.recipe-card').filter({
    has: page.getByRole('link', { name: title, exact: true }),
  }).locator('form[action*="/favorito"] button').first();
  await expect(persistedHomeButton).toContainText(initiallySaved ? 'Guardar en favoritos' : 'Guardado en favoritos');

  await page.goto('/es/buscar?q=' + encodeURIComponent(title));
  const searchCard = page.locator('.recipe-card').filter({
    has: page.getByRole('link', { name: title, exact: true }),
  });
  await expect(searchCard.locator('form[action*="/favorito"] button').first())
    .toContainText(initiallySaved ? 'Guardar en favoritos' : 'Guardado en favoritos');

  await searchCard.locator('form[action*="/favorito"] button').first().click();
  const reverted = page.locator('.recipe-card').filter({
    has: page.getByRole('link', { name: title, exact: true }),
  }).locator('form[action*="/favorito"] button').first();
  await expect(reverted).toContainText(initiallySaved ? 'Guardado en favoritos' : 'Guardar en favoritos');
});
