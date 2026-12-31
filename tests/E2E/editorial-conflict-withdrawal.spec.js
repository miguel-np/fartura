const { test, expect } = require('@playwright/test');
test.use({ trace: 'off', screenshot: 'off', video: 'off' });
test.beforeEach(({ browserName }, testInfo) => {
  testInfo.annotations.push({ type: 'sensitive-diagnostics', description: browserName });
});

const locales = [
  { key: 'es', create: '/es/editor/recetas/nueva', list: '/es/editor/recetas', publish: 'Publicar receta', savePublish: 'Guardar cambios y publicar', saveDraft: 'Guardar nueva versión', publicLink: 'Ver pública', conflict: 'La receta ha cambiado mientras la editabas.', openCurrent: 'Abrir la versión actual en otra pestaña', confirmation: 'Dejará de ser pública', retired: 'La receta se ha retirado y ya no es pública.' },
  { key: 'gl', create: '/gl/editor/receitas/nova', list: '/gl/editor/receitas', publish: 'Publicar receita', savePublish: 'Gardar cambios e publicar', saveDraft: 'Gardar nova versión', publicLink: 'Ver publicación', conflict: 'A receita cambiou mentres a editabas.', openCurrent: 'Abrir a versión actual noutra lapela', confirmation: 'Deixará de ser pública', retired: 'A receita retirouse e xa non é pública.' },
];

for (const [index, locale] of locales.entries()) {
  test(locale.key + ': editorial conflict recovery and withdrawal without JavaScript', async ({ browser }, testInfo) => {
    test.setTimeout(90000);
    const publisher = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (220 + index * 3 + testInfo.retry) } });
    const anon = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
    try {
      const page = await publisher.newPage();
      await page.goto('/es/acceder');
      await page.locator('[name="_username"]').fill(process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test');
      await page.locator('[name="_password"]').fill(process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
      await page.getByRole('button', { name: 'Acceder', exact: true }).click();
      await expect(page).toHaveURL(/\/es$/);
      await page.goto(locale.create);
      const title = 'Auditoría editorial sintética ' + locale.key + ' ' + Date.now();
      await page.locator('#recipe-title').fill(title);
      await page.locator('[name="ingredients[0][reference]"]').fill('Harina');
      await page.locator('[name="steps[0][instruction]"]').fill('Mezclar el contenido inicial.');
      await page.getByRole('button', { name: locale.publish, exact: true }).click();
      await expect(page).toHaveURL(new RegExp(locale.list + '$'));
      const row = page.getByRole('row').filter({ hasText: title });
      await expect(row.locator('.badge-published')).toHaveCount(1);
      const publicPath = await row.getByRole('link', { name: locale.publicLink }).getAttribute('href');
      const editPath = await row.getByRole('link', { name: 'Editar', exact: true }).getAttribute('href');
      const second = await publisher.newPage();
      const publicPage = await anon.newPage();
      expect((await publicPage.goto(publicPath)).status()).toBe(200);
      await expect(publicPage.getByRole('heading', { name: title, exact: true })).toBeVisible();
      await expect(publicPage.locator('html')).toHaveAttribute('lang', locale.key);
      await page.goto(editPath);
      await second.goto(editPath);
      await page.locator('[name="steps[0][instruction]"]').fill('Primera edición publicada.');
      await page.getByRole('button', { name: locale.savePublish, exact: true }).click();
      await expect(page).toHaveURL(new RegExp(locale.list + '$'));
      await second.locator('[name="steps[0][instruction]"]').fill('Segunda edición aún sin publicar.');
      const [rejected] = await Promise.all([
        second.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === editPath),
        second.getByRole('button', { name: locale.savePublish, exact: true }).click(),
      ]);
      expect(rejected.status()).toBe(409);
      await expect(second.getByText(locale.conflict, { exact: true })).toBeVisible();
      await expect(second.locator('[name="steps[0][instruction]"]')).toHaveValue('Segunda edición aún sin publicar.');
      await expect(second.getByRole('link', { name: locale.openCurrent })).toHaveAttribute('href', editPath);
      const [latest] = await Promise.all([
        second.waitForEvent('popup'),
        second.getByRole('link', { name: locale.openCurrent }).click(),
      ]);
      await expect(latest.locator('[name="steps[0][instruction]"]')).toHaveValue('Primera edición publicada.');
      await latest.close();
      await expect(second.locator('[name="steps[0][instruction]"]')).toHaveValue('Segunda edición aún sin publicar.');
      await publicPage.reload();
      await expect(publicPage.getByText('Primera edición publicada.', { exact: true })).toBeVisible();
      await expect(publicPage.getByText('Segunda edición aún sin publicar.', { exact: true })).toHaveCount(0);
      await page.goto(editPath);
      await page.locator('[name="steps[0][instruction]"]').fill('Borrador nuevo aún no publicado.');
      await page.getByRole('button', { name: locale.saveDraft, exact: true }).click();
      await expect(page).toHaveURL(new RegExp(locale.list + '$'));
      const currentRow = page.getByRole('row').filter({ hasText: title });
      await expect(currentRow.locator('.badge-draft')).toHaveCount(1);
      await expect(currentRow.getByRole('link', { name: locale.publicLink })).toHaveAttribute('href', publicPath);
      await publicPage.goto(publicPath);
      await expect(publicPage.getByText('Primera edición publicada.', { exact: true })).toBeVisible();
      await expect(publicPage.getByText('Borrador nuevo aún no publicado.', { exact: true })).toHaveCount(0);
      await currentRow.locator('.withdraw summary').click();
      const confirmation = currentRow.locator('.withdraw form');
      await expect(confirmation).toContainText(locale.confirmation);
      const [retired] = await Promise.all([
        page.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname.endsWith('/eliminar')),
        confirmation.getByRole('button', { name: 'Retirar', exact: true }).click(),
      ]);
      expect(retired.status()).toBe(303);
      await expect(page.getByText(locale.retired, { exact: true })).toBeVisible();
      await expect(currentRow).toHaveCount(0);
      const gone = await publicPage.goto(publicPath);
      expect(gone.status()).toBe(404);
      const search = await publicPage.goto('/es/buscar?q=' + encodeURIComponent(title));
      expect(search.status()).toBe(200);
      await expect(publicPage.getByRole('link', { name: title, exact: true })).toHaveCount(0);
    } finally { await publisher.close(); await anon.close(); }
  });
}
