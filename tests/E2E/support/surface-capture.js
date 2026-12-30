const { expect } = require('@playwright/test');
const { writeFile } = require('node:fs/promises');
const { installSurfaceTiming, readSurfaceTiming } = require('./surface-timing.js');

const editorialForms = new Set(['editorial-create', 'editorial-edit', 'editorial-translation']);

async function assertEditorialControlGeometry(page, surface, viewport) {
  const card = page.locator('.backoffice__form-card');
  await expect(card).toBeVisible();
  const measured = await card.evaluate((element) => {
    const bounds = element.getBoundingClientRect();
    const controls = [...element.querySelectorAll('input:not([type=hidden]), textarea, select, button')]
      .filter((control) => control.getClientRects().length > 0);
    const removeButtons = [...element.querySelectorAll('[data-dynamic-remove]')]
      .map((button) => ({ width: button.getBoundingClientRect().width, height: button.getBoundingClientRect().height }));
    return {
      controls: controls.length,
      minInset: Math.min(...controls.map((control) => {
        const rect = control.getBoundingClientRect();
        return Math.min(rect.left - bounds.left, bounds.right - rect.right);
      })),
      removeButtons,
    };
  });

  const context = surface.key + ' at ' + viewport.width + 'px';
  expect(measured.controls, context + ': measure visible form controls').toBeGreaterThan(0);
  // A clipped form card can hide overflow even when the document width passes.
  expect(measured.minInset, context + ': controls must remain inside the padded card').toBeGreaterThanOrEqual(10);
  if (surface.key !== 'editorial-translation') {
    expect(measured.removeButtons.length, context + ': dynamic rows have removal controls').toBeGreaterThan(0);
    for (const button of measured.removeButtons) {
      expect(button.width, context + ': removal action must not collapse').toBeGreaterThanOrEqual(100);
      expect(button.height, context + ': removal text must not wrap one character per line').toBeLessThanOrEqual(100);
    }
  }
  await expect(page.locator('.backoffice__form > .backoffice__form-actions')).toBeVisible();
}

async function captureSurface(page, testInfo, surface, viewport) {
  await installSurfaceTiming(page);
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  const response = await page.goto(surface.path, { waitUntil: 'networkidle' });

  expect(response, surface.key + ': navigation should return an HTTP response').not.toBeNull();
  expect(response.status(), surface.key + ': expected HTTP status').toBe(surface.expectedStatus ?? 200);

  const expectedPath = new URL(surface.path, page.url()).pathname;
  const actualPath = new URL(page.url()).pathname;
  expect(
    actualPath,
    surface.key + ': route unexpectedly redirected to a different page',
  ).toBe(expectedPath);

  if (surface.expectedStatus !== undefined) {
    // These are synthetic public error URLs; report safe rendering metadata, not request data.
    console.info(JSON.stringify({ surface: surface.key, status: response.status(), title: await page.title(), headings: await page.locator('h1').allTextContents(), mainCount: await page.locator('main#main-content').count() }));
  }
  await expect(page.locator('#main-content'), surface.key + ': application main landmark').toBeVisible();
  const routeLocale = expectedPath.startsWith('/gl') ? 'gl' : (expectedPath.startsWith('/es') ? 'es' : /^(es|gl)(-|$)/);
  await expect(page.locator('html')).toHaveAttribute('lang', routeLocale);
  if (surface.expectedStatus !== undefined) {
    await expect(page.locator('body')).not.toContainText('Symfony Exception');
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex,nofollow');
  }

  const geometry = await page.evaluate(() => {
    const ids = [...document.querySelectorAll('[id]')].map((node) => node.id);
    return {
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      bodyWidth: document.body.scrollWidth,
      mainCount: document.querySelectorAll('main#main-content').length,
      duplicateIds: ids.filter((id, index) => ids.indexOf(id) !== index),
      missingImageAlt: document.querySelectorAll('img:not([alt])').length,
      locale: document.documentElement.lang,
      viewportHeight: document.documentElement.clientHeight,
      formCount: document.querySelectorAll('form').length,
      visibleFormControls: [...document.querySelectorAll('form input:not([type=hidden]), form select, form textarea')].filter((control) => control.getClientRects().length > 0).length,
    };
  });

  expect(geometry.documentWidth, surface.key + ' document overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.bodyWidth, surface.key + ' body overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.mainCount, surface.key + ': exactly one main landmark').toBe(1);
  expect(geometry.duplicateIds, surface.key + ': IDs must be unique').toEqual([]);
  expect(geometry.missingImageAlt, surface.key + ': images must have an alt attribute').toBe(0);

  if (editorialForms.has(surface.key)) {
    await assertEditorialControlGeometry(page, surface, viewport);
  }

  const performance = await readSurfaceTiming(page);
  expect(performance.navigationTtfbMs, surface.key + ' navigation timing').not.toBeNull();
  expect(performance.domContentLoadedMs, surface.key + ' DOM ready timing').not.toBeNull();

  const stem = 'ux-surface-' + surface.key + '-' + viewport.width;
  const name = stem + '.png';
  const screenshotPath = testInfo.outputPath(name);
  const mask = [page.locator('#two-factor-secret'), page.locator('#provisioning-uri'), page.locator('#two-factor-qr')];
  await page.screenshot({ path: screenshotPath, fullPage: true, animations: 'disabled', mask });
  await testInfo.attach(name, { path: screenshotPath, contentType: 'image/png' });
  const geometryName = stem + '-geometry.json';
  const geometryPath = testInfo.outputPath(geometryName);
  await writeFile(geometryPath, JSON.stringify({ ...geometry, httpStatus: response.status(), performance: { ...performance, mode: 'mixed-cache-lab' } }, null, 2));
  await testInfo.attach(geometryName, { path: geometryPath, contentType: 'application/json' });
}


module.exports = { captureSurface, editorialForms };
