const { test, expect } = require('@playwright/test');
const crypto = require('node:crypto');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';
const adminEmail = process.env.E2E_ADMIN_EMAIL || 'e2e-admin@example.test';
const communityFixtureEmail = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
const communityFixturePassword = process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456';
const adminPassword = process.env.E2E_ADMIN_PASSWORD || 'E2eAdmin!123456';
const communityPassword = 'E2eCommunity!123456';
const adminTotpSecret = 'JBSWY3DPEHPK3PXP';

function totpCode(secret, timestamp = Math.floor(Date.now() / 1000)) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let buffer = 0;
  let bits = 0;
  const bytes = [];

  for (const character of secret) {
    const value = alphabet.indexOf(character.toUpperCase());
    if (value < 0) {
      throw new Error('Invalid TOTP secret.');
    }
    buffer = (buffer << 5) | value;
    bits += 5;
    if (bits >= 8) {
      bits -= 8;
      bytes.push((buffer >> bits) & 0xff);
    }
  }

  const counter = Math.floor(timestamp / 30);
  const counterBuffer = Buffer.alloc(8);
  counterBuffer.writeUInt32BE(Math.floor(counter / 0x100000000), 0);
  counterBuffer.writeUInt32BE(counter >>> 0, 4);
  const digest = crypto.createHmac('sha1', Buffer.from(bytes)).update(counterBuffer).digest();
  const offset = digest[19] & 0x0f;
  const value = ((digest[offset] & 0x7f) << 24)
    | ((digest[offset + 1] & 0xff) << 16)
    | ((digest[offset + 2] & 0xff) << 8)
    | (digest[offset + 3] & 0xff);

  return String(value % 1_000_000).padStart(6, '0');
}
let recipeTitle = '';
let recipeSlug = '';
let communityEmail = '';
let reviewBody = '';
let modifiedReviewBody = '';

