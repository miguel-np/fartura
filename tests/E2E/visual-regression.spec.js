const { test, expect } = require('@playwright/test');

const viewports = [320, 375, 768, 1280, 1440];
const surfaces = [
  { key: 'home', path: '/es' },
  { key: 'search-empty', path: '/es/buscar' },
  { key: 'search-no-results', path: '/es/buscar?q=fartura-regression-query-with-no-matches' },
];

test.describe('visual baseline capture and viewport invariants', () => {
  for (const surface of surfaces) {
    test(`${surface.key}: no document-level horizontal overflow`, async ({ page }, testInfo) => {
      for (const width of viewports) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(surface.path);
        await expect(page.locator('#main-content')).toBeVisible();
        if (surface.key.startsWith('search-')) {
          await expect(page.locator('#search-q')).toBeVisible();
        }
        if (surface.key === 'search-no-results') {
          await expect(page.getByText('No hemos encontrado recetas que coincidan con tu búsqueda.')).toBeVisible();
        }

        const dimensions = await page.evaluate(() => ({
          documentWidth: document.documentElement.scrollWidth,
          viewportWidth: document.documentElement.clientWidth,
        }));
        expect(
          dimensions.documentWidth,
          `${surface.key} overflows at ${width}px (${JSON.stringify(dimensions)})`,
        ).toBeLessThanOrEqual(dimensions.viewportWidth + 1);

        const screenshotPath = testInfo.outputPath(`${surface.key}-${width}.png`);
        await page.screenshot({
          path: screenshotPath,
          fullPage: true,
          animations: 'disabled',
        });
        await testInfo.attach(`${surface.key}-${width}`, {
          path: screenshotPath,
          contentType: 'image/png',
        });
      }
    });
  }
});

test('mobile sign-in keeps the empty email field and its focus ring visible', async ({ page }) => {
  test.skip(process.platform !== 'linux', 'The reference images use Chromium on Linux.');
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/es/acceder');
  const email = page.locator('#username');
  await expect(email).toHaveValue('');
  await page.evaluate(() => document.fonts.ready);
  for (const state of ['rest', 'focus']) {
    if (state === 'focus') {
      await email.focus();
      await expect(email).toBeFocused();
    }
    // Include the outer focus ring, keeping text and dynamic content outside the crop.
    const { x, y, width, height } = await email.boundingBox();
    await expect(page).toHaveScreenshot(`mobile-email-${state}.png`, {
      clip: { x: Math.round(x) - 6, y: Math.round(y) - 6, width: Math.round(width) + 12, height: Math.round(height) + 12 },
      animations: 'disabled',
      threshold: 0.05,
      maxDiffPixels: 10,
    });
  }
});
