const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');
const { createActionTimings } = require('./support/action-timing.js');
const { recipe, recipeTitle, newIsolatedContext, communityLogin, createReview } = require('./support/community-journeys.js');

test('favorites, collections and own opinions preserve their state through creation, changes and removal', async ({ browser }, testInfo) => {
  test.setTimeout(90_000);
  const timing = createActionTimings(testInfo, 'community-lifecycle', 'reader');
  const actor = await newIsolatedContext(browser, 0, testInfo.retry);
  const anonymous = await browser.newContext();
  try {
    const page = await actor.newPage();
    const publicPage = await anonymous.newPage();
    await communityLogin(page, 'community-lifecycle', testInfo.retry);
    await page.goto(recipe);
    const favoriteAdd = timing.start('favorite-add', page);
    await page.getByRole('button', { name: /Guardar en favoritos/ }).click();
    await expect(page.getByRole('button', { name: /Guardado en favoritos/ })).toBeVisible();
    favoriteAdd();

    const collectionName = 'Colección prueba ' + randomUUID();
    await page.goto('/es/colecciones');
    await page.getByRole('textbox', { name: 'Nueva colección', exact: true }).fill(collectionName);
    const collectionCreate = timing.start('collection-create', page);
    await page.getByRole('button', { name: 'Crear colección' }).click();
    const link = page.getByRole('link', { name: collectionName, exact: true });
    const collectionPath = await link.getAttribute('href');
    expect(collectionPath).toMatch(/^\/es\/colecciones\//);
    collectionCreate();

    await page.goto('/es/favoritos');
    const card = page.locator('.recipe-card').filter({ hasText: recipeTitle });
    await card.getByLabel('Añadir', { exact: true }).selectOption({ label: collectionName });
    const collectionAdd = timing.start('collection-add-recipe', page);
    await card.getByRole('button', { name: 'Añadir', exact: true }).click();
    await expect(page.locator('.flash-success[role="status"]')).toContainText('Receta añadida a la colección');
    collectionAdd();
    await page.goto(collectionPath);
    await expect(page.getByRole('link', { name: recipeTitle, exact: true })).toBeVisible();
    await page.reload();
    await expect(page.getByRole('link', { name: recipeTitle, exact: true })).toBeVisible();
    const collectionRemove = timing.start('collection-remove-recipe', page);
    await page.getByRole('button', { name: 'Quitar de la colección' }).click();
    await expect(page.getByText('Esta colección todavía no contiene recetas.')).toBeVisible();
    collectionRemove();
    await page.goto('/es/favoritos');
    await expect(card).toBeVisible();
    const favoriteRemove = timing.start('favorite-remove', page);
    await card.getByRole('button', { name: 'Quitar de favoritos' }).click();
    await expect(page.getByText('Aún no has guardado ninguna receta.')).toBeVisible();
    favoriteRemove();

    const first = 'Opinión prueba ' + randomUUID();
    const edited = 'Opinión editada ' + randomUUID();
    await createReview(page, first, timing);
    await publicPage.goto(recipe);
    await expect(publicPage.locator('.review-public').filter({ hasText: first })).toBeVisible();
    const own = page.locator('.review-own');
    await own.getByLabel('Valoración', { exact: true }).selectOption('3');
    await own.getByLabel('Comentario').fill(edited);
    const reviewEdit = timing.start('review-edit', page);
    await own.getByRole('button', { name: 'Modificar opinión' }).click();
    await expect(page.locator('.flash-success[role="status"]')).toContainText('Opinión modificada');
    reviewEdit();
    await publicPage.reload();
    await expect(publicPage.locator('.review-public').filter({ hasText: edited }).locator('[aria-label="Valoración: 3 de 5"]')).toBeVisible();
    await expect(publicPage.getByText(first, { exact: true })).toHaveCount(0);
    await page.goto('/es/perfil/opiniones');
    await expect(page.locator('.profile-review-card').filter({ hasText: edited })).toBeVisible();
    await page.goto(recipe);
    const reviewDelete = timing.start('review-delete', page);
    await own.getByRole('button', { name: 'Eliminar opinión' }).click();
    await expect(own).toHaveCount(0);
    reviewDelete();
    await publicPage.reload();
    await expect(publicPage.getByText(edited, { exact: true })).toHaveCount(0);
    await page.goto('/es/perfil/opiniones');
    await expect(page.locator('.profile-review-card')).toHaveCount(0);
    await timing.attach();
  } finally {
    await actor.close();
    await anonymous.close();
  }
});
