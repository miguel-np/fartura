const { test, expect } = require('@playwright/test');

const viewports = [
  { name: 'small-mobile', width: 320, height: 740 },
  { name: 'mobile', width: 375, height: 812 },
  { name: 'tablet', width: 768, height: 1024 },
  { name: 'laptop', width: 1280, height: 800 },
  { name: 'desktop', width: 1440, height: 900 },
];

const publicPaths = ['/', '/buscar', '/registro', '/login'];

async function assertNoAccidentalHorizontalOverflow(page) {
  await expect.poll(() => page.evaluate(() =>
    document.documentElement.scrollWidth <= window.innerWidth + 1
      && document.body.scrollWidth <= window.innerWidth + 1
  )).toBeTruthy();
}

test.describe('responsive layout resilience', () => {
  for (const viewport of viewports) {
    test(viewport.name + ': public surfaces fit the viewport', async ({ browser }) => {
      const context = await browser.newContext({
        viewport: { width: viewport.width, height: viewport.height },
      });
      const page = await context.newPage();

      for (const path of publicPaths) {
        await page.goto(path, { waitUntil: 'domcontentloaded' });
        await assertNoAccidentalHorizontalOverflow(page);
        await expect(page.locator('main#main-content')).toBeVisible();
      }

      await context.close();
    });
  }

  test('long editorial content and enlarged text do not widen the document', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto('/', { waitUntil: 'domcontentloaded' });

    await page.evaluate(() => {
      document.documentElement.style.fontSize = '200%';

      const longText =
        'SupercalifragilisticoespialidosamenteextraordinariamenteLargoSinEspaciosParaValidarLaResilienciaVisual';
      const longTitle = longText + longText + longText;

      document.querySelectorAll(
        '.hero-discovery h1, .section-header h2, .recipe-card__title, .recipe-card__description, .meta'
      ).forEach((element) => {
        element.textContent = longTitle;
      });

      document.querySelectorAll(
        '.hero-actions .button, .recipe-actions .button, button'
      ).forEach((element) => {
        if (element.offsetParent !== null) {
          element.textContent = longText;
        }
      });
    });

    await assertNoAccidentalHorizontalOverflow(page);
  });
});
