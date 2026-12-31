const { test, expect } = require('@playwright/test');
const { fixtureEmail, credentials } = require('./support/community-journeys.js');

const variants = [
  { locale: 'es', create: '/es/editor/recetas/nueva', list: '/es/editor/recetas', publish: 'Publicar receta', publicLink: 'Ver pública', manage: 'Gestionar opiniones', disable: 'Desactivar opiniones', enable: 'Activar opiniones', closed: 'Las opiniones están desactivadas en esta receta.', save: 'Guardar valoración', count: '1 valoración de la comunidad', js: false },
  { locale: 'gl', create: '/gl/editor/receitas/nova', list: '/gl/editor/receitas', publish: 'Publicar receita', publicLink: 'Ver publicación', manage: 'Xestionar opinións', disable: 'Desactivar opinións', enable: 'Activar opinións', closed: 'As opinións están desactivadas nesta receita.', save: 'Gardar valoración', count: '1 valoración da comunidade', js: true },
];

for (const [index, v] of variants.entries()) {
  test(`${v.locale}: closing opinions is reversible and ratings remain independent`, async ({ browser }, testInfo) => {
    test.setTimeout(90000);
    const publisher = await browser.newContext({ javaScriptEnabled: v.js, viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': `198.51.100.${237 + index * 6 + testInfo.retry}` } });
    const reader = await browser.newContext({ javaScriptEnabled: v.js, viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': `198.51.100.${240 + index * 6 + testInfo.retry}` } });
    const anon = await browser.newContext({ javaScriptEnabled: v.js });
    try {
      const authorPage = await publisher.newPage();
      await credentials(authorPage, process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test', process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
      await expect(authorPage).toHaveURL(/\/es$/);
      await authorPage.goto('/es/perfil');
      await authorPage.getByLabel('Nombre público').fill('Autor editorial sintético');
      await authorPage.getByRole('button', { name: 'Guardar cambios', exact: true }).click();
      await authorPage.goto(v.create);
      const title = `Opiniones E2E ${v.locale} ${Date.now()}`;
      await authorPage.locator('#recipe-title').fill(title);
      await authorPage.locator('[name="ingredients[0][reference]"]').fill('Patata');
      await authorPage.locator('[name="steps[0][instruction]"]').fill('Cocer.');
      await authorPage.getByRole('button', { name: v.publish, exact: true }).click();
      await expect(authorPage).toHaveURL(new RegExp(v.list + '$'));
      const row = authorPage.getByRole('row').filter({ hasText: title });
      let publicPath = await row.getByRole('link', { name: v.publicLink }).getAttribute('href');
      const editPath = await row.getByRole('link', { name: 'Editar', exact: true }).getAttribute('href');
      await authorPage.goto(editPath);
      await authorPage.locator('#recipe-title').fill(`${title} sin guardar`);
      const [settings] = await Promise.all([authorPage.waitForEvent('popup'), authorPage.getByRole('link', { name: v.manage }).click()]);
      await expect(settings.getByRole('button', { name: v.disable, exact: true })).toBeVisible();

      const readerPage = await reader.newPage();
      await credentials(readerPage, fixtureEmail(process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test', `opinions-${v.locale}`, testInfo.retry), process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456');
      await expect(readerPage).toHaveURL(/\/es$/);
      await readerPage.goto(publicPath);
      if (v.locale === 'gl') {
        // Editorial source publication is Spanish; use the supported cross-locale public URL.
        const localized = new URL(publicPath, readerPage.url());
        localized.pathname = localized.pathname.replace('/es/recetas/', '/gl/receitas/');
        localized.searchParams.set('content_locale', 'es');
        publicPath = localized.pathname + localized.search;
        await readerPage.goto(publicPath);
      }
      await expect(readerPage.locator('html')).toHaveAttribute('lang', v.locale);
      await readerPage.locator('#personal-rating').selectOption('5');
      await readerPage.getByRole('button', { name: v.save, exact: true }).click();
      await expect(readerPage.locator('.reviews-summary__score')).toHaveText('5,0/5');
      const text = `Comentario conservado ${v.locale} ${Date.now()}`;
      const composer = readerPage.locator('.review-composer form');
      await composer.locator('textarea').fill(text);
      await composer.getByRole('button', { name: 'Enviar opinión', exact: true }).click();
      await expect(readerPage.locator('.review-own textarea')).toHaveValue(text);
      const visitor = await anon.newPage();
      await visitor.goto(publicPath);
      await expect(visitor.locator('.review-public').filter({ hasText: text })).toBeVisible();
      // A stale comment form is still open in a reader tab when the author closes it.
      await composer.locator('textarea').fill('Texto que non debe publicarse');
      await settings.getByRole('button', { name: v.disable, exact: true }).click();
      await expect(settings.getByRole('button', { name: v.enable, exact: true })).toBeVisible();
      await expect(authorPage.locator('#recipe-title')).toHaveValue(`${title} sin guardar`);
      await composer.getByRole('button', { name: 'Enviar opinión', exact: true }).click();
      await expect(readerPage.locator('#community-reviews .flash-error')).toContainText(v.closed);
      await expect(readerPage.locator('textarea[name="body"]')).toHaveCount(0);
      await expect(readerPage.locator('.reviews-summary__score')).toHaveText('5,0/5');
      await visitor.reload();
      await expect(visitor.locator('#community-reviews')).not.toContainText(text);
      await expect(visitor.locator('.reviews-summary__score')).toHaveText('5,0/5');
      await readerPage.locator('#personal-rating').selectOption('2');
      await readerPage.getByRole('button', { name: v.save, exact: true }).click();
      await expect(readerPage.locator('.reviews-summary__score')).toHaveText('2,0/5');
      await expect(readerPage.locator('.reviews-summary__count')).toHaveText(v.count);
      for (const width of [320, 375, 1440]) {
        await readerPage.setViewportSize({ width, height: 812 });
        await readerPage.waitForLoadState('load');
        const geometry = await readerPage.evaluate(() => {
          const section = document.querySelector('.community-reviews').getBoundingClientRect();
          const rating = document.querySelector('#personal-rating').getBoundingClientRect();
          return { document: document.documentElement.scrollWidth, viewport: document.documentElement.clientWidth, rating: rating.right, leftInset: rating.left - section.left, rightInset: section.right - rating.right };
        });
        expect(geometry.document).toBeLessThanOrEqual(geometry.viewport + 1);
        expect(geometry.rating).toBeLessThanOrEqual(geometry.viewport + 1);
        expect(geometry.leftInset).toBeLessThanOrEqual(16);
        expect(geometry.rightInset).toBeLessThanOrEqual(16);
        const screenshot = testInfo.outputPath(`ux-surface-opinions-closed-${v.locale}-${width}.png`);
        await readerPage.locator('#community-reviews').screenshot({ path: screenshot, animations: 'disabled' });
        await testInfo.attach(`opinions-closed-${v.locale}-${width}`, { path: screenshot, contentType: 'image/png' });
      }
      await settings.getByRole('button', { name: v.enable, exact: true }).click();
      await expect(settings.getByRole('button', { name: v.disable, exact: true })).toBeVisible();
      await visitor.reload();
      await expect(visitor.locator('.review-public').filter({ hasText: text })).toBeVisible();
      await expect(visitor.locator('#community-reviews')).not.toContainText('Texto que non debe publicarse');
      await expect(visitor.locator('.reviews-summary__score')).toHaveText('2,0/5');
    } finally { await publisher.close(); await reader.close(); await anon.close(); }
  });
}
