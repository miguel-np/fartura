const { test, expect } = require('@playwright/test');
const { execFile } = require('node:child_process');
const { promisify } = require('node:util');
const { writeFile } = require('node:fs/promises');
const { PNG } = require('pngjs');

const run = promisify(execFile);
const png = Buffer.from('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', 'base64');

function largeSyntheticPng() {
  // Deterministic high-entropy pixels, to exercise a real file larger than PHP's
  // historical 2 MiB default without using a user photo or an oversized pixel count.
  const fixture = new PNG({ width: 1024, height: 1024 });
  let state = 0x13579bdf;
  for (let i = 0; i < fixture.data.length; i += 4) {
    state ^= state << 13;
    state ^= state >>> 17;
    state ^= state << 5;
    fixture.data[i] = state & 255;
    fixture.data[i + 1] = (state >>> 8) & 255;
    fixture.data[i + 2] = (state >>> 16) & 255;
    fixture.data[i + 3] = 255;
  }
  return PNG.sync.write(fixture, { colorType: 2 });
}

async function captureCover(page, testInfo, state, locale, widths) {
  // The headless no-JavaScript page can expose DOM content before render-blocking
  // styles finish loading. Verify the actual styled surface before measuring it.
  await page.waitForLoadState('load');
  await expect(page.locator('.editorial-cover-page')).toHaveCSS('display', 'grid');
  for (const width of widths) {
    await page.setViewportSize({ width, height: 812 });
    const geometry = await page.evaluate(() => ({
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      bodyWidth: document.body.scrollWidth,
      mainCount: document.querySelectorAll('main#main-content').length,
      headingCount: document.querySelectorAll('h1').length,
      missingImageAlt: document.querySelectorAll('img:not([alt])').length,
      overflowElements: [...document.querySelectorAll('main *')].filter((element) => {
        const box = element.getBoundingClientRect();
        return element.getClientRects().length > 0 && (box.right > document.documentElement.clientWidth + 1 || box.left < -1);
      }).map((element) => {
        const chain = [];
        for (let node = element; node && chain.length < 5; node = node.parentElement) {
          const rect = node.getBoundingClientRect();
          const style = getComputedStyle(node);
          chain.push({ tag: node.tagName, class: typeof node.className === 'string' ? node.className : '', x: Math.round(rect.left), width: Math.round(rect.width), cssWidth: style.width, maxInline: style.maxInlineSize, grid: style.gridTemplateColumns, padding: style.paddingInline, display: style.display });
        }
        return chain;
      }).slice(0, 12),
      controlsFit: [...document.querySelectorAll('main input:not([type=hidden]), main button, main a.button')]
        .filter((element) => element.getClientRects().length > 0)
        .every((element) => {
          const box = element.getBoundingClientRect();
          return box.left >= -1 && box.right <= document.documentElement.clientWidth + 1;
        }),
    }));
    expect(geometry.documentWidth, JSON.stringify(geometry.overflowElements)).toBeLessThanOrEqual(width + 1);
    expect(geometry.bodyWidth).toBeLessThanOrEqual(width + 1);
    expect(geometry.mainCount).toBe(1);
    expect(geometry.headingCount).toBe(1);
    expect(geometry.missingImageAlt).toBe(0);
    expect(geometry.controlsFit).toBeTruthy();
    const prefix = 'ux-surface-editorial-cover-' + locale + '-' + state + '-' + width;
    const screenshot = testInfo.outputPath(prefix + '.png');
    const json = testInfo.outputPath(prefix + '-geometry.json');
    await page.screenshot({ path: screenshot, fullPage: true, animations: 'disabled' });
    await writeFile(json, JSON.stringify(geometry, null, 2));
    await testInfo.attach(prefix, { path: screenshot, contentType: 'image/png' });
    await testInfo.attach(prefix + '-geometry', { path: json, contentType: 'application/json' });
  }
}