test.describe.serial('critical browser flows', () => {
  test('editorial create, edit and publish', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Correo electrónico').fill(editorEmail);
    await page.getByLabel('Contraseña').fill(editorPassword);
    await page.getByRole('button', { name: 'Acceder' }).click();
    await page.waitForURL('**/');

    const suffix = Date.now().toString();
    recipeTitle = `Receta E2E ${suffix}`;
    recipeSlug = `receta-e2e-${suffix}`;

    await page.goto('/editor/recetas/nueva');
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(recipeTitle);
    await page.getByRole('textbox', { name: /Slug/ }).fill(recipeSlug);
    await page.locator('input[name="ingredients[0][reference]"]').fill('harina');
    await page.locator('input[name="ingredients[0][quantity]"]').fill('500');
    await page.locator('input[name="ingredients[0][unit]"]').fill('g');
    await page.locator('textarea[name="steps[0][instruction]"]').fill('Mezclar los ingredientes.');
    await page.getByRole('button', { name: 'Guardar borrador' }).click();
    await page.waitForURL('**/editor/recetas');

    const row = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(row).toBeVisible();
    await row.getByRole('link', { name: 'Editar' }).click();

    recipeTitle = `${recipeTitle} Editada`;
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(recipeTitle);
    await page.getByRole('button', { name: 'Guardar nueva versión' }).click();
    await page.waitForURL('**/editor/recetas');

    const editedRow = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(editedRow).toBeVisible();
    await editedRow.getByRole('button', { name: 'Publicar' }).click();
    await page.waitForURL('**/editor/recetas');

    const publishedRow = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(publishedRow.locator('.badge-published')).toHaveCount(1);
    await publishedRow.getByRole('link', { name: 'Ver pública' }).click();
    await expect(page.getByRole('heading', { name: recipeTitle })).toBeVisible();

    await page.locator('.account-menu-trigger').click();
    await page.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await page.waitForURL('**/');
  });

  test('login, search, favorite, collection and review', async ({ browser }, testInfo) => {
    const context = await browser.newContext({
      extraHTTPHeaders: {
        'X-Forwarded-For': `198.51.100.${testInfo.retry + 1}`,
      },
    });
    const page = await context.newPage();
    communityEmail = communityFixtureEmail;
    reviewBody = `Opinión E2E pendiente ${Date.now()}.`;
    modifiedReviewBody = `Opinión E2E modificada ${Date.now()}.`;
    const collectionName = `Colección E2E ${Date.now()}`;

    await page.goto('/login');
    await page.getByLabel('Correo electrónico').fill(communityFixtureEmail);
    await page.getByLabel('Contraseña').fill(communityFixturePassword);
    await page.getByRole('button', { name: 'Acceder' }).click();
    await page.waitForURL('**/');

    await page.goto(`/buscar?q=${encodeURIComponent(recipeTitle)}`);
    await expect(page.getByRole('link', { name: recipeTitle, exact: true })).toBeVisible();

    await page.getByRole('link', { name: recipeTitle }).click();
    await expect(page.getByRole('heading', { name: recipeTitle })).toBeVisible();

    const cookingToggle = page.getByRole('button', { name: 'Empezar modo cocina' });
    await expect(cookingToggle).toBeVisible();
    await cookingToggle.click();
    await expect(page.locator('body')).toHaveClass(/cooking-mode/);

    const cookingStep = page.locator('[data-cooking-step]').first();
    await cookingStep.focus();
    await cookingStep.press('Enter');
    await expect(cookingStep).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-cooking-progress]')).toContainText('1 de 1');
    await page.getByRole('button', { name: 'Salir del modo cocina' }).click();
    await expect(page.locator('body')).not.toHaveClass(/cooking-mode/);

    const favoriteButton = page.locator('form[action*="/favorito"] button').first();
    await expect(favoriteButton).toBeVisible();
    if (await favoriteButton.getByText('Guardar en favoritos', { exact: false }).count()) {
      await favoriteButton.click();
    }
    await expect(page).toHaveURL(/\/es\/recetas\//);
    await page.reload();
    await page.locator('nav.site-nav').getByRole('link', { name: 'Favoritos', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/favoritos/);
    await expect(page.getByRole('link', { name: recipeTitle })).toBeVisible({ timeout: 10000 });

    await page.locator('nav.site-nav').getByRole('link', { name: 'Colecciones', exact: true }).click();
    await page.getByLabel('Nueva colección').fill(collectionName);
    await page.getByRole('button', { name: 'Crear colección' }).click();
    await expect(page.getByRole('heading', { name: collectionName, exact: true })).toBeVisible();

    await page.goto(`/es/recetas/${recipeSlug}`);
    const existingReviewDelete = page.getByRole('button', { name: 'Eliminar opinión' });
    if (await existingReviewDelete.count()) {
      await existingReviewDelete.click();
      await page.waitForURL(/recetas/);
    }
    await page.getByLabel('Valoración').selectOption('5');
    await page.getByLabel('Comentario (opcional)').fill(reviewBody);
    await page.getByRole('button', { name: 'Enviar opinión' }).click();
    await page.waitForURL(/\/es\/recetas\//);
    await page.reload();
    await expect(page.locator('#community-reviews')).toContainText(reviewBody, { timeout: 10000 });

    const ownReview = page.locator('#community-reviews .review-own').filter({ hasText: reviewBody }).first();
    await expect(ownReview).toBeVisible({ timeout: 10000 });
    await ownReview.getByLabel('Comentario', { exact: true }).fill(modifiedReviewBody);
    await ownReview.getByRole('button', { name: 'Modificar opinión' }).click();
    await page.waitForURL(/\/es\/recetas\//);
    await page.reload();
    await expect(page.locator('#community-reviews .review-own')).toContainText(modifiedReviewBody, { timeout: 10000 });

    await page.locator('#community-reviews .review-own').getByRole('button', { name: 'Eliminar opinión' }).click();
    await page.waitForURL(/recetas/);
    await page.reload();
    await expect(page.getByText(modifiedReviewBody)).toHaveCount(0);

    await page.getByLabel('Valoración').selectOption('5');
    await page.getByLabel('Comentario (opcional)').fill(reviewBody);
    await page.getByRole('button', { name: 'Enviar opinión' }).click();
    await expect(page.getByRole('status')).toContainText('Gracias por tu opinión');

    await page.locator('.account-menu-trigger').click();
    await page.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await page.waitForURL('**/');
    await context.close();
  });

  test('admin moderation and authorization failures', async ({ browser }, testInfo) => {
    const community = await browser.newContext();
    const communityPage = await community.newPage();
    await communityPage.goto('/login');
    await communityPage.getByLabel('Correo electrónico').fill(communityEmail);
    await communityPage.getByLabel('Contraseña').fill(communityPassword);
    await communityPage.getByRole('button', { name: 'Acceder' }).click();
    await communityPage.waitForURL('**/');

    const editorialResponse = await communityPage.goto('/editor/recetas');
    expect(editorialResponse.status()).toBe(403);
    const adminResponse = await communityPage.goto('/admin');
    expect(adminResponse.status()).toBe(403);

    await community.close();

    const admin = await browser.newContext();
    const adminPage = await admin.newPage();
    await adminPage.goto('/login');
    await adminPage.getByLabel('Correo electrónico').fill(adminEmail);
    await adminPage.getByLabel('Contraseña').fill(adminPassword);
    await adminPage.getByRole('button', { name: 'Acceder' }).click();
    await adminPage.waitForURL('**/admin/2fa/verify');
    await adminPage.getByLabel('Código').fill(totpCode(adminTotpSecret));
    await adminPage.getByRole('button', { name: 'Verificar' }).click();
    await adminPage.waitForURL('**/admin', { timeout: 10000 });

    await adminPage.goto('/admin/opiniones');
    await expect(adminPage.getByRole('heading', { name: /opiniones/i })).toBeVisible({ timeout: 10000 });
    await expect(adminPage.getByText(reviewBody)).toHaveCount(0);

    await adminPage.locator('.account-menu-trigger').click();
    await adminPage.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await admin.close();

    const verified = await browser.newContext();
    const verifiedPage = await verified.newPage();
    await verifiedPage.goto('/es/recetas/' + recipeSlug);
    await expect(verifiedPage.getByText(reviewBody)).toBeVisible();
    await verified.close();
  });
});
