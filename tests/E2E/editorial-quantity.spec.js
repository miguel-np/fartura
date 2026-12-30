const { test, expect } = require('@playwright/test');

for (const locale of [
  { key: 'es', path: '/es/editor/recetas/nueva', list: '/es/editor/recetas', save: 'Guardar borrador', edit: 'Editar', saveVersion: 'Guardar nueva versión', add: 'Añadir ingrediente', remove: 'Eliminar ingrediente', help: /Usa coma o punto/, error: /Introduce un número no negativo/, js: true },
  { key: 'gl', path: '/gl/editor/receitas/nova', list: '/gl/editor/receitas', save: 'Gardar borrador', edit: 'Editar', saveVersion: 'Gardar nova versión', help: /Usa coma ou punto/, error: /Introduce un número non negativo/, js: false },
]) {
  test(`${locale.key}: author can correct local decimal quantities without losing the draft`, async ({ browser }, testInfo) => {
    const context = await browser.newContext({ javaScriptEnabled: locale.js, viewport: { width: 375, height: 812 } });
    try {
      const page = await context.newPage();
      await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${(locale.js ? 87 : 90) + testInfo.retry}` });
      await page.goto('/es/acceder');
      await page.locator('[name="_username"]').fill(process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test');
      await page.locator('[name="_password"]').fill(process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
      await page.getByRole('button', { name: 'Acceder', exact: true }).click();
      await expect(page).toHaveURL(/\/es$/);
      await page.goto(locale.path);
      const title = 'Cantidad decimal de prueba ' + locale.key + ' ' + Date.now();
      const quantity = page.locator('[name="ingredients[0][quantity]"]');
      await expect(quantity).toHaveAccessibleDescription(locale.help);
      await page.locator('#recipe-title').fill(title);
      await page.locator('[name="ingredients[0][reference]"]').fill('Harina');
      await quantity.fill('1,5');
      await page.locator('[name="ingredients[0][unit]"]').fill('kg');
      await page.locator('[name="steps[0][instruction]"]').fill('Mezclar.');
      const [created] = await Promise.all([
        page.waitForResponse(item => item.request().method() === 'POST' && new URL(item.url()).pathname === locale.path),
        page.getByRole('button', { name: locale.save }).click(),
      ]);
      expect(created.status()).toBe(303);
      await expect(page).toHaveURL(new RegExp(locale.list + '$'));
      const row = page.getByRole('row').filter({ hasText: title });
      await expect(row).toBeVisible();
      await row.getByRole('link', { name: locale.edit, exact: true }).click();
      await expect(quantity).toHaveValue(/^1\.50*$/);
      const editPath = new URL(page.url()).pathname;
      await quantity.fill('1,2.3');
      const [invalid] = await Promise.all([
        page.waitForResponse(item => item.request().method() === 'POST' && new URL(item.url()).pathname === editPath),
        page.getByRole('button', { name: locale.saveVersion }).click(),
      ]);
      expect(invalid.status()).toBe(422);
      await expect(quantity).toHaveValue('1,2.3');
      await expect(quantity).toHaveAttribute('aria-invalid', 'true');
      await expect(quantity).toHaveAccessibleDescription(locale.error);
      await expect(quantity).toBeFocused();
      await expect(page.locator('#recipe-title')).toHaveValue(title);
      await expect(page.locator('[name="steps[0][instruction]"]')).toHaveValue('Mezclar.');
      if (locale.js) {
        await page.getByRole('button', { name: locale.add }).click();
        const clonedQuantity = page.locator('[name="ingredients[1][quantity]"]');
        await expect(clonedQuantity).toHaveValue('');
        await expect(clonedQuantity).not.toHaveAttribute('aria-invalid', 'true');
        await expect(clonedQuantity).not.toHaveAttribute('autofocus', '');
        await expect(clonedQuantity).toHaveAccessibleDescription(locale.help);
        await expect(page.locator('#ingredient-quantity-error-0')).toHaveCount(1);
        await page.locator('[data-dynamic-list="ingredients"] [data-dynamic-row]').last().getByRole('button', { name: locale.remove }).click();
        await expect(quantity).toHaveAttribute('aria-invalid', 'true');
      }
      await quantity.fill('2,75');
      await page.getByRole('button', { name: locale.saveVersion }).click();
      await expect(page).toHaveURL(new RegExp(locale.list + '$'));
      await row.getByRole('link', { name: locale.edit, exact: true }).click();
      await expect(quantity).toHaveValue(/^2\.750*$/);
      await expect(quantity).not.toHaveAttribute('aria-invalid', 'true');
    } finally {
      await context.close();
    }
  });
}
