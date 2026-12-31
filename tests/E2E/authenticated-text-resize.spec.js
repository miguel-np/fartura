const { test, expect } = require('@playwright/test');

const actors = [
  { email: process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test', password: process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456', locale: 'es', author: true, paths: ['/es/editor/recetas', '/es/editor/recetas/nueva', '/es/perfil', '/es/favoritos', '/es/colecciones', '/es/cuenta/seguridad', '/es/cuenta/privacidad'] },
  { email: process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test', password: process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456', locale: 'gl', author: false, paths: ['/gl/perfil', '/gl/favoritos', '/gl/coleccions', '/gl/conta/seguridade', '/gl/conta/privacidade'] },
];

async function assertCreate(nav, width) {
  const create = nav.locator('a[href="/es/editor/recetas/nueva"]');
  await expect(create).toBeVisible();
  if (width <= 640) await create.scrollIntoViewIfNeeded();
  const bounds = await create.boundingBox();
  expect.soft(bounds.x + bounds.width, 'Create remains horizontally reachable').toBeLessThanOrEqual(width + 1);
}

for (const [index, actor] of actors.entries()) {
  test(actor.locale + ': authenticated screens keep navigation and editor usable at 200% text', async ({ browser }, testInfo) => {
    test.setTimeout(90000);
    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (210 + index * 3 + testInfo.retry) } });
    try {
      const page = await context.newPage();
      await page.goto('/es/acceder');
      await page.locator('[name="_username"]').fill(actor.email);
      await page.locator('[name="_password"]').fill(actor.password);
      await page.getByRole('button', { name: 'Acceder', exact: true }).click();
      await expect(page).toHaveURL(/\/es$/);
      for (const path of actor.paths) {
        expect((await page.goto(path)).status()).toBe(200);
        await expect(page.locator('html')).toHaveAttribute('lang', actor.locale);
        await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
        for (const width of [375, 768, 1440]) {
          await page.setViewportSize({ width, height: 900 });
          const overflow = await page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) - innerWidth);
          expect.soft(overflow, path + ' at ' + width + ' CSS px').toBeLessThanOrEqual(1);
          await expect(page.locator('.nav-language__trigger')).toBeVisible();
          const language = await page.locator('.nav-language__trigger').boundingBox();
          expect.soft(language.x + language.width, 'Language trigger stays within the viewport').toBeLessThanOrEqual(width + 1);
          const nav = page.locator(width <= 640 ? '.mobile-nav' : '.nav-account-actions');
          await expect(nav).toBeVisible();
          if (actor.author) await assertCreate(nav, width);
          if (path.endsWith('/nueva')) {
            const remove = page.locator('[data-dynamic-remove="ingredients"]').first();
            await expect(remove).toBeVisible();
            const clipped = await remove.evaluate(button => button.scrollWidth - button.clientWidth);
            expect.soft(clipped, 'Remove ingredient text fits').toBeLessThanOrEqual(1);
            await expect(page.getByRole('button', { name: 'Guardar borrador', exact: true })).toBeVisible();
          }
        }
      }
    } finally { await context.close(); }
  });
}
