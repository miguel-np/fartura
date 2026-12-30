const { expect } = require('@playwright/test');

const recipe = '/es/recetas/tortilla-e2e';
const recipeTitle = 'Tortilla de patatas para pruebas de navegador';
const communityEmail = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
const communityPassword = process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456';
const adminEmail = process.env.E2E_ADMIN_EMAIL || 'e2e-admin@example.test';
const adminPassword = process.env.E2E_ADMIN_PASSWORD || 'E2eAdmin!123456';

function fixtureEmail(base, actor, retry) {
  const at = base.lastIndexOf('@');
  return base.slice(0, at) + '+serial-' + actor + '-' + retry + base.slice(at);
}

async function newIsolatedContext(browser, index, retry) {
  return browser.newContext({ extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (175 + index * 3 + retry) } });
}

async function credentials(page, email, password) {
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill(email);
  await page.getByLabel('Contraseña', { exact: true }).fill(password);
  await page.getByRole('button', { name: 'Acceder', exact: true }).click();
}

async function communityLogin(page, actor, retry) {
  await credentials(page, fixtureEmail(communityEmail, actor, retry), communityPassword);
  await expect(page).toHaveURL(/\/es\/?$/);
}

async function createReview(page, text, timing = null) {
  await page.goto(recipe);
  const composer = page.locator('.review-composer form');
  await composer.getByLabel('Valoración').selectOption('5');
  await composer.getByLabel('Comentario').fill(text);
  const confirm = timing?.start('review-create', page);
  await composer.getByRole('button', { name: 'Enviar opinión' }).click();
  await expect(page.locator('.flash-success[role="status"]')).toContainText('Gracias por tu opinión');
  await expect(page.locator('.review-own textarea')).toHaveValue(text);
  confirm?.();
}

module.exports = { recipe, recipeTitle, communityEmail, adminEmail, adminPassword, fixtureEmail, newIsolatedContext, credentials, communityLogin, createReview };
