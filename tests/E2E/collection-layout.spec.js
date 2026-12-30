const { test, expect } = require('@playwright/test');

test('empty collections prioritize creation, then recover from invalid names and show the created collection', async ({ browser }, testInfo) => {
  test.setTimeout(60_000);
  const fixture = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
  const at = fixture.lastIndexOf('@');
  const email = fixture.slice(0, at) + '+serial-collection-layout-' + testInfo.retry + fixture.slice(at);
  const context = await browser.newContext({ javaScriptEnabled: false, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (166 + testInfo.retry) } });
  try {
    const page = await context.newPage();
    await page.goto('/es/acceder');
    await page.getByLabel('Correo electrónico').fill(email);
    await page.getByLabel('Contraseña', { exact: true }).fill(process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/?$/);
    for (const [path, title, metric] of [['/es/colecciones', 'Nueva colección', 'Recetas en colecciones'], ['/gl/coleccions', 'Nova colección', 'Receitas en coleccións']]) {
      for (const width of [320,375,768,1440]) {
        await page.setViewportSize({ width, height: 812 });
        await page.goto(path);
        const create = page.locator('#collection-name');
        const summary = page.locator('.collection-summary');
        await expect(page.getByRole('heading', { name: title, exact: true })).toBeVisible();
        await expect(summary).toContainText(metric);
        expect((await create.boundingBox()).y).toBeLessThan((await summary.boundingBox()).y);
        await expect(summary.locator('a')).toHaveCount(0);
        await expect(page.locator('main#main-content')).toBeVisible();
      }
    }
    await page.setViewportSize({ width: 320, height: 740 });
    await page.goto('/es/colecciones');
    await page.getByRole('textbox', { name: 'Nueva colección', exact: true }).fill('   ');
    await page.getByRole('button', { name: 'Crear colección' }).click();
    await expect(page.getByRole('alert')).toContainText('Introduce un nombre para la colección');
    await expect(page.getByRole('textbox', { name: 'Nueva colección', exact: true })).toBeVisible();
    const name = 'Cenas de prueba ' + Date.now();
    await page.getByRole('textbox', { name: 'Nueva colección', exact: true }).fill(name);
    await page.getByRole('button', { name: 'Crear colección' }).click();
    const item = page.getByRole('link', { name, exact: true });
    await expect(item).toBeVisible();
    await page.reload();
    await expect(item).toBeVisible();
    await item.click();
    await expect(page.getByRole('heading', { name, exact: true })).toBeVisible();
    await expect(page.getByText('Esta colección todavía no contiene recetas.')).toBeVisible();
    await page.getByRole('link', { name: 'Volver a colecciones', exact: true }).click();
    await expect(item).toBeVisible();
  } finally {
    await context.close();
  }
});