test('only the author can manage a processed cover without losing editor changes', async ({ browser }, testInfo) => {
  test.setTimeout(90_000);
  const context = await browser.newContext({ viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (176 + testInfo.retry) } });
  try {
    const page = await context.newPage();
    await page.goto('/es/acceder');
    await page.getByLabel('Correo electrónico').fill(process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test');
    await page.getByLabel('Contraseña', { exact: true }).fill(process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/?$/);
    await page.goto('/es/editor/recetas/nueva');
    const title = 'Portada E2E ' + Date.now();
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(title);
    await page.locator('input[name="ingredients[0][reference]"]').fill('patata');
    await page.locator('textarea[name="steps[0][instruction]"]').fill('Cocer.');
    await page.locator('button[name="intent"][value="draft"]').click();
    await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
    const row = page.getByRole('row').filter({ hasText: title });
    await row.getByRole('link', { name: 'Editar', exact: true }).click();
    const editorTitle = page.getByRole('textbox', { name: 'Título', exact: true });
    const newTitle = title + ' sin guardar';
    await editorTitle.fill(newTitle);
    const popupPromise = context.waitForEvent('page');
    await page.getByRole('link', { name: 'Gestionar portada', exact: true }).click();
    const cover = await popupPromise;
    await expect(cover.getByRole('heading', { name: 'Portada de la receta' })).toBeVisible();
    await expect(editorTitle).toHaveValue(newTitle);
    await captureCover(cover, testInfo, 'empty', 'es', [320, 375, 768, 1440]);

    await cover.locator('#cover-file').setInputFiles({ name: 'incorrecta.png', mimeType: 'image/png', buffer: Buffer.from('not an image') });
    await cover.getByRole('button', { name: 'Subir foto', exact: true }).click();
    await expect(cover.getByRole('alert')).toContainText('No se pudo validar la imagen');
    await captureCover(cover, testInfo, 'invalid', 'es', [375]);
    await cover.locator('#cover-file').setInputFiles({ name: 'portada.png', mimeType: 'image/png', buffer: png });
    await cover.getByRole('button', { name: 'Subir foto', exact: true }).click();
    await expect(cover.locator('[data-cover-state]')).toContainText('pendiente');
    await expect(cover.getByRole('button', { name: 'Usar esta foto como portada' })).toHaveCount(0);
    await captureCover(cover, testInfo, 'pending', 'es', [375]);

    // This invokes the real Messenger worker only in the isolated E2E application, whose
    // storage and transactional mail services are local/in-memory in APP_ENV=test.
    expect(process.env.APP_ENV).toBe('test');
    expect(process.env.BASE_URL).toMatch(/^http:\/\/127\.0\.0\.1:[0-9]+$/);
    await run(process.env.E2E_PHP_BIN || 'php', ['bin/console', 'messenger:consume', 'async', '--limit=20', '--time-limit=8', '--no-interaction'], { timeout: 20_000 });
    await expect(cover.locator('[data-cover-state]')).toContainText('Actualiza el estado', { timeout: 10_000 });
    await cover.getByRole('link', { name: 'Actualizar estado' }).click();
    await expect(cover.locator('[data-cover-state]')).toContainText('lista');
    await expect(cover.getByRole('img', { name: 'Nueva foto de portada' })).toBeVisible();
    await expect.poll(() => cover.getByRole('img', { name: 'Nueva foto de portada' }).evaluate((image) => image.naturalWidth)).toBeGreaterThan(0);
    await captureCover(cover, testInfo, 'ready', 'es', [320, 375, 768, 1440]);
    await cover.getByRole('button', { name: 'Usar esta foto como portada' }).click();
    await expect(cover.getByRole('img', { name: 'Portada actual' })).toBeVisible();
    await expect(editorTitle).toHaveValue(newTitle);
    await cover.getByRole('button', { name: 'Quitar portada actual' }).click();
    await expect(cover.getByText('Esta receta no tiene una portada visible.')).toBeVisible();
    await expect(editorTitle).toHaveValue(newTitle);
  } finally {
    await context.close();
  }
});

test('the published cover workflow works in Galician without JavaScript', async ({ browser }, testInfo) => {
  test.setTimeout(60_000);
  const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 320, height: 740 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (179 + testInfo.retry) } });
  const reader = await browser.newContext({ javaScriptEnabled: false });
  try {
    const page = await context.newPage();
    await page.goto('/es/acceder');
    await page.getByLabel('Correo electrónico').fill(process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test');
    await page.getByLabel('Contraseña', { exact: true }).fill(process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/?$/);
    const fixture = '00000000-0000-7000-8000-000000000001';
    const url = '/gl/editor/receitas/' + fixture + '/portada';
    const publicCover = '/media/recipes/' + fixture + '/cover/thumb.webp';
    await page.goto(url);
    await expect(page.getByRole('heading', { name: 'Portada da receita' })).toBeVisible();
    // The test fixture has no cover; ensure the state is recoverable on retries.
    const remove = page.getByRole('button', { name: 'Quitar portada actual' });
    if (await remove.isVisible()) await remove.click();
    const cancel = page.getByRole('button', { name: 'Cancelar nova foto' });
    if (await cancel.isVisible()) await cancel.click();
    expect((await reader.request.get(publicCover)).status()).toBe(404);

    const largePhoto = largeSyntheticPng();
    expect(largePhoto.length).toBeGreaterThan(2 * 1024 * 1024);
    expect(largePhoto.length).toBeLessThan(8 * 1024 * 1024);
    await page.locator('#cover-file').setInputFiles({ name: 'portada.png', mimeType: 'image/png', buffer: largePhoto });
    await page.getByRole('button', { name: 'Subir foto', exact: true }).click();
    await expect(page.locator('[data-cover-state]')).toContainText('pendente');
    expect((await reader.request.get(publicCover)).status()).toBe(404);
    expect(process.env.APP_ENV).toBe('test');
    expect(process.env.BASE_URL).toMatch(/^http:\/\/127\.0\.0\.1:[0-9]+$/);
    await run(process.env.E2E_PHP_BIN || 'php', ['bin/console', 'messenger:consume', 'async', '--limit=20', '--time-limit=8', '--no-interaction'], { timeout: 20_000 });
    await page.getByRole('link', { name: 'Actualizar estado' }).click();
    await expect(page.locator('[data-cover-state]')).toContainText('lista');
    await captureCover(page, testInfo, 'ready', 'gl', [320, 1440]);
    await page.setViewportSize({ width: 320, height: 740 });
    await page.getByRole('button', { name: 'Usar esta foto como portada' }).click();
    const publicResponse = await reader.request.get(publicCover);
    expect(publicResponse.status()).toBe(200);
    expect(publicResponse.headers()['content-type']).toBe('image/webp');
    const editorResponse = await reader.request.get(url, { maxRedirects: 0 });
    expect(editorResponse.status()).toBe(302);
    expect(editorResponse.headers().location).toMatch(/\/gl\/entrar$/);
    await page.getByRole('button', { name: 'Quitar portada actual' }).click();
    expect((await reader.request.get(publicCover)).status()).toBe(404);
    await expect(page.getByText('Esta receita non ten portada visible.')).toBeVisible();
    expect(await page.locator('body').evaluate((body) => body.scrollWidth)).toBeLessThanOrEqual(321);
  } finally {
    await reader.close();
    await context.close();
  }
});
