const { test, expect } = require('@playwright/test');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';

function translationEmail(retry) {
  const at = editorEmail.lastIndexOf('@');
  return `${editorEmail.slice(0, at)}+serial-translation-${retry}${editorEmail.slice(at)}`;
}

test('publishing a changed translation uses the visible fields, not the previous draft', async ({ page }, testInfo) => {
  test.setTimeout(60_000);
  await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${70 + testInfo.retry}` });
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill(translationEmail(testInfo.retry));
  await page.getByLabel('Contraseña').fill(editorPassword);
  await page.getByRole('button', { name: 'Acceder', exact: true }).click();
  await expect(page).toHaveURL(/\/es\/?$/);

  // Publication requires an explicit public author name. Exercise the profile form too.
  await page.goto('/es/perfil');
  await page.getByLabel('Nombre público').fill('Autor de traducción E2E');
  await page.getByRole('button', { name: 'Guardar cambios', exact: true }).click();
  await expect(page.getByLabel('Nombre público')).toHaveValue('Autor de traducción E2E');

  const suffix = Date.now();
  const sourceTitle = `Receta de traducción ${suffix}`;
  await page.goto('/es/editor/recetas/nueva');
  await page.getByRole('textbox', { name: 'Título', exact: true }).fill(sourceTitle);
  await page.locator('input[name="ingredients[0][reference]"]').fill('patata');
  await page.locator('textarea[name="steps[0][instruction]"]').fill('Cocer la patata.');
  await page.getByRole('button', { name: 'Publicar receta', exact: true }).click();
  await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
  const row = page.getByRole('row').filter({ hasText: sourceTitle });
  await row.getByRole('link', { name: 'Gallego', exact: true }).click();
  await expect(page).toHaveURL(/\/traduccion\/gl$/);

  const draftTitle = `Receita gardada ${suffix}`;
  const publishedTitle = `Receita actualizada ${suffix}`;
  const title = page.locator('#translation-title');
  const ingredient = page.locator('input[name="ingredients[0][reference]"]');
  const step = page.locator('textarea[name="steps[0][instruction]"]');
  await title.fill(draftTitle);
  await ingredient.fill('pataca');
  await step.fill('Cocer a pataca.');
  await page.getByRole('button', { name: 'Guardar traducción', exact: true }).click();
  await expect(title).toHaveValue(draftTitle);

  await title.fill(publishedTitle);
  await ingredient.fill('pataca nova');
  await step.fill('Cortar e cocer a pataca.');
  await page.getByRole('button', { name: /publicar traducción/i }).click();
  await expect(title).toHaveValue(publishedTitle);
  await expect(title).toBeDisabled();
  await expect(ingredient).toHaveValue('pataca nova');
  await expect(step).toHaveValue('Cortar e cocer a pataca.');

  await page.goto(`/gl/procurar?q=${encodeURIComponent(publishedTitle)}`);
  const recipe = page.getByRole('link', { name: publishedTitle, exact: true }).first();
  await expect(recipe).toBeVisible();
  await recipe.click();
  await expect(page.getByRole('heading', { name: publishedTitle, exact: true })).toBeVisible();
  await expect(page.locator('.recipe-steps').getByText('Cortar e cocer a pataca.', { exact: true })).toBeVisible();
});
